<?php

namespace Tests\Feature\Reservations;

use App\Console\Commands\ConfigureRoomDemo;
use App\Models\User;
use App\Services\RoomCatalogService;
use App\Services\RoomReservationService;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\RoomBookingFixtures as Fixtures;
use Tests\TestCase;

class RoomCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_room_catalog_requires_verified_exact_authority_and_has_no_admin_role_bypass(): void
    {
        $this->get(route('rooms.index'))->assertRedirect(route('login'));
        $this->post(route('rooms.store'), $this->input())->assertRedirect(route('login'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($user)->get(route('rooms.index'))->assertForbidden();
        $this->post(route('rooms.store'), $this->input())->assertForbidden();
        $user->givePermissionTo(Permission::findOrCreate('resource.manage', 'web'));
        $this->get(route('rooms.index'))->assertOk();
        $user->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($user->fresh())->get(route('rooms.index'))->assertRedirect(route('verification.notice'));
        $this->assertDatabaseCount('resources', 0);
    }

    public function test_catalog_search_keeps_the_filtered_page_when_reviewing_and_editing_a_room(): void
    {
        $this->actingAs($this->actor());
        $now = now();
        $rows = [];
        foreach (range(101, 122) as $number) {
            $rows[] = ['kind' => 'room', 'label' => "Studio {$number}", 'retired_at' => $now];
        }
        DB::table('resources')->insert($rows);
        DB::table('resources')->insert(['kind' => 'room', 'label' => 'Studio Active']);
        DB::table('resources')->insert(['kind' => 'room', 'label' => 'Seminar Hall', 'retired_at' => $now]);

        $this->get(route('rooms.index', ['state' => 'retired', 'q' => '122']))->assertOk()
            ->assertViewHas('rooms', fn ($rooms) => $rooms->pluck('label')->all() === ['Studio 122']);
        $first = $this->get(route('rooms.index', ['state' => 'retired', 'q' => 'sTuDio']))->assertOk()
            ->assertSeeText('Showing 1–20 of 22 retired rooms')->assertDontSeeText('Studio 122');
        $next = $first->viewData('rooms')->nextPageUrl();
        $this->assertNotNull($next);
        $first->assertSee($next);
        $second = $this->get($next)->assertOk()->assertSeeText('Showing 21–22 of 22 retired rooms');
        $dom = $this->catalogMarkup($second->getContent());
        $clear = $dom->evaluate('string(//main//a[contains(., "Clear search")]/@href)');
        $this->get($clear)->assertOk()->assertSeeText('Showing 1–20 of 23 retired rooms')
            ->assertDontSeeText('Studio Active');
        $create = $dom->evaluate('string(//main//a[contains(., "Create room")]/@href)');
        $createForm = $this->catalogMarkup($this->get($create)->assertOk()->getContent());
        $store = $createForm->evaluate('string(//main//form[@method="post"]/@action)');
        $created = $this->post($store, $this->input(['label' => 'New Active Room']))->assertRedirect();
        $createdPage = $this->get($created->headers->get('Location'))->assertOk()->assertSeeText('New Active Room');
        $this->get($this->catalogBackUrl($createdPage->getContent()))->assertOk()->assertSeeText('Showing 21–22 of 22 retired rooms');

        $review = $dom->evaluate('string(//main//a[contains(., "Studio 122")]/@href)');
        $page = $this->get($review)->assertOk()->assertSeeText('Studio 122');
        $form = $this->catalogMarkup($page->getContent());
        $update = $form->evaluate('string(//main//form[@method="post"]/@action)');
        $this->get($this->catalogBackUrl($page->getContent()))->assertOk()->assertSeeText('Showing 21–22 of 22 retired rooms')
            ->assertViewHas('rooms', fn ($rooms) => $rooms->pluck('label')->all() === ['Studio 121', 'Studio 122']);

        $change = $this->change(['label' => 'Studio 122 Annex']);
        $this->post($update, [...$change, 'q' => 'unexpected body field'])->assertUnprocessable();
        $saved = $this->post($update, $change)->assertRedirect();
        $page = $this->get($saved->headers->get('Location'))->assertOk()->assertSeeText('Studio 122 Annex');
        $this->get($this->catalogBackUrl($page->getContent()))->assertOk()->assertSeeText('Showing 21–22 of 22 retired rooms')
            ->assertViewHas('rooms', fn ($rooms) => $rooms->pluck('label')->all() === ['Studio 121', 'Studio 122 Annex']);
    }

    public function test_catalog_search_treats_special_characters_literally_and_limits_results_to_rooms_in_the_selected_state(): void
    {
        $this->actingAs($this->actor());
        $label = 'Lab 50%_A!';
        DB::table('resources')->insert(['kind' => 'room', 'label' => $label]);
        DB::table('resources')->insert(['kind' => 'room', 'label' => 'Lab 500XA']);
        DB::table('resources')->insert(['kind' => 'room', 'label' => $label.' retired', 'retired_at' => now()]);
        DB::table('resources')->insert(['kind' => 'equipment', 'label' => $label.' kit', 'total_qty' => 2, 'unavailable_on_hand' => 0]);

        foreach (['50%', '_A', 'A!'] as $search) {
            $this->get(route('rooms.index', ['q' => $search]))->assertOk()
                ->assertViewHas('rooms', fn ($rooms) => $rooms->pluck('label')->all() === [$label]);
        }
        $this->get(route('rooms.index', ['q' => 'not present']))->assertOk()->assertSeeText('No active rooms match your search.')
            ->assertViewHas('rooms', fn ($rooms) => $rooms->isEmpty());
        foreach ([['array'], str_repeat('a', 256)] as $invalidSearch) {
            $this->get(route('rooms.index', ['q' => $invalidSearch]))->assertUnprocessable();
        }
    }

    private function catalogBackUrl(string $html): string
    {
        $index = route('rooms.index').'?';
        $url = $this->catalogMarkup($html)->evaluate("string(//main//a[starts-with(@href, '{$index}')]/@href)");
        $this->assertNotSame('', $url);

        return $url;
    }

    private function catalogMarkup(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $this->assertTrue($document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));

        return new DOMXPath($document);
    }

    public function test_creation_normalizes_label_and_commits_room_audit_and_receipt_once(): void
    {
        $actor = $this->actor();
        $data = $this->input(['label' => "  Synthetic\t Room\u{00A0}201  "]);
        $result = $this->service()->create($actor, $data);
        $this->assertDatabaseHas('resources', ['id' => $result['room_id'], 'kind' => 'room', 'label' => 'Synthetic Room 201',
            'total_qty' => null, 'unavailable_on_hand' => null, 'retired_at' => null, 'version' => 0]);
        $this->assertDatabaseHas('audit_events', ['event_key' => $result['event_key'], 'subject_type' => 'resource', 'event_type' => 'room.create']);
        $this->assertDatabaseHas('command_receipts', ['operation' => 'room.catalog', 'idempotency_key' => $data['idempotency_key']]);
        $replay = $this->service()->create($actor, $data);
        $this->assertTrue($replay['replayed']);
        $this->assertSame($result['room_id'], $replay['room_id']);
        $this->assertDatabaseCount('resources', 1);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
    }

    public function test_retired_name_is_reserved_but_different_kind_can_share_a_label(): void
    {
        $actor = $this->actor();
        $room = $this->service()->create($actor, $this->input());
        $this->service()->change($actor, $room['room_id'], $this->change(['action' => 'retire']));
        try {
            $this->service()->create($actor, $this->input(['label' => 'synthetic room 201']));
            $this->fail('A retired room must retain its normalized label.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('label', $exception->errors());
        }
        DB::table('resources')->insert(['kind' => 'equipment', 'label' => 'Synthetic Room 201', 'total_qty' => 1, 'unavailable_on_hand' => 0, 'version' => 0]);
        $this->assertDatabaseCount('resources', 2);
    }

    public function test_rename_retirement_and_reactivation_preserve_resource_and_staff_scope_identity(): void
    {
        $actor = $this->actor();
        $room = $this->service()->create($actor, $this->input());
        DB::table('staff_scopes')->insert(['user_id' => $actor->id, 'resource_id' => $room['room_id'],
            'capability' => 'reservation.view-assigned', 'active' => true, 'assigned_at' => now()->utc()->format('Y-m-d H:i:s.u'), 'revision' => 0]);
        $this->service()->change($actor, $room['room_id'], $this->change(['action' => 'rename', 'label' => 'Synthetic Room 202']));
        $this->service()->change($actor, $room['room_id'], $this->change(['action' => 'retire', 'expected_version' => '1']));
        $this->service()->change($actor, $room['room_id'], $this->change(['action' => 'reactivate', 'expected_version' => '2']));
        $this->assertDatabaseHas('resources', ['id' => $room['room_id'], 'label' => 'Synthetic Room 202', 'version' => 3, 'retired_at' => null]);
        $this->assertDatabaseHas('staff_scopes', ['user_id' => $actor->id, 'resource_id' => $room['room_id'], 'active' => 1, 'revision' => 0]);
        $this->service()->create($actor, $this->input());
        $this->assertDatabaseCount('resources', 2);
    }

    public function test_stale_change_changed_replay_payload_and_no_op_do_not_add_effects(): void
    {
        $actor = $this->actor();
        $created = $this->service()->create($actor, $this->input());
        $change = $this->change(['action' => 'retire']);
        $this->service()->change($actor, $created['room_id'], $change);
        $this->assertTrue($this->service()->change($actor, $created['room_id'], $change)['replayed']);
        foreach ([$this->change(['action' => 'reactivate']), [...$change, 'reason' => 'Different reason'],
            $this->change(['action' => 'retire', 'expected_version' => '1'])] as $invalid) {
            try {
                $this->service()->change($actor, $created['room_id'], $invalid);
                $this->fail('Changed, stale or no-op commands must fail.');
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }
        $this->assertDatabaseCount('audit_events', 2);
        $this->assertDatabaseCount('command_receipts', 2);
        $this->assertDatabaseHas('resources', ['id' => $created['room_id'], 'version' => 1]);
    }

    public function test_revoked_authority_denies_historical_receipt_even_with_loaded_permissions(): void
    {
        $actor = $this->actor();
        $input = $this->input();
        $this->service()->create($actor, $input);
        $actor->load('permissions');
        DB::table('model_has_permissions')->where('model_id', $actor->id)->where('model_type', $actor->getMorphClass())->delete();
        try {
            $this->service()->create($actor, $input);
            $this->fail('Revoked grants must deny replay.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('audit_events', 1);
    }

    public function test_protected_shape_fields_and_unsupported_input_are_rejected_without_changes(): void
    {
        $actor = $this->actor();
        foreach (['kind' => 'equipment', 'total_qty' => '8', 'version' => '3', 'retired_at' => '2026-11-17', 'unexpected' => 'value'] as $field => $value) {
            try {
                $this->service()->create($actor, $this->input([$field => $value]));
                $this->fail('Protected or unexpected input must fail.');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
        $this->assertDatabaseCount('resources', 0);
        $this->assertDatabaseCount('audit_events', 0);
        $this->assertDatabaseCount('command_receipts', 0);
    }

    public function test_receipt_failure_rolls_back_catalog_and_audit_writes(): void
    {
        $actor = $this->actor();
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail): void {
            if ($fail && str_starts_with(strtolower(ltrim($sql)), 'insert') && str_contains($sql, 'command_receipts')) {
                throw new \RuntimeException('Synthetic receipt failure');
            }
        });
        try {
            $this->service()->create($actor, $this->input());
            $this->fail('Expected injected receipt failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic receipt failure', $exception->getMessage());
        } finally {
            $fail = false;
        }
        $this->assertDatabaseCount('resources', 0);
        $this->assertDatabaseCount('audit_events', 0);
        $this->assertDatabaseCount('command_receipts', 0);
    }

    public function test_http_forms_render_and_failed_review_keeps_version_and_key_until_explicit_refresh(): void
    {
        $actor = $this->actor();
        $this->actingAs($actor)->get(route('rooms.create'))->assertOk();
        $create = [...$this->input(), '_token' => 'csrf-test-placeholder'];
        $response = $this->post(route('rooms.store'), $create);
        $room = DB::table('resources')->first();
        $show = route('rooms.show', $room->id);
        $response->assertRedirect($show)->assertSessionHas('room_catalog_created', (string) $room->id);
        $sessionCookie = config('session.cookie');
        $saved = $this->withCookie($sessionCookie, $response->getCookie($sessionCookie)->getValue())->get($show)->assertOk();
        $markup = $this->catalogMarkup($saved->getContent());
        $this->assertStringContainsString($room->label.' was created.', $markup->evaluate('normalize-space(//main)'));
        $manage = '//main//details[summary[normalize-space(.)="Manage room"]]';
        $this->assertCount(1, $markup->query($manage.'[not(@open)]'));

        $this->post(route('rooms.store'), $create)->assertRedirect($show)
            ->assertSessionHas('status', 'Previous room command retrieved.')->assertSessionMissing('room_catalog_created');

        $invalid = $this->change();
        $failed = $this->post(route('rooms.update', $room->id), $invalid)->assertStatus(422);
        $markup = $this->catalogMarkup($failed->getContent());
        $this->assertCount(1, $markup->query($manage.'[@open]'));
        $this->assertSame($invalid['reason'], $markup->evaluate('string(//textarea[@name="reason"])'));

        $input = $this->change(['action' => 'retire']);
        DB::table('resources')->where('id', $room->id)->update(['version' => 1]);
        $stale = $this->post(route('rooms.update', $room->id), $input)->assertStatus(409)
            ->assertSee('value="'.$input['idempotency_key'].'"', false)->assertSee('name="expected_version" value="0"', false);
        $markup = $this->catalogMarkup($stale->getContent());
        $this->assertCount(1, $markup->query($manage.'[@open]'));
        $this->assertSame('retire', $markup->evaluate('string(//select[@name="action"]/option[@selected]/@value)'));
        $this->get(route('rooms.show', $room->id))->assertOk()->assertSee('name="expected_version" value="0"', false);
        $this->get(route('rooms.show', ['room' => $room->id, 'fresh' => 1]))->assertOk()->assertSee('name="expected_version" value="1"', false);
    }

    public function test_retirement_preserves_saved_request_snapshots_and_does_not_cancel_it(): void
    {
        $fixture = Fixtures::make();
        [$group] = Fixtures::storedGroup($fixture);
        $before = DB::table('reservation_groups')->where('id', $group)->first();
        $actor = $this->actor();
        $this->service()->change($actor, (string) $before->resource_id, $this->change(['action' => 'retire']));
        $after = DB::table('reservation_groups')->where('id', $group)->first();
        $this->assertSame($before->snapshots, $after->snapshots);
        $this->assertSame($before->decision_state, $after->decision_state);
        $this->assertSame((string) $before->version, (string) $after->version);
    }

    public function test_demo_catalog_extends_the_reviewed_timetable_without_disturbing_existing_bookings(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-16 08:00:00', 'UTC'));
        $fixture = Fixtures::make();
        $admin = $this->demoAdministrator();

        DB::table('resources')->where('id', $fixture['room'])->update(['label' => 'RM 101']);
        $otherRoom = (string) DB::table('resources')->insertGetId(['kind' => 'room', 'label' => 'Unreviewed seminar room', 'version' => 0]);
        [$disk, $key, $source, $checksum, $class, $block] = $this->demoTimetableWithClass($fixture);

        $bookings = app(RoomReservationService::class);
        $bookings->submit($fixture['requester'], Fixtures::command($fixture));
        $before = Fixtures::state();
        $expected = [
            'RM 101', 'RM 102', 'RM 103', 'RM 104', 'RM 105', 'RM 106',
            'RM 201', 'RM 202', 'RM 203',
            'Lab 1', 'Lab 2', 'Lab 3', 'Lab 4', 'Lab 5', 'Lab 6',
            'RM 401', 'RM 402', 'RM 403', 'EDL', 'Smart Room', 'ITL Room',
            'RM 501', 'RM 502', 'RM 503', 'RM 504', 'RM 505', 'RM 506',
        ];
        $this->installDemoCatalog($admin);

        $rooms = DB::table('resources')->where('kind', 'room')->where('id', '<>', $otherRoom)->pluck('id', 'label');
        $this->assertEqualsCanonicalizing($expected, $rooms->keys()->all());
        $this->assertSame($fixture['room'], (string) $rooms['RM 101']);
        $activeId = DB::table('terms')->where('id', $fixture['term'])->value('active_import_id');
        $this->assertNotSame($fixture['import'], (string) $activeId);
        $active = DB::table('schedule_imports')->where('id', $activeId)->firstOrFail();
        $this->assertEqualsCanonicalizing($rooms->map(fn ($id) => (string) $id)->values()->all(), json_decode($active->reviewed_room_ids, true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame($source, $disk->get($key));
        $this->assertSame($active->checksum, hash('sha256', $disk->get($active->storage_key)));
        $this->assertDatabaseHas('schedule_imports', ['id' => $fixture['import'], 'checksum' => $checksum, 'storage_key' => $key]);

        $activeBlock = DB::table('class_blocks')->where('import_id', $activeId)->where('resource_id', $fixture['room'])->sole();
        $this->assertDatabaseHas('class_blocks', ['id' => $block, 'import_id' => $fixture['import'], ...$class]);
        $this->assertDatabaseHas('room_claims', ['resource_id' => $fixture['room'], 'slot_start' => $class['starts_at'], 'class_block_id' => $activeBlock->id]);
        $after = Fixtures::state();
        foreach (['reservation_groups', 'reservation_occurrences', 'notification_outbox'] as $table) {
            $this->assertSame($before[$table], $after[$table]);
        }
        $this->assertSame(array_filter($before['room_claims'], fn ($claim) => $claim['occurrence_id'] !== null),
            array_filter($after['room_claims'], fn ($claim) => $claim['occurrence_id'] !== null));
        $existing = $bookings->availability($fixture['requester'], $fixture['room'], '2026-11-16');
        $this->assertEqualsCanonicalizing(['class', 'pending'], array_column($existing['intervals'], 'state'));
        $this->assertSame([], $bookings->availability($fixture['requester'], (string) $rooms['Lab 1'], '2026-11-16')['intervals']);
        $preview = $bookings->preview($fixture['requester'], [...$fixture['input'], 'resource_id' => (string) $rooms['Lab 1']]);
        $this->assertSame('Lab 1', $preview['snapshots']['resource_label']);
        try {
            $bookings->availability($fixture['requester'], $otherRoom, '2026-11-16');
            $this->fail('An unrelated room must still require timetable review.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->service()->change($admin, (string) $rooms['Lab 6'], $this->change(['action' => 'rename', 'label' => 'Renamed demo lab']));
        $this->service()->change($admin, (string) $rooms['RM 506'], $this->change(['action' => 'retire']));
        $beforeRetry = Fixtures::state();
        $this->installDemoCatalog($admin);
        $this->assertSame($beforeRetry, Fixtures::state());
        $this->assertDatabaseCount('resources', 28);
        $this->assertDatabaseCount('schedule_imports', 2);
        $this->assertDatabaseHas('terms', ['id' => $fixture['term'], 'active_import_id' => $activeId]);
        $this->assertDatabaseHas('resources', ['id' => $rooms['Lab 6'], 'label' => 'Renamed demo lab']);
        $this->assertNotNull(DB::table('resources')->where('id', $rooms['RM 506'])->value('retired_at'));
    }

    public function test_demo_catalog_rolls_back_when_the_reviewed_private_timetable_has_changed(): void
    {
        $fixture = Fixtures::make();
        [$disk, $key, $source] = $this->demoTimetableWithClass($fixture);
        $disk->put($key, $source."\n");
        $before = Fixtures::state();

        try {
            $this->installDemoCatalog($this->demoAdministrator());
            $this->fail('A catalog extension must reject a changed source.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(409, $exception->getStatusCode());
            $this->assertStringContainsString('checksum', $exception->getMessage());
        }

        $this->assertDatabaseCount('resources', 1);
        $this->assertDatabaseCount('schedule_imports', 1);
        $this->assertDatabaseCount('class_blocks', 1);
        $this->assertDatabaseHas('terms', ['id' => $fixture['term'], 'active_import_id' => $fixture['import'], 'revision' => 0]);
        $this->assertSame($before, Fixtures::state());
        $this->assertSame([$key], $disk->allFiles());
    }

    private function demoAdministrator(): User
    {
        $admin = $this->actor();
        $admin->forceFill(['name' => 'Demo Administrator', 'email' => 'laan-demo-admin@example.test', 'email_verified_at' => now()])->save();

        return $admin;
    }

    private function installDemoCatalog(User $admin): void
    {
        $command = new class extends ConfigureRoomDemo
        {
            public function install(string $adminId): void
            {
                $this->extendCatalog($adminId);
            }
        };
        $command->install((string) $admin->getKey());
    }

    private function demoTimetableWithClass(array $fixture): array
    {
        $baseline = [
            'synthetic' => true, 'name' => 'Synthetic 2026 Term', 'start_date' => '2026-11-01', 'end_date_exclusive' => '2027-01-01',
            'review_reason' => 'Reviewed synthetic class and calendar.', 'reviewed_empty_timetable' => false,
            'room_ids' => [$fixture['room']], 'classes' => [
                ['resource_id' => $fixture['room'], 'date' => '2026-11-18', 'start_time' => '10:00', 'end_time' => '10:30'],
            ],
            'holidays' => [], 'exam_dates' => [], 'closures' => [],
        ];
        $source = json_encode($baseline, JSON_THROW_ON_ERROR);
        $checksum = hash('sha256', $source);
        $key = 'room-demo-baselines/'.$checksum.'.json';
        $disk = Storage::fake('local');
        $disk->put($key, $source);
        DB::table('schedule_imports')->where('id', $fixture['import'])->update(['checksum' => $checksum, 'storage_key' => $key]);
        $class = ['resource_id' => $fixture['room'], 'starts_at' => '2026-11-18 02:00:00.000000', 'ends_at' => '2026-11-18 02:30:00.000000'];
        $block = DB::table('class_blocks')->insertGetId(['import_id' => $fixture['import'], ...$class]);
        DB::table('room_claims')->insert(['resource_id' => $fixture['room'], 'slot_start' => $class['starts_at'], 'class_block_id' => $block]);

        return [$disk, $key, $source, $checksum, $class, $block];
    }

    private function actor(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('resource.manage', 'web'));

        return $user;
    }

    private function input(array $overrides = []): array
    {
        return array_replace(['label' => 'Synthetic Room 201', 'reason' => 'Synthetic catalog evidence.', 'idempotency_key' => (string) Str::uuid()], $overrides);
    }

    private function change(array $overrides = []): array
    {
        return array_replace(['action' => 'rename', 'expected_version' => '0', 'reason' => 'Synthetic catalog decision.',
            'idempotency_key' => (string) Str::uuid()], $overrides);
    }

    private function service(): RoomCatalogService
    {
        return app(RoomCatalogService::class);
    }
}
