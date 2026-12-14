<?php

namespace App\Services\Access;

use App\Support\Access\GymRoleIdentity;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use RuntimeException;

/** Read-only role lookup. Never creates roles, gyms, grants or assignments. */
class RoleIdentityResolver
{
    /**
     * Future scoped assignment reader. Both role and pivot must match the chosen
     * gym. A platform owner is a separate global assignment, never a gym role.
     *
     * @return list<GymRoleIdentity>
     */
    public function scopedAssignments(ConnectionInterface $db, int|string $modelId, string $modelType, ?string $gymUuid): array
    {
        $roles = config('permission.table_names.roles');
        $pivots = config('permission.table_names.model_has_roles');
        $scope = config('permission.column_names.team_foreign_key', 'team_id');
        foreach ([$roles, $pivots] as $table) {
            if (! $db->getSchemaBuilder()->hasColumn($table, $scope)) {
                throw new RuntimeException('Gym role assignments require prepared role and pivot scope columns.');
            }
        }
        $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $modelKey = config('permission.column_names.model_morph_key', 'model_id');
        $rows = $db->table($pivots.' as assignments')->leftJoin($roles.' as roles', 'roles.id', '=', 'assignments.'.$roleKey)
            ->where('assignments.'.$modelKey, $modelId)->where('assignments.model_type', $modelType)
            ->orderBy('roles.name')->orderBy('roles.guard_name')
            ->get(['roles.id', 'roles.name', 'roles.guard_name', 'roles.'.$scope.' as role_scope', 'assignments.'.$scope.' as assignment_scope']);
        $result = [];
        foreach ($rows as $row) {
            if ($row->id === null) {
                throw new RuntimeException('Gym role assignment refers to a missing role.');
            }
            if ($row->name === 'owner' && $row->guard_name === 'web') {
                if ($row->role_scope !== null || $row->assignment_scope !== null) {
                    throw new RuntimeException('Platform owner must retain global role and assignment scope.');
                }
                $identity = GymRoleIdentity::platformOwner();
            } else {
                if ($gymUuid === null || $row->role_scope === null || $row->assignment_scope === null
                    || (int) $row->role_scope !== (int) $row->assignment_scope) {
                    throw new RuntimeException('Gym role and assignment scope must match the chosen gym.');
                }
                $identity = GymRoleIdentity::gym($gymUuid, $row->name, $row->guard_name);
            }
            // Resolving in the source also verifies active gym identity, scope and uniqueness.
            if ($this->scopedRoleId($db, $identity) !== (int) $row->id) {
                throw new RuntimeException('Gym role assignment belongs to a different gym.');
            }
            if (isset($result[$identity->key()])) {
                throw new RuntimeException('Duplicate scoped role assignment requires review.');
            }
            $result[$identity->key()] = $identity;
        }
        if (count($result) > 1 && isset($result[GymRoleIdentity::platformOwner()->key()])) {
            throw new RuntimeException('Platform owner assignments must be reviewed separately from gym roles.');
        }

        return array_values($result);
    }

    /** Future scoped lookup: no fallback to another gym or a global same-name role. */
    public function scopedRoleId(ConnectionInterface $db, GymRoleIdentity $identity): int
    {
        $table = config('permission.table_names.roles');
        $scope = config('permission.column_names.team_foreign_key', 'team_id');
        if (! $db->getSchemaBuilder()->hasColumn($table, $scope)) {
            throw new RuntimeException('Gym role lookup requires the prepared scope column.');
        }
        $role = $db->table($table)->where('name', $identity->name)->where('guard_name', $identity->guard);
        if ($identity->gymUuid === null) {
            $role->whereNull($scope);
        } else {
            $gyms = $db->table('gyms')->where('uuid', $identity->gymUuid)->whereNull('deleted_at')->limit(2)->get(['id']);
            if ($gyms->count() !== 1) {
                throw new RuntimeException('Gym role identity has no unique active local gym.');
            }
            $role->where($scope, $gyms->first()->id);
        }

        return $this->oneRoleId($role->limit(2)->get(['id', 'name', 'guard_name']), $identity->name, $identity->guard);
    }

    /** Legacy sync, staff writers and seeders must stop before a cutover can lose scope. */
    public function assertLegacy(ConnectionInterface $db): void
    {
        if (config('permission.teams')) {
            throw new RuntimeException('Legacy role operations cannot run with permission teams enabled.');
        }
        $scope = config('permission.column_names.team_foreign_key', 'team_id');
        $schema = $db->getSchemaBuilder();
        foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $key) {
            $table = config('permission.table_names.'.$key);
            if ($schema->hasTable($table) && $schema->hasColumn($table, $scope)
                && $db->table($table)->whereNotNull($scope)->exists()) {
                throw new RuntimeException("Legacy role operations guard refuses scoped permission data in [{$db->getName()}.{$table}].");
            }
        }
    }

    /** Preserve the legacy wire shape/fingerprints while rejecting lost/ambiguous assignments. */
    public function legacyAssignments(ConnectionInterface $db, int|string $modelId, string $modelType): array
    {
        $this->assertLegacy($db);
        $roles = config('permission.table_names.roles');
        $pivots = config('permission.table_names.model_has_roles');
        $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $modelKey = config('permission.column_names.model_morph_key', 'model_id');
        $rows = $db->table($pivots.' as assignments')->leftJoin($roles.' as roles', 'roles.id', '=', 'assignments.'.$roleKey)
            ->where('assignments.'.$modelKey, $modelId)->where('assignments.model_type', $modelType)
            ->orderBy('roles.name')->orderBy('roles.guard_name')->get(['roles.id', 'roles.name', 'roles.guard_name']);
        $result = [];
        $seen = [];
        foreach ($rows as $row) {
            if ($row->id === null) {
                throw new RuntimeException('Legacy user sync refuses an assignment to a missing role.');
            }
            $key = json_encode([$row->name, $row->guard_name], JSON_THROW_ON_ERROR);
            if (isset($seen[$key])) {
                throw new RuntimeException('Legacy user sync refuses ambiguous same-name role assignments.');
            }
            $seen[$key] = true;
            $result[] = ['name' => $row->name, 'guard_name' => $row->guard_name];
        }

        return $result;
    }

    public function legacyRoleIds(ConnectionInterface $db, array $identities): array
    {
        $this->assertLegacy($db);
        $table = config('permission.table_names.roles');
        $ids = [];
        foreach ($identities as $identity) {
            $id = $this->oneRoleId($db->table($table)->where('name', $identity['name'])
                ->where('guard_name', $identity['guard_name'])->limit(2)->get(['id', 'name', 'guard_name']),
                $identity['name'], $identity['guard_name']);
            if (in_array($id, $ids, true)) {
                throw new RuntimeException('Legacy user sync refuses duplicate role identities.');
            }
            $ids[] = $id;
        }

        return $ids;
    }

    private function oneRoleId(Collection $rows, string $name, string $guard): int
    {
        if ($rows->count() !== 1 || $rows->first()->name !== $name || $rows->first()->guard_name !== $guard) {
            throw new RuntimeException('Role identity must match exactly one local role; missing or ambiguous match.');
        }

        return (int) $rows->first()->id;
    }
}
