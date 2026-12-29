<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymModule;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Support\Access\AccessCatalog;
use Database\Seeders\PermissionTableSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AccessServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_module_enablement_and_direct_permission_are_both_required(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff($gym);
        $service = app(AccessService::class);
        $this->assertFalse($service->allows($user, 'partners.view', $gym));
        $this->grant($user, 'partners.view');
        $this->assertFalse($service->allows($user, 'partners.view', $gym));
        $setting = $this->module($gym, 'partners', true);
        $this->assertTrue($service->allows($user, 'partners.view', $gym));
        $this->assertFalse($service->allows($user, 'partners.update', $gym));
        $setting->update(['enabled' => false]);
        $this->assertFalse($service->allows($user, 'partners.view', $gym));
        $setting->update(['enabled' => true]);
        $this->assertTrue($service->allows($user, 'partners.view', $gym));
        $this->assertTrue($user->fresh()->hasDirectPermission('partners.view', 'web'));
    }

    public function test_role_grants_are_supported_without_a_role_name_allowlist(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff($gym, ['custom_reception']);
        $role = Role::query()->where('name', 'custom_reception')->sole();
        $role->givePermissionTo($this->permission('partners.view'));
        $this->module($gym, 'partners', true);
        $service = app(AccessService::class);
        $this->assertTrue($service->allows($user, 'partners.view', $gym));
        $role->revokePermissionTo('partners.view');
        $this->assertFalse($service->allows($user, 'partners.view', $gym));
    }

    public static function gymRoles(): array
    {
        return array_map(fn ($role) => [$role], ['founder', 'super_admin', 'admin', 'manager', 'trainer', 'accountant']);
    }

    #[DataProvider('gymRoles')]
    public function test_gym_role_names_never_bypass_permissions_modules_or_gym_scope(string $role): void
    {
        $gym = Gym::query()->create(['name' => 'Own gym']);
        $other = Gym::query()->create(['name' => 'Other gym']);
        $user = $this->staff($gym, [$role]);
        $this->module($gym, 'partners', true);
        $this->module($other, 'partners', true);
        $service = app(AccessService::class);
        $this->assertFalse($service->allows($user, 'partners.view', $gym));
        $this->grant($user, 'partners.view');
        $this->assertTrue($service->allows($user, 'partners.view', $gym));
        $this->assertFalse($service->allows($user, 'partners.view', $other));
        GymModule::query()->where('gym_id', $gym->id)->update(['enabled' => false]);
        $this->assertFalse($service->allows($user, 'partners.view', $gym));
    }

    public function test_transitive_dependencies_must_be_enabled_and_do_not_grant_additional_permissions(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff($gym);
        $this->grant($user, 'reports.sales.view');
        $this->module($gym, 'sales_reports', true);
        $service = app(AccessService::class);
        $this->assertFalse($service->allows($user, 'reports.sales.view', $gym));
        $this->module($gym, 'memberships', true);
        $this->assertFalse($service->allows($user, 'reports.sales.view', $gym));
        $this->module($gym, 'members', true);
        $this->assertTrue($service->allows($user, 'reports.sales.view', $gym));
        $this->assertFalse($service->allows($user, 'memberships.view', $gym));
        $this->assertFalse($service->allows($user, 'reports.sales.export', $gym));
    }

    public function test_owner_has_platform_access_and_can_manage_unconfigured_or_disabled_gyms(): void
    {
        $owner = $this->staff(null, ['owner']);
        $gym = Gym::query()->create(['name' => 'Unconfigured gym']);
        $other = Gym::query()->create(['name' => 'Disabled gym']);
        $this->module($other, 'partners', false);
        $service = app(AccessService::class);
        $this->assertTrue($service->allows($owner, 'partners.view', $gym));
        $this->assertTrue($service->allows($owner, 'partners.update', $other));
        $this->assertTrue($service->allows($owner, 'platform.gyms.manage'));
        $this->assertTrue($service->allows($owner, 'platform.access.manage'));
        $this->assertFalse($service->allows($owner, 'partners.view'));
        $this->assertFalse($service->allows($owner, 'platform.access.manage', $gym));
        $this->assertFalse($service->allows($owner, 'unknown.permission', $gym));
        $this->assertDatabaseCount('permissions', 0);
        $this->assertDatabaseCount('gym_modules', 1);
    }

    public function test_even_an_explicit_platform_grant_does_not_turn_gym_staff_into_owner(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff($gym, ['founder', 'admin']);
        $this->grant($user, 'platform.access.manage');
        $service = app(AccessService::class);
        $this->assertFalse($service->allows($user, 'platform.access.manage'));
        $this->assertFalse($service->allows($user, 'platform.access.manage', $gym));
    }

    public function test_missing_permission_definitions_unknown_names_and_legacy_permissions_are_denied_without_writes(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff($gym);
        $this->module($gym, 'partners', true);
        $this->grant($user, 'invented.view');
        $this->grant($user, 'product-list');
        $service = app(AccessService::class);
        $before = $this->snapshot();
        $this->assertFalse($service->allows($user, 'partners.view', $gym));
        $this->assertFalse($service->allows($user, 'invented.view', $gym));
        $this->assertFalse($service->allows($user, 'product-list', $gym));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_guest_unsaved_user_unassigned_staff_and_missing_gym_context_are_denied(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff(null, ['admin']);
        $this->grant($user, 'partners.view');
        $this->module($gym, 'partners', true);
        $service = app(AccessService::class);
        $this->assertFalse($service->allows(null, 'partners.view', $gym));
        $this->assertFalse($service->allows(new User, 'partners.view', $gym));
        $this->assertFalse($service->allows($user, 'partners.view', $gym));
        // The model intentionally forbids reassignment; simulate a DB-side assignment.
        DB::table('users')->where('id', $user->id)->update(['gym_id' => $gym->id]);
        $this->assertFalse($service->allows($user, 'partners.view'));
        $this->assertTrue($service->allows($user, 'partners.view', $gym));
    }

    public function test_reused_actor_models_do_not_keep_revoked_permissions_old_gym_or_owner_role(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff($gym, ['owner']);
        $this->grant($user, 'partners.view');
        $this->module($gym, 'partners', true);
        $user->load(['roles', 'permissions']);
        $service = app(AccessService::class);
        $this->assertTrue($service->allows($user, 'partners.view', $gym));
        $fresh = $user->fresh();
        $fresh->removeRole('owner');
        $this->assertFalse($service->allows($user, 'platform.access.manage'));
        $fresh->revokePermissionTo('partners.view');
        $this->assertFalse($service->allows($user, 'partners.view', $gym));
        $this->grant($fresh, 'partners.view');
        DB::table('users')->where('id', $user->id)->update(['gym_id' => null]);
        $this->assertFalse($service->allows($user, 'partners.view', $gym));
    }

    public static function unavailableUsers(): array
    {
        return [['admin', 'inactive'], ['owner', 'inactive'], ['admin', 'deleted'], ['owner', 'deleted'], ['owner', 'removed']];
    }

    #[DataProvider('unavailableUsers')]
    public function test_inactive_deleted_or_removed_users_are_denied_even_with_a_stale_active_model(string $role, string $state): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff($gym, [$role]);
        $this->grant($user, 'partners.view');
        $this->module($gym, 'partners', true);
        $fresh = $user->fresh();
        match ($state) {
            'inactive' => $fresh->update(['active' => false]),
            'deleted' => $fresh->delete(),
            'removed' => $fresh->forceDelete(),
        };
        $service = app(AccessService::class);
        $this->assertFalse($service->allows($user, 'partners.view', $gym));
        $this->assertFalse($service->allows($user, 'platform.access.manage'));
    }

    public function test_unsaved_missing_or_deleted_gyms_are_denied_even_for_owner(): void
    {
        $owner = $this->staff(null, ['owner']);
        $gym = Gym::query()->create(['name' => 'Gym']);
        $service = app(AccessService::class);
        $this->assertFalse($service->allows($owner, 'partners.view', new Gym));
        $gym->fresh()->delete();
        $this->assertFalse($service->allows($owner, 'partners.view', $gym));
        $gym->fresh()->forceDelete();
        $this->assertFalse($service->allows($owner, 'partners.view', $gym));
    }

    public function test_foreign_database_models_cannot_reuse_local_user_or_gym_ids(): void
    {
        $gym = Gym::query()->create(['name' => 'Local gym']);
        $owner = $this->staff(null, ['owner']);
        config()->set('database.connections.access_other', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $foreignUser = clone $owner;
        $foreignUser->setConnection('access_other');
        $foreignGym = clone $gym;
        $foreignGym->setConnection('access_other');
        $service = app(AccessService::class);
        $this->assertFalse($service->allows($foreignUser, 'platform.access.manage'));
        $this->assertFalse($service->allows($foreignUser, 'partners.view', $gym));
        $this->assertFalse($service->allows($owner, 'partners.view', $foreignGym));
    }

    public function test_other_guard_owner_roles_or_permissions_do_not_grant_web_access(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff($gym);
        $this->module($gym, 'partners', true);
        $role = Role::query()->create(['name' => 'owner', 'guard_name' => 'api', 'g_name' => 'Owner']);
        $permission = Permission::create(['name' => 'partners.view', 'guard_name' => 'api']);
        DB::table('model_has_roles')->insert(['role_id' => $role->id, 'model_id' => $user->id, 'model_type' => $user->getMorphClass()]);
        DB::table('model_has_permissions')->insert(['permission_id' => $permission->id, 'model_id' => $user->id, 'model_type' => $user->getMorphClass()]);
        $service = app(AccessService::class);
        $this->assertFalse($service->allows($user, 'partners.view', $gym));
        $this->assertFalse($service->allows($user, 'platform.access.manage'));
    }

    public function test_authorize_returns_for_allowed_access_and_throws_403_for_denied_access(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff($gym);
        $this->grant($user, 'partners.view');
        $this->module($gym, 'partners', true);
        app(AccessService::class)->authorize($user, 'partners.view', $gym);
        $this->expectException(HttpException::class);
        try {
            app(AccessService::class)->authorize($user, 'partners.update', $gym);
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            throw $exception;
        }
    }

    public function test_future_catalog_modules_use_the_same_permission_and_dependency_checks(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff($gym);
        $this->grant($user, 'partners.reports.view');
        $this->module($gym, 'future_partner_reports', true);
        $finance = $this->module($gym, 'finance', false);
        $this->assertFalse(app(AccessService::class)->allows($user, 'partners.reports.view', $gym));

        $definitions = config('access.modules');
        $definitions['future_partner_reports'] = ['label' => 'Partner reports', 'assignment_scope' => 'gym',
            'requires' => ['partners'], 'permissions' => ['partners.reports.view']];
        $this->app->instance(AccessCatalog::class, new AccessCatalog($definitions));
        $service = app(AccessService::class);
        $this->assertFalse($service->allows($user, 'partners.reports.view', $gym));
        $this->module($gym, 'partners', true);
        $this->assertTrue($service->allows($user, 'partners.reports.view', $gym));
        $this->assertFalse($service->allows($user, 'partners.view', $gym));
        $this->assertFalse($finance->fresh()->enabled);
    }

    public function test_reading_new_access_does_not_change_live_routes_assignments_modules_or_sync(): void
    {
        $this->seed([RoleSeeder::class, PermissionTableSeeder::class]);
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff($gym, ['admin']);
        $this->grant($user, 'product-list');
        $this->actingAs($user)->get('/hy/user/list')->assertOk();
        $before = $this->snapshot();
        Bus::fake();
        config()->set('sync.enabled', true);
        $service = app(AccessService::class);
        foreach (app(AccessCatalog::class)->permissions() as $permission) {
            $this->assertFalse($service->allows($user, $permission, str_starts_with($permission, 'platform.') ? null : $gym));
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(config('permission.teams'));
        $this->assertTrue($user->fresh()->hasPermissionTo('product-list'));
        $this->actingAs($user)->get('/hy/user/list')->assertOk();
        Bus::assertNothingDispatched();
    }

    private function staff(?Gym $gym, array $roles = []): User
    {
        $user = User::factory()->create(['gym_id' => $gym?->id, 'active' => true]);
        foreach ($roles as $role) {
            $user->assignRole(Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web'], ['g_name' => $role]));
        }

        return $user;
    }

    private function permission(string $name): Permission
    {
        return Permission::findOrCreate($name, 'web');
    }

    private function grant(User $user, string $permission): void
    {
        $user->givePermissionTo($this->permission($permission));
    }

    private function module(Gym $gym, string $key, bool $enabled): GymModule
    {
        return GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => $key, 'enabled' => $enabled]);
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['users', 'gyms', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions', 'gym_modules', 'activity_logs'] as $table) {
            $snapshot[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }

        return $snapshot;
    }
}
