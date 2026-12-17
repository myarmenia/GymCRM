<?php

namespace Tests\Feature;

use App\Models\EntryCode;
use App\Models\Gym;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class EntryCodeListTest extends TestCase
{
    use RefreshDatabase;

    public function test_entry_codes_are_sorted_by_descending_token_before_pagination(): void
    {
        $gym = Gym::query()->create(['name' => 'Main gym']);
        $user = User::factory()->create(['gym_id' => $gym->id]);
        $user->assignRole(Role::query()->create([
            'name' => 'super_admin',
            'guard_name' => 'web',
            'g_name' => 'super_admin',
        ]));

        foreach (['9', '100', 'CARD-A', '006', '40', '3', '000099', '20', 'CARD-Z', '5', '100000000000000000000', '7'] as $token) {
            EntryCode::query()->create(['gym_id' => $gym->id, 'token' => $token, 'type' => 'rfId']);
        }

        $filters = ['locale' => 'hy', 'per_page' => 10];
        $this->actingAs($user)->get(route('entry-code.list', $filters))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('EntryCode/List')
                ->where('entryCodes.data', fn ($rows) => collect($rows)->pluck('token')->all() === [
                    '100000000000000000000', '100', '000099', '40', '20', '9', '7', '006', '5', '3',
                ]));

        $this->get(route('entry-code.list', $filters + ['page' => 2]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('entryCodes.data', fn ($rows) => collect($rows)->pluck('token')->all() === ['CARD-Z', 'CARD-A']));
    }
}

