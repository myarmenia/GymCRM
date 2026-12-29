<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymSetting;
use App\Models\MembershipCategory;
use App\Models\MembershipPlan;
use App\Models\PaymentMethod;
use App\Models\Person;
use App\Models\PersonMembership;
use App\Models\Role;
use App\Models\ScheduleName;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SingleVisitMembershipValidityTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_single_visit_plan_is_saved_for_zero_months_and_sold_for_one_calendar_day(): void
    {
        Bus::fake();
        $gym = Gym::query()->create(['name' => 'Central']);
        GymSetting::query()->create([
            'gym_id' => $gym->id,
            'membership_start_mode' => GymSetting::FIRST_ENTRY,
        ]);
        $admin = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $admin->assignRole(Role::query()->firstOrCreate([
            'name' => 'admin', 'guard_name' => 'web', 'g_name' => 'admin',
        ]));
        $seller = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $seller->assignRole(Role::query()->firstOrCreate([
            'name' => 'sales_manager', 'guard_name' => 'web', 'g_name' => 'sales_manager',
        ]));

        $category = MembershipCategory::query()->create(['gym_id' => $gym->id, 'slug' => 'visits']);
        $schedule = ScheduleName::query()->create(['gym_id' => $gym->id, 'name' => 'Regular', 'status' => true]);
        $planData = [
            'membership_category_id' => $category->id,
            'schedule_name_id' => $schedule->id,
            'price' => 100,
            'main_price' => 100,
            'price_type' => 'percent',
            'price_value' => 0,
            'duration_type' => 'visit',
            'duration_value' => 2,
            'visits_limit' => 1,
            'guest_limit' => 0,
            'freeze_limit' => 0,
            'freeze_days_limit' => 0,
            'active' => true,
            'translations' => ['en' => ['name' => 'Visits']],
            'allowed_seller_uuids' => [$seller->uuid],
        ];

        $locale = ['locale' => 'en'];
        $storePlan = route('membership_plan.store', $locale);
        $this->actingAs($admin)->post($storePlan, $planData)
            ->assertSessionHasNoErrors()->assertRedirect();
        $singleVisit = MembershipPlan::query()->sole();
        $this->assertSame(0, $singleVisit->duration_value);

        $singleVisit->update(['duration_value' => 2]);
        $this->put(route('membership_plan.update', [...$locale, 'id' => $singleVisit->id]), $planData)
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(0, $singleVisit->fresh()->duration_value);

        $this->postJson($storePlan, [...$planData, 'visits_limit' => 3, 'duration_value' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('duration_value');
        $this->post($storePlan, [...$planData, 'visits_limit' => 3])
            ->assertSessionHasNoErrors()->assertRedirect();
        $multipleVisits = MembershipPlan::query()->where('visits_limit', 3)->sole();
        $this->assertSame(2, $multipleVisits->duration_value);

        $person = Person::query()->create([
            'name' => 'Customer', 'email' => 'single-visit-validity@example.com',
            'phone' => '+37499123456', 'password' => 'password',
        ]);
        $person->gyms()->attach($gym->id);
        $payment = PaymentMethod::query()->create(['slug' => 'cash']);
        $saleRoute = [...$locale, 'person' => $person->id];
        $startDate = now()->addDays(2)->toDateString();
        $saleData = [
            'membership_plan_id' => $singleVisit->id,
            'sales_manager_id' => $seller->id,
            'start_date' => $startDate,
            'end_date' => now()->addDays(3)->toDateString(),
            'is_hdm' => true,
            'hdm_processed_externally' => true,
            'is_full_payment' => true,
            'amount' => 100,
            'payment_method_id' => $payment->id,
        ];

        $this->actingAs($seller)->get(route('membership_sale.create', $saleRoute))
            ->assertInertia(fn (Assert $page) => $page
                ->component('MembershipSales/Create')
                ->where('membershipPlans.0.duration_value', 2)
                ->where('membershipPlans.1.duration_value', 0));
        $storeSale = route('membership_sale.store', $saleRoute);
        $this->postJson($storeSale, $saleData)->assertCreated();
        $singleMembership = PersonMembership::query()->where('membership_plan_id', $singleVisit->id)->sole();
        $this->assertSame(GymSetting::SALE_DATE, $singleMembership->activation_start_mode);
        $this->assertSame($startDate, $singleMembership->start_date->toDateString());
        $this->assertSame($startDate, $singleMembership->end_date->toDateString());
        $this->assertSame($startDate, $singleMembership->valid_at->toDateString());

        $this->postJson($storeSale, [...$saleData, 'membership_plan_id' => $multipleVisits->id])->assertCreated();
        $multipleMembership = PersonMembership::query()->where('membership_plan_id', $multipleVisits->id)->sole();
        $this->assertSame(GymSetting::FIRST_ENTRY, $multipleMembership->activation_start_mode);
        $this->assertNull($multipleMembership->start_date);
        $this->assertNull($multipleMembership->end_date);

        $legacyPlan = $singleVisit->replicate(['id', 'uuid', 'version', 'created_at', 'updated_at']);
        $legacyPlan->duration_value = 2;
        $legacyPlan->save();
        $this->postJson($storeSale, [...$saleData, 'membership_plan_id' => $legacyPlan->id])->assertCreated();
        $this->assertTrue($legacyPlan->isLocked());

        $this->actingAs($admin)->put(
            route('membership_plan.update', [...$locale, 'id' => $legacyPlan->id]), $planData,
        )->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(2, $legacyPlan->fresh()->duration_value);
    }
}
