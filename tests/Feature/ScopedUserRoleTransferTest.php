<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Access\ScopedUserRoleTransferService;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ScopedUserRoleTransferTest extends TestCase
{
    private const USER = '23558d05-b1c2-4daa-a22d-8516c452627a';

    private const GYM = '13558d05-b1c2-4daa-a22d-8516c452627a';

    private const OTHER_GYM = '33558d05-b1c2-4daa-a22d-8516c452627a';

    private ConnectionInterface $source;

    private ConnectionInterface $target;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['role_transfer_source', 'role_transfer_target'] as $name) {
            config()->set('database.connections.'.$name, ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
            DB::purge($name);
            $this->createSchema(DB::connection($name));
        }
        $this->source = DB::connection('role_transfer_source');
        $this->target = DB::connection('role_transfer_target');
        $this->seedDatabase($this->source, 0, 9, 7);
        $this->seedDatabase($this->target, 50, 27, 17);
        $this->assign($this->source, 5, 41, 9);
        $this->assign($this->target, 55, 92, 27);
    }

    protected function tearDown(): void
    {
        foreach (['role_transfer_source', 'role_transfer_target'] as $name) {
            DB::purge($name);
        }
        parent::tearDown();
    }

    public function test_snapshot_and_plan_are_read_only_and_use_portable_identity_instead_of_local_ids(): void
    {
        $before = $this->state();
        $packet = $this->packet();
        $this->assertSame(['schema', 'user', 'roles'], array_keys($packet));
        $this->assertSame(self::GYM, $packet['roles'][0]['identity']['gym_uuid']);
        $this->assertSame('admin', $packet['roles'][0]['identity']['name']);
        $this->assertSame(['staff.profile.view', 'staff.view'], $packet['roles'][0]['permission_names']);
        $plan = $this->service()->plan($this->target, $packet);
        $this->assertTrue($plan['would_change']);
        $this->assertSame(55, $plan['target_user_id']);
        $this->assertSame([['role_id' => 91, 'team_id' => 27]], $plan['assignments']);
        $this->assertSame($before, $this->state());
        $this->assertFalse(config('permission.teams'));
    }

    public function test_transfer_updates_only_the_existing_targets_scoped_pivots_and_its_audit(): void
    {
        $beforeSource = $this->state($this->source);
        $beforeOtherTables = $this->state($this->target, ['users', 'gyms', 'roles', 'permissions', 'role_has_permissions', 'model_has_permissions']);
        $packet = $this->packet();
        $plan = $this->service()->plan($this->target, $packet);
        $this->offline();
        $this->assertSame('updated', $this->service()->apply($this->target, $packet, $plan['fingerprint'])['status']);
        $this->assertSame([91], $this->target->table('model_has_roles')->where('model_id', 55)->pluck('role_id')->all());
        $this->assertSame([27], $this->target->table('model_has_roles')->where('model_id', 55)->pluck('team_id')->all());
        $this->assertSame($beforeSource, $this->state($this->source));
        $this->assertSame($beforeOtherTables, $this->state($this->target, ['users', 'gyms', 'roles', 'permissions', 'role_has_permissions', 'model_has_permissions']));
        $audit = $this->target->table('activity_logs')->sole();
        $this->assertSame('user.scoped_roles_transferred', $audit->action);
        $this->assertSame(55, $audit->loggable_id);
        $this->assertSame(27, $audit->gym_id);
        $this->assertNull($audit->user_id);
        $this->assertTrue(json_decode($audit->meta, true)['system_transfer']);
        $fresh = $this->service()->plan($this->target, $packet);
        $this->assertSame('unchanged', $this->service()->apply($this->target, $packet, $fresh['fingerprint'])['status']);
        $this->assertSame(1, $this->target->table('activity_logs')->count());
    }

    public function test_both_directions_use_each_databases_own_gym_and_role_ids(): void
    {
        $this->offline();
        $packet = $this->packet();
        $plan = $this->service()->plan($this->target, $packet);
        $this->service()->apply($this->target, $packet, $plan['fingerprint']);
        $this->target->table('model_has_roles')->where('model_id', 55)->delete();
        $this->assign($this->target, 55, 93, 27);
        $reverse = $this->service()->snapshot($this->target, self::USER);
        $plan = $this->service()->plan($this->source, $reverse);
        $this->assertSame([['role_id' => 43, 'team_id' => 9]], $plan['assignments']);
        $this->service()->apply($this->source, $reverse, $plan['fingerprint']);
        $this->assertSame([43], $this->source->table('model_has_roles')->where('model_id', 5)->pluck('role_id')->all());
        $this->assertSame('founder', $this->service()->snapshot($this->source, self::USER)['roles'][0]['identity']['name']);
    }

    public function test_distinct_multiple_roles_and_explicit_empty_assignment_lists_are_preserved(): void
    {
        $this->assign($this->source, 5, 43, 9);
        $packet = $this->packet();
        $this->offline();
        $plan = $this->service()->plan($this->target, $packet);
        $this->service()->apply($this->target, $packet, $plan['fingerprint']);
        $this->assertEqualsCanonicalizing([91, 93], $this->target->table('model_has_roles')->where('model_id', 55)->pluck('role_id')->all());
        $this->source->table('model_has_roles')->delete();
        $empty = $this->packet();
        $plan = $this->service()->plan($this->target, $empty);
        $this->service()->apply($this->target, $empty, $plan['fingerprint']);
        $this->assertSame(0, $this->target->table('model_has_roles')->count());
        $this->assertSame([], $this->service()->snapshot($this->target, self::USER)['roles']);
    }

    public function test_other_users_and_model_types_are_untouched(): void
    {
        $this->target->table('users')->insert(['id' => 56, 'uuid' => '43558d05-b1c2-4daa-a22d-8516c452627a', 'gym_id' => 17, 'version' => 2, 'active' => true]);
        $this->assign($this->target, 56, 97, 17);
        $this->target->table('model_has_roles')->insert(['role_id' => 91, 'model_id' => 55, 'model_type' => 'ExternalModel', 'team_id' => 27]);
        $plan = $this->service()->plan($this->target, $this->packet());
        $this->offline();
        $this->service()->apply($this->target, $this->packet(), $plan['fingerprint']);
        $this->assertSame(1, $this->target->table('model_has_roles')->where('model_id', 56)->where('role_id', 97)->count());
        $this->assertSame(1, $this->target->table('model_has_roles')->where('model_type', 'ExternalModel')->where('role_id', 91)->count());
    }

    public function test_platform_owner_is_retained_globally_and_its_permission_definitions_are_not_copied(): void
    {
        foreach ([$this->source, $this->target] as $db) {
            $db->table('users')->update(['gym_id' => null]);
            $db->table('model_has_roles')->delete();
        }
        $this->assign($this->source, 5, 44, null);
        $this->assign($this->target, 55, 94, null);
        $this->source->table('role_has_permissions')->insert(['role_id' => 44, 'permission_id' => 999]);
        $packet = $this->packet();
        $this->assertNull($packet['roles'][0]['permission_names']);
        $packet['roles'][0]['identity'] = array_reverse($packet['roles'][0]['identity'], true);
        $plan = $this->service()->plan($this->target, $packet);
        $this->assertSame([['role_id' => 94, 'team_id' => null]], $plan['assignments']);
        $this->offline();
        $before = $this->state();
        $this->assertSame('unchanged', $this->service()->apply($this->target, $packet, $plan['fingerprint'])['status']);
        $this->assertSame($before, $this->state());
    }

    #[DataProvider('ownerTransitions')]
    public function test_automatic_owner_promotion_and_removal_are_refused(bool $sourceOwner): void
    {
        $db = $sourceOwner ? $this->source : $this->target;
        $db->table('users')->update(['gym_id' => null]);
        // Keep profile scope equal; role identity alone decides the reserved transition.
        ($sourceOwner ? $this->target : $this->source)->table('users')->update(['gym_id' => null]);
        $db->table('model_has_roles')->delete();
        $this->assign($db, $sourceOwner ? 5 : 55, $sourceOwner ? 44 : 94, null);
        ($sourceOwner ? $this->target : $this->source)->table('model_has_roles')->delete();
        $this->refused(fn () => $this->service()->plan($this->target, $this->packet()), 'owner promotion or removal');
    }

    public static function ownerTransitions(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('connections')]
    public function test_direct_grants_on_either_side_require_explicit_review(string $side): void
    {
        $db = $side === 'source' ? $this->source : $this->target;
        $db->table('model_has_permissions')->insert(['permission_id' => 999, 'model_id' => $side === 'source' ? 5 : 55,
            'model_type' => User::class, 'team_id' => null]);
        $this->refused(fn () => $this->service()->plan($this->target, $this->packet()), 'Direct permission grants');
    }

    public static function connections(): array
    {
        return [['source'], ['target']];
    }

    public function test_missing_account_including_super_admin_is_never_created(): void
    {
        $this->source->table('model_has_roles')->update(['role_id' => 45]);
        $this->target->table('users')->delete();
        $this->refused(fn () => $this->service()->plan($this->target, $this->packet()), 'accounts are never created');
        $this->assertSame(0, $this->target->table('users')->count());
    }

    #[DataProvider('profileChanges')]
    public function test_stale_or_unreconciled_target_profile_blocks_role_transfer(string $field, mixed $value): void
    {
        $this->target->table('users')->update([$field => $value]);
        $this->refused(fn () => $this->service()->plan($this->target, $this->packet()), 'Reconcile the same user profile');
    }

    public static function profileChanges(): array
    {
        return [['version', 3], ['version', 1], ['active', false], ['deleted_at', '2026-12-08 10:00:00']];
    }

    public function test_matching_inactive_and_deleted_profile_status_is_preserved(): void
    {
        foreach ([$this->source, $this->target] as $db) {
            $db->table('users')->update(['active' => false, 'deleted_at' => '2026-12-08 10:00:00']);
        }
        $packet = $this->packet();
        $plan = $this->service()->plan($this->target, $packet);
        $this->offline();
        $this->service()->apply($this->target, $packet, $plan['fingerprint']);
        $row = $this->target->table('users')->sole();
        $this->assertSame(0, $row->active);
        $this->assertSame('2026-12-08 10:00:00', $row->deleted_at);
        $this->assertSame(2, $row->version);
    }

    #[DataProvider('badTargetStates')]
    public function test_missing_foreign_legacy_or_divergent_target_roles_are_not_repaired(string $state): void
    {
        match ($state) {
            'missing_role' => $this->target->table('roles')->where('id', 91)->delete(),
            'foreign_role' => $this->target->table('roles')->where('id', 91)->update(['team_id' => 17, 'name' => 'foreign_admin']),
            'legacy_pivot' => $this->target->table('model_has_roles')->update(['team_id' => null]),
            'grant_mismatch' => $this->target->table('role_has_permissions')->where('role_id', 91)->delete(),
            'delegation_mismatch' => $this->target->table('roles')->where('id', 91)->update(['g_name' => 'owner']),
            'orphan_grant' => $this->target->table('role_has_permissions')->insert(['role_id' => 91, 'permission_id' => 999]),
            'missing_gym' => $this->target->table('gyms')->where('id', 27)->delete(),
            'deleted_gym' => $this->target->table('gyms')->where('id', 27)->update(['deleted_at' => '2026-12-08 10:00:00']),
            'foreign_user_gym' => $this->target->table('users')->update(['gym_id' => 17]),
        };
        $this->refused(fn () => $this->service()->plan($this->target, $this->packet()));
    }

    public static function badTargetStates(): array
    {
        return array_map(fn ($case) => [$case], ['missing_role', 'foreign_role', 'legacy_pivot', 'grant_mismatch', 'delegation_mismatch', 'orphan_grant', 'missing_gym', 'deleted_gym', 'foreign_user_gym']);
    }

    public function test_orphan_and_foreign_source_assignments_are_not_silently_filtered(): void
    {
        $this->source->table('model_has_roles')->update(['role_id' => 999]);
        $this->refused(fn () => $this->packet(), 'missing role');
        $this->source->table('model_has_roles')->update(['role_id' => 47, 'team_id' => 7]);
        $this->refused(fn () => $this->packet(), 'different gym');
    }

    public function test_fingerprints_are_portable_and_canonical_across_order_and_numeric_ids(): void
    {
        $this->source->table('model_has_roles')->delete();
        $this->assign($this->source, 5, 43, 9);
        $this->assign($this->source, 5, 41, 9);
        $this->target->table('model_has_roles')->delete();
        $this->assign($this->target, 55, 91, 27);
        $this->assign($this->target, 55, 93, 27);
        $packet = $this->packet();
        $other = $this->service()->snapshot($this->target, self::USER);
        $this->assertSame($this->service()->fingerprint($packet), $this->service()->fingerprint($other));
        $packet['roles'] = array_reverse($packet['roles']);
        foreach ($packet['roles'] as &$role) {
            $role['permission_names'] = array_reverse($role['permission_names']);
            $role['identity'] = array_reverse($role['identity'], true);
        }
        unset($role);
        $packet['user'] = array_reverse($packet['user'], true);
        $this->assertSame($this->service()->fingerprint($packet), $this->service()->fingerprint($other));
        $this->assertFalse($this->service()->plan($this->target, $packet)['would_change']);
    }

    #[DataProvider('invalidPackets')]
    public function test_malformed_or_unreviewed_wire_payloads_fail_before_writes(string $case): void
    {
        $packet = $this->packet();
        switch ($case) {
            case 'schema': $packet['schema'] = 'legacy_roles';
                break;
            case 'numeric_user_id': $packet['user']['id'] = 5;
                break;
            case 'numeric_role_id': $packet['roles'][0]['identity']['id'] = 41;
                break;
            case 'missing_roles': unset($packet['roles']);
                break;
            case 'non_list_roles': $packet['roles'] = ['admin' => $packet['roles'][0]];
                break;
            case 'duplicate_role': $packet['roles'][] = $packet['roles'][0];
                break;
            case 'foreign_scope': $packet['roles'][0]['identity']['gym_uuid'] = self::OTHER_GYM;
                break;
            case 'unknown_role': $packet['roles'][0]['identity']['name'] = 'custom_role';
                break;
            case 'other_guard': $packet['roles'][0]['identity']['guard_name'] = 'api';
                break;
            case 'scoped_owner': $packet['roles'][0]['identity']['name'] = 'owner';
                break;
            case 'owner_case': $packet['roles'][0]['identity']['name'] = 'OWNER';
                break;
            case 'platform_grant': $packet['roles'][0]['permission_names'][] = 'platform.gyms.manage';
                break;
            case 'unknown_grant': $packet['roles'][0]['permission_names'][] = 'legacy_permission';
                break;
            case 'duplicate_grant': $packet['roles'][0]['permission_names'][] = 'staff.view';
                break;
            case 'non_list_grants': $packet['roles'][0]['permission_names'] = ['staff.view' => true];
                break;
            case 'non_string_grant': $packet['roles'][0]['permission_names'][] = [];
                break;
            case 'invalid_uuid': $packet['user']['uuid'] = 'invalid';
                break;
            case 'invalid_version': $packet['user']['version'] = 0;
                break;
            case 'invalid_active': $packet['user']['active'] = 1;
                break;
            case 'invalid_delegation': $packet['roles'][0]['g_name'] = 'owner';
                break;
            case 'missing_identity_field': unset($packet['roles'][0]['identity']['scope']);
                break;
        }
        $this->refused(fn () => $this->service()->plan($this->target, $packet));
    }

    public static function invalidPackets(): array
    {
        return array_map(fn ($case) => [$case], ['schema', 'numeric_user_id', 'numeric_role_id', 'missing_roles', 'non_list_roles', 'duplicate_role', 'foreign_scope',
            'unknown_role', 'other_guard', 'scoped_owner', 'owner_case', 'platform_grant', 'unknown_grant', 'duplicate_grant', 'non_list_grants',
            'non_string_grant', 'invalid_uuid', 'invalid_version', 'invalid_active', 'invalid_delegation', 'missing_identity_field']);
    }

    #[DataProvider('disabledWrites')]
    public function test_normal_operation_cannot_apply_role_transfers(bool $teams, bool $maintenance): void
    {
        $packet = $this->packet();
        $plan = $this->service()->plan($this->target, $packet);
        config()->set('permission.teams', $teams);
        $this->maintenance($maintenance);
        $this->refused(fn () => $this->service()->apply($this->target, $packet, $plan['fingerprint']), 'coordinated maintenance');
    }

    public static function disabledWrites(): array
    {
        return [[false, false], [true, false], [false, true]];
    }

    public function test_stale_plan_is_rejected_after_another_valid_assignment_change(): void
    {
        $packet = $this->packet();
        $plan = $this->service()->plan($this->target, $packet);
        $this->target->table('model_has_roles')->update(['role_id' => 93]);
        $this->offline();
        $this->refused(fn () => $this->service()->apply($this->target, $packet, $plan['fingerprint']), 'plan changed');
    }

    public function test_target_grant_changes_after_review_cannot_be_overwritten_by_apply(): void
    {
        $packet = $this->packet();
        $plan = $this->service()->plan($this->target, $packet);
        $this->target->table('role_has_permissions')->where('role_id', 91)->delete();
        $this->offline();
        $this->refused(fn () => $this->service()->apply($this->target, $packet, $plan['fingerprint']), 'grants or delegation differ');
    }

    public function test_changed_numeric_target_user_id_invalidates_the_local_review_token(): void
    {
        $packet = $this->packet();
        $plan = $this->service()->plan($this->target, $packet);
        $this->target->table('users')->where('id', 55)->update(['id' => 155]);
        $this->target->table('model_has_roles')->where('model_id', 55)->update(['model_id' => 155]);
        $this->offline();
        $this->refused(fn () => $this->service()->apply($this->target, $packet, $plan['fingerprint']), 'plan changed');
    }

    public function test_roleless_accounts_without_a_gym_remain_unassigned(): void
    {
        foreach ([$this->source, $this->target] as $db) {
            $db->table('users')->update(['gym_id' => null]);
            $db->table('model_has_roles')->delete();
        }
        $packet = $this->packet();
        $plan = $this->service()->plan($this->target, $packet);
        $this->assertSame([], $plan['assignments']);
        $this->assertFalse($plan['would_change']);
        $this->assertNull($packet['user']['gym_uuid']);
    }

    #[DataProvider('unreviewedGrants')]
    public function test_unreviewed_stored_source_grants_cannot_be_packaged(string $name, string $guard): void
    {
        $this->source->table('permissions')->where('id', 6)->update(['name' => $name, 'guard_name' => $guard]);
        $this->refused(fn () => $this->packet());
    }

    public static function unreviewedGrants(): array
    {
        return [['legacy_permission', 'web'], ['platform.gyms.manage', 'web'], ['staff.view', 'api']];
    }

    public function test_an_explicit_empty_permission_list_is_not_filled_from_a_template(): void
    {
        $this->source->table('role_has_permissions')->where('role_id', 41)->delete();
        $this->target->table('role_has_permissions')->where('role_id', 91)->delete();
        $packet = $this->packet();
        $this->assertSame([], $packet['roles'][0]['permission_names']);
        $plan = $this->service()->plan($this->target, $packet);
        $this->offline();
        $this->service()->apply($this->target, $packet, $plan['fingerprint']);
        $this->assertSame(0, $this->target->table('role_has_permissions')->where('role_id', 91)->count());
    }

    public function test_audit_failure_and_outer_rollback_restore_all_role_assignments(): void
    {
        $packet = $this->packet();
        $plan = $this->service()->plan($this->target, $packet);
        $this->offline();
        $before = $this->state();
        $this->target->beginTransaction();
        $this->service()->apply($this->target, $packet, $plan['fingerprint']);
        $this->assertSame(1, $this->target->table('activity_logs')->count());
        $this->target->rollBack();
        $this->assertSame($before, $this->state());
        $this->target->getSchemaBuilder()->drop('activity_logs');
        $before = $this->state();
        try {
            $this->service()->apply($this->target, $packet, $plan['fingerprint']);
            $this->fail('Audit failure must roll back the pivot replacement.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('activity_logs', $error->getMessage());
        }
        $this->assertSame($before, $this->state());
    }

    public function test_missing_preparation_cannot_fall_back_to_legacy_transport(): void
    {
        $this->target->getSchemaBuilder()->table('roles', fn (Blueprint $table) => $table->dropUnique('roles_scope_name_guard_unique'));
        $this->refused(fn () => $this->service()->plan($this->target, $this->packet()), 'scoped uniqueness');
    }

    private function service(): ScopedUserRoleTransferService
    {
        return app(ScopedUserRoleTransferService::class);
    }

    private function packet(): array
    {
        return $this->service()->snapshot($this->source, self::USER);
    }

    private function maintenance(bool $active): void
    {
        $maintenance = Mockery::mock(MaintenanceMode::class);
        $maintenance->shouldReceive('active')->andReturn($active);
        $this->app->instance(MaintenanceMode::class, $maintenance);
    }

    private function offline(): void
    {
        config()->set('permission.teams', true);
        $this->maintenance(true);
    }

    private function assign(ConnectionInterface $db, int $userId, int $roleId, ?int $team): void
    {
        $db->table('model_has_roles')->insert(['role_id' => $roleId, 'model_id' => $userId, 'model_type' => User::class, 'team_id' => $team]);
    }

    private function refused(callable $work, string $message = ''): void
    {
        $before = $this->state();
        try {
            $work();
            $this->fail('Expected an explicit refusal.');
        } catch (RuntimeException $error) {
            if ($message !== '') {
                $this->assertStringContainsString($message, $error->getMessage());
            }
        }
        $this->assertSame($before, $this->state());
    }

    private function state(?ConnectionInterface $connection = null, ?array $tables = null): string
    {
        $state = [];
        foreach ($connection === null ? [$this->source, $this->target] : [$connection] as $db) {
            foreach ($tables ?? ['users', 'gyms', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions', 'activity_logs'] as $table) {
                if ($db->getSchemaBuilder()->hasTable($table)) {
                    $state[$db->getName()][$table] = $db->table($table)->get()->toArray();
                }
            }
        }

        return json_encode($state, JSON_THROW_ON_ERROR);
    }

    private function seedDatabase(ConnectionInterface $db, int $offset, int $gym, int $otherGym): void
    {
        $db->table('gyms')->insert([['id' => $gym, 'uuid' => self::GYM], ['id' => $otherGym, 'uuid' => self::OTHER_GYM]]);
        $db->table('users')->insert(['id' => 5 + $offset, 'uuid' => self::USER, 'gym_id' => $gym, 'version' => 2, 'active' => true]);
        foreach ([41 => ['admin', $gym, 'super_admin'], 42 => ['trainer', $gym, 'super_admin'], 43 => ['founder', $gym, 'super_admin'],
            44 => ['owner', null, 'owner'], 45 => ['super_admin', $gym, 'owner'], 46 => ['admin', null, 'super_admin'], 47 => ['admin', $otherGym, 'super_admin']] as $id => [$name, $team, $group]) {
            $db->table('roles')->insert(['id' => $id + $offset, 'name' => $name, 'team_id' => $team, 'guard_name' => 'web', 'g_name' => $group]);
        }
        $db->table('permissions')->insert([['id' => 6 + $offset, 'name' => 'staff.view', 'guard_name' => 'web'], ['id' => 7 + $offset, 'name' => 'staff.profile.view', 'guard_name' => 'web']]);
        foreach ([[41, 6], [41, 7], [43, 7], [45, 6], [45, 7]] as [$role, $permission]) {
            $db->table('role_has_permissions')->insert(['role_id' => $role + $offset, 'permission_id' => $permission + $offset]);
        }
    }

    private function createSchema(ConnectionInterface $db): void
    {
        $schema = $db->getSchemaBuilder();
        $schema->create('gyms', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->softDeletes();
        });
        $schema->create('users', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('gym_id')->nullable();
            $table->unsignedBigInteger('version');
            $table->boolean('active');
            $table->softDeletes();
        });
        $schema->create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->string('g_name');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('scope_key')->virtualAs('coalesce(team_id, 0)');
            $table->unique(['scope_key', 'name', 'guard_name'], 'roles_scope_name_guard_unique');
        });
        $schema->create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
        });
        $schema->create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('permission_id');
        });
        foreach (['model_has_roles' => 'role_id', 'model_has_permissions' => 'permission_id'] as $name => $key) {
            $schema->create($name, function (Blueprint $table) use ($key): void {
                $table->unsignedBigInteger($key);
                $table->unsignedBigInteger('model_id');
                $table->string('model_type');
                $table->unsignedBigInteger('team_id')->nullable();
                $table->primary([$key, 'model_id', 'model_type']);
            });
        }
        $schema->create('activity_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('gym_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('action');
            $table->string('loggable_type');
            $table->unsignedBigInteger('loggable_id');
            $table->text('message');
            $table->json('changes');
            $table->json('meta');
            $table->timestamps();
        });
    }
}
