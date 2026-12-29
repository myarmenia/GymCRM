<?php

namespace Tests\Feature;

use App\Models\AttendanceSheet;
use App\Models\Gym;
use App\Models\MembershipCategory;
use App\Models\MembershipPlan;
use App\Models\MembershipSale;
use App\Models\Person;
use App\Models\PersonMembership;
use App\Models\PersonMembershipFreeze;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TrainerTodayCustomersTest extends TestCase
{
    use RefreshDatabase;

    public function test_today_view_separates_eligible_customers_from_those_who_entered_with_their_trainer_membership(): void
    {
        $today = today();
        $gym = Gym::query()->create(['name' => 'Gym']);
        Role::query()->create(['name' => 'trainer', 'guard_name' => 'web', 'g_name' => 'trainer']);
        $trainer = User::query()->create([
            'gym_id' => $gym->id, 'name' => 'First', 'surname' => 'Trainer',
            'email' => 'first-trainer@example.com', 'password' => 'password',
        ]);
        $trainer->assignRole('trainer');
        $otherTrainer = User::query()->create([
            'gym_id' => $gym->id, 'name' => 'Second', 'surname' => 'Trainer',
            'email' => 'second-trainer@example.com', 'password' => 'password',
        ]);
        $otherTrainer->assignRole('trainer');
        $category = MembershipCategory::query()->create([
            'gym_id' => $gym->id, 'slug' => 'trainer-today',
        ]);
        $plan = MembershipPlan::query()->create([
            'gym_id' => $gym->id, 'membership_category_id' => $category->id,
            'price' => 10000, 'duration_type' => 'month', 'duration_value' => 1,
        ]);

        $addMembership = function (string $name, array $changes = []) use ($gym, $plan, $trainer, $today): PersonMembership {
            $person = Person::query()->create([
                'name' => $name, 'email' => strtolower($name).'@example.com',
                'password' => 'password',
                'phone' => '+37499'.str_pad((string) (Person::query()->count() + 1), 6, '0', STR_PAD_LEFT),
            ]);
            $person->gyms()->attach($gym->id);
            $sale = MembershipSale::query()->create([
                'user_id' => $trainer->id, 'person_id' => $person->id,
                'gym_id' => $gym->id, 'membership_plan_id' => $plan->id,
            ]);

            return PersonMembership::query()->create([
                'membership_sale_id' => $sale->id, 'user_id' => $trainer->id,
                'person_id' => $person->id, 'gym_id' => $gym->id,
                'membership_plan_id' => $plan->id, 'trainer_id' => $trainer->id,
                'status' => 'active', 'start_date' => $today->copy()->subDay()->toDateString(),
                'end_date' => $today->copy()->addDay()->toDateString(),
                'valid_at' => $today->copy()->addDay()->toDateString(),
                ...$changes,
            ]);
        };

        $eligible = $addMembership('Alice');
        $otherGym = Gym::create(['name' => 'Other gym']);
        $eligible->person->gyms()->attach($otherGym->id, ['is_blocked' => true]);
        $addMembership('Blocked')->person->gymLink($gym->id)->update(['is_blocked' => true]);
        $addMembership('Detached')->person->gymLink($gym->id)->delete();
        $addMembership('OtherGym', ['gym_id' => $otherGym->id]);
        $otherTrainersCustomer = $addMembership('OtherTrainer', ['trainer_id' => $otherTrainer->id]);
        $waiting = $addMembership('Waiting', ['status' => 'waiting']);
        $waitingFirstEntry = $addMembership('WaitingFirstEntry', [
            'status' => 'waiting',
            'activation_start_mode' => 'first_entry',
            'start_date' => null,
            'end_date' => null,
            'valid_at' => null,
        ]);
        $addMembership('Frozen', ['status' => 'frozen']);
        $addMembership('Future', ['start_date' => $today->copy()->addDay()->toDateString()]);
        $addMembership('FutureWaiting', [
            'status' => 'waiting',
            'start_date' => $today->copy()->addDay()->toDateString(),
        ]);
        $addMembership('Expired', ['valid_at' => $today->copy()->subDay()->toDateString()]);
        $usedUp = $addMembership('NoVisits', ['visits_left' => 0]);
        $paused = $addMembership('Paused');
        PersonMembershipFreeze::query()->create([
            'person_membership_id' => $paused->id,
            'start_date' => $today->toDateString(),
            'end_date' => $today->toDateString(),
        ]);

        $recordEntry = static function (PersonMembership $membership, string $date, string $direction = 'entry'): void {
            AttendanceSheet::query()->create([
                'relation_type' => Person::class,
                'relation_id' => $membership->person_id,
                'gym_id' => $membership->gym_id,
                'entry_code' => 'TEST',
                'date' => $date,
                'direction' => $direction,
                'type' => 'manual',
            ])->personMemberships()->attach($membership->id);
        };
        $recordEntry($eligible, $today->copy()->subDay()->setTime(10, 0)->toDateTimeString());
        $recordEntry($eligible, $today->copy()->setTime(11, 0)->toDateTimeString(), 'exit');

        $otherMembershipForAlice = PersonMembership::query()->create([
            'membership_sale_id' => $eligible->membership_sale_id,
            'user_id' => $trainer->id,
            'person_id' => $eligible->person_id,
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'trainer_id' => $otherTrainer->id,
            'status' => 'active',
            'start_date' => $today->copy()->subDay()->toDateString(),
            'end_date' => $today->copy()->addDay()->toDateString(),
            'valid_at' => $today->copy()->addDay()->toDateString(),
        ]);
        $recordEntry($otherMembershipForAlice, $today->copy()->setTime(12, 0)->toDateTimeString());
        $recordEntry($usedUp, $today->copy()->setTime(9, 0)->toDateTimeString());
        $visited = $addMembership('Visited');
        $recordEntry($visited, $today->copy()->setTime(10, 0)->toDateTimeString());
        $recordEntry($visited, $today->copy()->setTime(13, 0)->toDateTimeString());

        $this->actingAs($trainer)
            ->get(route('trainer.today-visits', ['locale' => 'hy']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Trainer/TodayVisits')
                ->where('activeView', 'can')
                ->has('canVisit.data', 3)
                ->where('canVisit.data.0.id', $eligible->person_id)
                ->has('canVisit.data.0.memberships', 1)
                ->where('canVisit.data.0.memberships.0.id', $eligible->id)
                ->where('canVisit.data.1.id', $waiting->person_id)
                ->where('canVisit.data.1.memberships.0.id', $waiting->id)
                ->where('canVisit.data.2.id', $waitingFirstEntry->person_id)
                ->where('canVisit.data.2.memberships.0.id', $waitingFirstEntry->id)
                ->has('alreadyVisited.data', 2)
                ->where('alreadyVisited.data.0.id', $usedUp->person_id)
                ->where('alreadyVisited.data.0.memberships.0.first_entry_at', $today->copy()->setTime(9, 0)->toDateTimeString())
                ->where('alreadyVisited.data.1.id', $visited->person_id)
                ->where('alreadyVisited.data.1.memberships.0.first_entry_at', $today->copy()->setTime(10, 0)->toDateTimeString())
                ->etc());

        $this->actingAs($trainer)
            ->get(route('trainer.today-visits', ['locale' => 'hy', 'view' => 'visited']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Trainer/TodayVisits')
                ->where('activeView', 'visited')
                ->has('alreadyVisited.data', 2)
                ->etc());

        $this->actingAs($otherTrainer)
            ->get(route('trainer.today-visits', ['locale' => 'hy']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Trainer/TodayVisits')
                ->has('canVisit.data', 1)
                ->where('canVisit.data.0.id', $otherTrainersCustomer->person_id)
                ->has('alreadyVisited.data', 1)
                ->where('alreadyVisited.data.0.id', $eligible->person_id)
                ->where('alreadyVisited.data.0.memberships.0.first_entry_at', $today->copy()->setTime(12, 0)->toDateTimeString())
                ->etc());

        $nonTrainer = User::query()->create([
            'gym_id' => $gym->id, 'name' => 'Office', 'surname' => 'User',
            'email' => 'office-user@example.com', 'password' => 'password',
        ]);
        $this->actingAs($nonTrainer)
            ->get(route('trainer.today-visits', ['locale' => 'hy']))
            ->assertForbidden();
    }
}
