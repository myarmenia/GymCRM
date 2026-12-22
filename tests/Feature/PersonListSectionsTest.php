<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use App\Models\VisitorService;
use App\Models\VisitorServiceSale;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PersonListSectionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_list_shows_only_current_usable_services_from_the_users_gym(): void
    {
        $gym = Gym::query()->create(['name' => 'Main']);
        $otherGym = Gym::query()->create(['name' => 'Other']);
        $user = User::factory()->create(['gym_id' => $gym->id]);
        $user->assignRole(Role::query()->firstOrCreate([
            'name' => 'manager', 'guard_name' => 'web', 'g_name' => 'manager',
        ]));
        $person = Person::query()->create(['name' => 'Visitor', 'type' => 'visitor']);
        $person->gyms()->attach([$gym->id, $otherGym->id]);
        $today = Carbon::today('Asia/Yerevan');
        $yesterday = $today->copy()->subDay()->toDateString();
        $tomorrow = $today->copy()->addDay()->toDateString();
        $service = VisitorService::query()->create([
            'gym_id' => $gym->id, 'name' => 'Pool', 'price' => 100, 'active' => true,
        ]);
        $otherService = VisitorService::query()->create([
            'gym_id' => $otherGym->id, 'name' => 'Other gym pool', 'price' => 100, 'active' => true,
        ]);
        $makeSale = function (VisitorService $catalog, string $name, array $changes = []) use ($user, $person, $yesterday, $tomorrow): VisitorServiceSale {
            return VisitorServiceSale::query()->create([
                'visitor_service_id' => $catalog->id, 'gym_id' => $catalog->gym_id,
                'person_id' => $person->id, 'sold_by' => $user->id,
                'name' => $name, 'price' => 100, 'payment_method' => 'cash',
                'starts_on' => $yesterday, 'ends_on' => $tomorrow,
                'visits_limit' => 2, 'visits_used' => 0, 'status' => 'active',
                ...$changes,
            ]);
        };

        $available = $makeSale($service, 'Available');
        $makeSale($service, 'Expired', ['ends_on' => $yesterday]);
        $makeSale($service, 'Future', ['starts_on' => $tomorrow]);
        $makeSale($service, 'Cancelled', ['status' => 'cancelled']);
        $makeSale($service, 'Used up', ['visits_used' => 2]);
        $makeSale($otherService, 'Other gym');

        $this->actingAs($user)->get(route('person.list', ['locale' => 'en']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('People/List')
                ->has('people.data.0.active_visitor_services', 1)
                ->where('people.data.0.active_visitor_services.0.id', $available->id)
                ->where('people.data.0.active_visitor_services.0.name', 'Available')
                ->etc());
    }

    public function test_clients_and_newcomers_are_separate_paginated_gym_scoped_sections(): void
    {
        $gym = Gym::query()->create(['name' => 'Main']);
        $otherGym = Gym::query()->create(['name' => 'Other']);
        $user = User::factory()->create(['gym_id' => $gym->id]);
        $user->assignRole(Role::query()->firstOrCreate([
            'name' => 'manager', 'guard_name' => 'web', 'g_name' => 'manager',
        ]));

        foreach (range(1, 11) as $index) {
            $person = Person::query()->create([
                'name' => 'Visitor '.$index,
                'type' => $index === 11 ? 'guest' : 'visitor',
            ]);
            $person->gyms()->attach($gym->id);
        }
        foreach (range(1, 3) as $index) {
            $person = Person::query()->create(['name' => 'Newcomer '.$index, 'type' => 'newcomer']);
            $person->gyms()->attach($gym->id);
        }
        $outside = Person::query()->create(['name' => 'Outside', 'type' => 'newcomer']);
        $outside->gyms()->attach($otherGym->id);

        $this->actingAs($user)->get(route('person.list', ['locale' => 'en']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('People/List')
                ->where('section', 'clients')
                ->where('people.total', 11)
                ->where('people.per_page', 20)
                ->has('people.data', 11)
                ->etc());
        $this->get(route('person.list', ['locale' => 'en', 'section' => 'clients', 'per_page' => 10, 'page' => 2]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('people.data.0.type', 'visitor')
                ->has('people.data', 1)
                ->etc());
        $this->get(route('person.list', ['locale' => 'en', 'section' => 'newcomers', 'type' => 'guest']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('section', 'newcomers')
                ->where('people.total', 3)
                ->has('people.data', 3)
                ->where('people.data.0.type', 'newcomer')
                ->etc());
    }
}
