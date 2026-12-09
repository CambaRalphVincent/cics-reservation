<?php

namespace Tests\Feature\Reservations;

use App\Console\Commands\ConfigureEquipmentDemo;
use App\Models\User;
use App\Services\CurrentAdministrativeAccess;
use App\Services\EquipmentReservationService;
use App\Services\RoomReservationService;
use Carbon\CarbonImmutable;
use Closure;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Rooms;
use Tests\Support\RoomDecisionFixtures;
use Tests\TestCase;

class EquipmentReservationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-18 09:00', 'Asia/Manila'));
    }

    public function test_equipment_demo_catalog_preserves_existing_pools_and_never_resets_stock_on_repeat(): void
    {
        Rooms::make();
        $actor = User::factory()->create(['name' => 'Demo Administrator', 'email' => 'laan-demo-admin@example.test']);
        $setup = new class extends ConfigureEquipmentDemo
        {
            public function installDemoPools(User $actor, bool $catalog): array
            {
                return $this->configurePools((string) $actor->id, app(CurrentAdministrativeAccess::class), $catalog);
            }
        };
        $this->assertHttpError(403, fn () => $setup->installDemoPools($actor, true));
        $actor->givePermissionTo(Permission::findOrCreate('resource.manage', 'web'));

        $legacy = $setup->installDemoPools($actor, false);
        $this->assertSame(['resource_id' => $legacy['resource_id'], 'label' => 'Demo Laptops', 'created' => true], $legacy);
        DB::table('resources')->where('id', $legacy['resource_id'])->update(['label' => 'Teaching Laptops', 'total_qty' => 7]);
        $personalPool = DB::table('resources')->insertGetId(['kind' => 'equipment', 'label' => 'portable speakers', 'total_qty' => 11, 'unavailable_on_hand' => 1]);

        $first = collect($setup->installDemoPools($actor, true)['pools'])->keyBy('label');
        $this->assertSame($legacy['resource_id'], $first['Teaching Laptops']['resource_id']);
        $this->assertFalse($first['Teaching Laptops']['created']);
        $this->assertSame((string) $personalPool, $first['portable speakers']['resource_id']);
        $this->assertSame('label already in use', $first['portable speakers']['skipped']);
        foreach (['Projectors' => 3, 'Wireless Microphones' => 6, 'HDMI Adapters' => 8] as $label => $quantity) {
            $this->assertDatabaseHas('resources', ['id' => $first[$label]['resource_id'], 'total_qty' => $quantity, 'unavailable_on_hand' => 0]);
        }
        $projectorId = $first['Projectors']['resource_id'];
        DB::table('resources')->where('id', $projectorId)->update([
            'label' => 'Retired Projectors', 'total_qty' => 2, 'unavailable_on_hand' => 1, 'retired_at' => now()->utc(), 'version' => 3,
        ]);

        $repeat = collect($setup->installDemoPools($actor, true)['pools'])->keyBy('label');
        $this->assertSame($projectorId, $repeat['Retired Projectors']['resource_id']);
        $this->assertNotContains(true, $repeat->pluck('created')->all());
        $this->assertSame(5, DB::table('resources')->where('kind', 'equipment')->count());
        $this->assertDatabaseHas('resources', ['id' => $projectorId, 'total_qty' => 2, 'unavailable_on_hand' => 1, 'version' => 3]);
        $this->assertNotNull(DB::table('resources')->where('id', $projectorId)->value('retired_at'));
        $this->assertDatabaseHas('resources', ['id' => $legacy['resource_id'], 'total_qty' => 7]);
        $this->assertDatabaseHas('resources', ['id' => $personalPool, 'total_qty' => 11, 'unavailable_on_hand' => 1]);
        $this->assertSame(3, DB::table('audit_events')->where('event_type', 'equipment.demo_catalog_initialized')->count());
        $this->assertSame(1, DB::table('audit_events')->where('event_type', 'equipment.demo_initialized')->count());
    }

    public function test_dashboard_groups_actions_by_current_authority(): void
    {
        $f = Equipment::make();
        $dashboard = route('dashboard');
        $requesterPage = $this->actingAs($f['requester'])->get($dashboard)->assertOk()
            ->assertSeeText('Your reservations')->assertSeeText('No upcoming reservations')
            ->assertDontSeeText('Needs attention')->assertDontSeeText('Requests to review')->assertDontSeeText('Request review')
            ->assertDontSeeText('Pickups and returns')->assertDontSeeText('Administration');
        $requesterDom = $this->htmlXPath($requesterPage->getContent());
        foreach (['availability.rooms', 'availability.equipment', 'reservations.index'] as $route) {
            $this->assertGreaterThan(0, $requesterDom->query('//nav//a[@href="'.route($route).'"]')->length, $route);
        }
        $this->assertCount(0, $requesterDom->query('//main//a[@href="'.route('reservations.index').'"]'));

        $this->actingAs($f['reviewer']->fresh())->get($dashboard)->assertOk()
            ->assertSeeText('Personal booking access')->assertSeeText('No upcoming reservations')->assertSeeText('My reservations');
        RoomDecisionFixtures::assign($f['reviewer'], $f['room']);
        $staff = $f['reviewer']->fresh();
        $this->actingAs($staff)->get($dashboard)->assertOk()
            ->assertSeeText('No requests awaiting review.')->assertDontSeeText('Your reservations')->assertDontSeeText('Personal booking access')
            ->assertSee(route('staff.room-decisions.index'))->assertDontSeeText('Pickups and returns')
            ->assertDontSee(route('staff.equipment-returns.index'));
        $this->assertSame('pending', $staff->fresh()->eligibility_state);
        $availability = $this->get(route('availability.rooms'))->assertOk();
        $staffNav = $this->htmlXPath($availability->getContent());
        $this->assertGreaterThan(0, $staffNav->query('//nav//a[@href="'.route('staff.room-decisions.index').'"]')->length);
        $this->assertCount(0, $staffNav->query('//nav//a[@href="'.route('staff.equipment-decisions.index').'"]'));
        $this->assertCount(0, $staffNav->query('//nav//a[@href="'.route('reservations.index').'"]'));

        RoomDecisionFixtures::assign($staff, $f['pool'], ['reservation.view-assigned', 'equipment.receive-assigned']);
        $mixed = $this->get($dashboard)->assertOk()->assertSeeText('Requests to review')->assertDontSeeText('Your reservations')
            ->assertDontSee(route('staff.equipment-releases.index'))->assertDontSeeText('Administration');
        $tools = $this->htmlXPath($mixed->getContent())->query('//main//section[@aria-labelledby="staff-tools"]//a');
        $this->assertCount(1, $tools);
        $this->assertSame(route('staff.equipment-returns.index'), $tools->item(0)->getAttribute('href'));

        $f['requester']->givePermissionTo(Permission::findOrCreate('resource.manage', 'web'));
        $this->actingAs($f['requester'])->get($dashboard)->assertOk()
            ->assertSeeText('Administration')->assertDontSeeText('Your reservations')->assertSeeText('My reservations')->assertSee(route('rooms.index'))
            ->assertDontSee(route('eligibility.index'))->assertDontSeeText('Request review')->assertDontSeeText('Pickups and returns');
    }

    public function test_dashboard_and_navigation_show_staff_only_their_personal_reservations(): void
    {
        $f = Equipment::make();
        RoomDecisionFixtures::assign($f['requester'], $f['room']);
        [$other, $membership] = Rooms::additionalRequester($f['reviewer'], $f['affiliation']);
        [$otherGroup] = Rooms::storedGroup([...$f, 'requester' => $other, 'membership' => $membership]);
        $otherUrl = route('reservations.show', $otherGroup);
        $navLink = '//nav//a[@href="'.route('reservations.index').'"]';
        $this->actingAs($f['requester']->fresh());
        $availability = $this->get(route('availability.rooms'))->assertOk();
        $this->assertCount(1, $this->htmlXPath($availability->getContent())->query($navLink));

        DB::table('user_affiliations')->where('id', $f['membership'])->update(['withdrawn_at' => now()->utc()]);
        $dashboard = route('dashboard');
        $page = $this->get($dashboard)->assertOk()->assertSeeText('Requests to review')
            ->assertDontSeeText('Your reservations')->assertDontSee($otherUrl);
        $this->assertCount(0, $this->htmlXPath($page->getContent())->query($navLink));

        [$history] = Rooms::storedGroup($f, ['decision_state' => 'cancelled'], ['state' => 'cancelled']);
        $page = $this->get($dashboard)->assertOk()->assertDontSeeText('Your reservations')->assertDontSeeText('No upcoming reservations');
        $this->assertCount(1, $this->htmlXPath($page->getContent())->query($navLink));
        $availability = $this->get(route('availability.rooms'))->assertOk();
        $this->assertCount(1, $this->htmlXPath($availability->getContent())->query($navLink));
        $this->get(route('reservations.index'))->assertOk()->assertSee(route('reservations.show', $history))->assertDontSee($otherUrl);

        [$ongoing] = Rooms::storedGroup($f, ['decision_state' => 'approved'], [
            'state' => 'approved', 'starts_at' => '2026-11-18 00:30:00.000000', 'ends_at' => '2026-11-18 02:00:00.000000',
        ]);
        [$future] = Rooms::storedGroup($f, ['resource_id' => $f['pool']]);
        $this->get($dashboard)->assertOk()->assertSeeTextInOrder(['Requests to review', 'Your reservations'])
            ->assertSee(route('reservations.show', $ongoing))->assertSee(route('reservations.show', $future))
            ->assertDontSee(route('reservations.show', $history))->assertDontSee($otherUrl);
    }

    public function test_dashboard_and_staff_menu_require_custody_capabilities_on_the_same_pool(): void
    {
        $f = Equipment::make();
        $actor = $f['reviewer'];
        $otherPool = (string) DB::table('resources')->insertGetId(['kind' => 'equipment', 'label' => 'Other cameras', 'total_qty' => 2, 'unavailable_on_hand' => 0]);
        RoomDecisionFixtures::assign($actor, $f['pool'], ['reservation.view-assigned', 'equipment.receive-assigned']);
        RoomDecisionFixtures::assign($actor, $otherPool, ['reservation.view-assigned', 'equipment.condition-assigned']);
        $url = route('staff.equipment-recoveries.index');
        $this->actingAs($actor->fresh())->get(route('dashboard'))->assertOk()
            ->assertSee(route('staff.equipment-returns.index'))->assertSee(route('staff.equipment-missing.index'))->assertDontSee($url);
        $this->get($url)->assertForbidden();

        RoomDecisionFixtures::assign($actor, $f['pool'], ['equipment.condition-assigned']);
        $response = $this->get(route('dashboard'))->assertOk();
        $dom = $this->htmlXPath($response->getContent());
        foreach (['//nav', '//main'] as $region) {
            $this->assertGreaterThan(0, $dom->query($region.'//a[@href="'.$url.'"]')->length, $region);
        }
        $this->get($url)->assertOk();
    }

    public function test_dashboard_lists_each_review_queue_once_and_keeps_empty_queues_in_the_staff_menu(): void
    {
        $f = Equipment::make();
        RoomDecisionFixtures::assign($f['reviewer'], $f['room']);
        RoomDecisionFixtures::assign($f['reviewer'], $f['pool']);
        $dashboard = route('dashboard');
        $queues = [
            route('staff.room-decisions.index') => 'Room requests',
            route('staff.equipment-decisions.index') => 'Equipment requests',
        ];
        $empty = $this->actingAs($f['reviewer']->fresh())->get($dashboard)->assertOk()
            ->assertSeeText('Requests to review')->assertSeeText('No requests awaiting review.');
        $markup = $this->htmlXPath($empty->getContent());
        $this->assertCount(0, $markup->query('//main//*[@id="staff-tools" or @id="your-reservations"]'));
        foreach ($queues as $url => $label) {
            $this->assertCount(0, $markup->query('//main//a[@href="'.$url.'"]'), $label);
            $this->assertCount(1, $markup->query('//nav//a[@href="'.$url.'"]'), $label);
        }

        Rooms::storedGroup($f);
        Rooms::storedGroup($f, ['resource_id' => $f['pool']]);
        $populated = $this->get($dashboard)->assertOk()->assertDontSeeText('No requests awaiting review.');
        $markup = $this->htmlXPath($populated->getContent());
        $this->assertSame('Requests to review', $markup->evaluate('normalize-space(//main//*[@id="attention-heading"])'));
        $this->assertCount(0, $markup->query('//main//*[@id="staff-tools" or @id="your-reservations"]'));
        foreach ($queues as $url => $label) {
            $link = '//main//a[@href="'.$url.'"]';
            $this->assertCount(1, $markup->query($link));
            $this->assertSame('1', $markup->evaluate('normalize-space('.$link.'//strong)'));
            $text = $markup->evaluate('normalize-space('.$link.')');
            $this->assertStringContainsString($label, $text);
            $this->assertStringContainsString('1 awaiting review', $text);
        }
    }

    public function test_dashboard_counts_match_scoped_review_queues_and_ready_eligibility_reviews(): void
    {
        $f = Equipment::make();
        $actor = $f['reviewer'];
        RoomDecisionFixtures::assign($actor, $f['room'], ['reservation.view-assigned']);
        RoomDecisionFixtures::assign($actor, $f['pool'], ['reservation.view-assigned']);
        $actor->givePermissionTo(Permission::findOrCreate('eligibility.manage', 'web'));
        $candidate = User::factory()->create();
        $unverified = User::factory()->unverified()->create();
        $outsideRoom = DB::table('resources')->insertGetId(['kind' => 'room', 'label' => 'Outside assignment']);
        Rooms::storedGroup($f);
        Rooms::storedGroup($f, ['resource_id' => $f['pool']]);
        Rooms::storedGroup($f, ['resource_id' => $f['pool']]);
        Rooms::storedGroup($f, ['resource_id' => $outsideRoom]);
        Rooms::storedGroup($f, ['fixed_expiry' => '2026-11-18 01:00:00.000000', 'pending_reminder_at' => '2026-11-16 01:00:00.000000']);
        Rooms::storedGroup($f, ['decision_state' => 'rejected'], ['state' => 'rejected']);

        $roomQueue = route('staff.room-decisions.index');
        $equipmentQueue = route('staff.equipment-decisions.index');
        $readyQueue = route('eligibility.index', ['state' => 'ready']);
        $dashboard = $this->actingAs($actor->fresh())->get(route('dashboard'))->assertOk();
        $dom = $this->htmlXPath($dashboard->getContent());
        $this->assertSame('Needs attention', $dom->evaluate('normalize-space(//main//*[@id="attention-heading"])'));
        $this->assertCount(0, $dom->query('//main//*[@id="staff-tools"]'));
        $counts = '//main//section[@aria-labelledby="attention-heading"]//a';
        $this->assertCount(3, $dom->query($counts));
        foreach ([$roomQueue => 1, $equipmentQueue => 2, $readyQueue => 1] as $url => $count) {
            $this->assertCount(1, $dom->query('//main//a[@href="'.$url.'"]'));
            $this->assertSame((string) $count, $dom->evaluate('normalize-space('.$counts.'[@href="'.$url.'"]//strong)'), $url);
        }
        $this->assertCount(1, $this->get($roomQueue)->assertOk()->viewData('requests'));
        $this->assertCount(2, $this->get($equipmentQueue)->assertOk()->viewData('requests'));
        $ready = $this->get($readyQueue)->assertOk()->viewData('users');
        $this->assertEquals([$candidate->id], $ready->pluck('id')->all());
        $this->get(route('eligibility.index'))->assertOk()->assertSee(route('eligibility.show', $unverified->id));
    }

    public function test_dashboard_pickups_due_now_match_the_queue_at_the_desk_boundaries(): void
    {
        $f = Equipment::approvedForRelease();
        DB::table('calendar_exceptions')->insert(['resource_id' => $f['pool'], 'term_id' => $f['term'],
            'kind' => 'closure', 'reason' => 'Desk closure', 'starts_at' => '2026-11-27 02:20:00.000000', 'ends_at' => '2026-11-27 02:30:00.000000']);
        $this->actingAs($f['custodian']);
        $due = route('staff.equipment-releases.index', ['window' => 'due']);
        foreach (['10:14:59' => 0, '10:15:00' => 1, '10:20:00' => 0, '10:30:00' => 1, '10:45:00' => 0] as $time => $expected) {
            $this->travelTo(CarbonImmutable::parse('2026-11-27 '.$time, 'Asia/Manila'));
            $response = $this->get(route('dashboard'))->assertOk();
            $dom = $this->htmlXPath($response->getContent());
            $card = '//main//section[@aria-labelledby="attention-heading"]//a[@href="'.$due.'"]';
            $this->assertSame('Needs attention', $dom->evaluate('normalize-space(//main//*[@id="attention-heading"])'));
            $this->assertSame((string) $expected, $dom->evaluate('normalize-space('.$card.'//strong)'), $time);
            $this->assertStringContainsString($expected.' due now', $dom->evaluate('normalize-space('.$card.')'), $time);
            $queue = $this->get($due)->assertOk()->viewData('occurrences');
            $this->assertEquals($expected ? [$f['occurrence']] : [], $queue->pluck('id')->all(), $time);
        }
    }

    public function test_dashboard_shows_the_owners_next_three_active_room_and_equipment_occurrences(): void
    {
        $f = Equipment::make();
        $now = '2026-11-18 01:00:00.000000';
        $started = ['starts_at' => '2026-11-18 00:30:00.000000', 'ends_at' => '2026-11-18 02:00:00.000000'];
        $approved = ['decision_state' => 'approved'];
        $loan = [...$approved, 'resource_id' => $f['pool']];
        $active = [...$started, 'state' => 'approved'];
        [$other, $otherMembership] = Rooms::additionalRequester($f['reviewer'], $f['affiliation']);

        Rooms::storedGroup($f, [...$approved, 'requester_id' => $other->id, 'user_affiliation_id' => $otherMembership], $active);
        foreach (['cancelled', 'rejected'] as $state) {
            Rooms::storedGroup($f, ['decision_state' => $state], [...$started, 'state' => $state]);
        }
        Rooms::storedGroup($f, ['fixed_expiry' => $now, 'pending_reminder_at' => '2026-11-16 01:00:00.000000'], $started);
        Rooms::storedGroup($f, $approved, [...$active, 'ends_at' => $now]);
        [, $closed] = Rooms::storedGroup($f, $loan, $active);
        DB::table('equipment_loans')->insert(['occurrence_id' => $closed, 'released_qty' => 1,
            'released_by' => $f['reviewer']->id, 'released_at' => $started['starts_at'], 'due_at' => $started['ends_at'],
            'closed_by' => $f['reviewer']->id, 'closed_at' => $now]);
        [, $missed] = Rooms::storedGroup($f, $loan, $active);
        DB::table('equipment_no_shows')->insert(['occurrence_id' => $missed, 'recorded_by' => $f['reviewer']->id,
            'recorded_at' => $now, 'reason' => 'Uncollected at cutoff.']);

        Rooms::storedGroup($f, $approved, ['starts_at' => '2026-11-25 01:00:00.000000', 'ends_at' => '2026-11-25 02:00:00.000000', 'state' => 'approved']);
        [$last] = Rooms::storedGroup($f);
        [$first] = Rooms::storedGroup($f, $approved, $active);
        [$second] = Rooms::storedGroup($f, $loan, ['starts_at' => '2026-11-19 01:00:00.000000', 'ends_at' => '2026-11-19 02:00:00.000000', 'state' => 'approved']);

        $page = $this->actingAs($f['requester'])->get(route('dashboard'))->assertOk()->assertDontSeeText('No upcoming reservations');
        $dom = $this->htmlXPath($page->getContent());
        $links = $dom->query('//main//section[@aria-labelledby="your-reservations"]//a[starts-with(@href,"'.route('reservations.index').'/")]');
        $this->assertCount(3, $links);
        foreach ([$first, $second, $last] as $index => $group) {
            $this->assertSame(route('reservations.show', $group), $links->item($index)->getAttribute('href'));
        }
    }

    public function test_borrower_can_preview_submit_and_open_their_saved_equipment_request(): void
    {
        $f = Equipment::make();
        DB::table('terms')->where('id', $f['term'])->update(['active_import_id' => null]);
        $before = Rooms::state();
        $this->actingAs($f['requester'])->get(route('equipment-reservations.create'))->assertOk();
        $invalid = $this->post(route('equipment-reservations.preview'), [
            ...$f['equipment_input'], 'picker' => 'search', 'equipment_search' => 'camera',
        ])->assertUnprocessable()->assertViewIs('equipment-reservations.create')->assertViewHas('equipmentSearch', 'camera');
        $this->assertEquipmentDraft($invalid->getContent(), $f['equipment_input']);
        $review = $this->post(route('equipment-reservations.preview'), [...$f['equipment_input'], 'equipment_search' => 'camera'])
            ->assertOk()->assertSee($f['equipment_input']['purpose']);
        $this->assertSame($before, Rooms::state());
        $data = $review->viewData('preview');
        $this->assertEquals(5, $data['available_qty']);
        $this->assertSame('2026-11-27 02:15:00', substr($data['fixed_expiry'], 0, 19));
        $this->assertSame('2026-11-25 01:00:00', substr($data['pending_reminder_at'], 0, 19));
        $command = [...$data['input'], ...$data['versions'], 'idempotency_key' => $review->viewData('idempotencyKey')];
        $response = $this->post(route('equipment-reservations.store'), $command);
        $group = DB::table('reservation_groups')->sole();
        $response->assertRedirect(route('reservations.show', $group->id));
        $this->assertDatabaseHas('reservation_groups', [
            'id' => $group->id, 'requester_id' => $f['requester']->id, 'requested_qty' => 3, 'decision_state' => 'pending',
        ]);
        $item = DB::table('reservation_occurrences')->where('group_id', $group->id)->sole();
        $this->assertSame('pending', $item->state);
        $this->assertSame('2026-11-27 03:15:00', substr($item->ends_at, 0, 19));
        $this->assertDatabaseCount('room_claims', 0);
        $this->assertDatabaseHas('audit_events', ['event_type' => 'reservation.submitted', 'actor_id' => $f['requester']->id]);
        $this->assertDatabaseHas('notification_outbox', ['kind' => 'reservation.submitted', 'recipient_id' => $f['requester']->id]);
        $saved = Rooms::state();
        $this->post(route('equipment-reservations.store'), $command)->assertRedirect(route('reservations.show', $group->id));
        $this->assertSame($saved, Rooms::state());
        $this->get(route('reservations.index'))->assertOk()
            ->assertSee(route('reservations.show', $group->id))
            ->assertSeeTextInOrder(['Synthetic camera pool', '3 units', $group->public_reference, 'Pending approval', 'Nov 18, 2026', '9:00 AM'])
            ->assertSee('datetime="2026-11-18T09:00:00+08:00"', false);
        $this->get(route('reservations.show', $group->id))->assertOk()->assertSee($f['equipment_input']['purpose'])
            ->assertSeeTextInOrder(['Reservation status', 'Pending approval', '3 units requested', 'Pick up', '10:15 AM', 'Return by', '11:15 AM'])
            ->assertSee('datetime="2026-11-27T10:15:00+08:00"', false)->assertSee('datetime="2026-11-27T11:15:00+08:00"', false)
            ->assertSeeTextInOrder(['Loan status', 'Not checked out']);
        $this->get(route('reservations.letter', $group->id))->assertOk()->assertSee('Synthetic camera pool')->assertSee('Synthetic Adviser');

        $this->travelTo(CarbonImmutable::parse($group->fixed_expiry, 'UTC'));
        $this->get(route('reservations.index'))->assertOk()->assertSeeText('Expired')->assertDontSeeText('Pending approval');
        $this->get(route('reservations.show', $group->id))->assertOk()->assertSeeTextInOrder(['Reservation status', 'Expired'])
            ->assertDontSee(route('reservations.cancel-preview', $group->id))->assertSee(route('reservations.letter', $group->id));
        $this->assertDatabaseHas('reservation_groups', ['id' => $group->id, 'decision_state' => 'pending']);
    }

    public function test_qr_letter_issuance_renders_an_svg_once_and_rejects_a_stale_repeat(): void
    {
        $f = Equipment::pendingDecision();
        $letter = route('reservations.letter', $f['group']);
        $issue = route('reservations.letter-qr', $f['group']);
        $before = Rooms::state();

        $page = $this->actingAs($f['requester'])->get($letter)->assertOk()->assertSee($issue)->assertSeeText($f['reference'])
            ->assertDontSee('data:image/svg+xml;base64,', false);
        $this->assertSame('0', $this->qrLetterVersion($page->getContent()));
        $this->assertDatabaseCount('reference_tokens', 0);

        $issued = $this->post($issue, ['expected_qr_id' => '0'])->assertOk()->assertViewIs('reservations.letter')->assertSeeText($f['reference']);
        $this->assertTrue($issued->headers->hasCacheControlDirective('private'));
        $this->assertTrue($issued->headers->hasCacheControlDirective('no-store'));
        $image = $issued->viewData('qrImage');
        $prefix = 'data:image/svg+xml;base64,';
        $this->assertIsString($image);
        $this->assertStringStartsWith($prefix, $image);
        $issued->assertSee($image, false);
        $svg = base64_decode(substr($image, strlen($prefix)), true);
        $this->assertIsString($svg);
        $xml = new DOMDocument;
        $this->assertTrue($xml->loadXML($svg, LIBXML_NONET));
        $this->assertSame('svg', $xml->documentElement->localName);
        $this->assertSame('http://www.w3.org/2000/svg', $xml->documentElement->namespaceURI);
        $this->assertGreaterThan(0, $xml->getElementsByTagName('path')->length + $xml->getElementsByTagName('use')->length);

        $token = DB::table('reference_tokens')->sole();
        $this->assertEquals($f['group'], $token->group_id);
        $this->assertNull($token->occurrence_id);
        $this->assertNull($token->revoked_at);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $token->token_hash);
        $this->assertSame('2026-12-04 03:15:00', substr($token->expires_at, 0, 19));
        $issued->assertDontSee($token->token_hash);
        $this->assertDoesNotMatchRegularExpression('/\b[0-9a-f]{64}\b/', strip_tags($issued->getContent()));

        $this->post($issue, ['expected_qr_id' => '0'])->assertConflict();
        $page = $this->get($letter)->assertOk()->assertSeeText($f['reference'])->assertDontSee('data:image/svg+xml;base64,', false);
        $this->assertSame((string) $token->id, $this->qrLetterVersion($page->getContent()));
        $this->assertEquals($token, DB::table('reference_tokens')->sole());
        $this->assertSame($before, Rooms::state());
    }

    public function test_qr_letter_replacement_revokes_only_group_tokens_and_preserves_manual_lookup(): void
    {
        $f = Equipment::approvedForRelease();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:15', 'Asia/Manila'));
        $old = str_repeat('ab12', 16);
        $child = str_repeat('cd34', 16);
        $token = ['group_id' => $f['group'], 'expires_at' => '2026-12-04 03:15:00'];
        $oldId = DB::table('reference_tokens')->insertGetId([...$token, 'token_hash' => hash('sha256', $old)]);
        DB::table('reference_tokens')->insert([...$token, 'occurrence_id' => $f['occurrence'], 'token_hash' => hash('sha256', $child)]);
        $scan = route('staff.equipment-releases.scan');
        $show = route('staff.equipment-releases.show', $f['occurrence']);
        $this->actingAs($f['custodian'])->post($scan, ['lookup_token' => $old])->assertOk()->assertSee($show);

        $letter = $this->actingAs($f['requester'])->get(route('reservations.letter', $f['group']))->assertOk();
        $version = $this->qrLetterVersion($letter->getContent());
        $this->assertSame((string) $oldId, $version);
        $this->post(route('reservations.letter-qr', $f['group']), ['expected_qr_id' => $version])
            ->assertOk()->assertSeeText($f['reference']);
        $this->assertNotNull(DB::table('reference_tokens')->where('id', $oldId)->sole()->revoked_at);
        $this->assertDatabaseCount('reference_tokens', 3);
        $active = DB::table('reference_tokens')->whereNull('occurrence_id')->whereNull('revoked_at')->sole();
        $this->assertNotSame(hash('sha256', $old), $active->token_hash);
        $this->actingAs($f['custodian'])->post($scan, ['lookup_token' => $old])
            ->assertOk()->assertSeeText('No matching assigned pickup.')->assertDontSee($show);
        $this->post($scan, ['lookup_token' => $child])->assertOk()->assertSee($show);
        $this->get(route('staff.equipment-releases.index', ['reference' => $f['reference']]))->assertOk()->assertSee($show);
        $this->assertDatabaseCount('equipment_loans', 0);
    }

    public function test_qr_letter_issuance_requires_the_verified_equipment_owner(): void
    {
        $f = Equipment::pendingDecision();
        [$roomGroup] = Rooms::storedGroup($f);
        $issue = route('reservations.letter-qr', $f['group']);
        $form = ['expected_qr_id' => '0'];
        $this->post($issue, $form)->assertRedirect(route('login'));
        $this->actingAs($f['reviewer'])->post($issue, $form)->assertNotFound();
        $this->actingAs($f['requester'])->post(route('reservations.letter-qr', $roomGroup), $form)->assertNotFound();
        $this->get(route('reservations.letter', $roomGroup))->assertOk()->assertDontSee('name="expected_qr_id"', false);

        DB::table('users')->where('id', $f['requester']->id)->update(['email_verified_at' => null]);
        $this->actingAs($f['requester']->refresh())->post($issue, $form)->assertRedirect(route('verification.notice'));
        $this->get(route('reservations.letter', $f['group']))->assertOk()->assertSeeText($f['reference'])->assertDontSee($issue);
        $this->assertDatabaseCount('reference_tokens', 0);
    }

    public function test_qr_letter_cutoff_uses_the_latest_scheduled_end_and_keeps_the_printable_reference(): void
    {
        $f = Equipment::approvedForRelease();
        DB::table('reservation_occurrences')->insert([
            'group_id' => $f['group'], 'sequence' => 2, 'state' => 'approved',
            'starts_at' => '2026-12-04 02:15:00', 'ends_at' => '2026-12-04 03:15:00',
        ]);
        $letter = route('reservations.letter', $f['group']);
        $issue = route('reservations.letter-qr', $f['group']);
        $this->travelTo(CarbonImmutable::parse('2026-12-11 03:14:59', 'UTC'));
        $this->actingAs($f['requester'])->post($issue, ['expected_qr_id' => '0'])->assertOk();
        $token = DB::table('reference_tokens')->sole();
        $this->assertSame('2026-12-11 03:15:00', substr($token->expires_at, 0, 19));
        $this->travelTo(CarbonImmutable::parse('2026-12-11 03:15:00', 'UTC'));
        $this->post($issue, ['expected_qr_id' => (string) $token->id])->assertConflict();
        $this->get($letter)->assertOk()->assertSeeText($f['reference'])->assertDontSee($issue);
        $this->assertEquals($token, DB::table('reference_tokens')->sole());
    }

    public function test_equipment_request_picker_searches_and_pages_without_losing_an_incomplete_draft(): void
    {
        $f = Equipment::make();
        $equipment = ['kind' => 'equipment', 'total_qty' => 5, 'unavailable_on_hand' => 0];
        $catalog = [];
        foreach (range(1, 20) as $number) {
            $catalog[] = [...$equipment, 'label' => "Field lens {$number}"];
        }
        DB::table('resources')->insert($catalog);
        $target = (string) DB::table('resources')->insertGetId([...$equipment, 'label' => 'Field lens 21']);

        $url = route('equipment-reservations.create');
        $this->actingAs($f['requester']);
        $before = Rooms::state();
        $prefill = [...$f['window'], 'resource_id' => $target];
        $entry = $this->get(route('equipment-reservations.create', $prefill))->assertOk();
        $this->assertEquipmentDraft($entry->getContent(), $prefill);

        $draft = [...$f['equipment_input'], 'due_time' => '', 'purpose' => 'Synthetic lenses for <rehearsal> & review'];
        $search = $this->post($url, [...$draft, 'picker' => 'search', 'equipment_search' => 'field LENS'])
            ->assertOk()->assertSeeText('Field lens 1')->assertDontSeeText('Field lens 21');
        $this->assertEquipmentDraft($search->getContent(), $draft);
        $markup = $this->htmlXPath($search->getContent());
        $next = $markup->evaluate('string(//button[contains(@formaction, "equipment_cursor=")]/@formaction)');
        $this->assertNotSame('', $next);
        parse_str(parse_url($next, PHP_URL_QUERY), $query);
        $this->assertSame('field LENS', $query['q']);
        $this->assertSame([], array_intersect_key($query, $draft));

        $second = $this->post($next, $draft)->assertOk()->assertSeeText('Field lens 21')->assertDontSeeText('Field lens 1');
        $this->assertEquipmentDraft($second->getContent(), $draft);
        $draft['resource_id'] = $target;
        $draft['due_time'] = '15:45';
        $clear = $this->post($url, [...$draft, 'picker' => 'clear', 'equipment_search' => 'field LENS'])
            ->assertOk()->assertSeeText('Synthetic camera pool');
        $this->assertEquipmentDraft($clear->getContent(), $draft);
        $this->assertSame($before, Rooms::state());
    }

    public function test_equipment_request_picker_pages_only_the_requesters_confirmed_affiliations(): void
    {
        $f = Equipment::make();
        [, $otherMembership] = Rooms::additionalRequester($f['reviewer'], $f['affiliation']);
        foreach (range(1, 20) as $number) {
            $name = "Synthetic Club {$number}";
            $affiliation = DB::table('affiliations')->insertGetId([
                'name' => $name, 'normalized_name' => strtolower($name), 'kind' => 'organization',
                'adviser_or_head_name' => 'Synthetic Adviser', 'active' => true,
            ]);
            DB::table('user_affiliations')->insert([
                'user_id' => $f['requester']->id, 'affiliation_id' => $affiliation,
                'confirmed_by' => $f['reviewer']->id, 'confirmed_at' => now(),
            ]);
        }

        $url = route('equipment-reservations.create');
        $draft = $f['equipment_input'];
        $page = $this->actingAs($f['requester'])->post($url, [...$draft, 'picker' => 'search', 'equipment_search' => 'camera'])
            ->assertOk()->assertDontSeeText('Synthetic Club 20');
        $form = $this->htmlXPath($page->getContent());
        $next = $form->evaluate('string(//button[contains(@formaction, "memberships_cursor=")]/@formaction)');
        $this->assertNotSame('', $next);
        $second = $this->post($next, $draft)->assertOk()->assertSeeText('Synthetic Club 20');
        $this->assertEquipmentDraft($second->getContent(), $draft);
        $form = $this->htmlXPath($second->getContent());
        foreach ($form->query('//button/@formaction | //form/@action') as $action) {
            parse_str(parse_url($action->value, PHP_URL_QUERY) ?: '', $query);
            $this->assertSame([], array_intersect_key($query, $draft));
        }

        $foreign = $this->post($url, [...$draft, 'user_affiliation_id' => $otherMembership])->assertOk();
        $this->assertNull($foreign->viewData('selectedMembership'));
        $form = $this->htmlXPath($foreign->getContent());
        $this->assertCount(0, $form->query("//select[@name='user_affiliation_id']//option[@value='{$otherMembership}']"));
    }

    public function test_equipment_availability_picker_keeps_the_pool_and_checked_dates_in_context(): void
    {
        $f = Equipment::make();
        $this->actingAs($f['requester']);
        $paging = ['equipment_cursor' => (new Cursor(['id' => $f['room']]))->encode(), 'q' => 'aMeRa'];
        $list = route('availability.equipment', $paging);

        $picker = $this->htmlXPath($this->get($list)->assertOk()->getContent());
        $this->assertSame('Equipment availability', $picker->evaluate('normalize-space(//main//h1)'));
        $row = '//main//a[contains(., "Synthetic camera pool") and contains(., "Check availability")]';
        $this->assertCount(1, $picker->query($row));
        $href = $picker->evaluate('string('.$row.'/@href)');
        parse_str(parse_url($href, PHP_URL_QUERY), $selection);
        $this->assertEquals(['resource_id' => $f['pool'], ...$paging], $selection);

        $detail = $this->htmlXPath($this->get($href)->assertOk()->getContent());
        $this->assertSame('Synthetic camera pool', $detail->evaluate('normalize-space(//main//h1)'));
        $this->assertCount(1, $detail->query('//main//a[@href="'.$list.'"]'));
        $requestButton = '//main//h1/../a[normalize-space(.)="Request this equipment" and contains(concat(" ", normalize-space(@class), " "), " availability-button ")]';
        $this->assertSame(route('equipment-reservations.create', ['resource_id' => $f['pool']]), $detail->evaluate('string('.$requestButton.'/@href)'));
        $form = '//main//form[@action="'.route('availability.equipment').'" and translate(@method, "GET", "get")="get"]';
        $this->assertCount(1, $detail->query($form));
        $this->assertSame($f['pool'], $detail->evaluate('string('.$form.'//input[@name="resource_id"]/@value)'));
        $this->assertSame($paging['equipment_cursor'], $detail->evaluate('string('.$form.'//input[@name="equipment_cursor"]/@value)'));
        $this->assertSame($paging['q'], $detail->evaluate('string('.$form.'//input[@name="q"]/@value)'));
        foreach (['pickup_date' => 'date', 'pickup_time' => 'time', 'due_date' => 'date', 'due_time' => 'time'] as $name => $type) {
            $id = $detail->evaluate('string('.$form.'//input[@name="'.$name.'" and @type="'.$type.'"]/@id)');
            $this->assertNotSame('', $id);
            $this->assertNotSame('', $detail->evaluate('normalize-space('.$form.'//label[@for="'.$id.'"])'));
        }
        $checkedWindow = [...$f['window'], ...$paging];
        $checked = $this->get(route('availability.equipment', $checkedWindow))->assertOk();
        $result = $this->htmlXPath($checked->getContent());
        $this->assertStringContainsString('5 units available', $result->evaluate('normalize-space(//main//*[@role="status"])'));
        foreach (['Previous week' => '2026-11-16', 'Next week' => '2026-11-30'] as $action => $expectedWeek) {
            $url = $result->evaluate('string(//main//a[contains(., "'.$action.'")]/@href)');
            $this->assertNotSame('', $url);
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            $this->assertEquals([...$checkedWindow, 'week' => $expectedWeek], $query);
        }
        $requestUrl = $result->evaluate('string('.$requestButton.'/@href)');
        $this->assertSame(route('equipment-reservations.create', $f['window']), $requestUrl);
        $this->assertCount(1, $result->query('//main//a[@href="'.$requestUrl.'"]'));
        $requestForm = $this->htmlXPath($this->get($requestUrl)->assertOk()->getContent());
        $this->assertSame($f['pool'], $requestForm->evaluate('string(//select[@name="resource_id"]/option[@selected]/@value)'));
        foreach (['pickup_date', 'pickup_time', 'due_date', 'due_time'] as $field) {
            $this->assertSame($f['window'][$field], $requestForm->evaluate('string(//input[@name="'.$field.'"]/@value)'));
        }
    }

    public function test_equipment_availability_search_finds_matches_across_pages_and_resets_the_picker(): void
    {
        $equipment = ['kind' => 'equipment', 'total_qty' => 1, 'unavailable_on_hand' => 0];
        $firstPage = [];
        foreach (range(100, 119) as $number) {
            $firstPage[] = [...$equipment, 'label' => "Studio camera {$number}"];
        }
        DB::table('resources')->insert($firstPage);
        $f = Equipment::make();
        $target = 'Studio camera 204';
        DB::table('resources')->where('id', $f['pool'])->update(['label' => $target]);
        DB::table('resources')->insert([...$equipment, 'label' => 'Projector']);
        $this->actingAs($f['requester']);

        $this->get(route('availability.equipment', ['q' => ' ']))->assertOk()
            ->assertSeeText('Studio camera 100')->assertDontSeeText($target);
        $this->get(route('availability.equipment', ['q' => '204']))->assertOk()
            ->assertViewHas('resources', fn ($resources) => $resources->pluck('label')->all() === [$target]);

        $query = 'o CaM';
        $first = $this->get(route('availability.equipment', ['q' => $query]))->assertOk()->assertDontSeeText($target);
        $nextUrl = $first->viewData('resources')->nextPageUrl();
        $this->assertNotNull($nextUrl);
        $second = $this->get($nextUrl)->assertOk()
            ->assertViewHas('resources', fn ($resources) => $resources->pluck('label')->all() === [$target]);
        $list = $this->htmlXPath($second->getContent());
        $searchForm = '//main//form[.//input[@name="q"]]';
        $this->assertSame(route('availability.equipment'), $list->evaluate("string({$searchForm}/@action)"));
        $this->assertCount(0, $list->query("{$searchForm}//input[@name='equipment_cursor']"));
        $clearUrl = $list->evaluate('string(//main//a[contains(., "Clear search")]/@href)');
        $this->assertSame(route('availability.equipment'), $clearUrl);

        $detailUrl = $list->evaluate('string(//main//a[contains(., "Studio camera 204")]/@href)');
        $detail = $this->htmlXPath($this->get($detailUrl)->assertOk()->getContent());
        $this->assertSame($target, $detail->evaluate('normalize-space(//main//h1)'));
        $backUrl = $detail->evaluate('string(//main//a[contains(., "Choose other equipment")]/@href)');
        $returned = $this->get($backUrl)->assertOk()
            ->assertViewHas('resources', fn ($resources) => $resources->pluck('label')->all() === [$target]);
        $this->assertSame($query, $this->htmlXPath($returned->getContent())->evaluate('string(//main//input[@name="q"]/@value)'));
    }

    public function test_equipment_availability_search_matches_literal_characters_only_in_active_equipment_labels(): void
    {
        $f = Equipment::make();
        $target = 'Tripod 50%_A!';
        DB::table('resources')->where('id', $f['pool'])->update(['label' => $target]);
        DB::table('resources')->where('id', $f['room'])->update(['label' => $target]);
        $equipment = ['kind' => 'equipment', 'total_qty' => 1, 'unavailable_on_hand' => 0];
        DB::table('resources')->insert([...$equipment, 'label' => 'Tripod 500XA?']);
        DB::table('resources')->insert([...$equipment, 'label' => $target.' retired', 'retired_at' => now()]);
        $this->actingAs($f['requester']);

        foreach (['50%', '_A', 'A!'] as $query) {
            $this->get(route('availability.equipment', ['q' => $query]))->assertOk()
                ->assertViewHas('resources', fn ($resources) => $resources->pluck('label')->all() === [$target]);
        }
        $this->get(route('availability.equipment', ['q' => 'unlisted']))->assertOk()->assertSeeText('No equipment types match your search.');
        foreach ([['invalid'], str_repeat('x', 256)] as $query) {
            $this->get(route('availability.equipment', ['q' => $query]))->assertUnprocessable();
        }
    }

    public function test_availability_keeps_browsing_open_when_requester_eligibility_or_membership_is_missing(): void
    {
        $f = Equipment::make();
        $pendingWithMembership = $f['requester']->forceFill([
            'eligibility_state' => 'pending', 'eligibility_confirmed_by' => null, 'eligibility_confirmed_at' => null,
        ]);
        $pendingWithMembership->save();
        $confirmedWithoutMembership = User::factory()->create([
            'eligibility_state' => 'confirmed', 'eligibility_confirmed_by' => $f['reviewer']->id, 'eligibility_confirmed_at' => now(),
        ]);

        foreach ([$pendingWithMembership, $confirmedWithoutMembership] as $actor) {
            $this->actingAs($actor)->get(route('availability.rooms', ['resource_id' => $f['room']]))->assertOk()
                ->assertSeeText('Next week')->assertDontSee(route('reservations.create'));
            $this->get(route('availability.equipment', ['resource_id' => $f['pool']]))->assertOk()
                ->assertSeeText('Check available quantity')->assertDontSee(route('equipment-reservations.create'));
            $this->get(route('availability.equipment', $f['window']))->assertOk()
                ->assertSeeText('5 units available')->assertSeeText('10:15 AM')->assertSeeText('Equipment available this week')
                ->assertDontSee(route('equipment-reservations.create'));
        }
    }

    public function test_guests_and_other_requesters_cannot_obtain_private_equipment_details(): void
    {
        $f = Equipment::make();
        foreach (['availability.equipment', 'equipment-reservations.create'] as $route) {
            $this->get(route($route))->assertRedirect(route('login'));
        }
        foreach (['equipment-reservations.create', 'equipment-reservations.preview', 'equipment-reservations.store'] as $route) {
            $this->post(route($route), $f['equipment_input'])->assertRedirect(route('login'));
        }
        $result = $this->service()->submit($f['requester'], Equipment::command($f));
        [$other, $membership] = Rooms::additionalRequester($f['reviewer'], $f['affiliation']);
        $command = Equipment::command([...$f, 'requester' => $other], ['user_affiliation_id' => $membership, 'requested_qty' => '1']);
        DB::table('users')->where('id', $other->id)->update(['email_verified_at' => null]);
        $page = $this->actingAs($other->refresh())->get(route('availability.equipment', $f['window']))->assertOk()
            ->assertDontSee($result['public_reference'])->assertDontSee($f['requester']->email)->assertDontSee($f['equipment_input']['purpose']);
        $page->assertSeeText('2 units available')->assertDontSee(route('equipment-reservations.create'));
        $this->assertEquals(2, $page->viewData('interval')['available_qty']);
        $this->post(route('equipment-reservations.create'), ['picker' => 'search', 'equipment_search' => 'camera'])
            ->assertRedirect(route('verification.notice'));
        $this->post(route('equipment-reservations.store'), $command)->assertRedirect(route('verification.notice'));
        $this->assertHttpError(403, fn () => $this->service()->submit($other, $command));
        $this->assertDatabaseCount('reservation_groups', 1);
        $this->get(route('reservations.index'))->assertOk()->assertDontSee($result['public_reference']);
        foreach (['reservations.show', 'reservations.letter', 'reservations.cancel-preview'] as $route) {
            $this->get(route($route, $result['group_id']))->assertNotFound()->assertDontSee($f['equipment_input']['purpose']);
        }
    }

    public function test_availability_uses_the_peak_concurrent_quantity_and_half_open_boundaries(): void
    {
        $f = Equipment::make();
        DB::table('resources')->where('id', $f['pool'])->update(['unavailable_on_hand' => 1]);
        $allocation = ['resource_id' => $f['pool'], 'decision_state' => 'approved', 'requested_qty' => 3];
        $slot = ['state' => 'approved', 'starts_at' => '2026-11-27 02:15:00.000000', 'ends_at' => '2026-11-27 02:45:00.000000'];
        Rooms::storedGroup($f, $allocation, $slot);
        Rooms::storedGroup($f, [...$allocation, 'requested_qty' => 2], [
            ...$slot, 'starts_at' => $slot['ends_at'], 'ends_at' => '2026-11-27 03:15:00.000000',
        ]);
        $this->assertEquals(1, $this->service()->availability($f['requester'], $f['window'])['available_qty']);
        $this->assertEquals(2, $this->service()->availability($f['requester'], [...$f['window'], 'pickup_time' => '10:45'])['available_qty']);
        $this->assertEquals(4, $this->service()->availability($f['requester'], [
            ...$f['window'], 'pickup_time' => '11:15', 'due_time' => '11:30',
        ])['available_qty']);
        $this->service()->submit($f['requester'], Equipment::command($f, ['requested_qty' => '1']));
        $this->assertEquals(0, $this->service()->availability($f['requester'], $f['window'])['available_qty']);
        $this->assertHttpError(409, fn () => Equipment::command($f, ['requested_qty' => '1']));
    }

    public function test_availability_counts_all_1001_overlapping_holds_and_all_1001_open_loans(): void
    {
        $f = Equipment::make();
        Equipment::largeApprovedPool($f);
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:20:00', 'Asia/Manila'));
        // 5,000 total less 2,001 units still out (one returned) and 2,002 committed for pickup.
        $current = $this->service()->availability($f['requester'], [...$f['window'], 'pickup_time' => '10:20']);
        $this->assertEquals(997, $current['available_qty']);
        $later = $this->service()->availability($f['requester'], [
            ...$f['window'], 'pickup_date' => '2026-11-30', 'due_date' => '2026-11-30',
        ]);
        $this->assertEquals(2999, $later['available_qty']);
    }

    public function test_pending_expiry_at_the_exact_boundary_restores_capacity_before_cleanup(): void
    {
        $f = Equipment::make();
        Rooms::storedGroup($f, [
            'resource_id' => $f['pool'], 'requested_qty' => 4, 'fixed_expiry' => '2026-11-27 02:15:00.000000',
        ], ['starts_at' => '2026-11-27 02:15:00.000000', 'ends_at' => '2026-11-27 03:15:00.000000']);
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:14:59.999999', 'Asia/Manila'));
        $this->assertEquals(1, $this->service()->availability($f['requester'], $f['window'])['available_qty']);
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:15:00', 'Asia/Manila'));
        $this->assertEquals(5, $this->service()->availability($f['requester'], $f['window'])['available_qty']);
        $this->assertDatabaseHas('reservation_groups', ['decision_state' => 'pending']);
    }

    public function test_new_submission_expires_an_older_hold_on_its_pool_once(): void
    {
        $f = Equipment::make();
        $older = $this->service()->submit($f['requester'], Equipment::command($f, [
            'pickup_date' => '2026-11-23', 'due_date' => '2026-11-23',
        ]));
        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:15', 'Asia/Manila'));
        $nextCommand = Equipment::command($f);
        $this->assertDatabaseHas('reservation_groups', ['id' => $older['group_id'], 'decision_state' => 'pending']);
        $next = $this->service()->submit($f['requester'], $nextCommand);
        $this->assertDatabaseHas('reservation_groups', ['id' => $older['group_id'], 'decision_state' => 'expired', 'version' => 1]);
        $this->assertDatabaseHas('reservation_occurrences', ['group_id' => $older['group_id'], 'state' => 'expired']);
        $this->assertDatabaseHas('reservation_groups', ['id' => $next['group_id'], 'decision_state' => 'pending']);
        $this->assertSame(1, DB::table('audit_events')->where('subject_id', $older['group_id'])->where('event_type', 'reservation.expired')->count());
        $this->assertSame(1, DB::table('notification_outbox')->where('group_id', $older['group_id'])->where('kind', 'reservation.expired')->count());
        $beforeReplay = Rooms::state();
        $this->assertTrue($this->service()->submit($f['requester'], $nextCommand)['replayed']);
        $this->assertSame($beforeReplay, Rooms::state());
    }

    public function test_physical_outstanding_carries_beyond_due_and_replaces_the_approved_hold(): void
    {
        $f = Equipment::make();
        [, $occurrence] = Rooms::storedGroup($f, [
            'resource_id' => $f['pool'], 'requested_qty' => 3, 'decision_state' => 'approved',
        ], ['starts_at' => '2026-11-27 02:00:00.000000', 'ends_at' => '2026-11-27 03:15:00.000000', 'state' => 'approved']);
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:05:00', 'Asia/Manila'));
        $loan = DB::table('equipment_loans')->insertGetId([
            'occurrence_id' => $occurrence, 'released_qty' => 3, 'released_by' => $f['reviewer']->id,
            'released_at' => '2026-11-27 02:00:00.000000', 'due_at' => '2026-11-27 03:15:00.000000',
        ]);
        $this->assertEquals(2, $this->service()->availability($f['requester'], $f['window'])['available_qty']);
        $later = [...$f['window'], 'pickup_date' => '2026-11-30', 'due_date' => '2026-11-30'];
        $this->assertEquals(2, $this->service()->availability($f['requester'], $later)['available_qty']);

        $receipt = DB::table('command_receipts')->insertGetId([
            'actor_id' => $f['reviewer']->id, 'operation' => 'custody.receive', 'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'synthetic receipt'), 'result' => '{}', 'committed_at' => '2026-11-27 02:05:00.000000',
        ]);
        DB::table('custody_receipts')->insert([
            'loan_id' => $loan, 'kind' => 'receipt', 'good_delta' => 1, 'damaged_delta' => 1,
            'actor_id' => $f['reviewer']->id, 'observed_at' => '2026-11-27 02:05:00.000000',
            'recorded_at' => '2026-11-27 02:05:00.000000', 'command_id' => $receipt,
        ]);
        DB::table('resources')->where('id', $f['pool'])->update(['unavailable_on_hand' => 1]);
        $this->assertEquals(3, $this->service()->availability($f['requester'], $later)['available_qty']);
    }

    public function test_exact_filing_deadline_and_calendar_day_three_allow_more_than_72_hours(): void
    {
        $f = Equipment::make();
        $this->travelTo(CarbonImmutable::parse('2026-11-24 17:00:00', 'Asia/Manila'));
        $input = [...$f['equipment_input'], 'pickup_time' => '08:00', 'due_date' => '2026-11-30', 'due_time' => '17:00'];
        $data = $this->service()->preview($f['requester'], $input);
        $this->assertSame('2026-11-24 09:00:00', substr($data['filing_deadline'], 0, 19));
        $this->assertSame('2026-11-30 09:00:00', substr($data['ends_at'], 0, 19));
        $command = [...$input, ...$data['versions'], 'idempotency_key' => (string) Str::uuid()];
        $this->travelTo(CarbonImmutable::parse('2026-11-24 17:00:00.000001', 'Asia/Manila'));
        $this->expectException(ValidationException::class);
        $this->service()->submit($f['requester'], $command);
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_request_values_cannot_be_previewed(array $change): void
    {
        $f = Equipment::make();
        $this->expectException(ValidationException::class);
        $this->service()->preview($f['requester'], [...$f['equipment_input'], ...$change]);
    }

    public static function invalidInputs(): array
    {
        return [
            'zero units' => [['requested_qty' => '0']],
            'fractional units' => [['requested_qty' => '1.5']],
            'pickup before opening' => [['pickup_time' => '07:59']],
            'pickup at closing' => [['pickup_time' => '17:00', 'due_date' => '2026-11-30']],
            'due after closing' => [['due_time' => '17:01']],
            'zero duration' => [['due_time' => '10:15']],
            'closed Saturday handoff' => [['due_date' => '2026-11-28']],
            'fourth calendar date' => [['due_date' => '2026-12-01']],
        ];
    }

    public function test_pool_and_shared_quota_are_rechecked_from_the_reviewed_command(): void
    {
        $f = Equipment::make();
        $equipment = Equipment::command($f);
        for ($i = 0; $i < 3; $i++) {
            Rooms::storedGroup($f);
        }
        $before = Rooms::state();
        $this->assertHttpError(409, fn () => $this->service()->submit($f['requester'], $equipment));
        $this->assertSame($before, Rooms::state());
        $this->assertHttpError(404, fn () => Equipment::command($f, ['resource_id' => $f['room']]));
    }

    public function test_membership_withdrawal_and_pool_revision_invalidate_reviewed_input(): void
    {
        $f = Equipment::make();
        $command = Equipment::command($f);
        DB::table('resources')->where('id', $f['pool'])->increment('version');
        $this->assertHttpError(409, fn () => $this->service()->submit($f['requester'], $command));
        $fresh = Equipment::command($f);
        DB::table('user_affiliations')->where('id', $f['membership'])->update(['withdrawn_at' => now()->utc()]);
        $this->assertHttpError(403, fn () => $this->service()->submit($f['requester'], $fresh));
        $this->assertDatabaseCount('reservation_groups', 0);
    }

    public function test_reused_key_rejects_changed_quantity_and_a_room_command_and_rechecks_eligibility(): void
    {
        $f = Equipment::make();
        // Use a room date whose filing window is still open on 18 November.
        $room = Rooms::command($f, ['date' => '2026-11-27']);
        $command = Equipment::command($f);
        $this->service()->submit($f['requester'], $command);
        $before = Rooms::state();
        $this->assertHttpError(409, fn () => $this->service()->submit($f['requester'], [...$command, 'requested_qty' => '2']));
        $this->assertHttpError(409, fn () => app(RoomReservationService::class)->submit($f['requester'], [
            ...$room, 'idempotency_key' => $command['idempotency_key'],
        ]));
        DB::table('users')->where('id', $f['requester']->id)->update([
            'eligibility_state' => 'withdrawn', 'eligibility_confirmed_at' => null, 'eligibility_confirmed_by' => null,
        ]);
        $this->assertHttpError(403, fn () => $this->service()->submit($f['requester'], $command));
        $this->assertSame($before, Rooms::state());
    }

    #[DataProvider('weeklyStockScenarios')]
    public function test_weekly_stock_summary_explains_quantities_and_retains_each_stock_period(array $segments, array $expectedSummary): void
    {
        $this->actingAs(User::factory()->make(['id' => 1]));
        // Direct view rendering skips the HTTP kernel that normally binds the signed-in user.
        request()->setUserResolver($this->app['auth']->userResolver());
        $startsAt = '2026-12-06 16:00:00'; // Monday midnight in Manila.
        $periods = [];
        foreach ($segments as [$endsAt, $quantity, $shortage]) {
            $periods[] = ['starts_at' => $startsAt, 'ends_at' => $endsAt, 'available_qty' => $quantity, 'shortage' => $shortage];
            $startsAt = $endsAt;
        }
        $page = $this->view('equipment-reservations.availability', [
            'selectedResource' => (object) ['id' => 2, 'label' => 'Demo Laptops'], 'equipmentSearch' => '',
            'draft' => [], 'failure' => [], 'interval' => null, 'canStartRequest' => false,
            'week' => [
                'week_start' => '2026-12-07', 'previous_week' => '2026-11-30', 'next_week' => '2026-12-14',
                'intervals' => $periods, 'exceptions' => [],
            ],
        ]);

        $dom = $this->htmlXPath((string) $page);
        $week = '//main//section[@aria-labelledby="equipment-week-heading"]';
        $summary = $dom->evaluate('normalize-space('.$week.'//*[contains(concat(" ", normalize-space(@class), " "), " equipment-stock-summary ") and not(ancestor::details)])');
        foreach ($expectedSummary as $phrase) {
            $this->assertStringContainsString($phrase, $summary);
        }
        $hasShortage = in_array(true, array_column($periods, 'shortage'), true);
        $this->assertSame($hasShortage, (bool) $dom->evaluate('boolean('.$week.'//text()[contains(., "Stock shortage") and not(ancestor::details)])'));

        $details = $dom->query($week.'//details');
        if (count($periods) === 1) {
            $this->assertCount(0, $details);

            return;
        }

        $this->assertCount(1, $details);
        $disclosure = $details->item(0);
        $this->assertFalse($disclosure->hasAttribute('open'));
        $this->assertSame('View all stock periods', $dom->evaluate('normalize-space(summary)', $disclosure));
        $rows = $dom->query('.//li', $disclosure);
        $this->assertCount(count($periods), $rows);
        foreach ($periods as $index => $period) {
            $text = $dom->evaluate('normalize-space(.)', $rows->item($index));
            $quantityLabel = match ($period['available_qty']) {
                0 => 'No units available',
                1 => '1 unit available',
                default => $period['available_qty'].' units available',
            };
            $this->assertStringContainsString($quantityLabel, $text);
            $this->assertSame($period['shortage'], str_contains($text, 'Stock shortage'));
            foreach (['starts_at', 'ends_at'] as $boundary) {
                $localTime = CarbonImmutable::parse($period[$boundary], 'UTC')->setTimezone('Asia/Manila');
                $this->assertStringContainsString($localTime->format('l, F j, Y'), $text);
                $this->assertStringContainsString($localTime->format('g:i A'), $text);
            }
        }
    }

    public static function weeklyStockScenarios(): array
    {
        $weekEnd = '2026-12-13 16:00:00';

        return [
            'five except for Friday afternoon' => [
                [['2026-12-11 05:00:00', 5, false], ['2026-12-11 06:00:00', 4, false], [$weekEnd, 5, false]],
                ['4 units available on Friday, December 11 from 1:00 PM to 2:00 PM.', '5 units available at all other times this week.'],
            ],
            'one overnight dip' => [
                [['2026-12-11 15:30:00', 5, false], ['2026-12-11 17:00:00', 1, false], [$weekEnd, 5, false]],
                ['1 unit available from Friday, December 11, 2026 at 11:30 PM until Saturday, December 12, 2026 at 1:00 AM.', '5 units available at all other times this week.'],
            ],
            'one all week' => [[[$weekEnd, 1, false]], ['1 unit available all week.']],
            'zero all week without a shortage' => [[[$weekEnd, 0, false]], ['No units available all week.']],
            'multiple dips including an overnight change' => [
                [['2026-12-11 15:00:00', 5, false], ['2026-12-11 17:00:00', 2, false], [$weekEnd, 3, false]],
                ['The quantity available this week ranges from 2 to 5.'],
            ],
            'quantity stays zero while a shortage begins' => [
                [['2026-12-11 05:00:00', 0, false], [$weekEnd, 0, true]],
                ['No units available all week.'],
            ],
        ];
    }

    public function test_overcommitted_pool_reports_a_weekly_shortage_without_discarding_existing_holds(): void
    {
        $f = Equipment::make();
        $result = $this->service()->submit($f['requester'], Equipment::command($f));
        DB::table('resources')->where('id', $f['pool'])->update(['unavailable_on_hand' => 4]);
        $page = $this->actingAs($f['reviewer'])->get(route('availability.equipment', [
            ...$f['window'], 'week' => '2026-11-23',
        ]))->assertOk()->assertSeeText('No units available')->assertSee('Stock shortage')->assertDontSee($result['public_reference']);
        $this->assertEquals(0, $page->viewData('interval')['available_qty']);
        $this->assertTrue($page->viewData('interval')['shortage']);
        $week = $page->viewData('week');
        $this->assertSame('2026-11-23', $week['week_start']);
        $shortage = collect($week['intervals'])->where('shortage', true)->sole();
        $this->assertSame('2026-11-27 02:15:00', substr($shortage['starts_at'], 0, 19));
        $this->assertSame('2026-11-27 03:15:00', substr($shortage['ends_at'], 0, 19));
        $this->assertDatabaseHas('reservation_groups', ['id' => $result['group_id'], 'requested_qty' => 3, 'decision_state' => 'pending']);
    }

    public function test_holiday_moves_filing_cutoff_and_a_pool_closure_blocks_the_pickup(): void
    {
        $f = Equipment::make();
        $exception = [
            'term_id' => $f['term'], 'kind' => 'holiday', 'reason' => 'Synthetic local holiday',
            'starts_at' => '2026-11-24 16:00:00.000000', 'ends_at' => '2026-11-25 16:00:00.000000',
        ];
        DB::table('calendar_exceptions')->insert($exception);
        $review = $this->service()->preview($f['requester'], $f['equipment_input']);
        $this->assertSame('2026-11-23 09:00:00', substr($review['filing_deadline'], 0, 19));
        DB::table('calendar_exceptions')->insert([
            ...$exception, 'kind' => 'closure', 'resource_id' => $f['pool'],
            'starts_at' => '2026-11-27 02:00:00.000000', 'ends_at' => '2026-11-27 02:16:00.000000',
        ]);
        $this->expectException(ValidationException::class);
        $this->service()->preview($f['requester'], $f['equipment_input']);
    }

    public function test_owner_cancellation_restores_the_held_quantity_even_after_membership_withdrawal(): void
    {
        $f = Equipment::make();
        $result = $this->service()->submit($f['requester'], Equipment::command($f));
        DB::table('user_affiliations')->where('id', $f['membership'])->update(['withdrawn_at' => now()->utc()]);
        $this->actingAs($f['requester'])->get(route('reservations.cancel-preview', $result['group_id']))->assertOk()
            ->assertSeeTextInOrder(['Synthetic camera pool', '3 units', 'Pick up', '10:15 AM', 'Return by', '11:15 AM'])
            ->assertSeeText($result['public_reference'])->assertSeeText('Keep request');
        $cancel = ['expected_version' => '0', 'idempotency_key' => (string) Str::uuid(), 'reason' => 'No longer needed.'];
        $this->post(route('reservations.cancel', $result['group_id']), $cancel)
            ->assertRedirect(route('reservations.show', $result['group_id']));
        $this->assertDatabaseHas('reservation_groups', ['id' => $result['group_id'], 'decision_state' => 'cancelled']);
        $this->assertDatabaseHas('reservation_occurrences', ['group_id' => $result['group_id'], 'state' => 'cancelled']);
        $this->assertEquals(5, $this->service()->availability($f['requester'], $f['window'])['available_qty']);
    }

    public function test_room_decision_routes_exclude_equipment_even_when_staff_have_explicit_assignments(): void
    {
        $f = Equipment::make();
        $saved = $this->service()->submit($f['requester'], Equipment::command($f));
        RoomDecisionFixtures::assign($f['reviewer'], $f['room']);
        RoomDecisionFixtures::assign($f['reviewer'], $f['pool']);
        $before = Rooms::state();
        $this->actingAs($f['reviewer'])->get(route('staff.room-decisions.index'))
            ->assertOk()->assertDontSee($saved['public_reference']);
        $this->get(route('staff.room-decisions.show', $saved['group_id']))->assertNotFound();
        $this->post(route('staff.room-decisions.update', $saved['group_id']), RoomDecisionFixtures::command())->assertNotFound();
        $this->assertSame($before, Rooms::state());
    }

    private function assertEquipmentDraft(string $html, array $expected): void
    {
        $form = $this->htmlXPath($html);
        foreach ($expected as $name => $value) {
            $field = match ($name) {
                'resource_id', 'user_affiliation_id' => "//select[@name='{$name}']//option[@selected]/@value",
                'purpose' => "//textarea[@name='purpose']",
                default => "//input[@name='{$name}']/@value",
            };
            $this->assertCount(1, $form->query($field), $name);
            $this->assertSame($value, $form->evaluate("string({$field})"), $name);
        }
    }

    private function htmlXPath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $this->assertTrue($document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));

        return new DOMXPath($document);
    }

    private function qrLetterVersion(string $html): string
    {
        $fields = $this->htmlXPath($html)->query('//form//input[@name="expected_qr_id"]');
        $this->assertCount(1, $fields);

        return $fields->item(0)->getAttribute('value');
    }

    private function service(): EquipmentReservationService
    {
        return app(EquipmentReservationService::class);
    }

    private function assertHttpError(int $status, Closure $operation): void
    {
        try {
            $operation();
            $this->fail('The equipment operation unexpectedly succeeded.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }
}
