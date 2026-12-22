<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use App\Services\Access\GymPermissionContext;
use App\Services\OwnerSales\OwnerSaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class TurnstileChannelAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;
    private Gym $other;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->withoutVite();
        $this->mock(OwnerSaleService::class, fn ($mock) => $mock->shouldReceive('gymHasAccess')->andReturnTrue());
        $this->gym = Gym::query()->create(['name' => 'Manager gym']);
        $this->other = Gym::query()->create(['name' => 'Other gym']);
        $this->manager = $this->employee('manager', $this->gym);

        config()->set('permission.teams', true);
        app(PermissionRegistrar::class)->teams = true;
        app(GymPermissionContext::class)->reset();
        // Authorize the actual HTTP route without contacting a websocket server.
        config()->set('broadcasting.default', 'pusher');
        config()->set('broadcasting.connections.pusher', [
            'driver' => 'pusher', 'key' => 'test-key', 'secret' => 'test-secret',
            'app_id' => 'test-app', 'options' => ['cluster' => 'mt1'],
        ]);
        Broadcast::purge();
        require base_path('routes/channels.php');
    }

    protected function tearDown(): void
    {
        app(GymPermissionContext::class)->reset();
        config()->set('permission.teams', false);
        app(PermissionRegistrar::class)->teams = false;
        parent::tearDown();
    }

    public function test_manager_can_subscribe_to_own_gym_without_an_ambient_team_or_cached_roles(): void
    {
        // This is the state at the separate /broadcasting/auth request.
        $this->assertNull(getPermissionsTeamId());
        $this->assertFalse($this->manager->hasRole('manager'));
        $this->assertTrue($this->manager->relationLoaded('roles'));

        $this->actingAs($this->manager)->postJson('/broadcasting/auth', $this->channel($this->gym))
            ->assertOk()->assertJsonStructure(['auth']);
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_manager_cannot_subscribe_to_another_gym(): void
    {
        $this->actingAs($this->manager)->postJson('/broadcasting/auth', $this->channel($this->other))
            ->assertForbidden();
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_another_role_does_not_gain_turnstile_access(): void
    {
        $admin = $this->employee('admin', $this->gym);
        $this->actingAs($admin)->postJson('/broadcasting/auth', $this->channel($this->gym))
            ->assertForbidden();
    }

    public function test_mismatched_role_assignment_cannot_authorize_the_channel(): void
    {
        DB::table('model_has_roles')->where('model_id', $this->manager->id)->update(['team_id' => $this->other->id]);
        $this->actingAs($this->manager)->postJson('/broadcasting/auth', $this->channel($this->gym))
            ->assertForbidden();
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_stale_session_cannot_subscribe_after_employee_moves_to_another_gym(): void
    {
        DB::table('users')->where('id', $this->manager->id)->update(['gym_id' => $this->other->id]);
        $this->actingAs($this->manager)->postJson('/broadcasting/auth', $this->channel($this->gym))
            ->assertForbidden();
    }

    public function test_manager_of_a_deleted_gym_cannot_subscribe(): void
    {
        $this->gym->delete();
        $this->actingAs($this->manager)->postJson('/broadcasting/auth', $this->channel($this->gym))
            ->assertForbidden();
    }

    public function test_context_is_restored_after_channel_authorization(): void
    {
        $authorize = Broadcast::getChannels()['turnstile.{clientId}'];
        app(GymPermissionContext::class)->gym($this->other, function () use ($authorize): void {
            $this->manager->load('roles');
            $this->assertTrue($authorize($this->manager, (string) $this->gym->id));
            $this->assertSame($this->other->id, getPermissionsTeamId());
            $this->assertFalse($authorize($this->manager, (string) $this->other->id));
            $this->assertSame($this->other->id, getPermissionsTeamId());
        });
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_deactivated_manager_with_a_stale_session_cannot_subscribe(): void
    {
        DB::table('users')->where('id', $this->manager->id)->update(['active' => false]);
        $this->actingAs($this->manager)->postJson('/broadcasting/auth', $this->channel($this->gym))
            ->assertForbidden();
    }

    public function test_guest_cannot_subscribe_to_turnstile_events(): void
    {
        $this->postJson('/broadcasting/auth', $this->channel($this->gym))->assertForbidden();
    }

    public function test_legacy_manager_can_still_subscribe_to_own_gym(): void
    {
        config()->set('permission.teams', false);
        app(PermissionRegistrar::class)->teams = false;
        $legacy = $this->employee('manager', $this->gym, scoped: false);
        $this->actingAs($legacy)->postJson('/broadcasting/auth', $this->channel($this->gym))
            ->assertOk();
    }

    public function test_personal_notification_channel_still_authorizes_its_owner(): void
    {
        $this->actingAs($this->manager)->postJson('/broadcasting/auth', [
            'socket_id' => '123.456', 'channel_name' => 'private-App.Models.User.'.$this->manager->id,
        ])->assertOk();
    }

    private function employee(string $name, Gym $gym, bool $scoped = true): User
    {
        $user = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $role = DB::table('roles')->insertGetId([
            'name' => $name, 'guard_name' => 'web', 'g_name' => $name,
            'team_id' => $scoped ? $gym->id : null,
        ]);
        DB::table('model_has_roles')->insert([
            'role_id' => $role, 'model_id' => $user->id,
            'model_type' => $user->getMorphClass(), 'team_id' => $scoped ? $gym->id : null,
        ]);

        return $user;
    }

    private function channel(Gym $gym): array
    {
        return ['socket_id' => '123.456', 'channel_name' => 'private-turnstile.'.$gym->id];
    }
}
