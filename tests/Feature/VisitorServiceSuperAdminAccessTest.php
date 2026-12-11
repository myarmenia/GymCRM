<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use App\Models\VisitorService;
use App\Models\VisitorServiceCategory;
use App\Models\VisitorServiceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class VisitorServiceSuperAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_and_sales_manager_can_edit_catalog_but_manager_cannot(): void
    {
        $gym = Gym::query()->create(['name' => 'Service gym']);
        $user = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $user->assignRole(Role::query()->firstOrCreate([
            'name' => 'super_admin', 'guard_name' => 'web', 'g_name' => 'super_admin',
        ]));
        $person = Person::query()->create([
            'name' => 'Ani', 'surname' => 'Test', 'email' => 'ani@example.test',
            'password' => bcrypt('password'), 'phone' => '+37499111222', 'type' => 'visitor',
        ]);
        $person->gyms()->attach($gym->id);
        $category = VisitorServiceCategory::query()->create([
            'gym_id' => $gym->id, 'name' => 'Wellness', 'active' => true,
        ]);
        $service = VisitorService::query()->create([
            'gym_id' => $gym->id, 'visitor_service_category_id' => $category->id,
            'name' => 'Massage', 'price' => 5000, 'visits_limit' => 1, 'active' => true,
        ]);
        $sale = VisitorServiceSale::query()->create([
            'visitor_service_id' => $service->id, 'gym_id' => $gym->id,
            'person_id' => $person->id, 'sold_by' => $user->id,
            'name' => 'Massage', 'price' => 5000, 'payment_method' => 'cash',
            'visits_limit' => 1, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31',
        ]);

        $this->actingAs($user);
        $this->get(route('visitor-services.categories.index', ['locale' => 'hy']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('VisitorServices/Categories/Index')->has('categories', 1));
        $this->get(route('visitor-services.index', ['locale' => 'hy']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('VisitorServices/Services/Index')->has('services', 1));
        $this->get(route('visitor-services.sales.index', ['locale' => 'hy']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('VisitorServices/Sales/Index')->has('sales.data', 1)->etc());

        $catalogPages = [
            route('visitor-services.categories.create', ['locale' => 'hy']),
            route('visitor-services.categories.edit', ['locale' => 'hy', 'category' => $category->id]),
            route('visitor-services.services.create', ['locale' => 'hy']),
            route('visitor-services.services.edit', ['locale' => 'hy', 'service' => $service->id]),
        ];
        $categoryStore = route('visitor-services.categories.store', ['locale' => 'hy']);
        $categoryUpdate = route('visitor-services.categories.update', ['locale' => 'hy', 'category' => $category->id]);
        $serviceStore = route('visitor-services.services.store', ['locale' => 'hy']);
        $serviceUpdate = route('visitor-services.services.update', ['locale' => 'hy', 'service' => $service->id]);
        $serviceData = [
            'visitor_service_category_id' => $category->id,
            'name' => 'New massage',
            'price' => 6000,
            'use_duration' => true,
            'duration_minutes' => 45,
            'use_visits' => true,
            'visits_limit' => 2,
            'active' => true,
        ];

        foreach ($catalogPages as $url) {
            $this->get($url)->assertOk();
        }
        $this->post($categoryStore, ['name' => 'New category', 'active' => true])->assertRedirect();
        $this->put($categoryUpdate, ['name' => 'Updated category', 'active' => true])->assertRedirect();
        $this->post($serviceStore, $serviceData)->assertRedirect();
        $this->put($serviceUpdate, [...$serviceData, 'name' => 'Updated massage'])->assertRedirect();
        $this->assertDatabaseHas('visitor_service_categories', ['gym_id' => $gym->id, 'name' => 'New category']);
        $this->assertDatabaseHas('visitor_service_categories', ['id' => $category->id, 'name' => 'Updated category']);
        $this->assertDatabaseHas('visitor_services', ['gym_id' => $gym->id, 'name' => 'New massage']);
        $this->assertDatabaseHas('visitor_services', ['id' => $service->id, 'name' => 'Updated massage']);

        $this->get(route('visitor-services.sales.create', ['locale' => 'hy', 'person' => $person->id]))->assertForbidden();
        $this->post(route('visitor-services.sales.person.store', ['locale' => 'hy', 'person' => $person->id]), [])->assertForbidden();
        $this->post(route('visitor-services.sales.store', ['locale' => 'hy']), [])->assertForbidden();
        $this->patch(route('visitor-services.sales.cancel', ['locale' => 'hy', 'sale' => $sale->id]))->assertForbidden();
        $this->assertSame('active', $sale->fresh()->status);

        $managerRole = Role::query()->firstOrCreate([
            'name' => 'manager', 'guard_name' => 'web', 'g_name' => 'manager',
        ]);
        $user->assignRole($managerRole);
        $this->get($catalogPages[0])->assertOk();
        $user->syncRoles([$managerRole]);

        foreach ($catalogPages as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->post($categoryStore, ['name' => 'Manager category', 'active' => true])->assertForbidden();
        $this->put($categoryUpdate, ['name' => 'Manager update', 'active' => true])->assertForbidden();
        $this->post($serviceStore, $serviceData)->assertForbidden();
        $this->put($serviceUpdate, $serviceData)->assertForbidden();

        $salesManagerRole = Role::query()->firstOrCreate([
            'name' => 'sales_manager', 'guard_name' => 'web', 'g_name' => 'sales_manager',
        ]);
        $user->syncRoles([$salesManagerRole]);
        foreach ($catalogPages as $url) {
            $this->get($url)->assertOk();
        }
        $this->post($categoryStore, ['name' => 'Sales category', 'active' => true])->assertRedirect();
        $this->put($categoryUpdate, ['name' => 'Sales update', 'active' => true])->assertRedirect();
        $this->post($serviceStore, [...$serviceData, 'name' => 'Sales service'])->assertRedirect();
        $this->put($serviceUpdate, [...$serviceData, 'name' => 'Sales update'])->assertRedirect();
        $this->assertDatabaseHas('visitor_service_categories', ['gym_id' => $gym->id, 'name' => 'Sales category']);
        $this->assertDatabaseHas('visitor_service_categories', ['id' => $category->id, 'name' => 'Sales update']);
        $this->assertDatabaseHas('visitor_services', ['gym_id' => $gym->id, 'name' => 'Sales service']);
        $this->assertDatabaseHas('visitor_services', ['id' => $service->id, 'name' => 'Sales update']);
    }
}
