<?php

namespace App\Services\Access;

use App\Models\Gym;
use App\Models\GymRoleDraft;
use App\Services\Audit\ActivityLogService;
use App\Support\Access\AccessCatalog;
use App\Support\Access\GymRoleDraftSnapshot;
use App\Support\Access\GymRoleIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

/** Offline cutover building block. No HTTP route, apply command or assignment writer. */
class GymRoleCopyService
{
    public function __construct(
        private readonly GymRoleDraftSnapshot $snapshots,
        private readonly AccessCatalog $catalog,
        private readonly ActivityLogService $audit,
    ) {}

    /** Read-only preview; a saved, valid draft is required, never a template fallback. */
    public function plan(string $gymUuid): array
    {
        return $this->build($this->gym($gymUuid));
    }

    /**
     * Explicit internal initialization for the future coordinated cutover.
     * No caller in current HTTP, jobs, seeds, commands or draft-save code.
     */
    public function initialize(string $gymUuid, string $draftUuid, int $draftVersion, string $fingerprint): array
    {
        if (! config('permission.teams') || ! app()->isDownForMaintenance()) {
            throw new RuntimeException('Gym role copies require team mode and coordinated maintenance; no live caller is enabled.');
        }

        return DB::transaction(function () use ($gymUuid, $draftUuid, $draftVersion, $fingerprint): array {
            $gym = $this->gym($gymUuid, true);
            $plan = $this->build($gym, true);
            if (! $plan['schema_ready']) {
                throw new RuntimeException('Scoped role uniqueness must be prepared before creating copies.');
            }
            if ($draftVersion < 1 || $plan['draft']['uuid'] !== $draftUuid || $plan['draft']['version'] !== $draftVersion
                || ! hash_equals($plan['fingerprint'], $fingerprint)) {
                throw new RuntimeException('Role copy plan changed; review a fresh plan before initializing.');
            }
            if ($plan['would_create_roles'] === 0) {
                return ['status' => 'unchanged', 'roles' => $plan['roles']];
            }
            $tables = config('permission.table_names');
            $permissionKey = config('permission.column_names.permission_pivot_key') ?: 'permission_id';
            $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
            $now = now();
            foreach ($plan['permissions_to_create'] as $name) {
                DB::table($tables['permissions'])->insert(['name' => $name, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
            }
            $permissions = DB::table($tables['permissions'])->where('guard_name', 'web')->get()->keyBy('name');
            $roles = [];
            foreach ($plan['roles'] as $role) {
                $id = DB::table($tables['roles'])->insertGetId(['name' => $role['identity']['name'], 'guard_name' => 'web',
                    'g_name' => $role['g_name'], 'team_id' => $gym->id, 'created_at' => $now, 'updated_at' => $now]);
                foreach ($role['permissions'] as $permission) {
                    DB::table($tables['role_has_permissions'])->insert([$roleKey => $id, $permissionKey => $permissions[$permission]->id]);
                }
                $roles[] = [...$role, 'role_id' => $id];
            }
            $this->audit->log(action: 'gym.role_copies_initialized', message: 'Gym role copies prepared without employee assignments.',
                entity: $gym, changes: [['field' => 'gym_roles', 'old' => null, 'new' => $roles]],
                meta: ['draft_uuid' => $draftUuid, 'draft_version' => $draftVersion, 'plan_fingerprint' => $fingerprint,
                    'employee_assignments_changed' => false], gymId: $gym->id);
            DB::afterCommit(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());

            return ['status' => 'created', 'roles' => $roles];
        }, 3);
    }

    private function gym(string $uuid, bool $lock = false): Gym
    {
        if (! Str::isUuid($uuid) || config('permission.column_names.team_foreign_key') !== 'team_id'
            || config('permission.table_names.roles') !== 'roles') {
            throw new RuntimeException('Expected a gym UUID and the prepared role scope configuration.');
        }
        $gyms = Gym::query()->where('uuid', strtolower($uuid))->when($lock, fn ($query) => $query->lockForUpdate())->limit(2)->get();
        if ($gyms->count() !== 1 || $gyms->first()->id < 1) {
            throw new RuntimeException('Expected exactly one existing non-deleted gym.');
        }

        return $gyms->first();
    }

    private function build(Gym $gym, bool $lock = false): array
    {
        $tables = config('permission.table_names');
        $schema = DB::getSchemaBuilder();
        if (! $schema->hasColumn($tables['roles'], 'team_id') || ! $schema->hasColumn('gym_role_drafts', 'revision_history')) {
            throw new RuntimeException('Prepared role scope and draft history storage are required.');
        }
        $draft = GymRoleDraft::query()->where('gym_id', $gym->id)->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if ($draft === null) {
            throw new RuntimeException('Save and synchronize the gym role draft before planning copies.');
        }
        $snapshot = $this->snapshots->decode((object) $draft->getAttributes());
        $scopeIndex = collect($schema->getIndexes($tables['roles']))->contains(fn ($index) => $index['unique']
            && $index['columns'] === ['scope_key', 'name', 'guard_name']);
        $oldIndex = collect($schema->getIndexes($tables['roles']))->contains(fn ($index) => $index['unique']
            && $index['columns'] === ['name', 'guard_name']);
        $ready = $schema->hasColumn($tables['roles'], 'scope_key') && $scopeIndex && ! $oldIndex;
        $allRoles = DB::table($tables['roles'])->when($lock, fn ($query) => $query->lockForUpdate())->get();
        if ($allRoles->contains(fn ($role) => strcasecmp($role->name, 'owner') === 0 && $role->team_id !== null)) {
            throw new RuntimeException('Scoped owner roles require review before preparing copies.');
        }
        $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $permissionKey = config('permission.column_names.permission_pivot_key') ?: 'permission_id';
        $grants = DB::table($tables['role_has_permissions'].' as rp')
            ->leftJoin($tables['permissions'].' as p', 'p.id', '=', 'rp.'.$permissionKey)
            ->get(['rp.'.$roleKey.' as role_id', 'p.id', 'p.name', 'p.guard_name'])->groupBy('role_id');
        $copies = $allRoles->filter(fn ($role) => $role->team_id !== null && (int) $role->team_id === (int) $gym->id);
        if ($copies->contains(fn ($role) => $role->guard_name !== 'web' || ! isset($snapshot['roles'][$role->name]))) {
            throw new RuntimeException('Unexpected scoped roles require review; copies cannot replace them.');
        }
        if ($copies->isNotEmpty() && $copies->count() !== count($snapshot['roles'])) {
            throw new RuntimeException('Partial gym role copies require review; no automatic repair is performed.');
        }
        $roles = [];
        $required = [];
        $definitions = $snapshot['roles'];
        ksort($definitions, SORT_STRING); // JSON object order differs between MySQL and SQLite.
        foreach ($definitions as $name => $definition) {
            $legacy = $allRoles->filter(fn ($role) => $role->team_id === null && $role->name === $name && $role->guard_name === 'web');
            if ($legacy->count() !== 1 || $legacy->first()->g_name !== $definition['g_name']) {
                throw new RuntimeException('Legacy role identity/delegation differs from the reviewed draft.');
            }
            $permissions = $definition['permissions'];
            foreach ($grants->get($legacy->first()->id, collect()) as $grant) {
                $module = $grant->id === null ? null : $this->catalog->moduleForPermission($grant->name);
                if ($module === null || $grant->guard_name !== 'web' || $this->catalog->module($module)['assignment_scope'] !== 'gym') {
                    throw new RuntimeException('Unknown, platform or other-guard legacy grants require an explicit migration decision.');
                }
                if (! in_array($grant->name, $snapshot['permission_scope'], true)) {
                    $permissions[] = $grant->name; // Preserve already granted gym permissions outside the reviewed module.
                }
            }
            $permissions = array_values(array_unique($permissions));
            sort($permissions, SORT_STRING);
            $copy = $copies->filter(fn ($role) => $role->name === $name && $role->guard_name === 'web');
            if ($copies->isNotEmpty()) {
                if ($copy->count() !== 1 || $copy->first()->g_name !== $definition['g_name']) {
                    throw new RuntimeException('Existing gym role identity/delegation differs; initialization cannot overwrite it.');
                }
                $existing = $grants->get($copy->first()->id, collect());
                $names = $existing->pluck('name')->sort(SORT_STRING)->values()->all();
                if ($existing->contains(fn ($grant) => $grant->id === null || $grant->guard_name !== 'web') || $names !== $permissions) {
                    throw new RuntimeException('Existing gym role grants differ; initialization cannot overwrite manual settings.');
                }
            }
            $required = [...$required, ...$permissions];
            $roles[] = ['identity' => GymRoleIdentity::gym($gym->uuid, $name)->toArray(),
                'legacy_role_id' => (int) $legacy->first()->id, 'role_id' => $copy->isEmpty() ? null : (int) $copy->first()->id,
                'g_name' => $definition['g_name'], 'permissions' => $permissions];
        }
        $definitions = DB::table($tables['permissions'])->get();
        $missing = [];
        foreach (array_unique($required) as $permission) {
            $matches = $definitions->filter(fn ($row) => strcasecmp($row->name, $permission) === 0 && strcasecmp($row->guard_name, 'web') === 0);
            if ($matches->isEmpty()) {
                $missing[] = $permission;
            } elseif ($matches->count() !== 1 || $matches->first()->name !== $permission || $matches->first()->guard_name !== 'web') {
                throw new RuntimeException('Ambiguous permission spelling/guard requires review.');
            }
        }
        sort($missing, SORT_STRING);
        $fingerprint = hash('sha256', json_encode(['gym_uuid' => strtolower($gym->uuid),
            'draft' => $this->snapshots->fingerprint($snapshot),
            'roles' => array_map(fn ($role) => array_intersect_key($role, array_flip(['identity', 'g_name', 'permissions'])), $roles)], JSON_THROW_ON_ERROR));

        return ['mode' => 'read_only_plan', 'gym_uuid' => $gym->uuid, 'schema_ready' => $ready,
            'draft' => ['uuid' => $draft->uuid, 'version' => $draft->version], 'fingerprint' => $fingerprint,
            'roles' => $roles, 'permissions_to_create' => $missing, 'would_create_roles' => $copies->isEmpty() ? count($roles) : 0,
            'write_requirements' => ['scoped_role_uniqueness', 'permission_teams', 'coordinated_maintenance_and_stopped_writers'],
            'employee_assignments_changed' => false];
    }
}
