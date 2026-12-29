<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\GymPermissionContext;
use App\Services\Access\GymRoleAssignmentConversionService;
use App\Services\Access\GymRoleDraftService;
use App\Services\Access\GymRolePublicationService;
use App\Support\Access\GymRoleDraftSnapshot;
use App\Support\Access\GymRoleTemplate;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class GymRoleAssignmentConversionTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private Gym $other;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->gym = Gym::query()->create(['name' => 'First']);
        $this->other = Gym::query()->create(['name' => 'Other']);
        foreach (app(GymRoleTemplate::class)->snapshot()['roles'] as $name => $definition) {
            Role::query()->create(['name' => $name, 'guard_name' => 'web', 'g_name' => $definition['g_name']]);
        }
        $ownerRole = Role::query()->create(['name' => 'owner', 'guard_name' => 'web', 'g_name' => 'owner']);
        $this->owner = User::factory()->create(['active' => true, 'gym_id' => null]);
        $this->owner->assignRole($ownerRole);
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
        }
        $this->maintenance(true);
        config()->set('permission.teams', true);
        foreach ([$this->gym, $this->other] as $gym) {
            $publications = app(GymRolePublicationService::class);
            $plan = $publications->plan($gym->uuid);
            $publications->publish($gym->uuid, $plan['fingerprint']);
        }
        config()->set('permission.teams', false);
    }

    public function test_plan_and_command_are_read_only_and_do_not_expose_profile_contacts(): void
    {
        $staff = $this->staff('admin');
        $before = $this->state();
        $plan = $this->plan();
        $this->assertTrue($plan['would_change']);
        $this->assertFalse($plan['cutover_ready']);
        $this->assertCount(1, $plan['changes']);
        $this->artisan('access:assignment-conversion-plan', ['gym_uuid' => $this->gym->uuid])->assertSuccessful();
        $output = Artisan::output();
        $this->assertStringNotContainsString($staff->email, $output);
        $this->assertStringNotContainsString('"password"', $output);
        $this->assertSame($before, $this->state());
        $this->assertFalse(config('permission.teams'));
        Bus::assertNothingDispatched();
    }

    public function test_conversion_moves_all_reviewed_roles_and_preserves_profiles_owner_other_gyms_and_definitions(): void
    {
        $staff = $this->staff();
        foreach (GymRoleTemplate::ROLES as $name) {
            $this->assign($staff, $name);
        }
        $inactive = $this->staff('trainer', ['active' => false]);
        $deleted = $this->staff('founder');
        $deleted->delete();
        $none = $this->staff();
        $other = $this->staff('admin', ['gym_id' => $this->other->id]);
        $profiles = DB::table('users')->get()->toJson();
        $definitions = $this->state(['roles', 'permissions', 'role_has_permissions', 'gym_role_drafts', 'gym_role_publications', 'gym_modules']);
        $owner = $this->pivots($this->owner);
        $otherBefore = $this->pivots($other);
        $plan = $this->plan();
        $this->conditions();
        $result = $this->service()->convert($this->gym->uuid, $plan['fingerprint']);
        $this->assertSame('converted', $result['status']);
        $this->assertSame(10, $result['assignments_changed']);
        foreach ([$staff, $inactive, $deleted] as $user) {
            foreach ($this->pivots($user) as $pivot) {
                $this->assertSame($this->gym->id, $pivot['team_id']);
                $this->assertSame($this->gym->id, (int) DB::table('roles')->where('id', $pivot['role_id'])->value('team_id'));
            }
        }
        $this->assertSame([], $this->pivots($none));
        $this->assertSame($profiles, DB::table('users')->get()->toJson());
        $this->assertSame($definitions, $this->state(['roles', 'permissions', 'role_has_permissions', 'gym_role_drafts', 'gym_role_publications', 'gym_modules']));
        $this->assertSame($owner, $this->pivots($this->owner));
        $this->assertSame($otherBefore, $this->pivots($other));
        $this->assertSame('converted', DB::table('gym_role_assignment_conversions')->sole()->state);
        $this->assertNull(DB::table('activity_logs')->where('action', 'gym.role_assignments_converted')->sole()->user_id);
        Bus::assertNothingDispatched();
    }

    public function test_fresh_retries_do_not_duplicate_receipts_writes_or_audit(): void
    {
        $this->staff('admin');
        $this->convert();
        $before = $this->state();
        $this->assertFalse($this->plan()['would_change']);
        $this->assertSame('unchanged', $this->service()->convert($this->gym->uuid, $this->plan()['fingerprint'])['status']);
        $this->assertSame($before, $this->state());
    }

    public function test_rollback_restores_exact_local_assignments_and_keeps_the_receipt_and_audit(): void
    {
        $staff = $this->staff('admin');
        $this->assign($staff, 'trainer');
        $before = $this->pivots($staff);
        $profiles = DB::table('users')->get()->toJson();
        $conversion = $this->convert();
        $plan = $this->plan(true);
        $this->assertSame('rolled_back', $this->service()->rollback($this->gym->uuid, $plan['fingerprint'])['status']);
        $this->assertSame($before, $this->pivots($staff));
        $this->assertSame($profiles, DB::table('users')->get()->toJson());
        $receipt = DB::table('gym_role_assignment_conversions')->sole();
        $this->assertSame($conversion['receipt_uuid'], $receipt->uuid);
        $this->assertSame('rolled_back', $receipt->state);
        $this->assertSame(2, $receipt->version);
        $this->assertSame(1, DB::table('activity_logs')->where('action', 'gym.role_assignments_rolled_back')->count());
        $audit = json_decode(DB::table('activity_logs')->where('action', 'gym.role_assignments_rolled_back')->sole()->changes, true);
        $this->assertSame($this->gym->id, $audit[0]['old'][0]['team_id']);
        $this->assertNull($audit[0]['new'][0]['team_id']);
        $after = $this->state();
        $this->assertSame('unchanged', $this->service()->rollback($this->gym->uuid, $this->plan(true)['fingerprint'])['status']);
        $this->assertSame($after, $this->state());
        $this->refused(fn () => $this->plan(), 'already rolled back');
    }

    public function test_converted_assignments_work_with_the_prepared_fresh_permission_context(): void
    {
        $staff = $this->staff('admin');
        $this->convert();
        app(GymPermissionContext::class)->forUser($staff, function (User $current): void {
            $this->assertTrue($current->hasRole('admin', 'web'));
            $this->assertTrue($current->hasPermissionTo('staff.view', 'web'));
            $this->assertSame($this->gym->id, getPermissionsTeamId());
        });
        $this->assertFalse($staff->relationLoaded('roles'));
    }

    public function test_an_empty_reviewed_gym_records_no_inferred_roles(): void
    {
        $staff = $this->staff();
        $result = $this->convert();
        $this->assertSame(0, $result['assignments_changed']);
        $this->assertSame([], $this->pivots($staff));
        $this->assertSame('rolled_back', $this->service()->rollback($this->gym->uuid, $this->plan(true)['fingerprint'])['status']);
    }

    public function test_each_gym_can_be_converted_and_restored_without_modifying_the_others_pivots(): void
    {
        $staff = $this->staff('admin');
        $other = $this->staff('admin', ['gym_id' => $this->other->id]);
        $this->convert();
        $first = $this->pivots($staff);
        $plan = $this->service()->plan($this->other->uuid);
        $this->service()->convert($this->other->uuid, $plan['fingerprint']);
        $this->assertSame($first, $this->pivots($staff));
        $this->assertSame($this->other->id, $this->pivots($other)[0]['team_id']);
        $this->service()->rollback($this->gym->uuid, $this->plan(true)['fingerprint']);
        $this->assertNull($this->pivots($staff)[0]['team_id']);
        $this->assertSame($this->other->id, $this->pivots($other)[0]['team_id']);
    }

    public function test_stale_plan_and_plan_for_another_gym_cannot_write(): void
    {
        $staff = $this->staff('admin');
        $plan = $this->plan();
        DB::table('users')->where('id', $staff->id)->increment('version');
        $this->conditions();
        $before = $this->state();
        $this->refused(fn () => $this->service()->convert($this->gym->uuid, $plan['fingerprint']), 'plan changed');
        $this->refused(fn () => $this->service()->convert($this->other->uuid, $this->plan()['fingerprint']), 'plan changed');
        $this->assertSame($before, $this->state());
    }

    #[DataProvider('runningModes')]
    public function test_writes_require_maintenance_and_team_mode(bool $teams, bool $maintenance): void
    {
        $this->staff('admin');
        $plan = $this->plan();
        config()->set('permission.teams', $teams);
        $this->maintenance($maintenance);
        $before = $this->state();
        $this->refused(fn () => $this->service()->convert($this->gym->uuid, $plan['fingerprint']), 'coordinated maintenance');
        $this->assertSame($before, $this->state());
    }

    public static function runningModes(): array
    {
        return [[false, false], [true, false], [false, true]];
    }

    #[DataProvider('blockers')]
    public function test_unresolved_and_preexisting_scoped_assignments_are_never_adopted(string $problem): void
    {
        $staff = $this->staff('admin');
        switch ($problem) {
            case 'direct': DB::table('model_has_permissions')->insert(['permission_id' => DB::table('permissions')->value('id'), 'model_type' => $staff->getMorphClass(), 'model_id' => $staff->id]);
                break;
            case 'untracked': DB::table('model_has_roles')->where('model_id', $staff->id)->update(['role_id' => $this->roleId('admin', $this->gym->id), 'team_id' => $this->gym->id]);
                break;
            case 'mixed': $this->assign($staff, 'trainer', $this->gym->id);
                break;
            case 'owner_extra': $this->assign($this->owner, 'trainer');
                break;
            case 'missing_gym': DB::table('users')->where('id', $staff->id)->update(['gym_id' => null]);
                break;
            case 'orphan': DB::table('model_has_roles')->insert(['role_id' => $this->roleId('trainer'), 'model_type' => $staff->getMorphClass(), 'model_id' => 999999]);
                break;
        }
        $before = $this->state();
        $this->refused(fn () => $this->plan(), '');
        $this->assertSame($before, $this->state());
    }

    public static function blockers(): array
    {
        return array_map(fn ($problem) => [$problem], ['direct', 'untracked', 'mixed', 'owner_extra', 'missing_gym', 'orphan']);
    }

    #[DataProvider('changedStates')]
    public function test_rollback_cannot_overwrite_changes_made_after_conversion(string $problem): void
    {
        $staff = $this->staff('admin');
        $this->convert();
        $oldPlan = $this->plan(true);
        switch ($problem) {
            case 'version': DB::table('users')->where('id', $staff->id)->increment('version');
                break;
            case 'status': DB::table('users')->where('id', $staff->id)->update(['active' => false]);
                break;
            case 'roles': DB::table('model_has_roles')->where('model_id', $staff->id)->update(['role_id' => $this->roleId('trainer', $this->gym->id)]);
                break;
            case 'new_user': $this->staff();
                break;
            case 'owner': DB::table('users')->where('id', $this->owner->id)->increment('version');
                break;
            case 'legacy_grants': DB::table('role_has_permissions')->insert(['role_id' => $this->roleId('admin'), 'permission_id' => DB::table('permissions')->where('name', 'staff.view')->value('id')]);
                break;
            case 'published_grants': DB::table('role_has_permissions')->where('role_id', $this->roleId('admin', $this->gym->id))->delete();
                break;
            case 'publication_version':
                $codec = app(GymRoleDraftSnapshot::class);
                $draft = DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole();
                $beforeDraft = $codec->decode($draft);
                $changed = $beforeDraft;
                $changed['version']++;
                $changed['revision_history'] = $codec->nextHistory($beforeDraft, (object) $changed);
                DB::table('gym_role_drafts')->where('id', $draft->id)->update($codec->payload($changed));
                $publication = app(GymRolePublicationService::class);
                $next = $publication->plan($this->gym->uuid);
                $publication->publish($this->gym->uuid, $next['fingerprint']);
                break;
            case 'direct': DB::table('model_has_permissions')->insert(['permission_id' => DB::table('permissions')->value('id'), 'model_type' => $staff->getMorphClass(), 'model_id' => $staff->id]);
                break;
        }
        $before = $this->state();
        $this->refused(fn () => $this->service()->rollback($this->gym->uuid, $oldPlan['fingerprint']), '');
        $this->assertSame($before, $this->state());
        $this->assertSame('converted', DB::table('gym_role_assignment_conversions')->sole()->state);
    }

    public static function changedStates(): array
    {
        return array_map(fn ($problem) => [$problem], ['version', 'status', 'roles', 'new_user', 'owner', 'legacy_grants', 'published_grants', 'direct', 'publication_version']);
    }

    public function test_no_receipt_or_tampered_receipt_cannot_restore_assignments(): void
    {
        $this->staff('admin');
        $this->refused(fn () => $this->plan(true), 'No local employee conversion receipt');
        $this->convert();
        DB::table('gym_role_assignment_conversions')->update(['fingerprint' => str_repeat('0', 64)]);
        $before = $this->state();
        $this->refused(fn () => $this->plan(true), 'Invalid local');
        $this->assertSame($before, $this->state());
    }

    public function test_outer_rollback_restores_assignments_receipt_and_audit(): void
    {
        $this->staff('admin');
        $plan = $this->plan();
        $before = $this->state();
        $this->conditions();
        DB::beginTransaction();
        $this->service()->convert($this->gym->uuid, $plan['fingerprint']);
        $this->assertSame(1, DB::table('gym_role_assignment_conversions')->count());
        DB::rollBack();
        $this->assertSame($before, $this->state());
    }

    #[DataProvider('failedDirections')]
    public function test_audit_failure_restores_every_assignment_and_receipt(string $direction): void
    {
        $this->staff('admin');
        if ($direction === 'rollback') {
            $this->convert();
        }
        $plan = $this->plan($direction === 'rollback');
        $this->conditions();
        Schema::drop('activity_logs');
        $before = $this->state();
        try {
            $direction === 'rollback' ? $this->service()->rollback($this->gym->uuid, $plan['fingerprint'])
                : $this->service()->convert($this->gym->uuid, $plan['fingerprint']);
            $this->fail('Expected audit write failure.');
        } catch (QueryException) {
            $this->assertSame($before, $this->state());
        }
    }

    public static function failedDirections(): array
    {
        return [['convert'], ['rollback']];
    }

    public function test_receipts_cannot_be_dropped_or_the_gym_hard_deleted(): void
    {
        $this->staff('admin');
        $this->convert();
        $this->refused(fn () => (require database_path('migrations/2026_12_09_000001_create_gym_role_assignment_conversions_table.php'))->down(), 'Cannot drop');
        $this->expectException(QueryException::class);
        DB::table('gyms')->where('id', $this->gym->id)->delete();
    }

    public function test_missing_receipt_storage_is_reported_without_changes(): void
    {
        (require database_path('migrations/2026_12_09_000001_create_gym_role_assignment_conversions_table.php'))->down();
        $before = $this->state();
        $this->refused(fn () => $this->plan(), 'receipt storage');
        $this->assertSame($before, $this->state());
    }

    private function staff(?string $role = null, array $attributes = []): User
    {
        $user = User::factory()->create(['gym_id' => $this->gym->id, ...$attributes]);
        if ($role !== null) {
            $this->assign($user, $role);
        }

        return $user;
    }

    private function assign(User $user, string $role, ?int $gymId = null): void
    {
        DB::table('model_has_roles')->insert(['role_id' => $this->roleId($role, $gymId), 'model_type' => $user->getMorphClass(),
            'model_id' => $user->id, 'team_id' => $gymId]);
    }

    private function roleId(string $name, ?int $gymId = null): int
    {
        return (int) DB::table('roles')->where('name', $name)->where('guard_name', 'web')->where('team_id', $gymId)->sole()->id;
    }

    private function pivots(User $user): array
    {
        return DB::table('model_has_roles')->where('model_id', $user->id)->where('model_type', $user->getMorphClass())
            ->orderBy('role_id')->get(['role_id', 'team_id'])->map(fn ($row) => (array) $row)->all();
    }

    private function service(): GymRoleAssignmentConversionService
    {
        return app(GymRoleAssignmentConversionService::class);
    }

    private function plan(bool $rollback = false): array
    {
        return $this->service()->plan($this->gym->uuid, $rollback);
    }

    private function convert(): array
    {
        $plan = $this->plan();
        $this->conditions();

        return $this->service()->convert($this->gym->uuid, $plan['fingerprint']);
    }

    private function conditions(): void
    {
        config()->set('permission.teams', true);
        app(PermissionRegistrar::class)->teams = true;
        $this->maintenance(true);
    }

    private function maintenance(bool $active): void
    {
        $maintenance = Mockery::mock(MaintenanceMode::class);
        $maintenance->shouldReceive('active')->andReturn($active);
        $this->app->instance(MaintenanceMode::class, $maintenance);
    }

    private function state(?array $tables = null): array
    {
        $state = [];
        foreach ($tables ?? ['users', 'roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'model_has_permissions',
            'gym_role_drafts', 'gym_role_publications', 'gym_role_assignment_conversions', 'activity_logs', 'gym_modules'] as $table) {
            if (Schema::hasTable($table)) {
                $state[$table] = DB::table($table)->get()->toJson();
            }
        }

        return $state;
    }

    private function refused(callable $work, string $message): void
    {
        try {
            $work();
            $this->fail('Expected refusal without assignment writes.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString($message, $error->getMessage());
        }
    }
}
