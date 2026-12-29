<?php

// Standalone fixture, deliberately outside PHPUnit's mandatory SQLite TestCase.
// Run only with tests/run-role-copy-mysql.sh (fresh tmpfs DB, network disabled).
use App\Models\GymRoleDraft;
use App\Models\User;
use App\Services\Access\GymAssignmentPlanService;
use App\Services\Access\GymPermissionContext;
use App\Services\Access\GymRoleCopyService;
use App\Services\Access\GymRoleAssignmentConversionService;
use App\Services\Access\GymRolePublicationService;
use App\Services\Access\ScopedUserRoleTransferService;
use App\Support\Access\GymRoleDraftSnapshot;
use App\Support\Access\GymRoleTemplate;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

if (getenv('SPORTCRM_ISOLATED_ROLE_COPY') !== 'yes' || getenv('DB_SOCKET') !== '/test-socket/mysql.sock'
    || getenv('DB_DATABASE') !== 'role_copy_rehearsal' || getenv('APP_ENV') !== 'testing') {
    throw new RuntimeException('Refusing to run outside the isolated role-copy fixture.');
}
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config()->set('database.connections.role_copy_rehearsal', [
    'driver' => 'mysql', 'host' => 'localhost', 'unix_socket' => '/test-socket/mysql.sock',
    'database' => 'role_copy_rehearsal', 'username' => 'root', 'password' => 'role-copy-rehearsal-only',
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
]);
DB::setDefaultConnection('role_copy_rehearsal');
config()->set('permission.teams', false);
config()->set('sync.enabled', false);
config()->set('cache.default', 'array');
if (Schema::getTables() !== []) {
    throw new RuntimeException('Expected an empty disposable database; refusing existing storage.');
}
$checks = 0;
$check = function (bool $condition, string $message) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$rejectDuplicate = function (callable $insert) use ($check): void {
    try {
        $insert();
        throw new RuntimeException('Expected a uniqueness violation.');
    } catch (QueryException $error) {
        $check($error->getCode() === '23000', 'Expected an integrity constraint violation.');
    }
};
$migration = fn (string $name) => require database_path('migrations/'.$name.'.php');
$migration('2026_03_31_120753_create_permission_tables')->up();
$migration('2026_04_08_104503_add_g_name_in_roles_table')->up();
$template = app(GymRoleTemplate::class)->snapshot();
foreach ($template['roles'] as $name => $definition) {
    DB::table('roles')->insert(['name' => $name, 'guard_name' => 'web', 'g_name' => $definition['g_name']]);
}
DB::table('roles')->insert(['name' => 'owner', 'guard_name' => 'web', 'g_name' => 'owner']);
$adminId = DB::table('roles')->where('name', 'admin')->value('id');
DB::table('model_has_roles')->insert(['role_id' => $adminId, 'model_type' => App\Models\User::class, 'model_id' => 5]);
$migration('2026_12_04_000001_prepare_gym_role_scope_columns')->up();
$unique = $migration('2026_12_07_000002_prepare_scoped_role_uniqueness');
$unique->up();
$check((int) DB::table('roles')->where('id', $adminId)->value('scope_key') === 0, 'Global scope key must be zero.');
$rejectDuplicate(fn () => DB::table('roles')->insert(['name' => 'admin', 'guard_name' => 'web', 'g_name' => 'super_admin']));
$rejectDuplicate(fn () => DB::table('roles')->insert(['name' => 'OWNER', 'guard_name' => 'web', 'g_name' => 'owner']));
foreach ([9, 27] as $scope) {
    DB::table('roles')->insert(['name' => 'scope_probe', 'guard_name' => 'web', 'g_name' => 'super_admin', 'team_id' => $scope]);
}
$rejectDuplicate(fn () => DB::table('roles')->insert(['name' => 'scope_probe', 'guard_name' => 'web', 'g_name' => 'super_admin', 'team_id' => 9]));
$check(DB::table('roles')->where('name', 'scope_probe')->count() === 2, 'Names must be independent across gyms.');
try {
    $unique->down();
    throw new RuntimeException('Rollback must refuse populated scopes.');
} catch (RuntimeException $error) {
    $check(str_contains($error->getMessage(), 'empty prepared permission scopes'), 'Rollback should preserve scoped roles.');
}
DB::table('roles')->where('name', 'scope_probe')->delete();
$unique->down();
$check(! Schema::hasColumn('roles', 'scope_key'), 'Empty-scope rollback must restore the original schema.');
$unique->up();
$check(DB::table('model_has_roles')->where('role_id', $adminId)->whereNull('team_id')->count() === 1, 'Migration must retain legacy assignments.');
Schema::create('gyms', function (Blueprint $table): void {
    $table->id(); $table->uuid('uuid')->unique(); $table->string('name'); $table->timestamps(); $table->softDeletes();
});
Schema::create('users', function (Blueprint $table): void {
    $table->id(); $table->uuid('uuid')->unique(); $table->unsignedBigInteger('gym_id')->nullable(); $table->unsignedBigInteger('version')->default(1); $table->boolean('active')->default(true); $table->softDeletes();
});
$migration('2026_07_31_000001_create_activity_logs_table')->up();
$migration('2026_12_07_000000_create_gym_role_drafts_table')->up();
$migration('2026_12_07_000001_add_revision_history_to_gym_role_drafts')->up();
$migration('2026_12_08_000000_create_gym_role_publications_table')->up();
$migration('2026_12_09_000001_create_gym_role_assignment_conversions_table')->up();
$uuids = [9 => 'a29bc8af-3c2f-46d7-a917-71a31a2d097d', 27 => 'b29bc8af-3c2f-46d7-a917-71a31a2d097d'];
foreach ($uuids as $gymId => $uuid) {
    DB::table('gyms')->insert(['id' => $gymId, 'uuid' => $uuid, 'name' => 'Fixture']);
    $roles = $template['roles'];
    if ($gymId === 27) {
        $roles['admin']['permissions'] = [];
    }
    $draft = new GymRoleDraft;
    $draft->forceFill(['gym_id' => $gymId, 'uuid' => (string) Str::uuid(), 'version' => 1,
        'template_key' => $template['key'], 'template_version' => $template['version'], 'guard_name' => 'web',
        'modules' => $template['modules'], 'permission_scope' => $template['permission_scope'], 'roles' => $roles]);
    $snapshot = app(GymRoleDraftSnapshot::class)->decode((object) $draft->getAttributes());
    $draft->forceFill(['revision_history' => $snapshot['revision_history']])->saveQuietly();
}
$copies = app(GymRoleCopyService::class);
$plans = array_map(fn ($uuid) => $copies->plan($uuid), $uuids);
$check(DB::table('roles')->count() === 9, 'Planning must not create roles.');
$check(DB::table('permissions')->count() === 0, 'Planning must not create permissions.');
config()->set('permission.teams', true);
$app->instance(MaintenanceMode::class, new class implements MaintenanceMode {
    public function activate(array $payload): void {}
    public function deactivate(): void {}
    public function active(): bool { return true; }
    public function data(): array { return []; }
});
foreach ($plans as $gymId => $plan) {
    $result = $copies->initialize($uuids[$gymId], $plan['draft']['uuid'], $plan['draft']['version'], $plan['fingerprint']);
    $check($result['status'] === 'created' && count($result['roles']) === 8, 'Expected eight independent role copies.');
    $check($copies->initialize($uuids[$gymId], $plan['draft']['uuid'], $plan['draft']['version'], $plan['fingerprint'])['status'] === 'unchanged', 'Initialization must be idempotent.');
}
$check(DB::table('roles')->count() === 25, 'Expected nine retained global and sixteen new scoped roles.');
$check(DB::table('model_has_roles')->count() === 1 && DB::table('model_has_roles')->whereNull('team_id')->count() === 1, 'Employee assignments must remain unchanged.');
$check(DB::table('model_has_permissions')->count() === 0, 'No direct grants may be added.');
$check(DB::table('roles')->where('name', 'owner')->whereNotNull('team_id')->count() === 0, 'Owner must remain global.');
foreach ([9 => 8, 27 => 0] as $gymId => $count) {
    $id = DB::table('roles')->where('team_id', $gymId)->where('name', 'admin')->value('id');
    $check(DB::table('role_has_permissions')->where('role_id', $id)->count() === $count, 'Per-gym draft grants must remain independent.');
}
$check(DB::table('activity_logs')->where('action', 'gym.role_copies_initialized')->count() === 2, 'Only actual initialization should be audited.');
$publications = app(GymRolePublicationService::class);
foreach ($uuids as $gymId => $uuid) {
    $publicationPlan = $publications->plan($uuid);
    $check($publications->publish($uuid, $publicationPlan['fingerprint'])['status'] === 'created', 'Exact unassigned copies must be adoptable by a publication.');
    $repeatPlan = $publications->plan($uuid);
    $check($publications->publish($uuid, $repeatPlan['fingerprint'])['status'] === 'unchanged', 'Publication must be idempotent.');
    $check($publications->snapshot(DB::connection(), $uuid)['version'] === 1, 'Stored JSON history must validate under MySQL object key ordering.');
}
$check(DB::table('roles')->count() === 25, 'Publishing existing copies must retain local role IDs.');

// Exercise the real guarded converter on this disposable schema only.
DB::table('users')->insert([
    ['id' => 5, 'uuid' => (string) Str::uuid(), 'gym_id' => 9],
    ['id' => 6, 'uuid' => (string) Str::uuid(), 'gym_id' => null],
]);
$ownerRole = DB::table('roles')->whereNull('team_id')->where('name', 'owner')->value('id');
DB::table('model_has_roles')->insert(['role_id' => $ownerRole, 'model_type' => User::class, 'model_id' => 6, 'team_id' => null]);
$assignmentPlans = app(GymAssignmentPlanService::class);
$conversions = app(GymRoleAssignmentConversionService::class);
$conversionPlan = $conversions->plan($uuids[9]);
$beforeConversion = DB::table('model_has_roles')->orderBy('model_id')->get()->toJson();
$profilesBeforeConversion = DB::table('users')->orderBy('id')->get()->toJson();
DB::beginTransaction();
$check($conversions->convert($uuids[9], $conversionPlan['fingerprint'])['status'] === 'converted', 'Real employee conversion must succeed.');
$check(DB::table('gym_role_assignment_conversions')->sole()->state === 'converted', 'Conversion receipt must be atomic with pivots.');
$repeatConversion = $conversions->plan($uuids[9]);
$check($conversions->convert($uuids[9], $repeatConversion['fingerprint'])['status'] === 'unchanged', 'Identical conversion retries must be no-ops under MySQL JSON ordering.');
$rollbackConversion = $conversions->plan($uuids[9], true);
$check($conversions->rollback($uuids[9], $rollbackConversion['fingerprint'])['status'] === 'rolled_back', 'Reviewed conversion rollback must succeed.');
$check($beforeConversion === DB::table('model_has_roles')->orderBy('model_id')->get()->toJson(), 'Rollback must restore exact original role IDs and scopes.');
$check($profilesBeforeConversion === DB::table('users')->orderBy('id')->get()->toJson(), 'Conversion and rollback must preserve profiles and versions.');
$repeatRollback = $conversions->plan($uuids[9], true);
$check($conversions->rollback($uuids[9], $repeatRollback['fingerprint'])['status'] === 'unchanged', 'Rollback retries must retain history without extra audit.');
DB::rollBack();
$check(DB::table('gym_role_assignment_conversions')->count() === 0, 'Outer rollback must remove both receipt revisions.');
$check(DB::table('activity_logs')->whereIn('action', ['gym.role_assignments_converted', 'gym.role_assignments_rolled_back'])->count() === 0, 'Outer rollback must remove conversion audits.');
$beforePivots = DB::table('model_has_roles')->orderBy('model_id')->get()->toJson();
$assignmentPlan = $assignmentPlans->plan($uuids[9]);
$check($assignmentPlan['mapping_ready'] && ! $assignmentPlan['cutover_ready'], 'Mapping readiness must not imply cutover readiness.');
$check($assignmentPlan['summary']['would_move_role_assignments'] === 1, 'Legacy admin must map to its gym role.');
$check($assignmentPlan['summary']['owners_retained'] === 1, 'Global owner must remain unchanged in the plan.');
$mapping = collect($assignmentPlan['users'])->firstWhere('user_id', 5)['roles'][0];
$check($mapping['source_role_id'] === (int) $adminId && $mapping['target_identity']['gym_uuid'] === $uuids[9], 'Plan must use explicit portable gym identity.');
$check($beforePivots === DB::table('model_has_roles')->orderBy('model_id')->get()->toJson(), 'Assignment planning must not write pivots.');
$check($assignmentPlan['fingerprint'] === $assignmentPlans->plan($uuids[9])['fingerprint'], 'Unchanged MySQL data must produce a stable local plan.');
$gymAdmin = DB::table('roles')->where('team_id', 9)->where('name', 'admin')->value('id');
$conversionPlan = $conversions->plan($uuids[9]);
$check($conversions->convert($uuids[9], $conversionPlan['fingerprint'])['status'] === 'converted', 'Fresh rehearsal after outer rollback must commit one receipt.');
$converted = $assignmentPlans->plan($uuids[9]);
$check($converted['summary']['already_scoped_role_assignments'] === 1 && $converted['summary']['would_move_role_assignments'] === 0, 'Converted fixture links must be recognized without another migration.');
$check($assignmentPlan['fingerprint'] !== $converted['fingerprint'], 'Changed assignment data must invalidate the review fingerprint.');
DB::table('model_has_roles')->where('model_id', 5)->update(['team_id' => 27]);
$check(! $assignmentPlans->plan($uuids[9])['mapping_ready'], 'A mismatched pivot scope must block mapping readiness.');
DB::table('model_has_roles')->where('model_id', 5)->update(['team_id' => 9]);
$directId = DB::table('permissions')->where('name', 'staff.view')->where('guard_name', 'web')->value('id');
DB::table('model_has_permissions')->insert(['permission_id' => $directId, 'model_type' => User::class, 'model_id' => 5, 'team_id' => null]);
$directPlan = $assignmentPlans->plan($uuids[9]);
$check(! $directPlan['mapping_ready'] && $directPlan['summary']['direct_permissions_requiring_review'] === 1, 'Even known direct grants require an explicit migration decision.');
DB::table('model_has_permissions')->delete();
app(PermissionRegistrar::class)->teams = true;
app(PermissionRegistrar::class)->forgetCachedPermissions();
$context = app(GymPermissionContext::class);
$staff = User::query()->findOrFail(5);
$owner = User::query()->findOrFail(6);
setPermissionsTeamId(27);
$context->forUser($staff, function (User $current, bool $isOwner) use ($check): void {
    $check(getPermissionsTeamId() === 9 && ! $isOwner, 'Actor context must use the stored local gym.');
    $check($current->hasRole('admin', 'web'), 'Scoped Spatie role read must see the correct gym copy.');
    $check($current->hasPermissionTo('staff.view', 'web'), 'Scoped Spatie permission read must see the reviewed grant.');
});
$check(getPermissionsTeamId() === 27, 'An explicit scope must restore its parent.');
$check(! $staff->relationLoaded('roles'), 'Escaped role relations must be cleared.');
$context->forUser($owner, function (User $current, bool $isOwner) use ($check): void {
    $check($isOwner && getPermissionsTeamId() === null, 'Platform owner must use global context.');
    $check($current->hasRole('owner', 'web'), 'Global owner assignment must remain visible.');
});
$check(getPermissionsTeamId() === 27, 'Owner checks must restore the caller context.');
$context->isolated(function () use ($check): void {
    $check(getPermissionsTeamId() === null, 'A new execution boundary must discard unmanaged ambient context.');
    setPermissionsTeamId(999);
});
$check(getPermissionsTeamId() === null, 'Execution cleanup must discard context left by a callback.');
$transfer = app(ScopedUserRoleTransferService::class);
$db = DB::connection();
$packet = $transfer->snapshot($db, $staff->uuid);
$check($packet['roles'][0]['identity']['gym_uuid'] === $uuids[9], 'Transfer packets must contain portable gym identity.');
$usersBefore = DB::table('users')->orderBy('id')->get()->toJson();
$rolesBefore = DB::table('roles')->orderBy('id')->get()->toJson();
$grantsBefore = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toJson();
$trainerId = DB::table('roles')->where('team_id', 9)->where('name', 'trainer')->value('id');
DB::table('model_has_roles')->where('model_id', 5)->where('model_type', User::class)->update(['role_id' => $trainerId]);
$transferPlan = $transfer->plan($db, $packet);
$check($transferPlan['would_change'] && $transferPlan['assignments'][0]['role_id'] === (int) $gymAdmin, 'Local transfer plan must resolve the correct gym admin.');
$db->beginTransaction();
$transfer->apply($db, $packet, $transferPlan['fingerprint']);
$check(DB::table('activity_logs')->where('action', 'user.scoped_roles_transferred')->count() === 1, 'Assignment audit must share the target transaction.');
$db->rollBack();
$check((int) DB::table('model_has_roles')->where('model_id', 5)->value('role_id') === (int) $trainerId, 'Outer rollback must restore the original role.');
$check(DB::table('activity_logs')->where('action', 'user.scoped_roles_transferred')->count() === 0, 'Outer rollback must remove the assignment audit.');
$result = $transfer->apply($db, $packet, $transferPlan['fingerprint']);
$check($result['status'] === 'updated', 'Prepared offline assignment transfer must succeed.');
$check((int) DB::table('model_has_roles')->where('model_id', 5)->value('role_id') === (int) $gymAdmin, 'Transfer must retain the resolved target role ID.');
$check((int) DB::table('model_has_roles')->where('model_id', 5)->value('team_id') === 9, 'Transfer must write the correct local pivot scope.');
$fresh = $transfer->plan($db, $packet);
$check($transfer->apply($db, $packet, $fresh['fingerprint'])['status'] === 'unchanged', 'Fresh identical retries must not rewrite assignments.');
$check(DB::table('activity_logs')->where('action', 'user.scoped_roles_transferred')->count() === 1, 'Identical retries must not duplicate audit.');
$check($usersBefore === DB::table('users')->orderBy('id')->get()->toJson(), 'Role transfer must not change profiles or user versions.');
$check($rolesBefore === DB::table('roles')->orderBy('id')->get()->toJson(), 'Role transfer must not create or update role definitions.');
$check($grantsBefore === DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toJson(), 'Role transfer must not overwrite role grants.');
$draftCodec = app(GymRoleDraftSnapshot::class);
$draftRow = DB::table('gym_role_drafts')->where('gym_id', 9)->first();
$beforeDraft = $draftCodec->decode($draftRow);
$nextDraft = $beforeDraft;
$nextDraft['version']++;
$nextDraft['roles']['admin']['permissions'] = [];
$nextDraft['revision_history'] = $draftCodec->nextHistory($beforeDraft, (object) $nextDraft);
DB::table('gym_role_drafts')->where('gym_id', 9)->update($draftCodec->payload($nextDraft));
$pivotsBeforePublication = DB::table('model_has_roles')->orderBy('model_id')->get()->toJson();
$keyBeforePublication = app(PermissionRegistrar::class)->cacheKey;
$nextPublication = $publications->plan($uuids[9]);
$check($publications->publish($uuids[9], $nextPublication['fingerprint'])['status'] === 'updated', 'A descendant draft must publish new role grants.');
$check((int) DB::table('roles')->where('team_id', 9)->where('name', 'admin')->value('id') === (int) $gymAdmin, 'Publication must retain assigned role IDs.');
$check($pivotsBeforePublication === DB::table('model_has_roles')->orderBy('model_id')->get()->toJson(), 'Publication must not rewrite employee assignments.');
$check($usersBefore === DB::table('users')->orderBy('id')->get()->toJson(), 'Publication must not modify profiles.');
$context->forUser($staff, function (User $current) use ($check): void {
    $check(! $current->hasPermissionTo('staff.view', 'web'), 'The next permission context must discard the cached revoked grant.');
});
$check($keyBeforePublication !== app(PermissionRegistrar::class)->cacheKey, 'Committed publication must change the local permission cache epoch.');
$check($publications->snapshot(DB::connection(), $uuids[9])['version'] === 2, 'Next publication must have its own increasing version.');
$check(DB::table('activity_logs')->where('action', 'gym.roles_published')->count() === 3, 'Publication audit must record only actual changes.');
try {
    $conversions->plan($uuids[9], true);
    throw new RuntimeException('Rollback must refuse a newer role publication.');
} catch (RuntimeException $error) {
    $check(str_contains($error->getMessage(), 'receipt no longer matches'), 'Published role changes must invalidate the old rollback receipt.');
}
echo 'MySQL '.DB::selectOne('SELECT VERSION() AS version')->version.': '.$checks.' role-copy/context/assignment/transfer/publication/conversion checks passed; disposable database only.'.PHP_EOL;
