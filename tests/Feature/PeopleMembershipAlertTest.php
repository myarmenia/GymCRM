<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\MembershipCategory;
use App\Models\MembershipPlan;
use App\Models\MembershipSale;
use App\Models\Person;
use App\Models\PersonMembership;
use App\Models\User;
use App\Repositories\People\PersonRepository;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PeopleMembershipAlertTest extends TestCase
{
    use RefreshDatabase;

    public function test_alerts_and_filters_cover_every_page_of_visitors(): void
    {
        $gym = Gym::query()->create(['name' => 'Alert gym']);
        $role = Role::query()->create(['name' => 'owner', 'guard_name' => 'web', 'g_name' => 'owner']);
        $user = User::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Alert',
            'surname' => 'Owner',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
        ]);
        $user->assignRole($role);

        $category = MembershipCategory::query()->create(['gym_id' => $gym->id, 'slug' => 'alerts']);
        $plan = MembershipPlan::query()->create([
            'membership_category_id' => $category->id,
            'gym_id' => $gym->id,
            'price' => 10000,
            'duration_type' => 'month',
            'duration_value' => 1,
        ]);
        $today = Carbon::today('Asia/Yerevan');
        $makePerson = function (string $name, ?Carbon $expiry, ?int $visitsLeft = 5) use ($gym, $plan, $user, $today): Person {
            $person = Person::query()->create([
                'name' => $name,
                'type' => 'visitor',
                'email' => Str::uuid().'@example.com',
                'password' => bcrypt('password'),
            ]);
            $person->gyms()->attach($gym->id);

            if ($expiry !== null) {
                $sale = MembershipSale::query()->create([
                    'user_id' => $user->id,
                    'person_id' => $person->id,
                    'gym_id' => $gym->id,
                    'membership_plan_id' => $plan->id,
                ]);
                PersonMembership::query()->create([
                    'membership_sale_id' => $sale->id,
                    'user_id' => $user->id,
                    'person_id' => $person->id,
                    'gym_id' => $gym->id,
                    'membership_plan_id' => $plan->id,
                    'status' => 'active',
                    'start_date' => $today->copy()->subDay()->toDateString(),
                    'end_date' => $expiry->toDateString(),
                    'valid_at' => $expiry->toDateString(),
                    'visits_left' => $visitsLeft,
                ]);
            }

            return $person;
        };

        $without = $makePerson('Without', null);
        $expired = $makePerson('Expired', $today->copy()->subDay());
        $nearDate = $makePerson('Near date', $today->copy()->addDays(2));
        $nearVisits = $makePerson('Near visits', $today->copy()->addDays(10), 2);
        $healthy = $makePerson('Healthy', $today->copy()->addDays(3), 3);

        $repository = new PersonRepository(new Person);
        $all = $repository->paginateForUser($user, 10)->getCollection()->keyBy('id');
        $this->assertSame('expired', $all[$without->id]->membership_alert);
        $this->assertSame('expired', $all[$expired->id]->membership_alert);
        $this->assertSame('expiring', $all[$nearDate->id]->membership_alert);
        $this->assertSame('expiring', $all[$nearVisits->id]->membership_alert);
        $this->assertNull($all[$healthy->id]->membership_alert);

        $expiredPage = $repository->paginateForUser($user, 2, ['membership_alert' => 'expired']);
        $this->assertSame(2, $expiredPage->total());
        $this->assertEqualsCanonicalizing([$without->id, $expired->id], $expiredPage->getCollection()->modelKeys());

        $expiringPage = $repository->paginateForUser($user, 1, ['membership_alert' => 'expiring']);
        $this->assertSame(2, $expiringPage->total());
        $this->assertSame('expiring', $expiringPage->items()[0]->membership_alert);

        $this->actingAs($user)->get(route('person.list', ['locale' => 'hy', 'membership_alert' => 'expiring']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('People/List')
                ->where('people.total', 2)
                ->etc());

        $otherGym = Gym::create(['name' => 'Other gym']);
        $manager = User::factory()->create(['gym_id' => $otherGym->id]);
        $manager->assignRole(Role::create(['name' => 'manager', 'guard_name' => 'web', 'g_name' => 'manager']));
        $nearDate->gyms()->attach($otherGym->id, ['type' => 'guest']);
        $healthy->gyms()->attach($otherGym->id, ['type' => 'newcomer']);

        $this->actingAs($manager)->get(route('person.list', ['locale' => 'hy', 'membership_alert' => 'expired']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('people.total', 1)
                ->where('people.data.0.id', $nearDate->id)
                ->where('people.data.0.type', 'guest')
                ->where('people.data.0.membership_alert', 'expired')
                ->has('people.data.0.memberships', 0)
                ->has('people.data.0.gyms', 1));
        $this->assertSame(0, $repository->paginateForUser($manager, 10, ['membership_alert' => 'expiring'])->total());
    }
}
