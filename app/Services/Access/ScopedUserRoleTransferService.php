<?php

namespace App\Services\Access;

use App\Models\User;
use App\Support\Access\AccessCatalog;
use App\Support\Access\GymRoleIdentity;
use App\Support\Access\GymRoleTemplate;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

/** Guarded offline role transfer, also used by SEV's prepared scoped user aggregate adapter. */
class ScopedUserRoleTransferService
{
    public function __construct(
        private readonly RoleIdentityResolver $identities,
        private readonly AccessCatalog $catalog,
    ) {}

    /** Read one existing, already-converted account. No numeric IDs leave this packet. */
    public function snapshot(ConnectionInterface $db, string $userUuid): array
    {
        return $this->read($db, $userUuid)['snapshot'];
    }

    public function fingerprint(array $packet): string
    {
        return $this->hash($this->normalize($packet));
    }

    /** Read-only: target account, gym and all role definitions must already exist. */
    public function plan(ConnectionInterface $target, array $packet): array
    {
        return $this->build($target, $this->normalize($packet));
    }

    /** Rehearsal/cutover only. The aggregate caller must authorize and sync the profile first. */
    public function apply(ConnectionInterface $target, array $packet, string $expectedPlan): array
    {
        if (! config('permission.teams') || ! app()->isDownForMaintenance()) {
            throw new RuntimeException('Scoped role transfer requires team mode and coordinated maintenance.');
        }

        return $this->applyPacket($target, $packet, $expectedPlan);
    }

    /** Called by the aggregate adapter after publication/profile reconciliation. */
    public function applyReviewed(ConnectionInterface $target, array $packet, string $expectedPlan): array
    {
        if (! config('permission.teams')) {
            throw new RuntimeException('Reviewed role transfer requires permission teams.');
        }
        app(ScopedPermissionState::class)->assertPrepared($target);

        return $this->applyPacket($target, $packet, $expectedPlan);
    }

    private function applyPacket(ConnectionInterface $target, array $packet, string $expectedPlan): array
    {
        $packet = $this->normalize($packet);

        return $target->transaction(function () use ($target, $packet, $expectedPlan): array {
            $plan = $this->build($target, $packet, true);
            if (! hash_equals($plan['fingerprint'], $expectedPlan)) {
                throw new RuntimeException('Scoped role transfer plan changed; review a fresh plan.');
            }
            if (! $plan['would_change']) {
                return ['status' => 'unchanged', 'user_uuid' => $packet['user']['uuid']];
            }
            $table = config('permission.table_names.model_has_roles');
            $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
            $modelKey = config('permission.column_names.model_morph_key', 'model_id');
            $morph = (new User)->getMorphClass();
            $target->table($table)->where($modelKey, $plan['target_user_id'])->where('model_type', $morph)->delete();
            foreach ($plan['assignments'] as $assignment) {
                $target->table($table)->insert([$roleKey => $assignment['role_id'], $modelKey => $plan['target_user_id'],
                    'model_type' => $morph, 'team_id' => $assignment['team_id']]);
            }
            // Write on the explicit target connection; auth IDs from the other DB are never audit actors.
            $target->table('activity_logs')->insert([
                'gym_id' => $plan['target_gym_id'], 'user_id' => null, 'action' => 'user.scoped_roles_transferred',
                'loggable_type' => User::class, 'loggable_id' => $plan['target_user_id'],
                'message' => 'Scoped employee roles transferred after profile reconciliation.',
                'changes' => json_encode([['field' => 'roles', 'old' => $plan['previous_roles'], 'new' => $packet['roles']]], JSON_THROW_ON_ERROR),
                'meta' => json_encode(['system_transfer' => true, 'actor_is_owner' => false, 'user_uuid' => $packet['user']['uuid'],
                    'snapshot_fingerprint' => $plan['snapshot_fingerprint'], 'plan_fingerprint' => $expectedPlan], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $target->afterCommit(function (): void {
                if (app()->resolved(PermissionRegistrar::class)) {
                    app(PermissionRegistrar::class)->forgetWildcardPermissionIndex();
                }
            });

            return ['status' => 'updated', 'user_uuid' => $packet['user']['uuid']];
        }, 3);
    }

    private function build(ConnectionInterface $db, array $packet, bool $lock = false): array
    {
        $current = $this->read($db, $packet['user']['uuid'], $lock);
        if ($current['snapshot']['user'] !== $packet['user']) {
            throw new RuntimeException('Reconcile the same user profile version, gym and status before transferring roles.');
        }
        $owner = fn (array $roles): bool => count($roles) === 1 && $roles[0]['identity']['scope'] === 'platform';
        if ($owner($packet['roles']) !== $owner($current['snapshot']['roles'])) {
            throw new RuntimeException('Platform owner promotion or removal requires a separate explicit operation.');
        }
        $assignments = [];
        foreach ($packet['roles'] as $role) {
            $identity = $this->identity($role['identity']);
            $definition = $this->definition($db, $identity, $lock);
            if ($definition['role'] !== $role) {
                throw new RuntimeException('Target role grants or delegation differ; synchronize reviewed role definitions first.');
            }
            $assignments[] = ['role_id' => $definition['id'], 'team_id' => $identity->gymUuid === null ? null : $current['gym_id']];
        }
        $plan = ['user_uuid' => $packet['user']['uuid'], 'target_user_id' => $current['id'], 'target_gym_id' => $current['gym_id'],
            'snapshot_fingerprint' => $this->hash($packet), 'target_fingerprint' => $this->hash($current['snapshot']),
            'previous_roles' => $current['snapshot']['roles'], 'assignments' => $assignments,
            'would_change' => $packet['roles'] !== $current['snapshot']['roles']];
        $plan['fingerprint'] = $this->hash($plan);

        return $plan;
    }

    private function read(ConnectionInterface $db, string $uuid, bool $lock = false): array
    {
        $this->assertPrepared($db);
        if (! Str::isUuid($uuid)) {
            throw new RuntimeException('Expected an existing user UUID.');
        }
        $users = $db->table('users')->whereRaw('LOWER(uuid) = ?', [strtolower($uuid)])
            ->when($lock, fn ($query) => $query->lockForUpdate())->limit(2)->get(['id', 'uuid', 'gym_id', 'version', 'active', 'deleted_at']);
        if ($users->count() !== 1) {
            throw new RuntimeException('Expected exactly one existing user; accounts are never created by role transfer.');
        }
        $user = $users->first();
        if ((int) $user->id < 1) {
            throw new RuntimeException('Expected a positive existing local user identity.');
        }
        $gymUuid = null;
        if ($user->gym_id !== null) {
            $gym = $db->table('gyms')->where('id', $user->gym_id)->whereNull('deleted_at')
                ->when($lock, fn ($query) => $query->lockForUpdate())->first();
            if ($gym === null || (int) $gym->id < 1 || ! Str::isUuid((string) $gym->uuid)
                || $db->table('gyms')->whereRaw('LOWER(uuid) = ?', [strtolower($gym->uuid)])->count() !== 1) {
                throw new RuntimeException('User gym must have a unique existing non-deleted identity.');
            }
            $gymUuid = strtolower($gym->uuid);
        }
        $modelKey = config('permission.column_names.model_morph_key', 'model_id');
        $morph = (new User)->getMorphClass();
        $direct = $db->table(config('permission.table_names.model_has_permissions'))->where($modelKey, $user->id)->where('model_type', $morph)
            ->when($lock, fn ($query) => $query->lockForUpdate())->get();
        if ($direct->isNotEmpty()) {
            throw new RuntimeException('Direct permission grants require an explicit migration decision before role transfer.');
        }
        if ($lock) {
            $db->table(config('permission.table_names.model_has_roles'))->where($modelKey, $user->id)->where('model_type', $morph)->lockForUpdate()->get();
        }
        $roles = [];
        foreach ($this->identities->scopedAssignments($db, $user->id, $morph, $gymUuid) as $identity) {
            $roles[] = $this->definition($db, $identity, $lock)['role'];
        }

        return ['id' => (int) $user->id, 'gym_id' => $user->gym_id === null ? null : (int) $user->gym_id,
            'snapshot' => $this->normalize(['schema' => 'gym_user_roles_v1',
                'user' => ['uuid' => strtolower($user->uuid), 'version' => (int) $user->version, 'gym_uuid' => $gymUuid,
                    'active' => (bool) $user->active, 'deleted_at' => $user->deleted_at], 'roles' => $roles])];
    }

    private function definition(ConnectionInterface $db, GymRoleIdentity $identity, bool $lock): array
    {
        $id = $this->identities->scopedRoleId($db, $identity);
        $role = $db->table(config('permission.table_names.roles'))->where('id', $id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if ($role === null || $id < 1 || $role->name !== $identity->name || $role->guard_name !== $identity->guard
            || $this->identities->scopedRoleId($db, $identity) !== $id) {
            throw new RuntimeException('Role definition changed while planning.');
        }
        $permissions = null;
        if ($identity->gymUuid !== null) {
            $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
            $permissionKey = config('permission.column_names.permission_pivot_key') ?: 'permission_id';
            $grants = $db->table(config('permission.table_names.role_has_permissions').' as grants')
                ->leftJoin(config('permission.table_names.permissions').' as p', 'p.id', '=', 'grants.'.$permissionKey)
                ->where('grants.'.$roleKey, $id)->when($lock, fn ($query) => $query->lockForUpdate())->get(['p.id', 'p.name', 'p.guard_name']);
            if ($grants->contains(fn ($grant) => $grant->id === null || $grant->guard_name !== 'web')) {
                throw new RuntimeException('Role grants contain missing or other-guard permission definitions.');
            }
            $permissions = $grants->pluck('name')->all();
            sort($permissions, SORT_STRING);
        }

        return ['id' => $id, 'role' => ['identity' => $identity->toArray(), 'g_name' => $role->g_name, 'permission_names' => $permissions]];
    }

    private function assertPrepared(ConnectionInterface $db): void
    {
        if (config('permission.column_names.team_foreign_key') !== 'team_id') {
            throw new RuntimeException('Expected the prepared team_id configuration.');
        }
        $schema = $db->getSchemaBuilder();
        foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $key) {
            if (! $schema->hasColumn(config('permission.table_names.'.$key), 'team_id')) {
                throw new RuntimeException('Scoped role transfer requires prepared role and assignment columns.');
            }
        }
        $roles = config('permission.table_names.roles');
        $indexes = collect($schema->getIndexes($roles));
        if (! $schema->hasColumn($roles, 'scope_key')
            || ! $indexes->contains(fn ($index) => $index['unique'] && $index['columns'] === ['scope_key', 'name', 'guard_name'])
            || $indexes->contains(fn ($index) => $index['unique'] && $index['columns'] === ['name', 'guard_name'])) {
            throw new RuntimeException('Scoped role transfer requires the prepared scoped uniqueness index.');
        }
    }

    private function normalize(array $packet): array
    {
        if (! $this->keys($packet, ['schema', 'user', 'roles']) || $packet['schema'] !== 'gym_user_roles_v1'
            || ! is_array($packet['user']) || ! $this->keys($packet['user'], ['uuid', 'version', 'gym_uuid', 'active', 'deleted_at'])
            || ! is_array($packet['roles']) || ! array_is_list($packet['roles'])) {
            throw new RuntimeException('Invalid scoped user-role packet structure.');
        }
        $user = $packet['user'];
        if (! is_string($user['uuid']) || ! Str::isUuid($user['uuid']) || ! is_int($user['version']) || $user['version'] < 1
            || ! is_bool($user['active']) || ($user['gym_uuid'] !== null && (! is_string($user['gym_uuid']) || ! Str::isUuid($user['gym_uuid'])))
            || ($user['deleted_at'] !== null && (! is_string($user['deleted_at']) || $user['deleted_at'] === '' || strlen($user['deleted_at']) > 64))) {
            throw new RuntimeException('Invalid scoped user identity or profile revision.');
        }
        $user = ['uuid' => strtolower($user['uuid']), 'version' => $user['version'],
            'gym_uuid' => $user['gym_uuid'] === null ? null : strtolower($user['gym_uuid']), 'active' => $user['active'], 'deleted_at' => $user['deleted_at']];
        $roles = [];
        $hasOwner = false;
        foreach ($packet['roles'] as $role) {
            if (! is_array($role) || ! $this->keys($role, ['identity', 'g_name', 'permission_names']) || ! is_array($role['identity'])) {
                throw new RuntimeException('Invalid scoped role definition.');
            }
            $identity = $this->identity($role['identity']);
            $owner = $identity->gymUuid === null;
            if (isset($roles[$identity->key()]) || ($owner && $role['g_name'] !== 'owner')
                || (! $owner && (! in_array($identity->name, GymRoleTemplate::ROLES, true)
                    || $identity->gymUuid !== $user['gym_uuid'] || $role['g_name'] !== ($identity->name === 'super_admin' ? 'owner' : 'super_admin')))) {
                throw new RuntimeException('Unreviewed, duplicate or foreign scoped role identity/delegation.');
            }
            $permissions = $role['permission_names'];
            if ($owner) {
                if ($permissions !== null) {
                    throw new RuntimeException('Platform owner grants are not transported by gym role transfer.');
                }
                $hasOwner = true;
            } else {
                if (! is_array($permissions) || ! array_is_list($permissions)) {
                    throw new RuntimeException('Expected an explicit role permission list.');
                }
                $seen = [];
                foreach ($permissions as $permission) {
                    $module = is_string($permission) ? $this->catalog->moduleForPermission($permission) : null;
                    if ($module === null || isset($seen[$permission]) || $this->catalog->module($module)['assignment_scope'] !== 'gym') {
                        throw new RuntimeException('Unknown, duplicate or platform role permission requires review.');
                    }
                    $seen[$permission] = true;
                }
                sort($permissions, SORT_STRING);
            }
            $roles[$identity->key()] = ['identity' => $identity->toArray(), 'g_name' => $role['g_name'], 'permission_names' => $permissions];
        }
        if ($hasOwner && count($roles) !== 1) {
            throw new RuntimeException('Platform owner must remain separate from gym role assignments.');
        }
        ksort($roles, SORT_STRING);

        return ['schema' => 'gym_user_roles_v1', 'user' => $user, 'roles' => array_values($roles)];
    }

    private function identity(array $data): GymRoleIdentity
    {
        if (! $this->keys($data, ['scope', 'gym_uuid', 'name', 'guard_name']) || ! is_string($data['name']) || ! is_string($data['guard_name'])) {
            throw new RuntimeException('Invalid portable role identity.');
        }
        if ($data['scope'] === 'platform' && $data['gym_uuid'] === null && $data['name'] === 'owner' && $data['guard_name'] === 'web') {
            return GymRoleIdentity::platformOwner();
        }
        if ($data['scope'] !== 'gym' || ! is_string($data['gym_uuid'])) {
            throw new RuntimeException('Only reviewed gym roles or explicit global owner are supported.');
        }

        try {
            return GymRoleIdentity::gym($data['gym_uuid'], $data['name'], $data['guard_name']);
        } catch (\InvalidArgumentException $error) {
            throw new RuntimeException('Invalid reviewed gym role identity.', 0, $error);
        }
    }

    private function keys(array $data, array $keys): bool
    {
        return count($data) === count($keys) && array_diff($keys, array_keys($data)) === [];
    }

    private function hash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }
}
