<?php

namespace App\Services\Access;

use App\Models\Gym;
use App\Support\Access\GymRoleDraftSnapshot;
use App\Support\Access\GymRolePublicationSnapshot;
use App\Support\Access\GymRoleTemplate;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Offline bootstrap and reviewed runtime updates share publication validation and atomic persistence. */
class GymRolePublicationService
{
    public function __construct(
        private readonly GymRoleDraftSnapshot $drafts,
        private readonly GymRolePublicationSnapshot $publications,
    ) {}

    public function plan(string $gymUuid): array
    {
        $db = DB::connection();

        return $db->transaction(fn () => $this->localPlan($db, $gymUuid, false));
    }

    public function publish(string $gymUuid, string $expectedPlan): array
    {
        $this->assertOffline();
        $db = DB::connection();

        return $db->transaction(function () use ($db, $gymUuid, $expectedPlan): array {
            return $this->save($db, $this->localPlan($db, $gymUuid, true), $expectedPlan);
        }, 3);
    }

    /** Ordinary updates require converted assignments; only an empty gym may bootstrap. */
    public function publishReviewed(string $gymUuid): array
    {
        $db = DB::connection();

        return $db->transaction(function () use ($db, $gymUuid): array {
            $this->assertReviewed($db, $gymUuid);
            $plan = $this->localPlan($db, $gymUuid, true);

            return $this->save($db, $plan, $plan['fingerprint']);
        }, 3);
    }

    public function receiveReviewed(ConnectionInterface $db, array $packet): array
    {
        $packet = $this->publications->normalize($packet);

        return $db->transaction(function () use ($db, $packet): array {
            $this->assertReviewed($db, $packet['gym_uuid']);
            $plan = $this->incomingPlan($db, $packet, true);

            return $this->save($db, $plan, $plan['fingerprint']);
        }, 3);
    }

    private function assertReviewed(ConnectionInterface $db, string $gymUuid): void
    {
        if (! config('permission.teams')) {
            throw new RuntimeException('Reviewed publication updates require permission teams.');
        }
        app(ScopedPermissionState::class)->assertPrepared($db);
        app(ScopedPermissionState::class)->lockGym($db, $gymUuid);
        if ($this->snapshot($db, $gymUuid) === null) {
            $this->assertEmptyBootstrap($db, $gymUuid);
        }
    }

    /** Never adopt an old employee or an untracked role while initializing a gym. */
    public function assertEmptyBootstrap(ConnectionInterface $db, string $gymUuid): void
    {
        $gym = $db->table('gyms')->where('uuid', $gymUuid)->whereNull('deleted_at')->lockForUpdate()->sole();
        if ($db->table('users')->where('gym_id', $gym->id)->exists()
            || $db->table(config('permission.table_names.roles'))->where('team_id', $gym->id)->exists()
            || $db->table('gym_role_publications')->where('gym_id', $gym->id)->exists()) {
            throw new RuntimeException('Only an empty gym without employees, scoped roles or publication may bootstrap during ordinary operation.');
        }
    }

    /** Snapshot the actual published definitions, even when a newer draft exists. */
    public function snapshot(ConnectionInterface $db, string $gymUuid): ?array
    {
        return $db->transaction(function () use ($db, $gymUuid): ?array {
            $context = $this->context($db, $gymUuid, false);
            if ($context['previous'] !== null) {
                $this->assertActual($context['actual'], $context['previous']['roles']);
            }

            return $context['previous'];
        });
    }

    public function receivePlan(ConnectionInterface $db, array $packet): array
    {
        $packet = $this->publications->normalize($packet);

        return $db->transaction(fn () => $this->incomingPlan($db, $packet, false));
    }

    public function receive(ConnectionInterface $db, array $packet, string $expectedPlan): array
    {
        $this->assertOffline();
        $packet = $this->publications->normalize($packet);

        return $db->transaction(fn () => $this->save($db, $this->incomingPlan($db, $packet, true), $expectedPlan), 3);
    }

    private function localPlan(ConnectionInterface $db, string $gymUuid, bool $lock): array
    {
        $context = $this->context($db, $gymUuid, $lock);
        ['draft' => $draft, 'previous' => $previous, 'actual' => $actual] = $context;
        if ($previous === null) {
            $roles = $this->baseline($db, $draft, $lock);
        } else {
            $this->assertActual($actual, $previous['roles']);
            $reference = $previous['draft'];
            if ($draft['uuid'] !== $reference['uuid'] || $draft['version'] < $reference['version']) {
                throw new RuntimeException('Published draft identity/version cannot be replaced or moved backwards.');
            }
            if ($draft['version'] === $reference['version']) {
                if ($this->drafts->fingerprint($draft) !== $reference['fingerprint']) {
                    throw new RuntimeException('Equal draft version has different published contents.');
                }

                return $this->incomingPlan($db, $previous, $lock);
            }
            if (($draft['revision_history'][$reference['version']] ?? null) !== $reference['fingerprint']) {
                throw new RuntimeException('Published draft ancestry is missing or divergent.');
            }
            if (array_diff($previous['permission_scope'], $draft['permission_scope']) !== []) {
                throw new RuntimeException('Reviewed permission scope contraction requires an explicit decision.');
            }
            $roles = $previous['roles'];
            foreach ($roles as $name => &$role) {
                $role['permissions'] = array_values(array_unique([
                    ...array_diff($role['permissions'], $draft['permission_scope']), ...$draft['roles'][$name]['permissions'],
                ]));
                sort($role['permissions'], SORT_STRING);
            }
            unset($role);
        }
        $packet = $this->publications->create($gymUuid, $draft, $this->drafts->fingerprint($draft), $roles, $previous);

        return $this->incomingPlan($db, $packet, $lock);
    }

    private function incomingPlan(ConnectionInterface $db, array $packet, bool $lock): array
    {
        $context = $this->context($db, $packet['gym_uuid'], $lock);
        ['gym' => $gym, 'draft' => $draft, 'previous' => $previous, 'actual' => $actual] = $context;
        $reference = $packet['draft'];
        $unchanged = $previous !== null && $this->publications->fingerprint($previous) === $this->publications->fingerprint($packet);
        if (! $unchanged && ($reference !== ['fingerprint' => $this->drafts->fingerprint($draft), 'uuid' => $draft['uuid'], 'version' => $draft['version']]
            || $packet['permission_scope'] !== $draft['permission_scope'])) {
            throw new RuntimeException('Synchronize the exact saved draft before publishing its role definitions.');
        }
        if (! $unchanged) {
            foreach ($packet['roles'] as $name => $role) {
                $reviewed = array_values(array_intersect($role['permissions'], $draft['permission_scope']));
                if ($role['g_name'] !== $draft['roles'][$name]['g_name'] || $reviewed !== $draft['roles'][$name]['permissions']) {
                    throw new RuntimeException('Published grants differ from the saved reviewed draft.');
                }
            }
        }
        if ($previous === null) {
            if ($this->baseline($db, $draft, $lock) !== $packet['roles']) {
                throw new RuntimeException('Initial inherited gym grants differ; review before adopting a publication.');
            }
            if ($actual !== []) {
                $this->assertActual($actual, $packet['roles']);
                if ($db->table(config('permission.table_names.model_has_roles'))->whereIn($this->roleKey(), array_column($actual, 'id'))->exists()) {
                    throw new RuntimeException('Untracked assigned gym roles cannot be adopted automatically.');
                }
            }
        } else {
            $this->assertActual($actual, $previous['roles']);
            if ($packet['uuid'] !== $previous['uuid']) {
                throw new RuntimeException('Publication identity mismatch.');
            }
            if ($packet['version'] < $previous['version']) {
                throw new RuntimeException('Target publication is newer.');
            }
            if ($packet['version'] === $previous['version']) {
                if ($this->publications->fingerprint($packet) !== $this->publications->fingerprint($previous)) {
                    throw new RuntimeException('Equal publication version has different contents.');
                }
            } elseif (($packet['revision_history'][$previous['version']] ?? null) !== $this->publications->fingerprint($previous)
                || $reference['uuid'] !== $previous['draft']['uuid'] || $reference['version'] <= $previous['draft']['version']
                || ($draft['revision_history'][$previous['draft']['version']] ?? null) !== $previous['draft']['fingerprint']
                || array_diff($previous['permission_scope'], $packet['permission_scope']) !== []) {
                throw new RuntimeException('Publication or draft ancestry is missing, divergent or contracts the reviewed scope.');
            }
            foreach ($packet['roles'] as $name => $role) {
                if (array_values(array_diff($role['permissions'], $packet['permission_scope']))
                    !== array_values(array_diff($previous['roles'][$name]['permissions'], $packet['permission_scope']))) {
                    throw new RuntimeException('Publication cannot change grants outside the reviewed draft scope.');
                }
            }
        }
        $collision = $db->table('gym_role_publications')->where('uuid', $packet['uuid'])->first();
        if ($collision !== null && (int) $collision->gym_id !== (int) $gym->id) {
            throw new RuntimeException('Publication UUID belongs to another gym.');
        }
        $missing = $this->permissionDefinitions($db, $packet['roles'], $lock);
        $hash = $this->publications->fingerprint($packet);
        $plan = ['gym_id' => (int) $gym->id, 'packet' => $packet, 'actual' => $actual, 'previous' => $previous,
            'permissions_to_create' => $missing,
            'would_change' => $previous === null || $this->publications->fingerprint($previous) !== $hash];
        $plan['fingerprint'] = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));

        return $plan;
    }

    private function context(ConnectionInterface $db, string $gymUuid, bool $lock): array
    {
        $schema = $db->getSchemaBuilder();
        $table = config('permission.table_names.roles');
        $indexes = collect($schema->getIndexes($table));
        if (! Str::isUuid($gymUuid) || strtolower($gymUuid) !== $gymUuid
            || config('permission.column_names.team_foreign_key') !== 'team_id'
            || ! $schema->hasColumn($table, 'scope_key')
            || ! $indexes->contains(fn ($index) => $index['unique'] && $index['columns'] === ['scope_key', 'name', 'guard_name'])
            || $indexes->contains(fn ($index) => $index['unique'] && $index['columns'] === ['name', 'guard_name'])
            || ! $schema->hasTable('gym_role_publications') || ! $schema->hasColumn('gym_role_drafts', 'revision_history')) {
            throw new RuntimeException('Prepared scoped uniqueness, draft history and publication storage are required.');
        }
        $gyms = $db->table('gyms')->where('uuid', $gymUuid)->whereNull('deleted_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())->limit(2)->get();
        if ($gyms->count() !== 1 || $gyms->first()->id < 1) {
            throw new RuntimeException('Expected exactly one existing non-deleted gym.');
        }
        $gym = $gyms->first();
        $row = $db->table('gym_role_drafts')->where('gym_id', $gym->id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($row === null) {
            throw new RuntimeException('A saved valid gym draft is required.');
        }
        $draft = $this->drafts->decode($row);
        $row = $db->table('gym_role_publications')->where('gym_id', $gym->id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $previous = $row === null ? null : $this->publications->decode($row, $gymUuid);
        $all = $db->table($table)->when($lock, fn ($q) => $q->lockForUpdate())->get();
        if ($all->contains(fn ($role) => strcasecmp($role->name, 'owner') === 0 && $role->team_id !== null)) {
            throw new RuntimeException('Scoped owner roles require an explicit migration decision.');
        }
        $actual = [];
        foreach ($all->filter(fn ($role) => $role->team_id !== null && (int) $role->team_id === (int) $gym->id) as $role) {
            if (! in_array($role->name, GymRoleTemplate::ROLES, true) || $role->guard_name !== 'web' || isset($actual[$role->name])) {
                throw new RuntimeException('Unexpected or duplicate scoped gym role.');
            }
            $actual[$role->name] = ['id' => (int) $role->id, 'g_name' => $role->g_name,
                'permissions' => $this->grants($db, $role->id, $lock)];
        }
        ksort($actual, SORT_STRING);

        return compact('gym', 'draft', 'previous', 'actual');
    }

    private function baseline(ConnectionInterface $db, array $draft, bool $lock): array
    {
        $roles = [];
        foreach ($draft['roles'] as $name => $definition) {
            $rows = $db->table(config('permission.table_names.roles'))->whereNull('team_id')->where('name', $name)
                ->where('guard_name', 'web')->when($lock, fn ($q) => $q->lockForUpdate())->get();
            if ($rows->count() !== 1 || $rows->first()->name !== $name || $rows->first()->guard_name !== 'web'
                || $rows->first()->g_name !== $definition['g_name']) {
                throw new RuntimeException('Legacy gym role identity/delegation requires review.');
            }
            $permissions = array_values(array_unique([...array_diff($this->grants($db, $rows->first()->id, $lock), $draft['permission_scope']),
                ...$definition['permissions']]));
            sort($permissions, SORT_STRING);
            $roles[$name] = ['g_name' => $definition['g_name'], 'permissions' => $permissions];
        }
        ksort($roles, SORT_STRING);

        // Validate inherited permissions too; unknown or platform grants must never disappear silently.
        return $this->publications->roles($roles);
    }

    private function grants(ConnectionInterface $db, int $roleId, bool $lock): array
    {
        $rows = $db->table(config('permission.table_names.role_has_permissions').' as grants')
            ->leftJoin(config('permission.table_names.permissions').' as p', 'p.id', '=', 'grants.'.$this->permissionKey())
            ->where('grants.'.$this->roleKey(), $roleId)->when($lock, fn ($q) => $q->lockForUpdate())
            ->get(['p.id', 'p.name', 'p.guard_name']);
        if ($rows->contains(fn ($row) => $row->id === null || $row->guard_name !== 'web')) {
            throw new RuntimeException('Role grants reference missing or other-guard permissions.');
        }
        $names = $rows->pluck('name')->all();
        sort($names, SORT_STRING);

        return $names;
    }

    private function assertActual(array $actual, array $expected): void
    {
        $definitions = array_map(fn ($role) => ['g_name' => $role['g_name'], 'permissions' => $role['permissions']], $actual);
        if ($definitions !== $expected) {
            throw new RuntimeException('Actual gym roles differ from the reviewed publication; manual drift requires review.');
        }
    }

    private function permissionDefinitions(ConnectionInterface $db, array $roles, bool $lock): array
    {
        $definitions = $db->table(config('permission.table_names.permissions'))->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $missing = [];
        foreach (array_unique(array_merge(...array_column($roles, 'permissions'))) as $name) {
            $rows = $definitions->filter(fn ($row) => strcasecmp($row->name, $name) === 0 && strcasecmp($row->guard_name, 'web') === 0);
            if ($rows->isEmpty()) {
                $missing[] = $name;
            } elseif ($rows->count() !== 1 || $rows->first()->name !== $name || $rows->first()->guard_name !== 'web') {
                throw new RuntimeException('Ambiguous permission spelling/guard requires review.');
            }
        }
        sort($missing, SORT_STRING);

        return $missing;
    }

    private function save(ConnectionInterface $db, array $plan, string $expectedPlan): array
    {
        if (! hash_equals($plan['fingerprint'], $expectedPlan)) {
            throw new RuntimeException('Publication plan changed; review a fresh plan.');
        }
        $packet = $plan['packet'];
        $result = ['gym_uuid' => $packet['gym_uuid'], 'version' => $packet['version']];
        if (! $plan['would_change']) {
            return ['status' => 'unchanged', ...$result];
        }
        $tables = config('permission.table_names');
        foreach ($plan['permissions_to_create'] as $name) {
            $db->table($tables['permissions'])->insert(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        }
        $ids = $db->table($tables['permissions'])->where('guard_name', 'web')->pluck('id', 'name');
        foreach ($packet['roles'] as $name => $role) {
            $id = $plan['actual'][$name]['id'] ?? $db->table($tables['roles'])->insertGetId([
                'name' => $name, 'guard_name' => 'web', 'g_name' => $role['g_name'], 'team_id' => $plan['gym_id'],
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $db->table($tables['role_has_permissions'])->where($this->roleKey(), $id)->delete();
            foreach ($role['permissions'] as $permission) {
                $db->table($tables['role_has_permissions'])->insert([$this->roleKey() => $id, $this->permissionKey() => $ids[$permission]]);
            }
        }
        $payload = ['uuid' => $packet['uuid'], 'version' => $packet['version'], 'fingerprint' => $this->publications->fingerprint($packet),
            'payload' => json_encode($packet, JSON_THROW_ON_ERROR), 'updated_at' => now()];
        if ($plan['previous'] === null) {
            $db->table('gym_role_publications')->insert(['gym_id' => $plan['gym_id'], 'created_at' => now(), ...$payload]);
        } else {
            $db->table('gym_role_publications')->where('gym_id', $plan['gym_id'])->update($payload);
        }
        $db->table('activity_logs')->insert([
            'gym_id' => $plan['gym_id'], 'user_id' => null, 'action' => 'gym.roles_published', 'loggable_type' => Gym::class,
            'loggable_id' => $plan['gym_id'], 'message' => 'Reviewed gym role definitions published by coordinated internal operation.',
            'changes' => json_encode([['field' => 'gym_roles', 'old' => $plan['previous']['roles'] ?? null, 'new' => $packet['roles']]], JSON_THROW_ON_ERROR),
            'meta' => json_encode(['system_transfer' => true, 'actor_is_owner' => false, 'draft' => $packet['draft'],
                'publication_version' => $packet['version'], 'fingerprint' => $payload['fingerprint'], 'employee_assignments_changed' => false], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['status' => $plan['previous'] === null ? 'created' : 'updated', ...$result];
    }

    private function assertOffline(): void
    {
        if (! config('permission.teams') || ! app()->isDownForMaintenance()) {
            throw new RuntimeException('Role publication requires team mode and coordinated maintenance.');
        }
    }

    private function roleKey(): string
    {
        return config('permission.column_names.role_pivot_key') ?: 'role_id';
    }

    private function permissionKey(): string
    {
        return config('permission.column_names.permission_pivot_key') ?: 'permission_id';
    }
}
