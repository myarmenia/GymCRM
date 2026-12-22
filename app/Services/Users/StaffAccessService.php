<?php

namespace App\Services\Users;

use App\DTO\User\UserDTO;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\RoleIdentityResolver;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StaffAccessService
{
    public function canViewList(?User $actor): bool
    {
        if (config('permission.teams')) {
            return app(ScopedStaffRoleService::class)->canViewList($actor);
        }

        return $actor !== null && ($actor->hasRole('owner')
            || ($actor->gym_id !== null && $actor->hasAnyRole(['super_admin', 'admin'])));
    }

    public function authorizeList(?User $actor): void
    {
        abort_unless($this->canViewList($actor), 403);
    }

    public function authorizeManagement(?User $actor, ?User $target = null): void
    {
        if (config('permission.teams')) {
            app(ScopedStaffRoleService::class)->authorizeManagement($actor, $target);

            return;
        }
        abort_unless($actor?->hasAnyRole(['owner', 'super_admin', 'admin', 'sales_manager']), 403);

        if ($actor->hasRole('owner')) {
            return;
        }

        abort_unless($actor->gym_id !== null, 403);

        if ($target !== null) {
            abort_if($target->hasRole('owner'), 403);
            abort_unless($target->gym_id !== null && (int) $target->gym_id === (int) $actor->gym_id, 403);
        }
    }

    public function authorizeRoles(?User $actor, ?array $names, ?User $target = null): Collection
    {
        // The existing form writer resolves role names globally. Do not run it during a scoped cutover.
        app(RoleIdentityResolver::class)->assertLegacy(DB::connection());
        $this->authorizeManagement($actor, $target);

        if (empty($names) || collect($names)->contains(fn ($name) => ! is_string($name) || $name === '')) {
            throw ValidationException::withMessages(['roles' => 'Please select valid roles.']);
        }

        $requested = collect($names)->unique()->values();
        $roles = Role::query()->where('guard_name', 'web')->whereIn('name', $requested)->get();

        if ($roles->count() !== $requested->count()) {
            throw ValidationException::withMessages(['roles' => 'Please select valid roles.']);
        }

        if ($actor->hasRole('owner')) {
            return $roles;
        }

        $available = Role::query()
            ->availableFor($actor)
            ->where('guard_name', 'web')
            ->where('name', '!=', 'owner')
            ->pluck('name');
        $current = $target?->roles()->where('guard_name', 'web')->pluck('name') ?? collect();
        $changed = $requested->diff($current)->merge($current->diff($requested));

        abort_unless($changed->diff($available)->isEmpty(), 403, 'You are not allowed to assign or remove these roles.');

        return $roles;
    }

    public function withRoles(?User $actor, UserDTO $data, ?User $target, Closure $work): User
    {
        if (config('permission.teams')) {
            return app(ScopedStaffRoleService::class)->write($actor, $data, $target, $work);
        }

        return $work($this->authorizeRoles($actor, $data->roles, $target));
    }

    public function assignRoles(User $user, Collection $roles, bool $replace = false): void
    {
        if (config('permission.teams')) {
            app(ScopedStaffRoleService::class)->assign($user, $roles);
        } elseif ($replace) {
            $user->syncRoles($roles);
        } else {
            $user->assignRole($roles);
        }
    }
}
