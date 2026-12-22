<?php

namespace Tests\Feature;

use App\Events\TurnstileEntryDetected;
use App\Events\VisitorServiceSessionExpired;
use App\Interfaces\AttendanceSheets\AttendanceSheetInterface;
use App\Interfaces\Turnstile\CheckEntryCodeInterface;
use App\Models\AttendanceSheet;
use App\Models\EntryCode;
use App\Models\EntryPermission;
use App\Models\Gym;
use App\Models\MembershipCategory;
use App\Models\MembershipPlan;
use App\Models\MembershipSale;
use App\Models\Notification;
use App\Models\HdmOperation;
use App\Models\HdmConfig;
use App\Models\HdmCashier;
use App\Models\PaymentMethod;
use App\Models\Person;
use App\Models\PersonMembership;
use App\Models\Role;
use App\Models\User;
use App\Models\VisitorService;
use App\Models\VisitorServiceCategory;
use App\Models\VisitorServiceSale;
use App\Models\VisitorServiceUse;
use App\Repositories\Turnstile\TurnstileRepository;
use App\Services\Turnstile\EntryExitSystemService;
use App\Services\Hdm\HdmOperationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class VisitorServiceEntryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fixture(): array
    {
        $gym = Gym::query()->create(['name' => 'Service gym']);
        $manager = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $manager->assignRole(Role::query()->firstOrCreate([
            'name' => 'manager', 'guard_name' => 'web', 'g_name' => 'manager',
        ]));
        $person = Person::query()->create([
            'name' => 'Ani', 'surname' => 'Test', 'email' => 'ani@example.test',
            'password' => bcrypt('password'), 'phone' => '+37499111222', 'type' => 'visitor',
        ]);
        $person->gyms()->attach($gym->id);
        $entryCode = EntryCode::query()->create([
            'gym_id' => $gym->id, 'token' => 'SERVICE-CARD', 'type' => 'rfId',
            'status' => true, 'activation' => true,
        ]);
        EntryPermission::query()->create([
            'entry_code_id' => $entryCode->id, 'relation_id' => $person->id,
            'relation_type' => Person::class, 'status' => true,
        ]);
        $serviceCategory = VisitorServiceCategory::query()->create([
            'gym_id' => $gym->id, 'name' => 'Wellness', 'active' => true,
        ]);
        $catalog = VisitorService::query()->create([
            'gym_id' => $gym->id, 'visitor_service_category_id' => $serviceCategory->id,
            'name' => 'Massage', 'price' => 5000,
            'duration_minutes' => 10, 'visits_limit' => 1, 'active' => true,
        ]);
        $sale = VisitorServiceSale::query()->create([
            'visitor_service_id' => $catalog->id, 'gym_id' => $gym->id,
            'person_id' => $person->id, 'sold_by' => $manager->id,
            'name' => 'Massage', 'price' => 5000, 'payment_method' => 'cash',
            'duration_minutes' => 10, 'visits_limit' => 1,
            'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31',
        ]);
        $turnstile = \Mockery::mock(TurnstileRepository::class);
        $turnstile->shouldReceive('getClientId')->zeroOrMoreTimes()->andReturn($gym->id);
        $checker = \Mockery::mock(CheckEntryCodeInterface::class);
        $checker->shouldReceive('checkEntryCode')->zeroOrMoreTimes()->andReturn((object) ['result' => $entryCode]);
        Event::fake([TurnstileEntryDetected::class]);

        $ees = new EntryExitSystemService(
            $turnstile, $checker,
            app(AttendanceSheetInterface::class),
        );

        return [$gym, $manager, $person, $sale, $ees];
    }

    private function scan(EntryExitSystemService $ees, Carbon $at): object
    {
        return $ees->ees((object) [
            'mac' => 'SERVICE-MAC',
            'entry_code' => 'SERVICE-CARD#'.$at->timestamp,
            'entry_code_type' => 'standart',
        ]);
    }

    public function test_visitor_profile_lists_sold_services(): void
    {
        [, $manager, $person, $sale] = $this->fixture();
        $sale->update(['pricing_type' => 'minute']);
        Role::query()->firstOrCreate([
            'name' => 'sales_manager', 'guard_name' => 'web', 'g_name' => 'sales_manager',
        ]);

        $this->actingAs($manager)
            ->get(route('person.profile', ['locale' => 'hy', 'id' => $person->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('People/Profile')
                ->has('serviceHistory.data', 1)
                ->where('serviceHistory.data.0.id', $sale->id)
                ->where('serviceHistory.data.0.name', 'Massage')
                ->where('serviceHistory.data.0.pricing_type', 'minute')
                ->where('serviceHistory.data.0.duration_minutes', 10)
                ->where('serviceHistory.data.0.visits_limit', 1)
                ->etc());
    }

    public function test_owner_only_sees_services_for_the_selected_profile_gym(): void
    {
        [$gym, $owner, $person, $sale] = $this->fixture();
        Role::firstOrCreate(['name' => 'sales_manager', 'guard_name' => 'web'], ['g_name' => 'sales_manager']);
        $owner->assignRole(Role::create(['name' => 'owner', 'guard_name' => 'web', 'g_name' => 'owner']));
        $other = Gym::create(['name' => 'Other gym']);
        $person->gyms()->attach($other->id);
        $profile = ['locale' => 'en', 'id' => $person->id];

        $this->actingAs($owner)->get(route('person.profile', $profile + ['gym_id' => $other->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('selectedGymId', $other->id)->has('profileGyms', 2)->has('serviceHistory.data', 0));
        $this->get(route('person.profile', $profile + ['gym_id' => $gym->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('serviceHistory.data', 1)->where('serviceHistory.data.0.id', $sale->id));
    }

    public function test_service_search_and_sale_use_the_live_gym_link_instead_of_the_shared_type(): void
    {
        [$gym, $manager, $person, $sale] = $this->fixture();
        $person->gyms()->attach(Gym::create(['name' => 'Other gym'])->id);
        $link = $person->gymLink($gym->id);
        $search = route('visitor-services.people', ['locale' => 'en', 'q' => 'Ani']);
        $store = route('visitor-services.sales.store', ['locale' => 'en']);
        $payload = [
            'person_id' => $person->id, 'visitor_service_id' => $sale->visitor_service_id,
            'starts_on' => '2026-12-03', 'ends_on' => '2026-12-04', 'payment_method' => 'cash',
        ];

        $link->update(['type' => 'guest']);
        $this->actingAs($manager)->getJson($search)->assertOk()->assertJsonCount(0);
        $this->get(route('visitor-services.sales.create', ['locale' => 'en', 'person' => $person->id]))
            ->assertNotFound();
        $this->postJson($store, $payload)->assertUnprocessable()->assertJsonValidationErrors('person_id');

        $person->update(['type' => 'guest']);
        $link->update(['type' => 'visitor']);
        $this->getJson($search)->assertOk()->assertJsonPath('0.id', $person->id);
        $this->postJson($store, $payload)->assertOk();

        $link->delete();
        $this->getJson($search)->assertOk()->assertJsonCount(0);
        $this->postJson($store, $payload)->assertUnprocessable()->assertJsonValidationErrors('person_id');
        $this->assertDatabaseCount('visitor_service_sales', 2);
    }

    public function test_service_entry_rechecks_the_gym_link_and_manual_scan_respects_other_gyms(): void
    {
        [$gym, $manager, $person, $sale, $ees] = $this->fixture();
        $other = Gym::create(['name' => 'Other gym']);
        $person->gyms()->attach($other->id, ['is_blocked' => true, 'type' => 'guest']);
        $at = Carbon::parse('2026-12-03 10:00:00', 'Asia/Yerevan');
        $entry = route('visitor-services.sales.entry', ['locale' => 'en', 'sale' => $sale->id]);
        $data = ['action' => 'entry', 'detected_at' => $at->toDateTimeString()];
        $link = $person->gymLink($gym->id);
        $link->update(['is_blocked' => true]);
        $this->actingAs($manager)->postJson($entry, $data)->assertJsonValidationErrors('service');
        $this->assertSame('person_blocked', $this->scan($ees, $at)->result['reason']);

        $link->update(['is_blocked' => false]);
        $result = $ees->manualScan($manager, 'SERVICE-CARD#'.$at->timestamp, 'enter');
        $this->assertTrue($result->result['access_allowed']);
        $this->assertSame(1, $sale->fresh()->visits_used);
        $this->assertSame($gym->id, AttendanceSheet::sole()->gym_id);
        $this->get(route('person.visits', ['locale' => 'en', 'id' => $person->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('person.gyms', 1)->where('person.gyms.0.id', $gym->id)
                ->where('recentAttendances.data.0.visitor_service_uses.0.sale.name', 'Massage'));

        $sale->update(['visits_limit' => 2]);
        $link->delete();
        $this->postJson($entry, $data)->assertUnprocessable()->assertJsonValidationErrors('service');
        $this->assertSame(1, $sale->fresh()->visits_used);
        $this->assertDatabaseCount('attendance_sheets', 1);
    }

    public function test_service_only_visitor_enters_once_until_session_expires(): void
    {
        [$gym, $manager, $person, $sale, $ees] = $this->fixture();
        $at = Carbon::parse('2026-12-03 10:00:00', 'Asia/Yerevan');

        $first = $this->scan($ees, $at);
        $this->assertTrue($first->result['access_allowed']);
        $this->assertSame(1, $sale->fresh()->visits_used);
        $this->assertDatabaseCount('attendance_sheets', 1);
        $use = VisitorServiceUse::query()->firstOrFail();
        $this->assertSame('2026-12-03 10:10:00', $use->expires_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('attendance_person_service', [
            'attendance_sheet_id' => $use->attendance_id,
            'visitor_service_sale_id' => $sale->id,
        ]);
        $this->assertSame('Massage', AttendanceSheet::query()->firstOrFail()->visitorServiceSales->first()->name);
        $this->actingAs($manager)
            ->get(route('person.visits', ['locale' => 'hy', 'id' => $person->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('People/VisitManagement')
                ->has('recentAttendances.data', 1)
                ->where('recentAttendances.data.0.visitor_service_uses.0.sale.name', 'Massage')
                ->has('recentAttendances.data.0.person_memberships', 0)
                ->etc());

        $duplicate = $this->scan($ees, $at->copy()->addMinute());
        $this->assertSame('service_session_active', $duplicate->result['reason']);
        $this->assertDatabaseCount('attendance_sheets', 1);
        $this->assertSame(1, $sale->fresh()->visits_used);

        $expired = $this->scan($ees, $at->copy()->addMinutes(11));
        $this->assertFalse($expired->result['access_allowed']);
        $this->assertSame('service_unavailable', $expired->result['reason']);
    }

    public function test_service_only_visitor_can_enter_twice_in_one_day_when_visits_remain(): void
    {
        [, , , $sale, $ees] = $this->fixture();
        $sale->update(['visits_limit' => 2]);
        $at = Carbon::parse('2026-12-03 10:00:00', 'Asia/Yerevan');

        $this->assertTrue($this->scan($ees, $at)->result['access_allowed']);
        $this->assertTrue($this->scan($ees, $at->copy()->addMinute())->result['access_allowed']);
        $this->assertSame(2, $sale->fresh()->visits_used);
        $this->assertDatabaseCount('attendance_sheets', 2);
        $this->assertDatabaseCount('visitor_service_uses', 2);
        $this->assertDatabaseCount('attendance_person_service', 2);

        $exhausted = $this->scan($ees, $at->copy()->addMinutes(2));
        $this->assertSame('service_session_active', $exhausted->result['reason']);
        $this->assertDatabaseCount('attendance_sheets', 2);
    }

    public function test_migration_backfills_service_entries_recorded_before_the_pivot_existed(): void
    {
        [, , , $sale, $ees] = $this->fixture();
        $this->assertTrue($this->scan($ees, Carbon::parse('2026-12-03 10:00:00', 'Asia/Yerevan'))->result['access_allowed']);
        $attendance = AttendanceSheet::query()->firstOrFail();

        $migration = require database_path('migrations/2026_12_07_000000_create_attendance_person_service_table.php');
        $migration->down();
        $migration->up();

        $this->assertDatabaseHas('attendance_person_service', [
            'attendance_sheet_id' => $attendance->id,
            'visitor_service_sale_id' => $sale->id,
        ]);
    }

    public function test_manager_chooses_service_when_membership_is_also_available(): void
    {
        [$gym, $manager, $person, $sale, $ees] = $this->fixture();
        $sale->update(['visits_limit' => 2]);
        $category = MembershipCategory::query()->create(['gym_id' => $gym->id, 'slug' => 'pool', 'active' => true]);
        $plan = MembershipPlan::query()->create([
            'gym_id' => $gym->id, 'membership_category_id' => $category->id,
            'price' => 10000, 'duration_type' => 'month', 'duration_value' => 1, 'active' => true,
        ]);
        $membershipSale = MembershipSale::query()->create([
            'user_id' => $manager->id, 'person_id' => $person->id, 'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id, 'total_price' => 10000,
            'final_price' => 10000, 'payment_status' => 'paid', 'sold_at' => '2026-12-01 09:00:00',
        ]);
        $membership = PersonMembership::query()->create([
            'membership_sale_id' => $membershipSale->id, 'user_id' => $manager->id,
            'person_id' => $person->id, 'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id, 'status' => 'active',
            'start_date' => '2026-12-01', 'valid_at' => '2026-12-31', 'visits_left' => 5,
        ]);
        $at = Carbon::parse('2026-12-03 12:00:00', 'Asia/Yerevan');
        $response = $this->scan($ees, $at);
        $this->assertTrue($response->result['access_allowed']);
        $this->assertDatabaseCount('attendance_sheets', 0);
        Event::assertDispatched(TurnstileEntryDetected::class, function ($event) use ($sale, $membership) {
            return ($event->payload['pending_attendance_selection'] ?? false)
                && ($event->payload['available_services'][0]['id'] ?? null) === $sale->id
                && ($event->payload['membership_activation_context']['selectable_memberships'][0]['id'] ?? null) === $membership->id;
        });

        $this->actingAs($manager)->postJson(route('visitor-services.sales.entry', ['locale' => 'en', 'sale' => $sale->id]), [
            'action' => 'entry', 'detected_at' => $at->toDateTimeString(),
            'entry_code' => 'SERVICE-CARD', 'scan_type' => 'rfId',
        ])->assertOk()->assertJsonStructure(['attendance_id', 'service_sale_id']);
        $this->assertDatabaseCount('attendance_sheets', 1);
        $this->assertSame(1, $sale->fresh()->visits_used);
        $this->assertSame(5, $membership->fresh()->visits_left);
        $this->assertCount(0, AttendanceSheet::query()->firstOrFail()->personMemberships);

        $this->assertTrue($this->scan($ees, $at->copy()->addMinute())->result['access_allowed']);
        $this->actingAs($manager)->postJson(route('visitor-services.sales.entry', [
            'locale' => 'en', 'sale' => $sale->id,
        ]), [
            'action' => 'entry', 'detected_at' => $at->copy()->addMinute()->toDateTimeString(),
        ])->assertOk()->assertJsonStructure(['attendance_id', 'service_sale_id']);
        $this->assertSame(2, $sale->fresh()->visits_used);
        $this->assertSame(5, $membership->fresh()->visits_left);
        $this->assertDatabaseCount('attendance_sheets', 2);
        $this->assertDatabaseCount('visitor_service_uses', 2);

        $this->actingAs($manager)->postJson(route('visitor-services.sales.entry', [
            'locale' => 'en', 'sale' => $sale->id,
        ]), [
            'action' => 'entry', 'detected_at' => $at->copy()->addMinutes(2)->toDateTimeString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('service');
        $this->assertDatabaseCount('attendance_sheets', 2);
    }

    public function test_manager_can_choose_membership_without_using_the_service(): void
    {
        [$gym, $manager, $person, $sale, $ees] = $this->fixture();
        $category = MembershipCategory::query()->create(['gym_id' => $gym->id, 'slug' => 'gym', 'active' => true]);
        $plan = MembershipPlan::query()->create([
            'gym_id' => $gym->id, 'membership_category_id' => $category->id,
            'price' => 10000, 'duration_type' => 'month', 'duration_value' => 1, 'active' => true,
        ]);
        $membershipSale = MembershipSale::query()->create([
            'user_id' => $manager->id, 'person_id' => $person->id, 'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id, 'total_price' => 10000,
            'final_price' => 10000, 'payment_status' => 'paid', 'sold_at' => '2026-12-01 09:00:00',
        ]);
        $membership = PersonMembership::query()->create([
            'membership_sale_id' => $membershipSale->id, 'user_id' => $manager->id,
            'person_id' => $person->id, 'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id, 'status' => 'active',
            'start_date' => '2026-12-01', 'valid_at' => '2026-12-31', 'visits_left' => 5,
        ]);
        $at = Carbon::parse('2026-12-03 13:00:00', 'Asia/Yerevan');
        $this->assertTrue($this->scan($ees, $at)->result['access_allowed']);
        $this->assertDatabaseCount('attendance_sheets', 0);

        $this->actingAs($manager)->postJson(route('membership_sale.activate_waiting', [
            'locale' => 'en', 'id' => $membership->id,
        ]), [
            'membership_ids' => [$membership->id], 'action' => 'entry',
            'detected_at' => $at->toDateTimeString(), 'entry_code' => 'SERVICE-CARD',
        ])->assertOk()->assertJsonStructure(['attendance_id']);
        $this->assertSame(4, $membership->fresh()->visits_left);
        $this->assertSame(0, $sale->fresh()->visits_used);
        $this->assertDatabaseCount('visitor_service_uses', 0);
    }

    public function test_manager_can_choose_memberships_or_service_after_membership_entry_earlier_that_day(): void
    {
        [$gym, $manager, $person, $sale, $ees] = $this->fixture();
        $sale->update(['status' => 'cancelled']);
        $category = MembershipCategory::query()->create(['gym_id' => $gym->id, 'slug' => 'gym', 'active' => true]);
        $plan = MembershipPlan::query()->create([
            'gym_id' => $gym->id, 'membership_category_id' => $category->id,
            'price' => 10000, 'duration_type' => 'month', 'duration_value' => 1, 'active' => true,
        ]);
        $memberships = collect();
        foreach (range(1, 2) as $number) {
            $membershipSale = MembershipSale::query()->create([
                'user_id' => $manager->id, 'person_id' => $person->id, 'gym_id' => $gym->id,
                'membership_plan_id' => $plan->id, 'total_price' => 10000,
                'final_price' => 10000, 'payment_status' => 'paid', 'sold_at' => '2026-12-01 09:00:00',
            ]);
            $memberships->push(PersonMembership::query()->create([
                'membership_sale_id' => $membershipSale->id, 'user_id' => $manager->id,
                'person_id' => $person->id, 'gym_id' => $gym->id,
                'membership_plan_id' => $plan->id, 'status' => 'active',
                'start_date' => '2026-12-01', 'valid_at' => '2026-12-31', 'visits_left' => 5,
            ]));
        }

        $at = Carbon::parse('2026-12-07 10:00:00', 'Asia/Yerevan');
        $this->assertSame('success', $this->scan($ees, $at)->result['status']);
        $this->assertDatabaseCount('attendance_sheets', 1);
        foreach ($memberships as $membership) {
            $this->assertSame(4, $membership->fresh()->visits_left);
        }

        $sale->update(['status' => 'active']);
        $this->assertSame('success', $this->scan($ees, $at->copy()->addHour())->result['status']);
        $this->assertDatabaseCount('attendance_sheets', 1);
        Event::assertDispatched(TurnstileEntryDetected::class, function ($event) use ($sale) {
            $payload = $event->payload;

            return ($payload['pending_attendance_selection'] ?? false)
                && ($payload['available_services'][0]['id'] ?? null) === $sale->id
                && ($payload['membership_activation_context']['automatic_membership_limit'] ?? null) >= 2
                && ($payload['membership_activation_context']['eligible_membership_count'] ?? null) === 2
                && ($payload['membership_activation_context']['selectable_memberships'] ?? null) === [];
        });

        $this->actingAs($manager)->postJson(route('membership_sale.activate_waiting', [
            'locale' => 'en', 'id' => $memberships->first()->id,
        ]), [
            'membership_ids' => [$memberships->first()->id], 'action' => 'entry',
            'detected_at' => $at->copy()->addHour()->toDateTimeString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('membership_ids');
        $this->assertDatabaseCount('attendance_sheets', 1);

        $this->actingAs($manager)->postJson(route('membership_sale.activate_waiting', [
            'locale' => 'en', 'id' => $memberships->first()->id,
        ]), [
            'membership_ids' => $memberships->pluck('id')->all(), 'action' => 'entry',
            'detected_at' => $at->copy()->addHour()->toDateTimeString(),
            'entry_code' => 'SERVICE-CARD',
        ])->assertUnprocessable()->assertJsonValidationErrors('membership_ids');
        $this->assertDatabaseCount('attendance_sheets', 1);
        foreach ($memberships as $membership) {
            $this->assertSame(4, $membership->fresh()->visits_left);
        }
        $this->assertSame(0, $sale->fresh()->visits_used);

        $this->assertSame('success', $this->scan($ees, $at->copy()->addHours(2))->result['status']);
        $this->actingAs($manager)->postJson(route('visitor-services.sales.entry', [
            'locale' => 'en', 'sale' => $sale->id,
        ]), [
            'action' => 'entry', 'detected_at' => $at->copy()->addHours(2)->toDateTimeString(),
            'entry_code' => 'SERVICE-CARD', 'scan_type' => 'rfId',
        ])->assertOk()->assertJsonStructure(['attendance_id', 'service_sale_id']);
        $this->assertDatabaseCount('attendance_sheets', 2);
        $this->assertSame(1, $sale->fresh()->visits_used);
        $this->assertDatabaseCount('visitor_service_uses', 1);
        foreach ($memberships as $membership) {
            $this->assertSame(4, $membership->fresh()->visits_left);
        }
    }

    public function test_unlimited_membership_cannot_record_a_second_entry_on_the_same_day(): void
    {
        [$gym, $manager, $person, $sale, $ees] = $this->fixture();
        $sale->update(['status' => 'cancelled']);
        $category = MembershipCategory::query()->create(['gym_id' => $gym->id, 'slug' => 'gym', 'active' => true]);
        $plan = MembershipPlan::query()->create([
            'gym_id' => $gym->id, 'membership_category_id' => $category->id,
            'price' => 10000, 'duration_type' => 'month', 'duration_value' => 1, 'active' => true,
        ]);
        $membershipSale = MembershipSale::query()->create([
            'user_id' => $manager->id, 'person_id' => $person->id, 'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id, 'total_price' => 10000,
            'final_price' => 10000, 'payment_status' => 'paid', 'sold_at' => '2026-12-01 09:00:00',
        ]);
        $membership = PersonMembership::query()->create([
            'membership_sale_id' => $membershipSale->id, 'user_id' => $manager->id,
            'person_id' => $person->id, 'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id, 'status' => 'active',
            'start_date' => '2026-12-01', 'valid_at' => '2026-12-31', 'visits_left' => null,
        ]);
        $at = Carbon::parse('2026-12-07 10:00:00', 'Asia/Yerevan');
        $this->assertSame('success', $this->scan($ees, $at)->result['status']);
        $this->assertDatabaseCount('attendance_sheets', 1);

        $sale->update(['status' => 'active']);
        $this->actingAs($manager)->postJson(route('membership_sale.activate_waiting', [
            'locale' => 'en', 'id' => $membership->id,
        ]), [
            'membership_ids' => [$membership->id], 'action' => 'entry',
            'detected_at' => $at->copy()->addHour()->toDateTimeString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('membership_ids');
        $this->assertDatabaseCount('attendance_sheets', 1);

        $this->actingAs($manager)->postJson(route('visitor-services.sales.entry', [
            'locale' => 'en', 'sale' => $sale->id,
        ]), [
            'action' => 'entry', 'detected_at' => $at->copy()->addHour()->toDateTimeString(),
        ])->assertOk()->assertJsonStructure(['attendance_id', 'service_sale_id']);
        $this->assertDatabaseCount('attendance_sheets', 2);
    }

    public function test_manager_can_select_memberships_individually_when_more_than_two_are_available(): void
    {
        [$gym, $manager, $person, $sale, $ees] = $this->fixture();
        $category = MembershipCategory::query()->create(['gym_id' => $gym->id, 'slug' => 'gym', 'active' => true]);
        $plan = MembershipPlan::query()->create([
            'gym_id' => $gym->id, 'membership_category_id' => $category->id,
            'price' => 10000, 'duration_type' => 'month', 'duration_value' => 1, 'active' => true,
        ]);
        $memberships = collect();
        foreach (range(1, 3) as $number) {
            $membershipSale = MembershipSale::query()->create([
                'user_id' => $manager->id, 'person_id' => $person->id, 'gym_id' => $gym->id,
                'membership_plan_id' => $plan->id, 'total_price' => 10000,
                'final_price' => 10000, 'payment_status' => 'paid', 'sold_at' => '2026-12-01 09:00:00',
            ]);
            $memberships->push(PersonMembership::query()->create([
                'membership_sale_id' => $membershipSale->id, 'user_id' => $manager->id,
                'person_id' => $person->id, 'gym_id' => $gym->id,
                'membership_plan_id' => $plan->id, 'status' => $number === 3 ? 'waiting' : 'active',
                'start_date' => '2026-12-01', 'valid_at' => '2026-12-31', 'visits_left' => 5,
            ]));
        }

        $at = Carbon::parse('2026-12-07 10:00:00', 'Asia/Yerevan');
        $this->assertSame('success', $this->scan($ees, $at)->result['status']);
        $this->assertDatabaseCount('attendance_sheets', 0);
        Event::assertDispatched(TurnstileEntryDetected::class, fn ($event) =>
            ($event->payload['membership_activation_context']['automatic_membership_limit'] ?? null) === 2
            && count($event->payload['membership_activation_context']['selectable_memberships'] ?? []) === 3
            && count($event->payload['available_services'] ?? []) === 1
        );

        $chosen = $memberships->first();
        $this->actingAs($manager)->postJson(route('membership_sale.activate_waiting', [
            'locale' => 'en', 'id' => $chosen->id,
        ]), [
            'membership_ids' => [$chosen->id], 'action' => 'entry',
            'detected_at' => $at->toDateTimeString(),
        ])->assertOk()->assertJsonStructure(['attendance_id']);
        $this->assertSame(4, $chosen->fresh()->visits_left);
        $this->assertSame(5, $memberships[1]->fresh()->visits_left);
        $this->assertSame(5, $memberships[2]->fresh()->visits_left);
        $this->assertSame(0, $sale->fresh()->visits_used);

        $this->assertSame('success', $this->scan($ees, $at->copy()->addHour())->result['status']);
        Event::assertDispatched(TurnstileEntryDetected::class, function ($event) use ($memberships) {
            $context = $event->payload['membership_activation_context'] ?? [];

            return ($event->payload['pending_attendance_selection'] ?? false)
                && ($context['eligible_membership_count'] ?? null) === 3
                && collect($context['selectable_memberships'] ?? [])->pluck('id')->sort()->values()->all()
                    === $memberships->slice(1)->pluck('id')->sort()->values()->all();
        });
        $this->actingAs($manager)->postJson(route('membership_sale.activate_waiting', [
            'locale' => 'en', 'id' => $chosen->id,
        ]), [
            'membership_ids' => [$chosen->id], 'action' => 'entry',
            'detected_at' => $at->copy()->addHour()->toDateTimeString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('membership_ids');
        $this->assertDatabaseCount('attendance_sheets', 1);

        $second = $memberships[1];
        $this->actingAs($manager)->postJson(route('membership_sale.activate_waiting', [
            'locale' => 'en', 'id' => $second->id,
        ]), [
            'membership_ids' => [$second->id], 'action' => 'entry',
            'detected_at' => $at->copy()->addHour()->toDateTimeString(),
        ])->assertOk()->assertJsonStructure(['attendance_id']);
        $this->assertDatabaseCount('attendance_sheets', 2);
        $this->assertSame(4, $chosen->fresh()->visits_left);
        $this->assertSame(4, $second->fresh()->visits_left);
        $this->assertSame(5, $memberships[2]->fresh()->visits_left);

        $this->actingAs($manager)->postJson(route('visitor-services.sales.entry', [
            'locale' => 'en', 'sale' => $sale->id,
        ]), [
            'action' => 'entry', 'detected_at' => $at->copy()->addHours(2)->toDateTimeString(),
        ])->assertOk()->assertJsonStructure(['attendance_id', 'service_sale_id']);
        $this->assertSame(1, $sale->fresh()->visits_used);
        $this->assertDatabaseCount('attendance_sheets', 3);

        $this->assertSame('success', $this->scan($ees, $at->copy()->addHours(3))->result['status']);
        $this->assertDatabaseCount('attendance_sheets', 3);
        Event::assertDispatched(TurnstileEntryDetected::class, function ($event) use ($memberships) {
            $context = $event->payload['membership_activation_context'] ?? [];

            return ($event->payload['pending_attendance_selection'] ?? false)
                && ($event->payload['available_services'] ?? []) === []
                && collect($context['selectable_memberships'] ?? [])->pluck('id')->all()
                    === [$memberships[2]->id];
        });

        $waiting = $memberships[2];
        $this->actingAs($manager)->postJson(route('membership_sale.activate_waiting', [
            'locale' => 'en', 'id' => $waiting->id,
        ]), [
            'membership_ids' => [$waiting->id], 'action' => 'entry',
            'detected_at' => $at->copy()->addHours(3)->toDateTimeString(),
        ])->assertOk()->assertJsonStructure(['attendance_id']);
        $this->assertDatabaseCount('attendance_sheets', 4);
        $this->assertSame('active', $waiting->fresh()->status);
        $this->assertSame(4, $waiting->fresh()->visits_left);
        $this->assertSame('entry_already_recorded_today',
            $this->scan($ees, $at->copy()->addHours(4))->result['reason']);
    }

    public function test_manager_chooses_between_multiple_sold_services(): void
    {
        [$gym, $manager, $person, $firstSale, $ees] = $this->fixture();
        $secondService = VisitorService::query()->create([
            'gym_id' => $gym->id, 'name' => 'Sauna', 'price' => 3000,
            'duration_minutes' => 5, 'visits_limit' => 1, 'active' => true,
        ]);
        $secondSale = VisitorServiceSale::query()->create([
            'visitor_service_id' => $secondService->id, 'gym_id' => $gym->id,
            'person_id' => $person->id, 'sold_by' => $manager->id,
            'name' => 'Sauna', 'price' => 3000, 'payment_method' => 'cash',
            'duration_minutes' => 5, 'visits_limit' => 1,
            'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31',
        ]);
        $at = Carbon::parse('2026-12-03 14:00:00', 'Asia/Yerevan');
        $this->assertTrue($this->scan($ees, $at)->result['access_allowed']);
        $this->assertDatabaseCount('attendance_sheets', 0);
        Event::assertDispatched(TurnstileEntryDetected::class, fn ($event) =>
            count($event->payload['available_services'] ?? []) === 2
            && ($event->payload['pending_attendance_selection'] ?? false)
        );

        $this->actingAs($manager)->postJson(route('visitor-services.sales.entry', [
            'locale' => 'en', 'sale' => $secondSale->id,
        ]), ['action' => 'entry', 'detected_at' => $at->toDateTimeString()])
            ->assertOk();
        $this->assertSame(0, $firstSale->fresh()->visits_used);
        $this->assertSame(1, $secondSale->fresh()->visits_used);
    }

    public function test_catalog_and_sale_are_limited_to_manager_and_same_gym(): void
    {
        [$gym, $manager, $person, $sale] = $this->fixture();
        $manager->assignRole(Role::query()->firstOrCreate([
            'name' => 'sales_manager', 'guard_name' => 'web', 'g_name' => 'sales_manager',
        ]));
        $outsider = User::factory()->create(['gym_id' => $gym->id]);
        $this->actingAs($outsider)->get(route('visitor-services.index', ['locale' => 'en']))->assertForbidden();
        $this->actingAs($manager)->get(route('visitor-services.index', ['locale' => 'en']))->assertOk();
        $this->actingAs($manager)->post(route('visitor-services.services.store', ['locale' => 'en']), [
            'visitor_service_category_id' => $sale->service->visitor_service_category_id,
            'name' => 'Sauna', 'price' => 3000, 'pricing_type' => 'visit', 'active' => true,
        ])->assertRedirect();
        $this->assertDatabaseHas('visitor_services', ['gym_id' => $gym->id, 'name' => 'Sauna', 'pricing_type' => 'visit']);
        $createdService = VisitorService::query()->where('name', 'Sauna')->firstOrFail();
        $this->actingAs($manager)->post(route('visitor-services.sales.store', ['locale' => 'en']), [
            'visitor_service_id' => $createdService->id, 'person_id' => $person->id,
            'quantity' => 2,
            'starts_on' => '2026-12-03', 'ends_on' => '2026-12-04', 'payment_method' => 'cash',
        ])->assertRedirect();
        $this->assertDatabaseHas('visitor_service_sales', [
            'visitor_service_id' => $createdService->id, 'person_id' => $person->id,
            'duration_minutes' => null, 'visits_limit' => 2, 'price' => 6000, 'unit_price' => 3000,
        ]);
        $this->actingAs($manager)->put(route('visitor-services.services.update', [
            'locale' => 'en', 'service' => $createdService->id,
        ]), [
            'visitor_service_category_id' => $sale->service->visitor_service_category_id,
            'name' => 'Sauna updated', 'price' => 4000, 'pricing_type' => 'minute', 'active' => true,
        ])->assertRedirect();
        $this->assertDatabaseHas('visitor_service_sales', [
            'visitor_service_id' => $createdService->id, 'name' => 'Sauna',
            'duration_minutes' => null, 'visits_limit' => 2, 'price' => 6000, 'unit_price' => 3000,
        ]);


        $otherGym = Gym::query()->create(['name' => 'Other gym']);
        $otherService = VisitorService::query()->create(['gym_id' => $otherGym->id, 'name' => 'Other', 'price' => 1, 'active' => true]);
        $this->actingAs($manager)->post(route('visitor-services.sales.store', ['locale' => 'en']), [
            'visitor_service_id' => $otherService->id, 'person_id' => $person->id,
            'starts_on' => '2026-12-03', 'ends_on' => '2026-12-04', 'payment_method' => 'cash',
        ])->assertSessionHasErrors('visitor_service_id');
    }

    public function test_minute_service_sale_uses_quantity_and_server_calculated_price(): void
    {
        [$gym, $manager, $person, $existingSale] = $this->fixture();
        $service = VisitorService::query()->create([
            'gym_id' => $gym->id,
            'visitor_service_category_id' => $existingSale->service->visitor_service_category_id,
            'name' => 'Pool', 'price' => 75.50, 'pricing_type' => 'minute', 'active' => true,
        ]);
        $payload = [
            'visitor_service_id' => $service->id, 'person_id' => $person->id,
            'starts_on' => '2026-12-03', 'ends_on' => '2026-12-04',
            'payment_method' => 'cash',
        ];

        $this->actingAs($manager)->post(route('visitor-services.sales.store', ['locale' => 'en']), $payload)
            ->assertSessionHasErrors('quantity');
        $this->actingAs($manager)->post(route('visitor-services.sales.store', ['locale' => 'en']), [
            ...$payload, 'quantity' => 1441,
        ])->assertSessionHasErrors('quantity');
        $this->actingAs($manager)->post(route('visitor-services.sales.store', ['locale' => 'en']), [
            ...$payload, 'quantity' => 12, 'price' => 1,
        ])->assertRedirect();

        $this->assertDatabaseHas('visitor_service_sales', [
            'visitor_service_id' => $service->id, 'pricing_type' => 'minute',
            'unit_price' => 75.50, 'price' => 906,
            'duration_minutes' => 12, 'visits_limit' => 1,
        ]);
    }

    public function test_category_is_created_before_service_and_can_be_edited(): void
    {
        [$gym, $manager] = $this->fixture();
        $manager->assignRole(Role::query()->firstOrCreate([
            'name' => 'sales_manager', 'guard_name' => 'web', 'g_name' => 'sales_manager',
        ]));

        $this->actingAs($manager)->post(route('visitor-services.categories.store', ['locale' => 'en']), [
            'name' => 'Sauna', 'active' => true,
        ])->assertRedirect(route('visitor-services.categories.index', ['locale' => 'en']));
        $category = VisitorServiceCategory::query()->where('gym_id', $gym->id)
            ->where('name', 'Sauna')->firstOrFail();

        $this->actingAs($manager)->post(route('visitor-services.services.store', ['locale' => 'en']), [
            'visitor_service_category_id' => $category->id,
            'name' => 'Steam bath', 'price' => 2500, 'adg_code' => '93.13',
            'pricing_type' => 'minute', 'active' => true,
        ])->assertRedirect(route('visitor-services.index', ['locale' => 'en']));
        $this->assertDatabaseHas('visitor_services', [
            'gym_id' => $gym->id, 'visitor_service_category_id' => $category->id,
            'name' => 'Steam bath', 'pricing_type' => 'minute', 'duration_minutes' => null, 'visits_limit' => null,
        ]);

        $this->actingAs($manager)->put(route('visitor-services.categories.update', [
            'locale' => 'en', 'category' => $category->id,
        ]), ['name' => 'Spa', 'active' => true])
            ->assertRedirect(route('visitor-services.categories.index', ['locale' => 'en']));
        $this->assertSame('Spa', $category->fresh()->name);
    }

    public function test_category_service_and_visitor_sale_have_separate_pages(): void
    {
        [$gym, $manager, $person, $sale] = $this->fixture();
        $manager->assignRole(Role::query()->firstOrCreate([
            'name' => 'sales_manager', 'guard_name' => 'web', 'g_name' => 'sales_manager',
        ]));
        $category = $sale->service->category;

        $this->actingAs($manager)->get(route('visitor-services.categories.index', ['locale' => 'en']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('VisitorServices/Categories/Index')->has('categories'));
        $this->actingAs($manager)->get(route('visitor-services.categories.create', ['locale' => 'en']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('VisitorServices/Categories/Create'));
        $this->actingAs($manager)->get(route('visitor-services.categories.edit', [
            'locale' => 'en', 'category' => $category->id,
        ]))->assertOk()->assertInertia(fn (Assert $page) => $page->component('VisitorServices/Categories/Edit'));

        $this->actingAs($manager)->get(route('visitor-services.index', ['locale' => 'en']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('VisitorServices/Services/Index')->has('services'));
        $this->actingAs($manager)->get(route('visitor-services.services.create', ['locale' => 'en']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('VisitorServices/Services/Create')->has('categories'));
        $this->actingAs($manager)->get(route('visitor-services.services.edit', [
            'locale' => 'en', 'service' => $sale->service->id,
        ]))->assertOk()->assertInertia(fn (Assert $page) => $page->component('VisitorServices/Services/Edit'));

        $this->actingAs($manager)->get(route('visitor-services.sales.create', [
            'locale' => 'en', 'person' => $person->id,
        ]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('VisitorServices/Sales/Create')->where('person.id', $person->id)->has('services'));

        $otherGym = Gym::query()->create(['name' => 'Outside']);
        $otherCategory = VisitorServiceCategory::query()->create([
            'gym_id' => $otherGym->id, 'name' => 'Outside category', 'active' => true,
        ]);
        $this->actingAs($manager)->get(route('visitor-services.categories.edit', [
            'locale' => 'en', 'category' => $otherCategory->id,
        ]))->assertNotFound();
        $this->actingAs($manager)->post(route('visitor-services.services.store', ['locale' => 'en']), [
            'visitor_service_category_id' => $otherCategory->id,
            'name' => 'Wrong gym', 'price' => 100, 'use_duration' => false,
            'use_visits' => false, 'active' => true,
        ])->assertSessionHasErrors('visitor_service_category_id');

        $outsider = User::factory()->create(['gym_id' => $gym->id]);
        $this->actingAs($outsider)->get(route('visitor-services.sales.create', [
            'locale' => 'en', 'person' => $person->id,
        ]))->assertForbidden();
    }

    public function test_sales_manager_sells_service_for_the_selected_visitor_only(): void
    {
        [$gym, $manager, $person, $sale] = $this->fixture();
        $seller = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $seller->assignRole(Role::query()->firstOrCreate([
            'name' => 'sales_manager', 'guard_name' => 'web', 'g_name' => 'sales_manager',
        ]));

        $this->actingAs($seller)->get(route('visitor-services.sales.create', [
            'locale' => 'en', 'person' => $person->id,
        ]))->assertOk();

        $response = $this->actingAs($seller)->postJson(route('visitor-services.sales.person.store', [
            'locale' => 'en', 'person' => $person->id,
        ]), [
            'person_id' => 999999,
            'visitor_service_id' => $sale->service->id,
            'starts_on' => '2026-12-03', 'ends_on' => '2026-12-04',
            'payment_method' => 'cash', 'is_hdm' => false,
        ]);
        $response->assertOk();
        $created = VisitorServiceSale::query()->findOrFail($response->json('sale_id'));
        $this->assertSame($person->id, $created->person_id);
        $this->assertSame($seller->id, $created->sold_by);
    }

    public function test_hdm_service_sale_prepares_external_fiscal_operation(): void
    {
        [$gym, $manager, $person, $sale] = $this->fixture();
        $service = $sale->service;
        $service->update(['adg_code' => '93.13']);
        PaymentMethod::query()->create(['slug' => 'cash']);

        $response = $this->actingAs($manager)->postJson(route('visitor-services.sales.store', [
            'locale' => 'en',
        ]), [
            'visitor_service_id' => $service->id,
            'person_id' => $person->id,
            'starts_on' => '2026-12-03',
            'ends_on' => '2026-12-04',
            'payment_method' => 'cash',
            'is_hdm' => true,
            'hdm_processed_externally' => true,
        ]);

        $response->assertOk()->assertJsonPath('need_print', false);
        $newSale = VisitorServiceSale::query()->findOrFail($response->json('sale_id'));
        $this->assertTrue($newSale->is_hdm);
        $this->assertSame('93.13', $newSale->adg_code);
        $operation = HdmOperation::query()->where('operationable_type', VisitorServiceSale::class)
            ->where('operationable_id', $newSale->id)->firstOrFail();
        $this->assertSame('external', $operation->status);
        $this->assertSame(5000.0, (float) $operation->payments()->sum('amount'));
    }

    public function test_cancelling_five_visit_service_returns_the_whole_fiscal_item(): void
    {
        config()->set('hdm.processing_mode', 'integrated');
        [$gym, $manager, , $sale] = $this->fixture();
        $payment = PaymentMethod::query()->create(['slug' => 'cash']);
        $sale->update([
            'pricing_type' => 'visit', 'unit_price' => 100, 'price' => 500,
            'visits_limit' => 5, 'duration_minutes' => null,
            'payment_method_id' => $payment->id, 'is_hdm' => true,
        ]);
        $device = HdmConfig::query()->create([
            'gym_id' => $gym->id, 'name' => 'reception', 'ip' => '127.0.0.1',
            'port' => 8080, 'password' => 'test', 'status' => true,
        ]);
        HdmCashier::query()->create([
            'gym_id' => $gym->id, 'user_id' => $manager->id,
            'hdm_config_id' => $device->id, 'name' => 'Cashier',
            'login' => 'cashier', 'pin' => '1234', 'status' => true,
        ]);
        $original = $sale->hdmOperations()->create([
            'user_id' => $manager->id, 'transaction_type' => 'sale',
            'status' => 'success', 'crn' => 'ORIGINAL', 'rseq' => '42',
            'request' => ['items' => [['qty' => 1, 'price' => 500]]],
        ]);

        $url = route('visitor-services.sales.cancel', ['locale' => 'en', 'sale' => $sale->id]);
        $response = $this->actingAs($manager)->patchJson($url);
        $response->assertOk()
            ->assertJsonPath('print_data.gateway_operation', 'return')
            ->assertJsonPath('print_data.receipt.crn', 'ORIGINAL')
            ->assertJsonPath('print_data.receipt.returnTicketId', 42)
            ->assertJsonPath('print_data.entity.total', 500);
        $this->assertSame('cancellation_pending', $sale->fresh()->status);
        $refund = $sale->hdmOperations()->where('transaction_type', 'refund')->firstOrFail();
        $this->assertSame($original->id, $refund->parent_operation_id);
        $this->assertSame(500.0, (float) $refund->payments()->sum('amount'));
        $this->actingAs($manager)->patchJson($url)->assertUnprocessable();
        $this->assertSame(1, $sale->hdmOperations()->where('transaction_type', 'refund')->count());

        $failed = app(HdmOperationService::class)->updateStatus([
            'operation_id' => $refund->id, 'status' => 'failed',
            'response' => ['error' => 'RETURN_FAILED'],
        ]);
        $this->assertTrue($failed['success']);
        $this->assertSame('active', $sale->fresh()->status);
        $this->actingAs($manager)->patchJson($url)->assertOk()
            ->assertJsonPath('print_data.receipt.returnTicketId', 42);
        $retry = $sale->hdmOperations()->where('transaction_type', 'refund')->latest('id')->firstOrFail();
        $this->assertNotSame($refund->id, $retry->id);

        $result = app(HdmOperationService::class)->updateStatus([
            'operation_id' => $retry->id, 'status' => 'success',
            'response' => ['crn' => 'RETURN', 'rseq' => '43'],
            'crn' => 'RETURN', 'rseq' => '43',
        ]);
        $this->assertTrue($result['success']);
        $this->assertSame('cancelled', $sale->fresh()->status);
    }

    public function test_external_fiscal_service_cancellation_records_full_refund_once(): void
    {
        [$gym, $manager, , $sale] = $this->fixture();
        $sale->update(['pricing_type' => 'visit', 'unit_price' => 100, 'price' => 500,
            'visits_limit' => 5, 'payment_method_id' => PaymentMethod::query()->create(['slug' => 'cash'])->id,
            'is_hdm' => true]);
        $original = $sale->hdmOperations()->create([
            'user_id' => $manager->id, 'transaction_type' => 'sale', 'status' => 'external',
        ]);

        $url = route('visitor-services.sales.cancel', ['locale' => 'en', 'sale' => $sale->id]);
        $this->actingAs($manager)->patchJson($url)->assertOk()->assertJsonPath('print_data', null);
        $this->assertSame('cancelled', $sale->fresh()->status);
        $refund = $sale->hdmOperations()->where('transaction_type', 'refund')->firstOrFail();
        $this->assertSame('external', $refund->status);
        $this->assertSame($original->id, $refund->parent_operation_id);
        $this->assertSame(500.0, (float) $refund->payments()->sum('amount'));
        $this->actingAs($manager)->patchJson($url)->assertUnprocessable();
    }

    public function test_expiry_notification_goes_to_staff_once(): void
    {
        [$gym, $manager, $person, $sale, $ees] = $this->fixture();
        $at = Carbon::parse('2026-12-03 10:00:00', 'Asia/Yerevan');
        $this->scan($ees, $at);
        $salesManager = User::factory()->create(['gym_id' => $gym->id]);
        $salesManager->assignRole(Role::query()->firstOrCreate([
            'name' => 'sales_manager', 'guard_name' => 'web', 'g_name' => 'sales_manager',
        ]));
        $superAdmin = User::factory()->create(['gym_id' => $gym->id]);
        $superAdmin->assignRole(Role::query()->firstOrCreate([
            'name' => 'super_admin', 'guard_name' => 'web', 'g_name' => 'super_admin',
        ]));
        $globalAdmin = User::factory()->create(['gym_id' => null]);
        $globalAdmin->assignRole(Role::query()->firstOrCreate([
            'name' => 'super_admin', 'guard_name' => 'web', 'g_name' => 'super_admin',
        ]));
        $otherGym = Gym::query()->create(['name' => 'Other gym']);
        $otherManager = User::factory()->create(['gym_id' => $otherGym->id]);
        $otherManager->assignRole(Role::query()->firstOrCreate([
            'name' => 'manager', 'guard_name' => 'web', 'g_name' => 'manager',
        ]));
        Carbon::setTestNow($at->copy()->addMinutes(11));
        Event::fake([VisitorServiceSessionExpired::class]);
        $this->artisan('visitor-services:notify-expired')->assertSuccessful();
        $this->assertSame(
            [$manager->id, $salesManager->id],
            Notification::query()->pluck('recipient_id')->sort()->values()->all(),
        );
        Event::assertDispatchedTimes(VisitorServiceSessionExpired::class, 1);
        Event::assertDispatched(VisitorServiceSessionExpired::class, fn ($event) =>
            $event->sellerId === $manager->id
            && count($event->broadcastOn()) === 1
            && $event->broadcastOn()[0]->name === 'private-App.Models.User.'.$manager->id
            && $event->personName === trim($person->name.' '.$person->surname)
            && $event->serviceName === $sale->name
        );
        $this->assertNotNull(VisitorServiceUse::query()->firstOrFail()->notification_sent_at);
        $this->artisan('visitor-services:notify-expired')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 2);
        Event::assertDispatchedTimes(VisitorServiceSessionExpired::class, 1);
    }

    public function test_expiry_modal_is_sent_to_sales_manager_when_they_sold_the_service(): void
    {
        [$gym, $manager, $person, $sale, $ees] = $this->fixture();
        $salesManager = User::factory()->create(['gym_id' => $gym->id]);
        $salesManager->assignRole(Role::query()->firstOrCreate([
            'name' => 'sales_manager', 'guard_name' => 'web', 'g_name' => 'sales_manager',
        ]));
        $sale->update(['sold_by' => $salesManager->id]);
        $at = Carbon::parse('2026-12-03 10:00:00', 'Asia/Yerevan');
        $this->scan($ees, $at);

        Carbon::setTestNow($at->copy()->addMinutes(11));
        Event::fake([VisitorServiceSessionExpired::class]);
        $this->artisan('visitor-services:notify-expired')->assertSuccessful();

        $this->assertSame(
            [$manager->id, $salesManager->id],
            Notification::query()->pluck('recipient_id')->sort()->values()->all(),
        );
        Event::assertDispatchedTimes(VisitorServiceSessionExpired::class, 1);
        Event::assertDispatched(VisitorServiceSessionExpired::class, fn ($event) =>
            $event->sellerId === $salesManager->id
            && count($event->broadcastOn()) === 1
            && $event->broadcastOn()[0]->name === 'private-App.Models.User.'.$salesManager->id
            && $event->serviceName === $sale->name
        );
    }

    public function test_copied_service_entry_does_not_create_a_second_expiry_alert(): void
    {
        [, $manager, , , $ees] = $this->fixture();
        $at = Carbon::parse('2026-12-03 10:00:00', 'Asia/Yerevan');
        $this->scan($ees, $at);
        $use = VisitorServiceUse::query()->firstOrFail();
        $use->update(['expiry_alerts_enabled' => false]);
        Carbon::setTestNow($at->copy()->addMinutes(11));
        Event::fake([VisitorServiceSessionExpired::class]);

        $this->artisan('visitor-services:notify-expired')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 0);
        Event::assertNotDispatched(VisitorServiceSessionExpired::class);
        $this->assertNull($use->fresh()->notification_sent_at);
        $this->actingAs($manager)
            ->getJson(route('visitor-services.expired-sessions.pending', ['locale' => 'en']))
            ->assertOk()->assertJsonCount(0, 'sessions');
    }

    public function test_seller_can_recover_and_acknowledge_an_expired_service_modal(): void
    {
        [$gym, $manager, , $sale, $ees] = $this->fixture();
        $salesManager = User::factory()->create(['gym_id' => $gym->id]);
        $salesManager->assignRole(Role::query()->firstOrCreate([
            'name' => 'sales_manager', 'guard_name' => 'web', 'g_name' => 'sales_manager',
        ]));
        $sale->update(['sold_by' => $salesManager->id]);
        $at = Carbon::parse('2026-12-03 10:00:00', 'Asia/Yerevan');
        $this->scan($ees, $at);
        $use = VisitorServiceUse::query()->firstOrFail();
        Carbon::setTestNow($at->copy()->addMinutes(11));

        $pending = route('visitor-services.expired-sessions.pending', ['locale' => 'en']);
        $acknowledge = route('visitor-services.expired-sessions.acknowledge', [
            'locale' => 'en', 'use' => $use->id,
        ]);
        $this->actingAs($manager)->getJson($pending)->assertOk()->assertJsonCount(0, 'sessions');
        $this->actingAs($manager)->postJson($acknowledge)->assertNotFound();
        $this->actingAs($salesManager)->getJson($pending)->assertOk()
            ->assertJsonCount(1, 'sessions')
            ->assertJsonPath('sessions.0.service_use_id', $use->id)
            ->assertJsonPath('sessions.0.service_name', $sale->name);
        $this->actingAs($salesManager)->postJson($acknowledge)->assertOk();
        $this->actingAs($salesManager)->getJson($pending)->assertOk()->assertJsonCount(0, 'sessions');
        $this->assertNotNull($use->fresh()->expiry_modal_acknowledged_at);
    }
}
