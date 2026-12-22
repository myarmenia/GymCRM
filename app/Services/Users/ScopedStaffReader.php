<?php

namespace App\Services\Users;

use App\Models\Gym;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Support\Access\AccessCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Staff display queries never depend on the ambient Spatie team. */
class ScopedStaffReader
{
    public function __construct(private readonly ScopedStaffRoleService $roles, private readonly AccessService $access) {}

    public function paginate(User $actor, int $perPage, array $filters)
    {
        $this->roles->authorize($actor, 'staff.view');
        $identity = $this->roles->identity($actor);
        $query = User::query();
        if ($identity['owner']) {
            $query->with('gym:id,name');
        } else {
            $query->where('users.gym_id', $identity['user']->gym_id);
        }
        // Do not forward arbitrary relation filters to the generic filter trait.
        $safe = array_intersect_key($filters, array_flip(['name', 'surname', 'phone', 'email', 'created_at_from', 'created_at_to']));
        foreach ($safe as $key => $value) {
            abort_unless(is_scalar($value) || $value === null, 422);
        }
        $query->filter($safe);
        if (isset($filters['role']) && $filters['role'] !== '') {
            abort_unless(is_string($filters['role']), 422);
            $query->whereExists(fn (Builder $assignments) => $this->roleQuery($assignments)
                ->where('r.name', $filters['role']));
        }
        $page = $query->orderBy('users.id')->paginate($perPage)->withQueryString();
        $abilities = [];
        $permissions = app(AccessCatalog::class)->permissions('staff');

        return $page->through(function (User $user) use ($actor, &$abilities, $permissions) {
            $names = [];
            $valid = true;
            try {
                $names = $this->roles->roleNames($user);
            } catch (HttpException $error) {
                if ($error->getStatusCode() !== 403) {
                    throw $error;
                }
                $valid = false;
            }
            $gymId = $user->gym_id;
            $abilities[$gymId ?? 0] ??= $this->access->decisions($actor, $permissions,
                $gymId === null ? null : Gym::query()->find($gymId));
            $actions = $valid && ! in_array('owner', $names, true)
                ? $abilities[$gymId ?? 0] : array_fill_keys($permissions, false);

            return [...$user->toArray(), 'roles' => array_map(fn ($name) => ['name' => $name], $names),
                'staffActions' => ['view' => $actions['staff.profile.view'], 'update' => $actions['staff.update'],
                    'status' => $actions['staff.status.update'], 'delete' => $actions['staff.delete']]];
        });
    }

    public function filterRoles(User $actor): array
    {
        $this->roles->authorize($actor, 'staff.view');
        $identity = $this->roles->identity($actor);
        $query = DB::table(config('permission.table_names.roles').' as r')
            ->join('gyms as g', 'g.id', '=', 'r.team_id')->whereNull('g.deleted_at')
            ->where('r.guard_name', 'web')->where('r.name', '!=', 'owner');
        if (! $identity['owner']) {
            $query->where('r.team_id', $identity['user']->gym_id);
        }

        return $query->distinct()->orderBy('r.name')->pluck('r.name')
            ->map(fn ($name) => ['value' => $name, 'label' => $name])->all();
    }

    private function roleQuery(Builder $query): Builder
    {
        $tables = config('permission.table_names');
        $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $modelKey = config('permission.column_names.model_morph_key', 'model_id');

        return $query->selectRaw('1')->from($tables['model_has_roles'].' as a')
            ->join($tables['roles'].' as r', 'r.id', '=', 'a.'.$roleKey)
            ->whereColumn('a.'.$modelKey, 'users.id')->where('a.model_type', (new User)->getMorphClass())
            ->where('r.guard_name', 'web')->where(function (Builder $scope) {
                $scope->where(fn (Builder $gym) => $gym->where('r.name', '!=', 'owner')
                    ->whereColumn('r.team_id', 'users.gym_id')->whereColumn('a.team_id', 'users.gym_id'))
                    ->orWhere(fn (Builder $owner) => $owner->where('r.name', 'owner')
                        ->whereNull('r.team_id')->whereNull('a.team_id'));
            });
    }
}
