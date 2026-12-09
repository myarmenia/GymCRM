<?php

namespace App\Services\Access;

use App\Models\User;
use App\Support\Access\AccessCatalog;
use App\Support\Access\GymRoleIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Local, read-only migration review. Does not authorize or execute a cutover. */
class GymAssignmentPlanService
{
    public function __construct(
        private readonly GymRoleCopyService $copies,
        private readonly AccessCatalog $catalog,
    ) {}

    public function plan(string $gymUuid): array
    {
        $copy = $this->copies->plan($gymUuid);
        $tables = config('permission.table_names');
        $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $permissionKey = config('permission.column_names.permission_pivot_key') ?: 'permission_id';
        $modelKey = config('permission.column_names.model_morph_key', 'model_id');
        if (config('permission.column_names.team_foreign_key') !== 'team_id') {
            throw new RuntimeException('Expected the prepared team_id scope configuration.');
        }
        foreach ([$tables['model_has_roles'], $tables['model_has_permissions']] as $table) {
            if (! DB::getSchemaBuilder()->hasColumn($table, 'team_id')) {
                throw new RuntimeException('Prepare nullable assignment scope columns before planning.');
            }
        }
        $gyms = DB::table('gyms')->orderBy('id')->get(['id', 'uuid', 'deleted_at'])->keyBy('id');
        $gymUuidCounts = $gyms->countBy(fn ($row) => strtolower((string) $row->uuid));
        $gym = $gyms->first(fn ($row) => $row->uuid === $copy['gym_uuid'] && $row->deleted_at === null);
        if ($gym === null) {
            throw new RuntimeException('Gym changed while planning; review a fresh plan.');
        }
        $users = DB::table('users')->orderBy('id')->get(['id', 'uuid', 'gym_id', 'active', 'deleted_at'])->keyBy('id');
        $uuidCounts = $users->countBy(fn ($user) => strtolower((string) $user->uuid));
        $roles = DB::table($tables['roles'])->orderBy('id')->get()->keyBy('id');
        $permissions = DB::table($tables['permissions'])->orderBy('id')->get()->keyBy('id');
        $roleRows = DB::table($tables['model_has_roles'])->orderBy('model_type')->orderBy($modelKey)->orderBy($roleKey)->get();
        $directRows = DB::table($tables['model_has_permissions'])->orderBy('model_type')->orderBy($modelKey)->orderBy($permissionKey)->get();
        $morph = (new User)->getMorphClass();
        $byUser = $roleRows->where('model_type', $morph)->groupBy($modelKey);
        $directByUser = $directRows->where('model_type', $morph)->groupBy($modelKey);
        $globalBlockers = [];
        foreach (['role' => $roleRows, 'permission' => $directRows] as $kind => $rows) {
            foreach ($rows as $row) {
                if ($row->model_type !== $morph || ! $users->has($row->{$modelKey})) {
                    $globalBlockers[] = ['code' => $row->model_type !== $morph ? 'unsupported_assignment_model' : 'missing_assignment_user',
                        'kind' => $kind, 'model_type' => $row->model_type, 'model_id' => (int) $row->{$modelKey},
                        'reference_id' => (int) $row->{$kind === 'role' ? $roleKey : $permissionKey}];
                }
            }
        }
        $entries = [];
        foreach ($users as $user) {
            $assigned = $byUser->get($user->id, collect());
            $direct = $directByUser->get($user->id, collect());
            $owner = $assigned->contains(fn ($row) => $this->globalOwner($row, $roles->get($row->{$roleKey})));
            $userGym = $gyms->get($user->gym_id);
            $invalidGymIdentity = $userGym !== null && (! Str::isUuid((string) $userGym->uuid)
                || $gymUuidCounts[strtolower((string) $userGym->uuid)] !== 1);
            $unresolved = ($assigned->isNotEmpty() || $direct->isNotEmpty()) && ! $owner
                && ($userGym === null || $userGym->deleted_at !== null || $invalidGymIdentity);
            $referencesGym = $assigned->contains(fn ($row) => (int) $row->team_id === (int) $gym->id
                || (int) ($roles->get($row->{$roleKey})?->team_id) === (int) $gym->id)
                || $direct->contains(fn ($row) => (int) $row->team_id === (int) $gym->id);
            // Include foreign references and unresolved global assignments: neither may disappear from a gym-only review.
            if ((int) $user->gym_id !== (int) $gym->id && ! $referencesGym && ! $unresolved && ! $owner) {
                continue;
            }
            $blockers = [];
            if (! Str::isUuid((string) $user->uuid) || $uuidCounts[strtolower((string) $user->uuid)] !== 1) {
                $blockers[] = 'invalid_or_duplicate_user_uuid';
            }
            if ($unresolved) {
                $blockers[] = $user->gym_id === null ? 'assignment_user_without_gym'
                    : ($userGym === null ? 'assignment_user_with_missing_gym'
                        : ($userGym->deleted_at !== null ? 'assignment_user_in_deleted_gym' : 'assignment_user_with_invalid_gym_identity'));
            }
            if ($referencesGym && (int) $user->gym_id !== (int) $gym->id) {
                $blockers[] = 'foreign_gym_assignment';
            }
            $mapped = [];
            $scopes = [];
            $names = [];
            foreach ($assigned as $row) {
                $role = $roles->get($row->{$roleKey});
                $target = $role === null ? null : collect($copy['roles'])->first(fn ($candidate) => $candidate['identity']['name'] === $role->name
                    && $candidate['identity']['guard_name'] === $role->guard_name);
                $isOwner = $this->globalOwner($row, $role);
                $state = 'blocked';
                if ($isOwner) {
                    $state = 'owner_retained';
                } elseif ($role === null) {
                    $blockers[] = 'missing_assigned_role';
                } elseif ($target === null) {
                    $blockers[] = 'unreviewed_role_identity';
                } elseif ($role->team_id === null && $row->team_id === null && (int) $role->id === $target['legacy_role_id']) {
                    $state = 'would_move';
                    $scopes[] = 'legacy';
                } elseif ((int) $role->team_id === (int) $gym->id && (int) $row->team_id === (int) $gym->id
                    && (int) $role->id === $target['role_id']) {
                    $state = 'already_scoped';
                    $scopes[] = 'scoped';
                } else {
                    $blockers[] = 'role_pivot_scope_mismatch';
                }
                if ($role !== null) {
                    $name = $role->guard_name.'|'.$role->name;
                    if (isset($names[$name])) {
                        $blockers[] = 'duplicate_role_identity';
                    }
                    $names[$name] = true;
                }
                $mapped[] = ['source_role_id' => (int) $row->{$roleKey}, 'source_team_id' => $row->team_id === null ? null : (int) $row->team_id,
                    'name' => $role?->name, 'guard_name' => $role?->guard_name,
                    'role_team_id' => $role?->team_id === null ? null : (int) $role->team_id, 'state' => $state,
                    'target_role_id' => $isOwner ? (int) $role->id : ($target['role_id'] ?? null),
                    'target_identity' => $isOwner ? GymRoleIdentity::platformOwner()->toArray() : ($target['identity'] ?? null)];
            }
            if (count(array_unique($scopes)) > 1) {
                $blockers[] = 'mixed_assignment_scopes';
            }
            if ($owner && ($assigned->count() !== 1 || $direct->isNotEmpty())) {
                $blockers[] = 'owner_assignments_require_review';
            }
            $directPlan = [];
            foreach ($direct as $row) {
                $permission = $permissions->get($row->{$permissionKey});
                $module = $permission === null ? null : $this->catalog->moduleForPermission($permission->name);
                $classification = $permission === null ? 'orphan' : ($permission->guard_name !== 'web' ? 'other_guard'
                    : ($module === null ? 'unknown' : $this->catalog->module($module)['assignment_scope']));
                // Even a known direct grant can bypass a revoked role permission. Never infer a keep/drop decision.
                $blockers[] = 'direct_permission_requires_decision';
                if ($row->team_id !== null && (int) $row->team_id !== (int) $gym->id) {
                    $blockers[] = 'direct_permission_scope_mismatch';
                }
                $directPlan[] = ['permission_id' => (int) $row->{$permissionKey}, 'name' => $permission?->name,
                    'guard_name' => $permission?->guard_name, 'team_id' => $row->team_id === null ? null : (int) $row->team_id,
                    'classification' => $classification, 'decision' => 'manual_review'];
            }
            $blockers = array_values(array_unique($blockers));
            sort($blockers, SORT_STRING);
            $entries[] = ['user_id' => (int) $user->id, 'user_uuid' => $user->uuid, 'gym_id' => $user->gym_id === null ? null : (int) $user->gym_id,
                'active' => (bool) $user->active, 'deleted_at' => $user->deleted_at,
                'status' => $blockers !== [] ? 'blocked' : ($owner ? 'owner_retained' : ($mapped === [] ? 'no_assignments'
                    : (in_array('legacy', $scopes, true) ? 'planned' : 'already_scoped'))),
                'roles' => $mapped, 'direct_permissions' => $directPlan, 'blockers' => $blockers];
        }
        $safe = collect($entries)->where('status', '!=', 'blocked');
        $targetsReady = $copy['schema_ready'] && $copy['would_create_roles'] === 0;
        $plan = ['mode' => 'read_only_assignment_plan', 'gym_uuid' => $copy['gym_uuid'], 'gym_id' => (int) $gym->id,
            'role_copy_plan' => ['draft' => $copy['draft'], 'fingerprint' => $copy['fingerprint'], 'targets_present' => $targetsReady],
            'mapping_ready' => $targetsReady && $globalBlockers === [] && collect($entries)->every(fn ($entry) => $entry['blockers'] === []),
            'cutover_ready' => false,
            'summary' => ['users_reviewed' => count($entries), 'users_blocked' => collect($entries)->where('status', 'blocked')->count(),
                'owners_retained' => $safe->where('status', 'owner_retained')->count(),
                'users_without_assignments' => $safe->where('status', 'no_assignments')->count(),
                'would_move_role_assignments' => $safe->sum(fn ($entry) => collect($entry['roles'])->where('state', 'would_move')->count()),
                'already_scoped_role_assignments' => $safe->sum(fn ($entry) => collect($entry['roles'])->where('state', 'already_scoped')->count()),
                'direct_permissions_requiring_review' => collect($entries)->sum(fn ($entry) => count($entry['direct_permissions'])),
                'global_blockers' => count($globalBlockers)],
            'users' => $entries, 'global_blockers' => $globalBlockers,
            'remaining_requirements' => ['review_direct_grants_and_blockers', 'stopped_writers_and_coordinated_assignment_converter',
                'scoped_role_grant_and_user_sync', 'business_route_context_and_permission_rollout', 'restored_database_rehearsal_and_rollback'],
            'employee_assignments_changed' => false];
        // Local review token, not a transport identity or permission grant. Binds local IDs and exact observed mappings.
        $plan['fingerprint'] = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));

        return $plan;
    }

    private function globalOwner(object $pivot, ?object $role): bool
    {
        return $role !== null && $role->name === 'owner' && $role->guard_name === 'web'
            && $role->team_id === null && $pivot->team_id === null;
    }
}
