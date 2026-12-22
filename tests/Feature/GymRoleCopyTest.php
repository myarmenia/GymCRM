<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymRoleDraft;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\GymRoleCopyService;
use App\Services\Access\GymRoleDraftService;
use App\Services\Audit\ActivityLogService;
use App\Support\Access\GymRoleTemplate;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Mockery;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class GymRoleCopyTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->gym = Gym::query()->create(['name' => 'First']);
        foreach (app(GymRoleTemplate::class)->snapshot()['roles'] as $name => $definition) {
            Role::query()->create(['name' => $name, 'guard_name' => 'web', 'g_name' => $definition['g_name']]);
        }
        $owner = Role::query()->create(['name' => 'owner', 'guard_name' => 'web', 'g_name' => 'owner']);
        $this->owner = User::factory()->create(['active' => true, 'gym_id' => null]);
        $this->owner->assignRole($owner);
        app(GymRoleDraftService::class)->initialize($this->owner, $this->gym->id);
    }

    public function test_plan_and_command_are_read_only_and_use_the_saved_draft_instead_of_current_template(): void
    {
        $draft = GymRoleDraft::query()->sole();
        app(GymRoleDraftService::class)->updatePermissions($this->editor($this->gym), $this->gym->id, $draft->version, ['admin' => []]);
        $before = $this->state();
        config()->set('access_role_template.roles.admin.permissions', ['staff.view']);
        $plan = $this->copies()->plan($this->gym->uuid);
        $this->assertTrue($plan['schema_ready']);
        $this->assertSame(8, $plan['would_create_roles']);
        $this->assertSame([], collect($plan['roles'])->first(fn ($role) => $role['identity']['name'] === 'admin')['permissions']);
        $this->artisan('access:role-copy-plan', ['gym_uuid' => $this->gym->uuid])->assertSuccessful();
        $this->assertSame($before, $this->state());
    }

    public function test_plan_works_before_uniqueness_migration_and_reports_not_ready(): void
    {
        (require database_path('migrations/2026_12_07_000002_prepare_scoped_role_uniqueness.php'))->down();
        $plan = $this->copies()->plan($this->gym->uuid);
        $this->assertFalse($plan['schema_ready']);
        $this->assertSame(8, $plan['would_create_roles']);
    }

    public function test_initialization_creates_independent_gym_roles_and_grants_without_changing_employee_access(): void
    {
        $staff = User::factory()->create(['gym_id' => $this->gym->id]);
        $staff->assignRole('admin');
        $employeeState = $this->state(['users', 'model_has_roles', 'model_has_permissions', 'gym_modules', 'gym_role_drafts']);
        $globalState = $this->globalRoles();
        $plan = $this->copies()->plan($this->gym->uuid);
        $this->cutoverConditions();
        $result = $this->initialize($plan);
        $this->assertSame('created', $result['status']);
        $this->assertCount(8, $result['roles']);
        $this->assertDatabaseCount('roles', 17);
        $this->assertSame($globalState, $this->globalRoles());
        $this->assertSame($employeeState, $this->state(['users', 'model_has_roles', 'model_has_permissions', 'gym_modules', 'gym_role_drafts']));
        $this->assertDatabaseMissing('roles', ['name' => 'owner', 'team_id' => $this->gym->id]);
        foreach ($result['roles'] as $role) {
            $this->assertNotSame($role['legacy_role_id'], $role['role_id']);
            $this->assertDatabaseHas('roles', ['id' => $role['role_id'], 'team_id' => $this->gym->id, 'scope_key' => $this->gym->id]);
            $names = DB::table('role_has_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('rp.role_id', $role['role_id'])->orderBy('p.name')->pluck('p.name')->all();
            $this->assertSame($role['permissions'], $names);
        }
        $this->assertDatabaseHas('activity_logs', ['action' => 'gym.role_copies_initialized', 'gym_id' => $this->gym->id]);
        Bus::assertNothingDispatched();
    }

    public function test_each_gym_gets_its_saved_permissions_without_sharing_role_ids(): void
    {
        $second = Gym::query()->create(['name' => 'Second']);
        $draft = app(GymRoleDraftService::class)->initialize($this->owner, $second->id);
        app(GymRoleDraftService::class)->updatePermissions($this->editor($second), $second->id, $draft->version, ['admin' => []]);
        $firstPlan = $this->copies()->plan($this->gym->uuid);
        $secondPlan = $this->copies()->plan($second->uuid);
        $this->cutoverConditions();
        $this->initialize($firstPlan);
        $this->copies()->initialize($second->uuid, $secondPlan['draft']['uuid'], $secondPlan['draft']['version'], $secondPlan['fingerprint']);
        $this->assertDatabaseCount('roles', 25);
        $secondAdmin = DB::table('roles')->where('team_id', $second->id)->where('name', 'admin')->sole();
        $firstAdmin = DB::table('roles')->where('team_id', $this->gym->id)->where('name', 'admin')->sole();
        $this->assertNotSame($firstAdmin->id, $secondAdmin->id);
        $this->assertSame(0, DB::table('role_has_permissions')->where('role_id', $secondAdmin->id)->count());
        $this->assertSame(8, DB::table('role_has_permissions')->where('role_id', $firstAdmin->id)->count());
    }

    public function test_repeated_initialization_is_a_no_op_without_extra_audit_or_grants(): void
    {
        $plan = $this->copies()->plan($this->gym->uuid);
        $this->cutoverConditions();
        $this->initialize($plan);
        $before = $this->state();
        $this->assertSame('unchanged', $this->initialize($plan)['status']);
        $this->assertSame($before, $this->state());
    }

    public function test_normal_running_application_cannot_initialize_copies(): void
    {
        $plan = $this->copies()->plan($this->gym->uuid);
        $before = $this->state();
        $this->assertRefused(fn () => $this->initialize($plan), 'team mode and coordinated maintenance');
        $this->assertSame($before, $this->state());
    }

    public function test_team_mode_alone_cannot_initialize_while_application_is_running(): void
    {
        $plan = $this->copies()->plan($this->gym->uuid);
        config()->set('permission.teams', true);
        $this->assertRefused(fn () => $this->initialize($plan), 'coordinated maintenance');
        $this->assertDatabaseCount('roles', 9);
    }

    public function test_maintenance_without_team_mode_cannot_initialize(): void
    {
        $plan = $this->copies()->plan($this->gym->uuid);
        $this->mockMaintenance();
        $this->assertRefused(fn () => $this->initialize($plan), 'team mode');
        $this->assertDatabaseCount('roles', 9);
    }

    public function test_stale_draft_version_or_identity_cannot_create_copies(): void
    {
        $plan = $this->copies()->plan($this->gym->uuid);
        $draft = GymRoleDraft::query()->sole();
        app(GymRoleDraftService::class)->updatePermissions($this->editor($this->gym), $this->gym->id, $draft->version, ['admin' => []]);
        $before = $this->state();
        $this->cutoverConditions();
        $this->assertRefused(fn () => $this->initialize($plan), 'plan changed');
        $this->assertSame($before, $this->state());
        $fresh = $this->copies()->plan($this->gym->uuid);
        $this->assertRefused(fn () => $this->copies()->initialize($this->gym->uuid, '00000000-0000-4000-8000-000000000000',
            $fresh['draft']['version'], $fresh['fingerprint']), 'plan changed');
    }

    public function test_changed_legacy_grants_make_the_previously_reviewed_plan_stale(): void
    {
        $plan = $this->copies()->plan($this->gym->uuid);
        $permission = Permission::query()->create(['name' => 'partners.view', 'guard_name' => 'web']);
        Role::query()->where('name', 'admin')->sole()->givePermissionTo($permission);
        $before = $this->state();
        $this->cutoverConditions();
        $this->assertRefused(fn () => $this->initialize($plan), 'plan changed');
        $this->assertSame($before, $this->state());
    }

    public function test_a_plan_for_one_gym_cannot_initialize_another_gym(): void
    {
        $second = Gym::query()->create(['name' => 'Second']);
        app(GymRoleDraftService::class)->initialize($this->owner, $second->id);
        $plan = $this->copies()->plan($this->gym->uuid);
        $this->cutoverConditions();
        $this->assertRefused(fn () => $this->copies()->initialize($second->uuid, $plan['draft']['uuid'], $plan['draft']['version'], $plan['fingerprint']), 'plan changed');
        $this->assertDatabaseCount('roles', 9);
    }

    public function test_json_object_order_does_not_change_the_reviewed_plan_fingerprint(): void
    {
        $plan = $this->copies()->plan($this->gym->uuid);
        $draft = GymRoleDraft::query()->sole();
        DB::table('gym_role_drafts')->update(['roles' => json_encode(array_reverse($draft->roles, true), JSON_THROW_ON_ERROR)]);
        $this->assertSame($plan['fingerprint'], $this->copies()->plan($this->gym->uuid)['fingerprint']);
    }

    public function test_known_existing_grants_outside_staff_are_preserved_and_reviewed_staff_grants_are_replaced(): void
    {
        $permission = Permission::query()->create(['name' => 'partners.view', 'guard_name' => 'web']);
        $staff = Permission::query()->create(['name' => 'staff.view', 'guard_name' => 'web']);
        Role::query()->where('name', 'trainer')->sole()->givePermissionTo([$permission, $staff]);
        $plan = $this->copies()->plan($this->gym->uuid);
        $trainer = collect($plan['roles'])->first(fn ($role) => $role['identity']['name'] === 'trainer');
        $this->assertSame(['partners.view'], $trainer['permissions']);
        $this->cutoverConditions();
        $this->initialize($plan);
        $this->assertDatabaseHas('role_has_permissions', ['role_id' => $trainer['legacy_role_id'], 'permission_id' => $staff->id]);
    }

    public function test_unknown_legacy_grant_requires_a_decision_instead_of_being_dropped(): void
    {
        $permission = Permission::query()->create(['name' => 'product-list', 'guard_name' => 'web']);
        Role::query()->where('name', 'admin')->sole()->givePermissionTo($permission);
        $this->assertRefused(fn () => $this->copies()->plan($this->gym->uuid), 'explicit migration decision');
        $this->assertDatabaseCount('roles', 9);
    }

    public function test_platform_permission_is_never_copied_to_a_gym_role(): void
    {
        $permission = Permission::query()->create(['name' => 'platform.access.manage', 'guard_name' => 'web']);
        Role::query()->where('name', 'admin')->sole()->givePermissionTo($permission);
        $this->assertRefused(fn () => $this->copies()->plan($this->gym->uuid), 'explicit migration decision');
    }

    public function test_other_guard_legacy_grant_requires_an_explicit_decision(): void
    {
        $permission = Permission::query()->create(['name' => 'partners.view', 'guard_name' => 'api']);
        $role = Role::query()->where('name', 'admin')->sole();
        DB::table('role_has_permissions')->insert(['role_id' => $role->id, 'permission_id' => $permission->id]);
        $this->assertRefused(fn () => $this->copies()->plan($this->gym->uuid), 'explicit migration decision');
    }

    public function test_missing_or_corrupt_draft_is_not_replaced_with_a_template(): void
    {
        GymRoleDraft::query()->delete();
        $this->assertRefused(fn () => $this->copies()->plan($this->gym->uuid), 'Save and synchronize');
        $this->assertDatabaseCount('roles', 9);
    }

    public function test_corrupt_saved_draft_cannot_supply_live_grants(): void
    {
        DB::table('gym_role_drafts')->update(['roles' => '{}']);
        $this->expectException(InvalidArgumentException::class);
        $this->copies()->plan($this->gym->uuid);
    }

    public function test_reviewed_fingerprint_is_required_even_with_current_draft_identity(): void
    {
        $plan = $this->copies()->plan($this->gym->uuid);
        $this->cutoverConditions();
        $this->assertRefused(fn () => $this->copies()->initialize($this->gym->uuid, $plan['draft']['uuid'], $plan['draft']['version'], str_repeat('0', 64)), 'plan changed');
        $this->assertDatabaseCount('roles', 9);
        $this->assertDatabaseCount('permissions', 0);
    }

    public function test_changed_legacy_delegation_requires_review_instead_of_copying_it(): void
    {
        DB::table('roles')->where('name', 'admin')->update(['g_name' => 'owner']);
        $this->assertRefused(fn () => $this->copies()->plan($this->gym->uuid), 'identity/delegation');
    }

    public function test_missing_legacy_role_is_not_created_implicitly(): void
    {
        DB::table('roles')->where('name', 'trainer')->delete();
        $this->assertRefused(fn () => $this->copies()->plan($this->gym->uuid), 'identity/delegation');
        $this->assertDatabaseCount('roles', 8);
    }

    public function test_case_variant_permission_is_not_used_for_a_reviewed_grant(): void
    {
        DB::table('permissions')->insert(['name' => 'Staff.view', 'guard_name' => 'web']);
        $this->assertRefused(fn () => $this->copies()->plan($this->gym->uuid), 'permission spelling/guard');
    }

    public function test_existing_scoped_owner_requires_review(): void
    {
        DB::table('roles')->insert(['name' => 'owner', 'guard_name' => 'web', 'g_name' => 'owner', 'team_id' => $this->gym->id]);
        $this->assertRefused(fn () => $this->copies()->plan($this->gym->uuid), 'Scoped owner roles');
    }

    public function test_custom_scoped_roles_are_not_discarded_to_make_room_for_a_template(): void
    {
        DB::table('roles')->insert(['name' => 'custom', 'guard_name' => 'web', 'g_name' => 'super_admin', 'team_id' => $this->gym->id]);
        $this->assertRefused(fn () => $this->copies()->plan($this->gym->uuid), 'Unexpected scoped roles');
    }

    public function test_partial_copy_is_not_silently_completed(): void
    {
        DB::table('roles')->insert(['name' => 'admin', 'guard_name' => 'web', 'g_name' => 'super_admin', 'team_id' => $this->gym->id]);
        $this->assertRefused(fn () => $this->copies()->plan($this->gym->uuid), 'Partial gym role copies');
    }

    public function test_manual_changes_to_existing_copies_are_never_overwritten_by_initialization(): void
    {
        $plan = $this->copies()->plan($this->gym->uuid);
        $this->cutoverConditions();
        $this->initialize($plan);
        $admin = DB::table('roles')->where('team_id', $this->gym->id)->where('name', 'admin')->sole();
        DB::table('role_has_permissions')->where('role_id', $admin->id)->delete();
        $before = $this->state();
        $this->assertRefused(fn () => $this->initialize($plan), 'cannot overwrite manual settings');
        $this->assertSame($before, $this->state());
    }

    public function test_audit_failure_rolls_back_all_new_roles_and_permission_definitions(): void
    {
        $plan = $this->copies()->plan($this->gym->uuid);
        $audit = Mockery::mock(ActivityLogService::class);
        $audit->shouldReceive('log')->once()->andThrow(new RuntimeException('Audit unavailable'));
        $this->app->instance(ActivityLogService::class, $audit);
        $before = $this->state();
        $this->cutoverConditions();
        $this->assertRefused(fn () => $this->initialize($plan), 'Audit unavailable');
        $this->assertSame($before, $this->state());
    }

    public function test_missing_uniqueness_preparation_blocks_writes(): void
    {
        (require database_path('migrations/2026_12_07_000002_prepare_scoped_role_uniqueness.php'))->down();
        $plan = $this->copies()->plan($this->gym->uuid);
        $this->cutoverConditions();
        $this->assertRefused(fn () => $this->initialize($plan), 'uniqueness must be prepared');
        $this->assertDatabaseCount('roles', 9);
    }

    public function test_deleted_or_missing_gym_is_not_created_implicitly(): void
    {
        $this->gym->delete();
        $this->assertRefused(fn () => $this->copies()->plan($this->gym->uuid), 'non-deleted gym');
        $this->assertRefused(fn () => $this->copies()->plan('00000000-0000-4000-8000-000000000000'), 'non-deleted gym');
    }

    private function editor(Gym $gym): User
    {
        $admin = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    private function copies(): GymRoleCopyService
    {
        return app(GymRoleCopyService::class);
    }

    private function initialize(array $plan): array
    {
        return $this->copies()->initialize($this->gym->uuid, $plan['draft']['uuid'], $plan['draft']['version'], $plan['fingerprint']);
    }

    private function mockMaintenance(): void
    {
        $maintenance = Mockery::mock(MaintenanceMode::class);
        $maintenance->shouldReceive('active')->andReturn(true);
        $this->app->instance(MaintenanceMode::class, $maintenance);
    }

    private function cutoverConditions(): void
    {
        config()->set('permission.teams', true);
        $this->mockMaintenance();
    }

    private function globalRoles(): array
    {
        return DB::table('roles')->whereNull('team_id')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    private function state(?array $tables = null): string
    {
        $state = [];
        foreach ($tables ?? ['users', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions',
            'role_has_permissions', 'gym_modules', 'gym_role_drafts', 'activity_logs'] as $table) {
            $state[$table] = DB::table($table)->get()->toArray();
        }

        return json_encode($state, JSON_THROW_ON_ERROR);
    }

    private function assertRefused(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('Expected explicit refusal without mutation.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString($message, $error->getMessage());
        }
    }
}
