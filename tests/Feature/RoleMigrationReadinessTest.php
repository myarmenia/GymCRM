<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\RoleMigrationReadinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use LogicException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class RoleMigrationReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_groups_legacy_roles_by_gym_uuid_and_preserves_founder_separately_from_owner(): void
    {
        $first = Gym::query()->create(['name' => 'First']);
        $second = Gym::query()->create(['name' => 'Second']);
        $user = $this->staff($first, ['admin', 'founder']);
        $this->staff($second, ['admin']);
        $this->staff($first, ['owner', 'admin']);
        $role = Role::query()->where('name', 'admin')->sole();
        $role->givePermissionTo([$this->permission('product-list'), $this->permission('partners.view')]);
        $user->givePermissionTo($this->permission('staff.view'));
        $report = $this->report();
        $this->assertSame('read_only', $report['mode']);
        $this->assertFalse($report['teams_enabled']);
        $this->assertSame(1, $report['owner_accounts']);
        $this->assertCount(3, $report['gym_role_candidates']);
        $admins = collect($report['gym_role_candidates'])->where('role_name', 'admin')->keyBy('gym_uuid');
        $this->assertSame(1, $admins[$first->uuid]['assigned_users']);
        $this->assertSame(1, $admins[$second->uuid]['assigned_users']);
        $this->assertSame($admins[$first->uuid]['legacy_role_id'], $admins[$second->uuid]['legacy_role_id']);
        $this->assertSame(['partners.view', 'product-list'], array_column($admins[$first->uuid]['existing_permissions'], 'name'));
        $this->assertSame('founder', collect($report['gym_role_candidates'])->firstWhere('role_name', 'founder')['role_name']);
        $this->assertSame(1, $report['direct_permission_assignments_to_review']);
        $this->assertSame([['name' => 'product-list', 'guard_name' => 'web']], $report['permission_names_requiring_mapping']);
    }

    public function test_deleted_and_inactive_users_are_inventoried_without_dropping_their_assignments(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $this->staff($gym, ['trainer']);
        $inactive = $this->staff($gym, ['trainer']);
        $inactive->update(['active' => false]);
        $deleted = $this->staff($gym, ['trainer']);
        $deleted->delete();
        $report = $this->report();
        $group = $report['gym_role_candidates'][0];
        $this->assertSame(3, $group['assigned_users']);
        $this->assertSame(1, $group['inactive_users']);
        $this->assertSame(1, $group['deleted_users']);
        $this->assertDatabaseCount('model_has_roles', 3);
    }

    public function test_unassigned_and_deleted_gym_users_are_reported_without_guessing_a_scope(): void
    {
        $unassigned = $this->staff(null, ['admin', 'trainer']);
        $unassigned->givePermissionTo($this->permission('partners.view'));
        $deletedGym = Gym::query()->create(['name' => 'Deleted']);
        $this->staff($deletedGym, ['founder']);
        $deletedGym->delete();
        $report = $this->report();
        $this->assertSame(1, $report['review']['users_without_gym']);
        $this->assertSame(0, $report['review']['users_with_missing_gym']);
        $this->assertSame(1, $report['review']['users_in_deleted_gyms']);
        $this->assertCount(1, $report['gym_role_candidates']);
        $this->assertTrue($report['gym_role_candidates'][0]['gym_deleted']);
    }

    public function test_other_models_guards_or_orphaned_pivots_require_review_instead_of_becoming_gym_roles(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff($gym, ['admin']);
        $apiRole = Role::query()->create(['name' => 'api_reader', 'guard_name' => 'api', 'g_name' => 'custom']);
        $otherRole = Role::query()->create(['name' => 'other_model_role', 'guard_name' => 'web', 'g_name' => 'custom']);
        DB::table('model_has_roles')->insert([
            ['role_id' => $apiRole->id, 'model_id' => $user->id, 'model_type' => $user->getMorphClass()],
            ['role_id' => $otherRole->id, 'model_id' => $user->id, 'model_type' => 'ExternalModel'],
            ['role_id' => $otherRole->id, 'model_id' => 99999, 'model_type' => $user->getMorphClass()],
        ]);
        $permission = $this->permission('partners.view');
        DB::table('model_has_permissions')->insert(['permission_id' => $permission->id, 'model_id' => $user->id, 'model_type' => 'ExternalModel']);
        $report = $this->report();
        $this->assertSame(1, $report['review']['non_web_role_assignments']);
        $this->assertSame(1, $report['review']['other_model_role_assignments']);
        $this->assertSame(1, $report['review']['other_model_direct_permissions']);
        $this->assertSame(1, $report['review']['missing_users']);
        $this->assertCount(1, $report['gym_role_candidates']);
        $this->assertSame([], $report['unused_global_roles']);
    }

    public function test_report_distinguishes_missing_scope_schema_from_populated_scope_without_mutating_either(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff($gym, ['admin']);
        DB::table('roles')->update(['team_id' => $gym->id]);
        $report = $this->report();
        $this->assertTrue($report['schema']['roles']['team_id_present']);
        $this->assertSame(1, $report['schema']['roles']['scoped_rows']);
        $this->assertSame(0, $report['schema']['model_has_roles']['scoped_rows']);
        // A report is also usable before applying the additive migration.
        DB::table('roles')->update(['team_id' => null]);
        (require database_path('migrations/2026_12_07_000002_prepare_scoped_role_uniqueness.php'))->down();
        (require database_path('migrations/2026_12_04_000001_prepare_gym_role_scope_columns.php'))->down();
        $before = $this->snapshot();
        $report = $this->report();
        $this->assertFalse($report['schema']['roles']['team_id_present']);
        $this->assertSame($before, $this->snapshot());
        $this->assertTrue($user->fresh()->hasRole('admin'));
    }

    public function test_unused_roles_are_reported_but_never_automatically_cloned(): void
    {
        $role = Role::query()->create(['name' => 'unused_custom', 'guard_name' => 'web', 'g_name' => 'custom']);
        $report = $this->report();
        $this->assertSame([['legacy_role_id' => $role->id, 'name' => 'unused_custom', 'guard_name' => 'web']], $report['unused_global_roles']);
        $this->assertSame([], $report['gym_role_candidates']);
        $this->assertDatabaseCount('roles', 1);
    }

    public function test_report_and_command_preserve_storage_access_and_queue_and_do_not_expose_profile_fields(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = $this->staff($gym, ['admin']);
        $user->givePermissionTo($this->permission('product-list'));
        $before = $this->snapshot();
        Bus::fake();
        config()->set('sync.enabled', true);
        $report = $this->report();
        $json = json_encode($report, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($user->email, $json);
        $this->assertStringNotContainsString($user->name, $json);
        $this->artisan('access:roles-report')->assertSuccessful();
        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(config('permission.teams'));
        $this->assertTrue($user->fresh()->hasPermissionTo('product-list'));
        Bus::assertNothingDispatched();
    }

    public function test_report_refuses_an_already_activated_team_configuration(): void
    {
        config()->set('permission.teams', true);
        $this->expectException(LogicException::class);
        $this->report();
    }

    private function report(): array
    {
        return app(RoleMigrationReadinessService::class)->report();
    }

    private function staff(?Gym $gym, array $roles): User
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

    private function snapshot(): array
    {
        $result = [];
        foreach (['users', 'gyms', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions', 'gym_modules', 'activity_logs'] as $table) {
            $result[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }

        return $result;
    }
}
