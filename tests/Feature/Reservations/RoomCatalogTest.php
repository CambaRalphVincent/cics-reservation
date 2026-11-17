<?php

namespace Tests\Feature\Reservations;

use App\Models\User;
use App\Services\RoomCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        $response = $this->post(route('rooms.store'), [...$this->input(), '_token' => 'csrf-test-placeholder']);
        $room = DB::table('resources')->first();
        $response->assertRedirect(route('rooms.show', $room->id));
        $this->get(route('rooms.show', $room->id))->assertOk();
        $input = $this->change(['action' => 'retire']);
        DB::table('resources')->where('id', $room->id)->update(['version' => 1]);
        $this->post(route('rooms.update', $room->id), $input)->assertStatus(409)
            ->assertSee('value="'.$input['idempotency_key'].'"', false)->assertSee('name="expected_version" value="0"', false);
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
