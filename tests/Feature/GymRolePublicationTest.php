<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Access\GymPermissionContext;
use App\Services\Access\GymRoleCopyService;
use App\Services\Access\GymRolePublicationCache;
use App\Services\Access\GymRolePublicationService;
use App\Support\Access\AccessCatalog;
use App\Support\Access\GymRoleDraftSnapshot;
use App\Support\Access\GymRolePublicationSnapshot;
use App\Support\Access\GymRoleTemplate;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class GymRolePublicationTest extends TestCase
{
    private const GYM = 'a29bc8af-3c2f-46d7-a917-71a31a2d097d';

    private const DRAFT = '73c7f78d-88b9-4722-b31b-8a713300c5ab';

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        config()->set('sync.enabled', true);
        config()->set('permission.teams', false);
        foreach (['publication_primary' => 9, 'mysql_second' => 27] as $connection => $gymId) {
            config()->set('database.connections.'.$connection, ['driver' => 'sqlite', 'database' => ':memory:',
                'prefix' => '', 'foreign_key_constraints' => true]);
            DB::purge($connection);
            DB::setDefaultConnection($connection);
            Schema::create('gyms', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->softDeletes();
            });
            Schema::create('users', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->unsignedBigInteger('gym_id')->nullable();
                $table->boolean('active')->default(true);
                $table->softDeletes();
            });
            foreach (['2026_03_31_120753_create_permission_tables', '2026_04_08_104503_add_g_name_in_roles_table',
                '2026_12_04_000001_prepare_gym_role_scope_columns', '2026_12_07_000002_prepare_scoped_role_uniqueness',
                '2026_12_07_000000_create_gym_role_drafts_table', '2026_12_07_000001_add_revision_history_to_gym_role_drafts',
                '2026_12_08_000000_create_gym_role_publications_table', '2026_07_31_000001_create_activity_logs_table'] as $name) {
                (require database_path('migrations/'.$name.'.php'))->up();
            }
            DB::table('gyms')->insert(['id' => $gymId, 'uuid' => self::GYM]);
            $template = app(GymRoleTemplate::class)->snapshot();
            foreach ($template['roles'] as $name => $definition) {
                DB::table('roles')->insert(['name' => $name, 'guard_name' => 'web', 'g_name' => $definition['g_name']]);
            }
            $ownerId = DB::table('roles')->insertGetId(['name' => 'owner', 'guard_name' => 'web', 'g_name' => 'owner']);
            DB::table('users')->insert(['id' => 1, 'uuid' => '22222222-2222-4222-8222-222222222222']);
            DB::table('model_has_roles')->insert(['role_id' => $ownerId, 'model_type' => User::class, 'model_id' => 1]);
            $draft = ['uuid' => self::DRAFT, 'version' => 1, 'gym_id' => $gymId, 'template_key' => $template['key'],
                'template_version' => $template['version'], 'guard_name' => 'web', 'modules' => $template['modules'],
                'permission_scope' => $template['permission_scope'], 'roles' => $template['roles']];
            $snapshots = app(GymRoleDraftSnapshot::class);
            DB::table('gym_role_drafts')->insert(['gym_id' => $gymId, ...$snapshots->payload($snapshots->decode((object) $draft))]);
        }
        DB::setDefaultConnection('publication_primary');
    }

    public function test_plan_is_read_only_and_initial_publication_preserves_global_owner_and_assignments(): void
    {
        $before = $this->state();
        $plan = $this->service()->plan(self::GYM);
        $this->assertSame($before, $this->state());
        $this->assertTrue($plan['would_change']);
        $this->offline();
        $this->assertSame('created', $this->service()->publish(self::GYM, $plan['fingerprint'])['status']);
        $this->assertSame($before['users'], $this->state()['users']);
        $this->assertSame($before['model_has_roles'], $this->state()['model_has_roles']);
        $this->assertSame($before['model_has_permissions'], $this->state()['model_has_permissions']);
        $this->assertSame($before['gym_role_drafts'], $this->state()['gym_role_drafts']);
        $this->assertSame($before['roles'], DB::table('roles')->whereNull('team_id')->get()->toJson());
        $this->assertSame(8, DB::table('roles')->where('team_id', 9)->count());
        $this->assertSame(0, DB::table('roles')->where('name', 'owner')->whereNotNull('team_id')->count());
        $this->assertSame([], $this->snapshot()['roles']['trainer']['permissions']);
        $this->assertSame('gym.roles_published', DB::table('activity_logs')->sole()->action);
        $this->assertNull(DB::table('activity_logs')->sole()->user_id);
        $published = $this->state();
        $retry = $this->service()->plan(self::GYM);
        $this->assertSame('unchanged', $this->service()->publish(self::GYM, $retry['fingerprint'])['status']);
        $this->assertSame($published, $this->state());
        Bus::assertNothingDispatched();
    }

    public function test_next_publication_retains_ids_assignments_and_inherited_grants_without_rereading_legacy_grants(): void
    {
        $id = DB::table('permissions')->insertGetId(['name' => 'partners.view', 'guard_name' => 'web']);
        $admin = DB::table('roles')->where('name', 'admin')->value('id');
        DB::table('role_has_permissions')->insert(['role_id' => $admin, 'permission_id' => $id]);
        $this->publish();
        $scoped = DB::table('roles')->where('team_id', 9)->where('name', 'admin')->value('id');
        DB::table('model_has_roles')->insert(['role_id' => $scoped, 'model_type' => User::class, 'model_id' => 2, 'team_id' => 9]);
        $pivots = DB::table('model_has_roles')->get()->toJson();
        $first = $this->snapshot();
        $this->edit('publication_primary', 'admin', []);
        DB::table('role_has_permissions')->where('role_id', $admin)->delete();
        $this->assertSame('updated', $this->publish()['status']);
        $this->assertSame(['partners.view'], $this->snapshot()['roles']['admin']['permissions']);
        $this->assertSame(2, $this->snapshot()['version']);
        $this->assertSame($scoped, DB::table('roles')->where('team_id', 9)->where('name', 'admin')->value('id'));
        $this->assertSame($pivots, DB::table('model_has_roles')->get()->toJson());
        $this->assertSame(app(GymRolePublicationSnapshot::class)->fingerprint($first), $this->snapshot()['revision_history'][1]);
    }

    public function test_snapshot_exports_published_roles_when_draft_has_advanced(): void
    {
        $this->publish();
        $first = $this->snapshot();
        $this->edit('publication_primary', 'admin', []);
        $this->assertSame($first, $this->snapshot());
    }

    public function test_future_module_can_expand_the_reviewed_scope_and_contraction_is_refused(): void
    {
        $this->publish();
        $codec = app(GymRoleDraftSnapshot::class);
        $before = $codec->decode(DB::table('gym_role_drafts')->sole());
        $expanded = $before;
        $expanded['version']++;
        $expanded['modules'][] = 'partners';
        $expanded['permission_scope'] = [...$expanded['permission_scope'], ...app(AccessCatalog::class)->permissions('partners')];
        $expanded['roles']['admin']['permissions'][] = 'partners.view';
        $expanded['revision_history'] = $codec->nextHistory($before, (object) $expanded);
        DB::table('gym_role_drafts')->update($codec->payload($expanded));
        $this->assertSame('updated', $this->publish()['status']);
        $this->assertContains('partners.view', $this->snapshot()['roles']['admin']['permissions']);
        $expanded = $codec->decode(DB::table('gym_role_drafts')->sole());
        $contracted = $before;
        $contracted['version'] = $expanded['version'] + 1;
        $contracted['revision_history'] = $codec->nextHistory($expanded, (object) $contracted);
        DB::table('gym_role_drafts')->update($codec->payload($contracted));
        $beforeRefusal = $this->state();
        $this->refused(fn () => $this->service()->plan(self::GYM), 'scope contraction');
        $this->assertSame($beforeRefusal, $this->state());
    }

    public function test_identical_publication_retry_does_not_overwrite_a_newer_inactive_target_draft(): void
    {
        $this->publish();
        $this->sync();
        $this->edit('mysql_second', 'admin', []);
        $before = $this->state('mysql_second');
        $this->assertSame('unchanged', $this->sync()['status']);
        $this->assertSame($before, $this->state('mysql_second'));
    }

    public function test_partial_untracked_roles_are_not_repaired_and_assigned_untracked_copies_are_not_adopted(): void
    {
        $copy = app(GymRoleCopyService::class);
        $plan = $copy->plan(self::GYM);
        $this->offline();
        $copy->initialize(self::GYM, $plan['draft']['uuid'], $plan['draft']['version'], $plan['fingerprint']);
        $scoped = DB::table('roles')->where('team_id', 9)->where('name', 'admin')->value('id');
        DB::table('model_has_roles')->insert(['role_id' => $scoped, 'model_type' => User::class, 'model_id' => 2, 'team_id' => 9]);
        $before = $this->state();
        $this->refused(fn () => $this->service()->plan(self::GYM), 'Untracked assigned');
        $this->assertSame($before, $this->state());
        DB::table('model_has_roles')->where('model_id', 2)->delete();
        $this->assertSame('created', $this->publish()['status']);
        $this->assertSame(17, DB::table('roles')->count());
        DB::table('gym_role_publications')->delete();
        DB::table('roles')->where('id', $scoped)->delete();
        $before = $this->state();
        $this->refused(fn () => $this->service()->plan(self::GYM), 'manual drift');
        $this->assertSame($before, $this->state());
    }

    public function test_divergent_publication_history_is_refused_even_after_exact_draft_reconciliation(): void
    {
        $this->publish();
        $this->sync();
        $this->edit('publication_primary', 'admin', []);
        $this->publish();
        $this->copyDraft('publication_primary', 'mysql_second');
        $packet = $this->snapshot();
        $packet['revision_history'][1] = str_repeat('0', 64);
        $before = $this->state('mysql_second');
        $this->refused(fn () => $this->service()->receivePlan(DB::connection('mysql_second'), $packet), 'ancestry');
        unset($packet['revision_history'][1]);
        $this->refused(fn () => $this->service()->receivePlan(DB::connection('mysql_second'), $packet), 'ancestry');
        $this->assertSame($before, $this->state('mysql_second'));
    }

    public function test_draft_rewritten_without_ancestry_or_with_same_revision_is_refused(): void
    {
        $this->publish();
        $codec = app(GymRoleDraftSnapshot::class);
        $row = $codec->decode(DB::table('gym_role_drafts')->sole());
        $row['roles']['admin']['permissions'] = [];
        unset($row['revision_history']);
        DB::table('gym_role_drafts')->update($codec->payload($codec->decode((object) $row)));
        $this->refused(fn () => $this->service()->plan(self::GYM), 'Equal draft version');
        $row['version']++;
        DB::table('gym_role_drafts')->update($codec->payload($codec->decode((object) $row)));
        $this->refused(fn () => $this->service()->plan(self::GYM), 'ancestry');
    }

    public function test_metadata_tampering_and_missing_scoped_uniqueness_fail_closed(): void
    {
        $this->publish();
        DB::table('gym_role_publications')->update(['fingerprint' => str_repeat('0', 64)]);
        $this->refused(fn () => $this->snapshot(), 'metadata');
        DB::table('gym_role_publications')->delete();
        DB::table('roles')->whereNotNull('team_id')->delete();
        config()->set('permission.teams', false);
        (require database_path('migrations/2026_12_07_000002_prepare_scoped_role_uniqueness.php'))->down();
        $this->refused(fn () => $this->service()->plan(self::GYM), 'Prepared scoped uniqueness');
    }

    public function test_stale_plan_refuses_all_mutation(): void
    {
        $plan = $this->service()->plan(self::GYM);
        $this->edit('publication_primary', 'admin', []);
        $this->offline();
        $before = $this->state();
        $this->refused(fn () => $this->service()->publish(self::GYM, $plan['fingerprint']), 'plan changed');
        $this->assertSame($before, $this->state());
    }

    public function test_manual_drift_is_never_overwritten_or_exported(): void
    {
        $this->publish();
        $id = DB::table('roles')->where('team_id', 9)->where('name', 'admin')->value('id');
        DB::table('role_has_permissions')->where('role_id', $id)->delete();
        $this->edit('publication_primary', 'admin', []);
        $before = $this->state();
        $this->refused(fn () => $this->service()->plan(self::GYM), 'manual drift');
        $this->refused(fn () => $this->snapshot(), 'manual drift');
        $this->assertSame($before, $this->state());
    }

    public function test_publication_requires_both_team_mode_and_maintenance(): void
    {
        $plan = $this->service()->plan(self::GYM);
        $this->refused(fn () => $this->service()->publish(self::GYM, $plan['fingerprint']), 'coordinated maintenance');
        config()->set('permission.teams', true);
        $this->refused(fn () => $this->service()->publish(self::GYM, $plan['fingerprint']), 'coordinated maintenance');
        $this->offline();
        config()->set('permission.teams', false);
        $this->refused(fn () => $this->service()->publish(self::GYM, $plan['fingerprint']), 'team mode');
        $this->assertSame(0, DB::table('gym_role_publications')->count());
    }

    public function test_atomic_rollback_includes_grants_metadata_and_audit(): void
    {
        $before = $this->state();
        $this->offline();
        DB::beginTransaction();
        $this->publish();
        $this->assertSame(1, DB::table('activity_logs')->count());
        DB::rollBack();
        $this->assertSame($before, $this->state());
        Schema::drop('activity_logs');
        $plan = $this->service()->plan(self::GYM);
        try {
            $this->service()->publish(self::GYM, $plan['fingerprint']);
            $this->fail('Expected audit storage failure.');
        } catch (QueryException) {
            $this->assertSame(9, DB::table('roles')->count());
            $this->assertSame(0, DB::table('permissions')->count());
            $this->assertSame(0, DB::table('gym_role_publications')->count());
        }
    }

    public function test_bidirectional_transfer_maps_gym_and_role_ids_and_keeps_explicit_empty_grants(): void
    {
        DB::connection('mysql_second')->table('roles')->insert(['id' => 100, 'name' => 'spitak_probe', 'guard_name' => 'web', 'g_name' => 'super_admin']);
        $this->publish();
        $before = $this->state('mysql_second');
        $this->assertSame('created', $this->sync()['status']);
        $this->assertSame($before['users'], $this->state('mysql_second')['users']);
        $this->assertSame($before['model_has_roles'], $this->state('mysql_second')['model_has_roles']);
        $this->assertSame($this->snapshot(), $this->snapshot('mysql_second'));
        $this->assertSame(8, DB::connection('mysql_second')->table('roles')->where('team_id', 27)->count());
        $this->assertNotSame(DB::table('roles')->where('team_id', 9)->where('name', 'admin')->value('id'),
            DB::connection('mysql_second')->table('roles')->where('team_id', 27)->where('name', 'admin')->value('id'));
        $this->assertSame('unchanged', $this->sync()['status']);
        $this->edit('mysql_second', 'admin', []);
        DB::setDefaultConnection('mysql_second');
        $this->publish();
        DB::setDefaultConnection('publication_primary');
        $this->copyDraft('mysql_second', 'publication_primary');
        $this->assertSame('updated', $this->sync()['status']);
        $this->assertSame([], $this->snapshot()['roles']['admin']['permissions']);
        $this->assertSame($this->snapshot(), $this->snapshot('mysql_second'));
    }

    public function test_unsynchronized_draft_and_newer_target_block_transfer(): void
    {
        $this->publish();
        $this->sync();
        $this->edit('publication_primary', 'admin', []);
        $this->publish();
        $before = $this->state('mysql_second');
        $this->refused(fn () => $this->sync(), 'exact saved draft');
        $this->assertSame($before, $this->state('mysql_second'));
        $this->copyDraft('publication_primary', 'mysql_second');
        $this->sync();
        $this->edit('mysql_second', 'trainer', ['staff.profile.view']);
        DB::setDefaultConnection('mysql_second');
        $this->publish();
        DB::setDefaultConnection('publication_primary');
        $this->copyDraft('mysql_second', 'publication_primary');
        $before = $this->state('mysql_second');
        $this->refused(fn () => $this->sync('primary_to_secondary'), 'exact saved draft');
        $this->assertSame($before, $this->state('mysql_second'));
    }

    public function test_independent_equal_version_publications_do_not_overwrite_each_other(): void
    {
        $this->publish();
        $this->sync();
        $this->edit('publication_primary', 'admin', []);
        $this->publish();
        $this->edit('mysql_second', 'trainer', ['staff.profile.view']);
        DB::setDefaultConnection('mysql_second');
        $this->publish();
        DB::setDefaultConnection('publication_primary');
        $before = $this->state('mysql_second');
        $this->refused(fn () => $this->sync(), 'exact saved draft');
        $this->assertSame($before, $this->state('mysql_second'));
    }

    public function test_target_manual_drift_and_stale_receive_plan_are_not_overwritten(): void
    {
        $this->publish();
        $packet = $this->snapshot();
        $target = DB::connection('mysql_second');
        $plan = $this->service()->receivePlan($target, $packet);
        $id = $target->table('permissions')->insertGetId(['name' => 'staff.view', 'guard_name' => 'web']);
        $this->refused(fn () => $this->service()->receive($target, $packet, $plan['fingerprint']), 'plan changed');
        $this->sync();
        $admin = $target->table('roles')->where('team_id', 27)->where('name', 'admin')->value('id');
        $target->table('role_has_permissions')->where('role_id', $admin)->where('permission_id', $id)->delete();
        $before = $this->state('mysql_second');
        $this->refused(fn () => $this->sync(), 'manual drift');
        $this->assertSame($before, $this->state('mysql_second'));
    }

    public function test_same_draft_cannot_smuggle_changed_grants_outside_its_reviewed_scope(): void
    {
        $this->publish();
        $this->sync();
        $this->edit('publication_primary', 'admin', []);
        $this->publish();
        $this->copyDraft('publication_primary', 'mysql_second');
        $packet = $this->snapshot();
        $packet['roles']['trainer']['permissions'] = ['partners.view'];
        $packet['revision_history'][2] = app(GymRolePublicationSnapshot::class)->fingerprint($packet);
        $this->refused(fn () => $this->service()->receivePlan(DB::connection('mysql_second'), $packet), 'outside the reviewed');
    }

    public function test_cache_epoch_observes_received_grants_in_an_already_running_process(): void
    {
        $this->publish();
        $this->sync();
        DB::setDefaultConnection('mysql_second');
        $registrar = app(PermissionRegistrar::class);
        $registrar->teams = true;
        $id = DB::table('roles')->where('team_id', 27)->where('name', 'admin')->value('id');
        DB::table('users')->insert(['id' => 2, 'uuid' => '33333333-3333-4333-8333-333333333333', 'gym_id' => 27]);
        DB::table('model_has_roles')->insert(['role_id' => $id, 'model_id' => 2, 'model_type' => User::class, 'team_id' => 27]);
        $actor = User::query()->findOrFail(2);
        $context = app(GymPermissionContext::class);
        $context->forUser($actor, fn (User $current) => $this->assertTrue($current->hasPermissionTo('staff.view', 'web')));
        $oldKey = $registrar->cacheKey;
        DB::setDefaultConnection('publication_primary');
        $this->edit('publication_primary', 'admin', []);
        $this->publish();
        $this->copyDraft('publication_primary', 'mysql_second');
        $this->sync();
        DB::setDefaultConnection('mysql_second');
        $context->forUser($actor, fn (User $current) => $this->assertFalse($current->hasPermissionTo('staff.view', 'web')));
        $this->assertNotSame($oldKey, $registrar->cacheKey);
        $targetKey = $registrar->cacheKey;
        DB::setDefaultConnection('publication_primary');
        app(GymRolePublicationCache::class)->refresh();
        $this->assertNotSame($targetKey, $registrar->cacheKey);
    }

    public function test_legacy_mode_does_not_query_publication_storage_or_change_cache_key(): void
    {
        $key = app(PermissionRegistrar::class)->cacheKey;
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(GymRolePublicationCache::class)->refresh();
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame($key, app(PermissionRegistrar::class)->cacheKey);
    }

    public function test_saved_publication_prevents_destructive_rollback_and_hard_gym_deletion(): void
    {
        $this->publish();
        $this->refused(fn () => (require database_path('migrations/2026_12_08_000000_create_gym_role_publications_table.php'))->down(), 'Cannot drop');
        $this->expectException(QueryException::class);
        DB::table('gyms')->where('id', 9)->delete();
    }

    #[DataProvider('invalidPackets')]
    public function test_invalid_packets_never_mutate_target(string $case): void
    {
        $this->publish();
        $packet = $this->snapshot();
        switch ($case) {
            case 'owner': $packet['roles']['owner'] = $packet['roles']['admin'];
                break;
            case 'platform': $packet['roles']['admin']['permissions'][] = 'gyms.manage';
                break;
            case 'unknown': $packet['roles']['admin']['permissions'][] = 'missing.permission';
                break;
            case 'delegation': $packet['roles']['trainer']['g_name'] = 'owner';
                break;
            case 'duplicate': $packet['roles']['admin']['permissions'][] = 'staff.view';
                break;
            case 'history': $packet['revision_history'][1] = str_repeat('0', 64);
                break;
            case 'id': $packet['gym_id'] = 9;
                break;
            case 'scope': $packet['permission_scope'] = [];
                break;
        }
        $before = $this->state('mysql_second');
        $this->refused(fn () => $this->service()->receivePlan(DB::connection('mysql_second'), $packet), '');
        $this->assertSame($before, $this->state('mysql_second'));
    }

    public static function invalidPackets(): array
    {
        return array_map(fn ($case) => [$case], ['owner', 'platform', 'unknown', 'delegation', 'duplicate', 'history', 'id', 'scope']);
    }

    private function edit(string $connection, string $role, array $permissions): void
    {
        $db = DB::connection($connection);
        $codec = app(GymRoleDraftSnapshot::class);
        $before = $codec->decode($db->table('gym_role_drafts')->sole());
        $row = $before;
        $row['version']++;
        $row['roles'][$role]['permissions'] = $permissions;
        $row['revision_history'] = $codec->nextHistory($before, (object) $row);
        $db->table('gym_role_drafts')->update($codec->payload($row));
    }

    private function copyDraft(string $source, string $target): void
    {
        $row = (array) DB::connection($source)->table('gym_role_drafts')->sole();
        unset($row['id'], $row['gym_id']);
        DB::connection($target)->table('gym_role_drafts')->update($row);
    }

    private function offline(): void
    {
        config()->set('permission.teams', true);
        $maintenance = Mockery::mock(MaintenanceMode::class);
        $maintenance->shouldReceive('active')->andReturn(true);
        $this->app->instance(MaintenanceMode::class, $maintenance);
    }

    private function service(): GymRolePublicationService
    {
        return app(GymRolePublicationService::class);
    }

    private function publish(): array
    {
        $plan = $this->service()->plan(self::GYM);
        $this->offline();

        return $this->service()->publish(self::GYM, $plan['fingerprint']);
    }

    private function snapshot(?string $connection = null): array
    {
        return $this->service()->snapshot(DB::connection($connection), self::GYM);
    }

    /** Exercise shared two-database publication transport without adding SEV orchestration to SPITAK. */
    private function sync(string $direction = 'auto'): array
    {
        $primary = DB::getDefaultConnection();
        $first = $this->service()->snapshot(DB::connection($primary), self::GYM);
        $second = $this->service()->snapshot(DB::connection('mysql_second'), self::GYM);
        $reverse = $direction === 'secondary_to_primary' || ($direction === 'auto'
            && ($first === null || ($second !== null && $second['version'] > $first['version'])));
        $packet = $reverse ? $second : $first;
        $db = DB::connection($reverse ? $primary : 'mysql_second');
        $plan = $this->service()->receivePlan($db, $packet);

        return $this->service()->receive($db, $packet, $plan['fingerprint']);
    }

    private function state(?string $connection = null): array
    {
        $state = [];
        foreach (['users', 'roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'model_has_permissions',
            'gym_role_drafts', 'gym_role_publications', 'activity_logs'] as $table) {
            $state[$table] = DB::connection($connection)->table($table)->get()->toJson();
        }

        return $state;
    }

    private function refused(callable $work, string $message): void
    {
        try {
            $work();
            $this->fail('Expected refusal without mutation.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString($message, $error->getMessage());
        }
    }
}
