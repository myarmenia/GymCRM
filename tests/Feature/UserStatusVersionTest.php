<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserStatusVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_list_status_changes_advance_the_version_used_by_dashboard_sync(): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $actor = User::factory()->create(['active' => true, 'gym_id' => $gym->id]);
        $actor->assignRole(Role::query()->create([
            'name' => 'admin', 'guard_name' => 'web', 'g_name' => 'super_admin',
        ]));
        $target = User::factory()->create(['active' => true, 'gym_id' => $gym->id]);
        $this->actingAs($actor);

        $this->patchJson("/tables/users/{$target->id}/toggle-active")
            ->assertOk()
            ->assertJsonPath('active', false);
        $this->assertFalse($target->refresh()->active);
        $this->assertSame(2, $target->version);

        $this->patchJson("/tables/users/{$target->id}/toggle-active")
            ->assertOk()
            ->assertJsonPath('active', true);
        $this->assertTrue($target->refresh()->active);
        $this->assertSame(3, $target->version);
    }
}
