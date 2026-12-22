<?php

namespace App\Services\Access;

use App\Models\User;
use App\Support\Access\AccessCatalog;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Inventories legacy assignments; never clones roles, infers grants or enables teams. */
class RoleMigrationReadinessService
{
    public function __construct(private readonly AccessCatalog $catalog) {}

    public function report(): array
    {
        if (config('permission.teams')) {
            throw new LogicException('This report expects legacy permission assignments with teams disabled.');
        }
        $tables = config('permission.table_names');
        $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $permissionKey = config('permission.column_names.permission_pivot_key') ?: 'permission_id';
        $modelKey = config('permission.column_names.model_morph_key', 'model_id');
        $morph = (new User)->getMorphClass();
        $db = DB::connection();
        $roles = $db->table($tables['roles'])->orderBy('id')->get()->keyBy('id');
        $grants = $db->table($tables['role_has_permissions'].' as rp')
            ->join($tables['permissions'].' as p', 'p.id', '=', 'rp.'.$permissionKey)
            ->orderBy('p.name')->get(['rp.'.$roleKey.' as role_id', 'p.name', 'p.guard_name'])
            ->groupBy('role_id');
        $users = $db->table('users')->get(['id', 'gym_id', 'active', 'deleted_at'])->keyBy('id');
        $gyms = $db->table('gyms')->get(['id', 'uuid', 'deleted_at'])->keyBy('id');
        $assignments = $db->table($tables['model_has_roles'])->get();
        $direct = $db->table($tables['model_has_permissions'])->get();
        $ownerIds = [];
        foreach ($assignments as $assignment) {
            $role = $roles->get($assignment->{$roleKey});
            if ($assignment->model_type === $morph && $users->has($assignment->{$modelKey})
                && $role?->name === 'owner' && $role->guard_name === 'web') {
                $ownerIds[$assignment->{$modelKey}] = true;
            }
        }
        $review = [
            'missing_users' => 0, 'missing_roles' => 0, 'users_without_gym' => 0,
            'users_with_missing_gym' => 0, 'users_in_deleted_gyms' => 0,
            'non_web_role_assignments' => 0, 'other_model_role_assignments' => 0,
            'other_model_direct_permissions' => 0,
        ];
        $unscopedUsers = [];
        $missingGymUsers = [];
        $deletedGymUsers = [];
        $groups = [];
        $usedRoles = [];
        foreach ($assignments as $assignment) {
            $usedRoles[$assignment->{$roleKey}] = true;
            if ($assignment->model_type !== $morph) {
                $review['other_model_role_assignments']++;
                continue;
            }
            $user = $users->get($assignment->{$modelKey});
            $role = $roles->get($assignment->{$roleKey});
            if ($user === null || $role === null) {
                $review[$user === null ? 'missing_users' : 'missing_roles']++;
                continue;
            }
            if (isset($ownerIds[$user->id])) {
                continue; // Platform-owner accounts are not candidates for gym-role copies.
            }
            if ($role->guard_name !== 'web') {
                $review['non_web_role_assignments']++;
                continue;
            }
            if ($user->gym_id === null) {
                $unscopedUsers[$user->id] = true;
                continue;
            }
            $gym = $gyms->get($user->gym_id);
            if ($gym === null || $gym->uuid === null) {
                $missingGymUsers[$user->id] = true;
                continue;
            }
            if ($gym->deleted_at !== null) {
                $deletedGymUsers[$user->id] = true;
            }
            $key = $gym->uuid.'|'.$role->name.'|'.$role->guard_name;
            $groups[$key] ??= [
                'gym_uuid' => $gym->uuid, 'gym_deleted' => $gym->deleted_at !== null,
                'legacy_role_id' => (int) $role->id, 'role_name' => $role->name, 'guard_name' => $role->guard_name,
                'delegation_group' => $role->g_name ?? null,
                'assigned_users' => 0, 'inactive_users' => 0, 'deleted_users' => 0,
                'existing_permissions' => $grants->get($role->id, collect())->map(fn ($p) => [
                    'name' => $p->name, 'guard_name' => $p->guard_name,
                ])->all(),
            ];
            $groups[$key]['assigned_users']++;
            $groups[$key]['inactive_users'] += ! (bool) $user->active;
            $groups[$key]['deleted_users'] += $user->deleted_at !== null;
        }
        // Direct grants need a separate migration too; report counts without identity/profile data.
        $directCount = 0;
        foreach ($direct as $assignment) {
            if ($assignment->model_type !== $morph) {
                $review['other_model_direct_permissions']++;
                continue;
            }
            $user = $users->get($assignment->{$modelKey});
            if ($user === null) {
                $review['missing_users']++;
            } elseif (! isset($ownerIds[$user->id])) {
                $directCount++;
                $gym = $gyms->get($user->gym_id);
                if ($user->gym_id === null) {
                    $unscopedUsers[$user->id] = true;
                } elseif ($gym === null || $gym->uuid === null) {
                    $missingGymUsers[$user->id] = true;
                } elseif ($gym->deleted_at !== null) {
                    $deletedGymUsers[$user->id] = true;
                }
            }
        }
        $review['users_without_gym'] = count($unscopedUsers);
        $review['users_with_missing_gym'] = count($missingGymUsers);
        $review['users_in_deleted_gyms'] = count($deletedGymUsers);
        $schema = [];
        foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $table) {
            $prepared = $db->getSchemaBuilder()->hasColumn($tables[$table], 'team_id');
            $schema[$table] = ['team_id_present' => $prepared, 'scoped_rows' => $prepared
                ? $db->table($tables[$table])->whereNotNull('team_id')->count() : 0];
        }
        ksort($groups);

        return [
            'mode' => 'read_only', 'teams_enabled' => false, 'schema' => $schema,
            'owner_accounts' => count($ownerIds), 'gym_role_candidates' => array_values($groups),
            'direct_permission_assignments_to_review' => $directCount,
            'permission_names_requiring_mapping' => $db->table($tables['permissions'])->orderBy('name')
                ->get(['name', 'guard_name'])->filter(fn ($p) => $p->guard_name !== 'web'
                    || $this->catalog->moduleForPermission($p->name) === null)
                ->map(fn ($p) => ['name' => $p->name, 'guard_name' => $p->guard_name])->values()->all(),
            'unused_global_roles' => $roles->filter(fn ($role) => ! isset($usedRoles[$role->id]))
                ->map(fn ($role) => ['legacy_role_id' => (int) $role->id, 'name' => $role->name, 'guard_name' => $role->guard_name])->values()->all(),
            'review' => $review,
        ];
    }
}
