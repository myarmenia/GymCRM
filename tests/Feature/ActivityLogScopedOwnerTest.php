<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use App\Services\Audit\ActivityLogService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ActivityLogScopedOwnerTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('actors')]
    public function test_owner_audit_flag_uses_fresh_global_assignment_inside_another_gym_context(string $role, bool $active, bool $expected): void
    {
        $this->seed(RoleSeeder::class);
        $gym = Gym::query()->create(['name' => 'Reviewed gym']);
        $actor = User::factory()->create(['gym_id' => null, 'active' => $active]);
        $actor->assignRole($role);
        $this->actingAs($actor);
        config()->set('permission.teams', true);
        app(PermissionRegistrar::class)->teams = true;
        setPermissionsTeamId($gym->id);
        try {
            $log = app(ActivityLogService::class)->log('gym.test', 'Fixture audit', $gym, gymId: $gym->id);
            $this->assertSame($expected, $log->meta['actor_is_owner']);
            $this->assertSame($actor->id, $log->user_id);
            $this->assertSame($gym->id, getPermissionsTeamId());
        } finally {
            config()->set('permission.teams', false);
            app(PermissionRegistrar::class)->teams = false;
            setPermissionsTeamId(null);
        }
    }

    public static function actors(): array
    {
        return [['owner', true, true], ['owner', false, false], ['admin', true, false]];
    }
}
