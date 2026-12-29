<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymRoleDraft;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\GymAssignmentPlanService;
use App\Services\Access\GymRoleCopyService;
use App\Services\Access\GymRoleDraftService;
use App\Support\Access\GymRoleTemplate;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class GymAssignmentPlanTest extends TestCase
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
        $role = Role::query()->create(['name' => 'owner', 'guard_name' => 'web', 'g_name' => 'owner']);
        $this->owner = User::factory()->create(['active' => true, 'gym_id' => null]);
        $this->owner->assignRole($role);
        app(GymRoleDraftService::class)->initialize($this->owner, $this->gym->id);
    }

    public function test_plan_and_command_leave_storage_configuration_and_queue_unchanged(): void
    {
        $staff = $this->staff('admin');
        $before = $this->state();
        $plan = $this->plan();
        $this->assertFalse($plan['mapping_ready']);
        $this->assertFalse($plan['cutover_ready']);
        $this->assertFalse($plan['employee_assignments_changed']);
        $this->assertSame(1, $plan['summary']['would_move_role_assignments']);
        $this->assertNull($this->entry($plan, $staff)['roles'][0]['target_role_id']);
        $this->artisan('access:assignment-plan', ['gym_uuid' => $this->gym->uuid])->assertFailed();
        $this->assertSame($before, $this->state());
        $this->assertFalse(config('permission.teams'));
        Bus::assertNothingDispatched();
    }

    public function test_all_reviewed_roles_map_to_their_own_gym_copies_while_owner_remains_global(): void
    {
        $staff = $this->staff();
        foreach (array_keys(app(GymRoleTemplate::class)->snapshot()['roles']) as $name) {
            $this->assign($staff, $this->roleId($name));
        }
        $this->createCopies($this->gym);
        $before = $this->state();
        $plan = $this->plan();
        $this->assertTrue($plan['mapping_ready']);
        $this->assertFalse($plan['cutover_ready']);
        $this->assertSame(8, $plan['summary']['would_move_role_assignments']);
        foreach ($this->entry($plan, $staff)['roles'] as $mapping) {
            $this->assertNotSame($mapping['source_role_id'], $mapping['target_role_id']);
            $this->assertSame($this->gym->uuid, $mapping['target_identity']['gym_uuid']);
            $this->assertSame($mapping['name'], $mapping['target_identity']['name']);
            $this->assertDatabaseHas('roles', ['id' => $mapping['target_role_id'], 'name' => $mapping['name'], 'team_id' => $this->gym->id]);
        }
        $owner = $this->entry($plan, $this->owner);
        $this->assertSame('owner_retained', $owner['status']);
        $this->assertSame($owner['roles'][0]['source_role_id'], $owner['roles'][0]['target_role_id']);
        $this->assertNull($owner['roles'][0]['target_identity']['gym_uuid']);
        $this->assertSame(1, $plan['summary']['owners_retained']);
        $this->artisan('access:assignment-plan', ['gym_uuid' => $this->gym->uuid])->assertSuccessful();
        $this->assertSame($before, $this->state());
    }

    public function test_inactive_and_soft_deleted_accounts_are_included_without_reactivation_or_new_grants(): void
    {
        $inactive = $this->staff('trainer', ['active' => false]);
        $deleted = $this->staff('founder');
        $deleted->delete();
        $none = $this->staff();
        $plan = $this->plan();
        $this->assertFalse($this->entry($plan, $inactive)['active']);
        $this->assertNotNull($this->entry($plan, $deleted)['deleted_at']);
        $this->assertSame('planned', $this->entry($plan, $deleted)['status']);
        $this->assertSame('no_assignments', $this->entry($plan, $none)['status']);
        $this->assertSame([], $this->entry($plan, $none)['roles']);
        $this->assertSame(2, $plan['summary']['would_move_role_assignments']);
        $this->assertSame(1, $plan['summary']['users_without_assignments']);
    }

    public function test_same_role_names_in_different_gyms_never_share_targets(): void
    {
        $second = Gym::query()->create(['name' => 'Second']);
        app(GymRoleDraftService::class)->initialize($this->owner, $second->id);
        $firstUser = $this->staff('admin');
        $secondUser = $this->staff('admin', ['gym_id' => $second->id]);
        $this->createCopies($this->gym);
        $this->createCopies($second);
        $first = $this->plan();
        $other = app(GymAssignmentPlanService::class)->plan($second->uuid);
        $this->assertNotSame($this->entry($first, $firstUser)['roles'][0]['target_role_id'], $this->entry($other, $secondUser)['roles'][0]['target_role_id']);
        $this->assertFalse(collect($first['users'])->contains('user_id', $secondUser->id));
        $this->assertTrue($first['mapping_ready']);
        $this->assertTrue($other['mapping_ready']);
    }

    public function test_valid_already_scoped_assignments_are_recognized_without_rewriting(): void
    {
        $staff = $this->staff('admin');
        $this->createCopies($this->gym);
        DB::table('model_has_roles')->where('model_id', $staff->id)->delete();
        $this->assign($staff, $this->roleId('admin', $this->gym->id), $this->gym->id);
        $before = $this->state();
        $plan = $this->plan();
        $this->assertSame('already_scoped', $this->entry($plan, $staff)['status']);
        $this->assertSame(0, $plan['summary']['would_move_role_assignments']);
        $this->assertSame(1, $plan['summary']['already_scoped_role_assignments']);
        $this->assertTrue($plan['mapping_ready']);
        $this->assertSame($before, $this->state());
    }

    public function test_partial_scope_on_one_user_is_reported_instead_of_repaired(): void
    {
        $staff = $this->staff('admin');
        $this->createCopies($this->gym);
        $this->assign($staff, $this->roleId('trainer', $this->gym->id), $this->gym->id);
        $this->assertContains('mixed_assignment_scopes', $this->entry($this->plan(), $staff)['blockers']);
        $this->assertSame(0, $this->plan()['summary']['would_move_role_assignments']);
    }

    public function test_duplicate_same_name_role_assignments_require_review(): void
    {
        $staff = $this->staff('admin');
        $this->createCopies($this->gym);
        $this->assign($staff, $this->roleId('admin', $this->gym->id), $this->gym->id);
        $this->assertContains('duplicate_role_identity', $this->entry($this->plan(), $staff)['blockers']);
    }

    public function test_a_global_role_with_a_populated_pivot_is_not_treated_as_converted(): void
    {
        $staff = $this->staff('admin');
        DB::table('model_has_roles')->where('model_id', $staff->id)->update(['team_id' => $this->gym->id]);
        $entry = $this->entry($this->plan(), $staff);
        $this->assertContains('role_pivot_scope_mismatch', $entry['blockers']);
        $this->assertSame('blocked', $entry['roles'][0]['state']);
    }

    public function test_foreign_scoped_roles_and_null_pivots_do_not_fall_back_to_local_roles(): void
    {
        $second = Gym::query()->create(['name' => 'Second']);
        app(GymRoleDraftService::class)->initialize($this->owner, $second->id);
        $this->createCopies($second);
        $staff = $this->staff();
        $this->assign($staff, $this->roleId('admin', $second->id));
        $this->assertContains('role_pivot_scope_mismatch', $this->entry($this->plan(), $staff)['blockers']);
    }

    public function test_foreign_user_referencing_this_gyms_roles_cannot_disappear_from_the_review(): void
    {
        $second = Gym::query()->create(['name' => 'Second']);
        $this->createCopies($this->gym);
        $staff = $this->staff(null, ['gym_id' => $second->id]);
        $this->assign($staff, $this->roleId('admin', $this->gym->id), $this->gym->id);
        $this->assertContains('foreign_gym_assignment', $this->entry($this->plan(), $staff)['blockers']);
        $this->assertFalse($this->plan()['mapping_ready']);
    }

    #[DataProvider('unreviewedRoles')]
    public function test_custom_other_guard_and_case_variant_roles_require_explicit_review(string $name, string $guard): void
    {
        $staff = $this->staff();
        $id = DB::table('roles')->insertGetId(['name' => $name, 'guard_name' => $guard, 'g_name' => 'super_admin']);
        $this->assign($staff, $id);
        $this->assertContains('unreviewed_role_identity', $this->entry($this->plan(), $staff)['blockers']);
    }

    public static function unreviewedRoles(): array
    {
        return [['custom_role', 'web'], ['admin', 'api'], ['ADMIN', 'web']];
    }

    #[DataProvider('directGrants')]
    public function test_every_direct_grant_requires_a_decision_even_when_its_name_is_known(string $name, string $guard, string $classification): void
    {
        $staff = $this->staff('admin');
        $id = DB::table('permissions')->insertGetId(['name' => $name, 'guard_name' => $guard]);
        DB::table('model_has_permissions')->insert(['permission_id' => $id, 'model_type' => $staff->getMorphClass(), 'model_id' => $staff->id]);
        $entry = $this->entry($this->plan(), $staff);
        $this->assertContains('direct_permission_requires_decision', $entry['blockers']);
        $this->assertSame($classification, $entry['direct_permissions'][0]['classification']);
        $this->assertSame('manual_review', $entry['direct_permissions'][0]['decision']);
        $this->assertSame(1, $this->plan()['summary']['direct_permissions_requiring_review']);
    }

    public static function directGrants(): array
    {
        return [['staff.view', 'web', 'gym'], ['platform.gyms.manage', 'web', 'platform'],
            ['legacy_permission', 'web', 'unknown'], ['staff.view', 'api', 'other_guard']];
    }

    public function test_owner_with_extra_roles_is_blocked_even_when_assigned_to_a_different_gym(): void
    {
        $second = Gym::query()->create(['name' => 'Second']);
        DB::table('users')->where('id', $this->owner->id)->update(['gym_id' => $second->id]);
        $this->assign($this->owner, $this->roleId('admin'));
        $entry = $this->entry($this->plan(), $this->owner);
        $this->assertContains('owner_assignments_require_review', $entry['blockers']);
        $this->assertSame(0, $this->plan()['summary']['owners_retained']);
    }

    public function test_owner_direct_grants_and_foreign_direct_pivots_are_not_silently_retained(): void
    {
        $second = Gym::query()->create(['name' => 'Second']);
        $id = DB::table('permissions')->insertGetId(['name' => 'staff.view', 'guard_name' => 'web']);
        DB::table('model_has_permissions')->insert(['permission_id' => $id, 'model_type' => User::class,
            'model_id' => $this->owner->id, 'team_id' => $second->id]);
        $entry = $this->entry($this->plan(), $this->owner);
        $this->assertContains('owner_assignments_require_review', $entry['blockers']);
        $this->assertContains('direct_permission_scope_mismatch', $entry['blockers']);
    }

    public function test_foreign_user_referencing_this_gym_only_through_a_direct_grant_is_reviewed(): void
    {
        $second = Gym::query()->create(['name' => 'Second']);
        $staff = $this->staff(null, ['gym_id' => $second->id]);
        $id = DB::table('permissions')->insertGetId(['name' => 'staff.view', 'guard_name' => 'web']);
        DB::table('model_has_permissions')->insert(['permission_id' => $id, 'model_type' => User::class,
            'model_id' => $staff->id, 'team_id' => $this->gym->id]);
        $this->assertContains('foreign_gym_assignment', $this->entry($this->plan(), $staff)['blockers']);
    }

    #[DataProvider('unresolvedGyms')]
    public function test_assignments_without_a_valid_live_gym_are_reported_globally(string $kind, string $expected): void
    {
        $second = Gym::query()->create(['name' => 'Deleted']);
        $second->delete();
        if ($kind === 'missing') {
            Schema::table('users', fn (Blueprint $table) => $table->dropForeign(['gym_id']));
        }
        $staff = $this->staff('admin', ['gym_id' => $kind === 'null' ? null : ($kind === 'missing' ? 98765 : $second->id)]);
        $this->assertContains($expected, $this->entry($this->plan(), $staff)['blockers']);
    }

    public static function unresolvedGyms(): array
    {
        return [['null', 'assignment_user_without_gym'], ['missing', 'assignment_user_with_missing_gym'], ['deleted', 'assignment_user_in_deleted_gym']];
    }

    public function test_assignments_in_a_gym_without_a_valid_uuid_are_not_hidden_by_gym_filtering(): void
    {
        $second = Gym::query()->create(['name' => 'Unmappable']);
        $staff = $this->staff('admin', ['gym_id' => $second->id]);
        DB::table('gyms')->where('id', $second->id)->update(['uuid' => 'invalid']);
        $this->assertContains('assignment_user_with_invalid_gym_identity', $this->entry($this->plan(), $staff)['blockers']);
    }

    public function test_missing_users_and_other_model_pivots_are_global_blockers(): void
    {
        DB::table('model_has_roles')->insert([
            ['role_id' => $this->roleId('admin'), 'model_type' => User::class, 'model_id' => 98765],
            ['role_id' => $this->roleId('admin'), 'model_type' => 'ExternalModel', 'model_id' => 123],
        ]);
        $id = DB::table('permissions')->insertGetId(['name' => 'staff.view', 'guard_name' => 'web']);
        DB::table('model_has_permissions')->insert(['permission_id' => $id, 'model_type' => 'ExternalModel', 'model_id' => 123]);
        $plan = $this->plan();
        $this->assertSame(3, $plan['summary']['global_blockers']);
        $this->assertSame(['missing_assignment_user', 'unsupported_assignment_model', 'unsupported_assignment_model'], array_column($plan['global_blockers'], 'code'));
    }

    public function test_orphan_role_and_permission_links_are_not_dropped_by_joins(): void
    {
        Schema::table('model_has_roles', fn (Blueprint $table) => $table->dropForeign(['role_id']));
        Schema::table('model_has_permissions', fn (Blueprint $table) => $table->dropForeign(['permission_id']));
        $staff = $this->staff();
        $this->assign($staff, 98765);
        DB::table('model_has_permissions')->insert(['permission_id' => 98765, 'model_type' => User::class, 'model_id' => $staff->id]);
        $entry = $this->entry($this->plan(), $staff);
        $this->assertContains('missing_assigned_role', $entry['blockers']);
        $this->assertSame('orphan', $entry['direct_permissions'][0]['classification']);
    }

    public function test_invalid_or_duplicate_uuid_is_a_blocker_without_repairing_identity(): void
    {
        $staff = $this->staff('admin');
        DB::table('users')->where('id', $staff->id)->update(['uuid' => 'invalid']);
        $this->assertContains('invalid_or_duplicate_user_uuid', $this->entry($this->plan(), $staff)['blockers']);
        Schema::table('users', fn (Blueprint $table) => $table->dropUnique(['uuid']));
        DB::table('users')->where('id', $staff->id)->update(['uuid' => strtoupper($this->owner->uuid)]);
        $this->assertContains('invalid_or_duplicate_user_uuid', $this->entry($this->plan(), $staff)['blockers']);
        $this->assertContains('invalid_or_duplicate_user_uuid', $this->entry($this->plan(), $this->owner)['blockers']);
    }

    public function test_fingerprint_changes_with_assignments_user_gym_status_and_copy_creation(): void
    {
        $staff = $this->staff();
        $empty = $this->plan()['fingerprint'];
        $this->assign($staff, $this->roleId('admin'));
        $assigned = $this->plan()['fingerprint'];
        $this->assertNotSame($empty, $assigned);
        $this->assertSame($assigned, $this->plan()['fingerprint']);
        DB::table('users')->where('id', $staff->id)->update(['active' => false]);
        $inactive = $this->plan()['fingerprint'];
        $this->assertNotSame($assigned, $inactive);
        $this->createCopies($this->gym);
        $copied = $this->plan()['fingerprint'];
        $this->assertNotSame($inactive, $copied);
        DB::table('users')->where('id', $staff->id)->update(['gym_id' => null]);
        $this->assertNotSame($copied, $this->plan()['fingerprint']);
    }

    public function test_output_does_not_contain_profile_credentials_or_infer_missing_accounts(): void
    {
        $staff = $this->staff('super_admin');
        $before = $this->state();
        $json = json_encode($this->plan(), JSON_THROW_ON_ERROR);
        foreach (['email', 'password', 'remember_token', $staff->email, $staff->name] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertSame($before, $this->state());
        $this->assertDatabaseCount('users', 2);
    }

    public function test_saved_draft_edits_change_the_plan_fingerprint_and_blocked_command_exits_unsuccessfully(): void
    {
        $staff = $this->staff('admin');
        $before = $this->plan()['fingerprint'];
        $draft = GymRoleDraft::query()->sole();
        app(GymRoleDraftService::class)->updatePermissions($this->staff('super_admin'), $this->gym->id, $draft->version, ['admin' => []]);
        $this->assertNotSame($before, $this->plan()['fingerprint']);
        $this->createCopies($this->gym);
        DB::table('model_has_roles')->where('model_id', $staff->id)->update(['team_id' => $this->gym->id]);
        $this->artisan('access:assignment-plan', ['gym_uuid' => $this->gym->uuid])->assertFailed();
    }

    public function test_missing_draft_or_invalid_gym_is_refused_without_template_fallback(): void
    {
        DB::table('gym_role_drafts')->delete();
        $before = $this->state();
        $this->artisan('access:assignment-plan', ['gym_uuid' => $this->gym->uuid])->assertFailed();
        $this->artisan('access:assignment-plan', ['gym_uuid' => 'invalid'])->assertFailed();
        $this->assertSame($before, $this->state());
    }

    public function test_missing_pivot_scope_schema_is_refused(): void
    {
        Schema::table('model_has_roles', function (Blueprint $table): void {
            $table->dropIndex('model_has_roles_team_foreign_key_index');
            $table->dropColumn('team_id');
        });
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('nullable assignment scope columns');
        $this->plan();
    }

    private function plan(): array
    {
        return app(GymAssignmentPlanService::class)->plan($this->gym->uuid);
    }

    private function entry(array $plan, User $user): array
    {
        return collect($plan['users'])->firstWhere('user_id', $user->id);
    }

    private function staff(?string $role = null, array $attributes = []): User
    {
        $user = User::factory()->create([...['gym_id' => $this->gym->id, 'active' => true], ...$attributes]);
        if ($role !== null) {
            $this->assign($user, $this->roleId($role));
        }

        return $user;
    }

    private function assign(User $user, int $roleId, ?int $team = null): void
    {
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team]);
    }

    private function roleId(string $name, ?int $team = null): int
    {
        return (int) DB::table('roles')->where('name', $name)->where('guard_name', 'web')->where('team_id', $team)->sole()->id;
    }

    private function createCopies(Gym $gym): void
    {
        $copies = app(GymRoleCopyService::class);
        $plan = $copies->plan($gym->uuid);
        config()->set('permission.teams', true);
        $maintenance = Mockery::mock(MaintenanceMode::class);
        $maintenance->shouldReceive('active')->andReturn(true);
        $this->app->instance(MaintenanceMode::class, $maintenance);
        $copies->initialize($gym->uuid, $plan['draft']['uuid'], $plan['draft']['version'], $plan['fingerprint']);
        config()->set('permission.teams', false);
    }

    private function state(): string
    {
        $state = [];
        foreach (['users', 'gyms', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions',
            'role_has_permissions', 'gym_modules', 'gym_role_drafts', 'activity_logs'] as $table) {
            $state[$table] = DB::table($table)->get()->toArray();
        }

        return json_encode($state, JSON_THROW_ON_ERROR);
    }
}
