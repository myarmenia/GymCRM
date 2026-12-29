<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\MembershipCategory;
use App\Models\MembershipPlan;
use App\Models\PaymentMethod;
use App\Models\Person;
use App\Models\Role;
use App\Models\ScheduleName;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MembershipPlanSellerAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_seller_assignments_control_the_sale_page_and_submission_even_after_the_plan_is_used(): void
    {
        Bus::fake();
        $gym = Gym::query()->create(['name' => 'Central']);
        $otherGym = Gym::query()->create(['name' => 'North']);
        $admin = $this->employee($gym, 'Admin', 'admin');
        $manager = $this->employee($gym, 'Manager', 'manager');
        $seller = $this->employee($gym, 'Seller', 'sales_manager');
        $otherSeller = $this->employee($gym, 'Unassigned', 'sales_manager');
        $outsider = $this->employee($otherGym, 'Other gym', 'sales_manager');
        $trainer = $this->employee($gym, 'Trainer', 'trainer');

        $category = MembershipCategory::query()->create([
            'gym_id' => $gym->id, 'active' => true, 'slug' => 'monthly',
        ]);
        $schedule = ScheduleName::query()->create([
            'gym_id' => $gym->id, 'name' => 'Morning', 'status' => true,
        ]);

        $planData = [
            'membership_category_id' => $category->id,
            'schedule_name_id' => $schedule->id,
            'price' => 100,
            'main_price' => 100,
            'price_type' => 'percent',
            'price_value' => 0,
            'duration_type' => 'month',
            'duration_value' => 1,
            'guest_limit' => 0,
            'freeze_limit' => 0,
            'freeze_days_limit' => 0,
            'active' => true,
            'translations' => ['en' => ['name' => 'Monthly']],
        ];

        $locale = ['locale' => 'en'];
        $this->actingAs($admin)->get(route('membership_plan.create', $locale))
            ->assertInertia(fn (Assert $page) => $page
                ->component('MembershipPlans/Create')
                ->has('sellerOptions', 3)
                ->where('sellerOptions.0.uuid', $manager->uuid)
                ->where('sellerOptions.0.roles', ['manager'])
                ->where('sellerOptions.1.uuid', $seller->uuid)
                ->where('sellerOptions.1.roles', ['sales_manager'])
                ->where('sellerOptions.2.uuid', $otherSeller->uuid));

        $storePlan = route('membership_plan.store', $locale);
        foreach ([$outsider, $trainer] as $invalidSeller) {
            $this->postJson($storePlan, [...$planData, 'allowed_seller_uuids' => [$invalidSeller->uuid]])
                ->assertUnprocessable()->assertJsonValidationErrors('allowed_seller_uuids');
        }

        $this->post($storePlan, [...$planData, 'allowed_seller_uuids' => [$seller->uuid, $manager->uuid]])
            ->assertSessionHasNoErrors()->assertRedirect(route('membership_plan.list', $locale));
        $plan = MembershipPlan::query()->sole();
        $planRoute = [...$locale, 'id' => $plan->id];
        $this->get(route('membership_plan.edit', $planRoute))
            ->assertInertia(fn (Assert $page) => $page
                ->component('MembershipPlans/Edit')
                ->has('sellerOptions', 3)
                ->has('membershipPlan.allowed_seller_uuids', 2));

        $person = Person::query()->create([
            'name' => 'Customer', 'email' => 'seller-test@example.com', 'password' => 'password',
            'phone' => '+37499123456',
        ]);
        $person->gyms()->attach($gym->id);
        $payment = PaymentMethod::query()->create(['slug' => 'cash']);
        $saleRoute = [...$locale, 'person' => $person->id];
        $createSale = route('membership_sale.create', $saleRoute);
        $storeSale = route('membership_sale.store', $saleRoute);
        $saleData = [
            'membership_plan_id' => $plan->id,
            'start_date' => now()->toDateString(),
            'is_hdm' => true,
            'hdm_processed_externally' => true,
            'is_full_payment' => true,
            'amount' => 100,
            'payment_method_id' => $payment->id,
        ];

        $this->actingAs($trainer)->postJson($storeSale, [...$saleData, 'sales_manager_id' => $seller->id])
            ->assertUnprocessable()->assertJsonValidationErrors('membership_plan_id');

        $this->actingAs($otherSeller)->get($createSale)
            ->assertInertia(fn (Assert $page) => $page->has('membershipPlans', 0));
        $this->postJson($storeSale, [...$saleData, 'sales_manager_id' => $seller->id])
            ->assertUnprocessable()->assertJsonValidationErrors('membership_plan_id');
        $this->putJson(route('membership_plan.update', $planRoute), [
            ...$planData, 'allowed_seller_uuids' => [$otherSeller->uuid],
        ])->assertForbidden();
        $this->assertDatabaseCount('membership_sales', 0);

        foreach ([$seller, $manager] as $allowed) {
            $this->actingAs($allowed)->get($createSale)
                ->assertInertia(fn (Assert $page) => $page
                    ->has('membershipPlans', 1)
                    ->where('membershipPlans.0.id', $plan->id));
        }
        $this->postJson($storeSale, $saleData)->assertCreated();
        $this->assertTrue($plan->isLocked());

        $this->actingAs($admin)->put(route('membership_plan.update', $planRoute), [
            ...$planData, 'allowed_seller_uuids' => [],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame([], $plan->fresh()->allowed_seller_uuids);
        $this->assertSame($plan->version + 1, $plan->fresh()->version);

        $this->actingAs($manager)->get($createSale)
            ->assertInertia(fn (Assert $page) => $page->has('membershipPlans', 0));
        $this->postJson($storeSale, $saleData)
            ->assertUnprocessable()->assertJsonValidationErrors('membership_plan_id');
        $this->assertDatabaseCount('membership_sales', 1);
    }

    private function employee(Gym $gym, string $name, string $role): User
    {
        $user = User::factory()->create(['name' => $name, 'gym_id' => $gym->id, 'active' => true]);
        $user->assignRole(Role::query()->firstOrCreate([
            'name' => $role, 'guard_name' => 'web', 'g_name' => $role,
        ]));

        return $user;
    }
}
