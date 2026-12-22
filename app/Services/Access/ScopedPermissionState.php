<?php

namespace App\Services\Access;

use App\Models\User;
use App\Support\Access\GymRoleTemplate;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/** Fresh stored-state guard shared by scoped HTTP writes and synchronization. */
class ScopedPermissionState
{
    public function assertPrepared(ConnectionInterface $db): void
    {
        $schema = $db->getSchemaBuilder();
        if (config('permission.column_names.team_foreign_key') !== 'team_id'
            || ! $schema->hasTable('gym_role_publications')) {
            throw new RuntimeException('Both databases require prepared scoped permissions and publication storage.');
        }
        $tables = config('permission.table_names');
        foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $key) {
            if (! $schema->hasColumn($tables[$key], 'team_id')) {
                throw new RuntimeException('Both databases require prepared scoped permissions and assignment columns.');
            }
        }
        $indexes = collect($schema->getIndexes($tables['roles']));
        if (! $schema->hasColumn($tables['roles'], 'scope_key')
            || ! $indexes->contains(fn ($index) => $index['unique'] && $index['columns'] === ['scope_key', 'name', 'guard_name'])
            || $indexes->contains(fn ($index) => $index['unique'] && $index['columns'] === ['name', 'guard_name'])) {
            throw new RuntimeException('Both databases require scoped role uniqueness before scoped user synchronization.');
        }
        if ($db->table($tables['model_has_permissions'])->exists()) {
            throw new RuntimeException('Direct user permission grants require an explicit migration decision before scoped user synchronization.');
        }
        if ($db->table($tables['roles'])->whereRaw('LOWER(name) = ?', ['owner'])->whereNotNull('team_id')->exists()) {
            throw new RuntimeException('Platform owner must remain a global role in both databases.');
        }
        $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $modelKey = config('permission.column_names.model_morph_key', 'model_id');
        $rows = $db->table($tables['model_has_roles'].' as a')->leftJoin($tables['roles'].' as r', 'r.id', '=', 'a.'.$roleKey)
            ->leftJoin('users as u', 'u.id', '=', 'a.'.$modelKey)->leftJoin('gyms as g', 'g.id', '=', 'u.gym_id')
            ->get(['r.id', 'r.name', 'r.guard_name', 'r.team_id as role_scope', 'a.team_id as assignment_scope',
                'a.model_type', 'a.'.$modelKey.' as model_id', 'u.id as user_id', 'u.gym_id', 'g.id as existing_gym_id', 'g.deleted_at as gym_deleted_at']);
        $seen = [];
        foreach ($rows as $row) {
            if ($row->id === null || $row->user_id === null || $row->model_type !== (new User)->getMorphClass() || $row->guard_name !== 'web') {
                throw new RuntimeException('Orphan, unsupported model or other-guard assignments block scoped user synchronization.');
            }
            $owner = $row->name === 'owner' && $row->role_scope === null && $row->assignment_scope === null;
            if (! $owner && (! in_array($row->name, GymRoleTemplate::ROLES, true) || $row->role_scope === null
                || $row->assignment_scope === null || (int) $row->role_scope < 1
                || (int) $row->role_scope !== (int) $row->assignment_scope || (int) $row->role_scope !== (int) $row->gym_id
                || $row->existing_gym_id === null || $row->gym_deleted_at !== null)) {
                throw new RuntimeException('Legacy, mixed or foreign gym assignments block scoped user synchronization.');
            }
            $key = (string) $row->model_id;
            if (isset($seen[$key][$row->name]) || ($owner && isset($seen[$key])) || isset($seen[$key]['owner'])) {
                throw new RuntimeException('Duplicate or mixed platform-owner assignments block scoped user synchronization.');
            }
            $seen[$key][$row->name] = true;
        }
    }

    public function lockGym(ConnectionInterface $db, ?string $gymUuid): void
    {
        if ($gymUuid === null) {
            return;
        }
        $gym = $db->table('gyms')->where('uuid', $gymUuid)->whereNull('deleted_at')->lockForUpdate()->first();
        if ($gym === null) {
            throw new RuntimeException('Scoped writes require the existing target gym.');
        }
        $db->table('gym_role_drafts')->where('gym_id', $gym->id)->lockForUpdate()->get();
        $db->table('gym_role_publications')->where('gym_id', $gym->id)->lockForUpdate()->get();
        $db->table(config('permission.table_names.roles'))->where('team_id', $gym->id)->orderBy('id')->lockForUpdate()->get();
    }
}
