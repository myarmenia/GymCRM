<?php

namespace App\Services\Users;

use App\DTO\User\UserDTO;
use App\Models\Gym;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Services\Access\GymPermissionContext;
use App\Services\Access\GymRolePublicationService;
use App\Services\Access\RoleIdentityResolver;
use App\Services\Access\ScopedPermissionState;
use App\Support\Access\AccessCatalog;
use App\Support\Access\GymRoleIdentity;
use App\Support\Access\GymRolePublicationSnapshot;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Prepared scoped staff forms/writer; working applications remain in legacy mode. */
class ScopedStaffRoleService
{
    public function __construct(
        private readonly RoleIdentityResolver $identities,
        private readonly GymRolePublicationService $publications,
        private readonly GymRolePublicationSnapshot $snapshots,
        private readonly GymPermissionContext $context,
    ) {}

    public function canViewList(?User $actor): bool
    {
        return $this->can($actor, 'staff.view');
    }

    public function identity(?User $actor): array
    {
        return $this->actor($actor);
    }

    public function can(?User $actor, string $permission, ?User $target = null, ?int $gymId = null): bool
    {
        try {
            $identity = $this->actor($actor);
            if ($target !== null) {
                $target = $this->localUser($target);
                if ($target->gym_id === null || in_array('owner', $this->names($target), true)) {
                    return false;
                }
                $gymId = $target->gym_id;
            }
            if ($gymId === null && $target === null && $identity['owner']) {
                return in_array($permission, app(AccessCatalog::class)->permissions('staff'), true);
            }
            $gymId ??= $identity['user']->gym_id;
            $gym = $gymId === null ? null : Gym::query()->find($gymId);

            return app(AccessService::class)->allows($identity['user'], $permission, $gym);
        } catch (HttpException $error) {
            if ($error->getStatusCode() !== 403) {
                throw $error;
            }

            return false;
        }
    }

    public function authorize(?User $actor, string $permission, ?User $target = null, ?int $gymId = null): void
    {
        abort_unless($this->can($actor, $permission, $target, $gymId), 403);
    }

    public function roleNames(User $user): array
    {
        return $this->names($this->localUser($user));
    }

    /** Keep generic table/attendance writes under the same reviewed scope as forms. */
    public function mutate(?User $actor, User $target, string $permission, Closure $work): mixed
    {
        if (! config('permission.teams') || DB::transactionLevel() < 1) {
            throw new RuntimeException('Scoped staff writes require team mode and a local transaction.');
        }
        $before = $this->localUser($target);
        $this->authorize($actor, $permission, $before);
        $this->lockState(Gym::query()->findOrFail($before->gym_id), [$actor->id, $target->id]);
        $current = $this->localUser($target);
        $this->authorize($actor, $permission, $current);
        $gym = Gym::query()->findOrFail($current->gym_id);
        $this->publication($gym);

        return $this->context->gym($gym, fn () => $work($current), $actor, $target, $current);
    }

    public function authorizeManagement(?User $actor, ?User $target = null): array
    {
        $identity = $this->actor($actor);
        abort_unless($target === null
            ? ($this->can($actor, 'staff.create') || $this->can($actor, 'staff.update'))
            : $this->can($actor, 'staff.update', $target), 403);
        if ($target !== null) {
            $current = $this->localUser($target);
            $targetRoles = $this->names($current);
            // Platform-owner promotion/removal/profile administration is a separate operation.
            abort_if(in_array('owner', $targetRoles, true), 403);
            abort_unless($identity['owner'] || (int) $current->gym_id === (int) $identity['user']->gym_id, 403);
        }

        return $identity;
    }

    public function options(?User $actor, ?int $gymId = null, ?User $target = null): array
    {
        $identity = $this->authorizeManagement($actor, $target);
        $this->authorize($actor, $target === null ? 'staff.create' : 'staff.update', $target, $gymId);
        if ($target === null) {
            $this->authorize($actor, 'staff.roles.assign', null, $gymId);
        }
        if ($identity['owner'] && $target === null && $gymId === null) {
            return $this->form([], null, null, [], true);
        }
        $gym = $this->gym($identity, $gymId, $target);
        $publication = $this->publication($gym);
        $current = $target === null ? [] : $this->names($this->localUser($target));
        $allowed = $this->available($identity, $publication);
        $roles = [];
        foreach ($publication['roles'] as $name => $definition) {
            if (in_array($name, [...$allowed, ...$current], true)) {
                $roles[] = ['name' => $name, 'guard_name' => 'web', 'g_name' => $definition['g_name']];
            }
        }

        return [...$this->form($roles, $gym, $this->snapshots->fingerprint($publication), $current, $identity['owner'] && $target === null),
            'canAssignStaffRoles' => $this->can($actor, 'staff.roles.assign', $target, $gym->id),
            'canChangeStaffStatus' => $target === null || $this->can($actor, 'staff.status.update', $target),
            'staffVersion' => $target === null ? null : (int) $this->localUser($target)->version];
    }

    /** Called inside the existing local UserService transaction; all rejection checks precede profile/files. */
    public function write(?User $actor, UserDTO $data, ?User $target, Closure $work): User
    {
        if (! config('permission.teams') || DB::transactionLevel() < 1) {
            throw new RuntimeException('Scoped staff writes require team mode and a local transaction.');
        }
        $this->context->teamsEnabled();
        $before = $this->authorizeManagement($actor, $target);
        $selected = $this->gym($before, $data->gym_id, $target);
        $this->lockState($selected, array_filter([$actor->id, $target?->id]));
        $identity = $this->authorizeManagement($actor, $target);
        $gym = $this->gym($identity, $data->gym_id, $target);
        $this->authorize($actor, $target === null ? 'staff.create' : 'staff.update', $target, $gym->id);
        $publication = $this->publication($gym);
        if (! is_string($data->role_publication) || ! hash_equals($this->snapshots->fingerprint($publication), $data->role_publication)) {
            throw ValidationException::withMessages(['roles' => __('staff_roles.changed')]);
        }
        $current = $target === null ? null : $this->localUser($target);
        if ($current !== null && $data->staff_version !== (int) $current->version) {
            throw ValidationException::withMessages(['roles' => __('staff_roles.employee_changed')]);
        }
        $names = $data->roles;
        if (! is_array($names) || $names === [] || count($names) !== count(array_unique($names, SORT_REGULAR))
            || collect($names)->contains(fn ($name) => ! is_string($name) || ! isset($publication['roles'][$name]))) {
            throw ValidationException::withMessages(['roles' => __('staff_roles.invalid')]);
        }
        $existing = $current === null ? [] : $this->names($current);
        $changed = array_merge(array_diff($names, $existing), array_diff($existing, $names));
        if ($target === null || $changed !== []) {
            $this->authorize($actor, 'staff.roles.assign', $target, $gym->id);
        }
        if ($current !== null) {
            $data->active ??= (bool) $current->active;
            if ($data->active !== (bool) $current->active) {
                $this->authorize($actor, 'staff.status.update', $target);
            }
        }
        abort_unless(array_diff($changed, $this->available($identity, $publication)) === [], 403);
        $roles = new Collection(array_map(fn ($name) => Role::query()->findOrFail(
            $this->identities->scopedRoleId(DB::connection(), GymRoleIdentity::gym($gym->uuid, $name))
        ), $names));
        $data->gym_id = (int) $gym->id;
        $this->entryCode($data, $current);

        return $this->context->gym($gym, function () use ($work, $roles, $current, $gym): User {
            $result = $work($roles);
            if ($current === null) {
                $meta = ['schema' => 'gym_staff_birth_v1', 'user_uuid' => $result->uuid, 'gym_uuid' => $gym->uuid,
                    'version' => 1, 'created_at' => $result->getRawOriginal('created_at')];
                DB::table('activity_logs')->insert(['gym_id' => $gym->id, 'user_id' => null,
                    'action' => 'user.scoped_account_created', 'loggable_type' => User::class, 'loggable_id' => $result->id,
                    'message' => 'New scoped staff identity created.', 'meta' => json_encode($meta, JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now()]);
            }
            if ($current !== null && (int) $result->version === (int) $current->version) {
                $result->version = (int) $current->version + 1;
                $result->save();
            }
            $result->unsetRelation('roles')->unsetRelation('permissions');

            return $result;
        }, $actor, $identity['user'], ...($target === null ? [] : [$target]));
    }

    /** Local IDs are resolved above, never accepted from the browser or ambient team context. */
    public function assign(User $user, Collection $roles): void
    {
        if (! config('permission.teams') || DB::transactionLevel() < 1
            || (int) getPermissionsTeamId() !== (int) $user->gym_id) {
            throw new RuntimeException('Scoped staff assignments require the reviewed local gym transaction.');
        }
        foreach ($roles as $role) {
            if ($role->guard_name !== 'web' || $role->name === 'owner' || (int) $role->team_id !== (int) $user->gym_id) {
                throw new RuntimeException('Staff roles must belong to the employee gym.');
            }
        }
        $table = config('permission.table_names.model_has_roles');
        $modelKey = config('permission.column_names.model_morph_key', 'model_id');
        $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        DB::table($table)->where($modelKey, $user->id)->where('model_type', $user->getMorphClass())->delete();
        DB::table($table)->insert($roles->map(fn ($role) => [$modelKey => $user->id, $roleKey => $role->id,
            'model_type' => $user->getMorphClass(), 'team_id' => $user->gym_id])->all());
        $user->unsetRelation('roles')->unsetRelation('permissions');
        DB::afterCommit(fn () => app(PermissionRegistrar::class)->forgetWildcardPermissionIndex());
    }

    private function actor(?User $actor): array
    {
        abort_unless(config('permission.teams') && $actor?->exists, 403);
        $this->context->teamsEnabled();
        $current = $this->localUser($actor);
        abort_unless($current->active, 403);
        $names = $this->names($current);

        return ['user' => $current, 'names' => $names, 'owner' => $names === ['owner']];
    }

    private function lockState(?Gym $gym = null, array $userIds = []): void
    {
        $this->context->teamsEnabled();
        if (! app()->isDownForMaintenance()) {
            $state = app(ScopedPermissionState::class);
            $state->assertPrepared(DB::connection());
            $state->lockGym(DB::connection(), $gym?->uuid);
            DB::table('users')->whereIn('id', $userIds)->orderBy('id')->lockForUpdate()->get();
            foreach (['model_has_roles', 'model_has_permissions'] as $key) {
                DB::table(config('permission.table_names.'.$key))
                    ->whereIn(config('permission.column_names.model_morph_key', 'model_id'), $userIds)->lockForUpdate()->get();
            }

            return;
        }
        // Rehearsal retains the converter's conservative whole-database lock order.
        foreach (['gyms', 'gym_role_drafts', 'gym_role_publications', config('permission.table_names.roles'),
            config('permission.table_names.permissions'), 'users'] as $table) {
            DB::table($table)->orderBy('id')->lockForUpdate()->get();
        }
        foreach (['role_has_permissions', 'model_has_roles', 'model_has_permissions'] as $key) {
            DB::table(config('permission.table_names.'.$key))->lockForUpdate()->get();
        }
    }

    private function localUser(User $user): User
    {
        abort_unless($user->exists && $user->getConnection()->getName() === DB::getDefaultConnection(), 403);
        $current = User::query()->find($user->id);
        abort_unless($current !== null && $current->uuid === $user->uuid, 403);

        return $current;
    }

    private function names(User $user): array
    {
        if (DB::table(config('permission.table_names.model_has_permissions'))
            ->where(config('permission.column_names.model_morph_key', 'model_id'), $user->id)
            ->where('model_type', $user->getMorphClass())->exists()) {
            abort(403, 'Direct permission grants require review.');
        }
        $gymUuid = $user->gym_id === null ? null : Gym::query()->whereKey($user->gym_id)->value('uuid');
        try {
            return array_map(fn ($role) => $role->name, $this->identities->scopedAssignments(DB::connection(), $user->id, $user->getMorphClass(), $gymUuid));
        } catch (RuntimeException|\InvalidArgumentException) {
            abort(403, 'Staff role assignments require migration review.');
        }
    }

    private function gym(array $identity, ?int $gymId, ?User $target): Gym
    {
        $current = $target === null ? null : $this->localUser($target);
        $expected = $current?->gym_id ?? ($identity['owner'] ? $gymId : $identity['user']->gym_id);
        if ($current !== null && $gymId !== null && $gymId !== (int) $current->gym_id) {
            throw ValidationException::withMessages(['gym_id' => __('staff_roles.move_separately')]);
        }
        abort_unless($identity['owner'] || $gymId === null || $gymId === (int) $identity['user']->gym_id, 403);
        $gym = $expected === null ? null : Gym::query()->find($expected);
        if ($gym === null) {
            throw ValidationException::withMessages(['gym_id' => __('staff_roles.choose_gym')]);
        }

        return $gym;
    }

    private function publication(Gym $gym): array
    {
        $packet = $this->publications->snapshot(DB::connection(), $gym->uuid);
        if ($packet === null) {
            throw ValidationException::withMessages(['roles' => __('staff_roles.unpublished')]);
        }

        return $packet;
    }

    private function available(array $identity, array $publication): array
    {
        if ($identity['owner']) {
            return array_keys($publication['roles']);
        }
        $groups = $identity['names'];
        if (in_array('admin', $groups, true)) {
            $groups[] = 'super_admin';
        }

        return array_keys(array_filter($publication['roles'], fn ($role) => in_array($role['g_name'], $groups, true)));
    }

    private function entryCode(UserDTO $data, ?User $current): void
    {
        if ($current !== null) {
            $existing = DB::table('entry_permissions as p')->leftJoin('entry_codes as c', 'c.id', '=', 'p.entry_code_id')
                ->where('p.relation_id', $current->id)->where('p.relation_type', $current->getMorphClass())->whereNull('p.deleted_at')
                ->get(['c.id', 'c.gym_id', 'c.deleted_at']);
            if ($existing->count() > 1 || $existing->contains(fn ($code) => $code->id === null
                || (int) $code->gym_id !== $data->gym_id || $code->deleted_at !== null)) {
                throw ValidationException::withMessages(['entry_code_id' => __('staff_roles.invalid_code')]);
            }
        }
        if ($data->entry_code_id === null) {
            return;
        }
        $code = DB::table('entry_codes')->where('id', $data->entry_code_id)->whereNull('deleted_at')->lockForUpdate()->first();
        $model = new User;
        $occupied = DB::table('entry_permissions')->where('entry_code_id', $data->entry_code_id)->whereNull('deleted_at')
            ->where(fn ($query) => $query->where('relation_type', '!=', $model->getMorphClass())
                ->orWhere('relation_id', '!=', $current?->id ?? 0))->exists();
        if ($code === null || (int) $code->gym_id !== $data->gym_id || $occupied) {
            throw ValidationException::withMessages(['entry_code_id' => __('staff_roles.invalid_code')]);
        }
    }

    private function form(array $roles, ?Gym $gym, ?string $publication, array $selected, bool $canSelect): array
    {
        return ['roles' => $roles, 'scopedRoleSelection' => true, 'rolePublication' => $publication,
            'staffGymId' => $gym?->id, 'staffGymName' => $gym?->name, 'selectedRoleNames' => $selected,
            'canSelectGym' => $canSelect, 'roleSelectionLabels' => ['choose_gym' => __('staff_roles.choose_gym'),
                'load_failed' => __('staff_roles.load_failed'), 'loading' => __('staff_roles.loading'), 'retry' => __('staff_roles.retry')]];
    }
}
