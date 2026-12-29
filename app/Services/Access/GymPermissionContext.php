<?php

namespace App\Services\Access;

use App\Models\Gym;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use InvalidArgumentException;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use WeakMap;

/** Context is a query boundary, not permission to act on the chosen gym. */
class GymPermissionContext
{
    private WeakMap $users;
    private array $frames = [];
    private int $sequence = 0;
    private bool $managed = false;

    public function __construct(private readonly RoleIdentityResolver $roles)
    {
        $this->users = new WeakMap;
    }

    public function teamsEnabled(): bool
    {
        if (! config('permission.teams') && ! app()->resolved(PermissionRegistrar::class)) {
            return false;
        }
        $registrar = app(PermissionRegistrar::class);
        if ($registrar->teams !== (bool) config('permission.teams')) {
            throw new LogicException('Permission configuration changed in a running process; restart it before selecting gym context.');
        }

        return $registrar->teams;
    }

    /** Fresh identity and assignment; never derives scope from submitted input. */
    public function forUser(?User $actor, Closure $work): mixed
    {
        abort_unless($actor?->exists && $actor->getConnection()->getName() === DB::getDefaultConnection(), 403);
        $enabled = $this->teamsEnabled();
        abort_if($enabled && $actor->getConnectionName() !== DB::getDefaultConnection(), 403);
        $current = User::query()->find($actor->getKey());
        abort_unless($current?->active, 403);
        $owner = $this->isPlatformOwner($current);
        $gym = null;
        if (! $owner) {
            abort_if($current->gym_id === null, 403, 'An assigned gym is required for permission context.');
            $gym = Gym::query()->find($current->gym_id);
            abort_unless($gym !== null, 403, 'An existing assigned gym is required for permission context.');
        }
        if ($enabled) {
            try {
                $this->roles->scopedAssignments(DB::connection(), $current->getKey(), $current->getMorphClass(), $gym?->uuid);
            } catch (RuntimeException|InvalidArgumentException) {
                abort(403, 'Permission assignments require migration review.');
            }
        }

        if ($owner) {
            return $this->platform(fn () => $work($current, true), $actor, $current);
        }

        return $this->gym($gym, fn () => $work($current, false), $actor, $current);
    }

    /** Raw global-owner lookup remains valid inside another gym's context. */
    public function isPlatformOwner(User $actor): bool
    {
        if (! $actor->exists || $actor->getConnection()->getName() !== DB::getDefaultConnection()
            || ($this->teamsEnabled() && $actor->getConnectionName() !== DB::getDefaultConnection())
            || ! User::query()->whereKey($actor->getKey())->where('active', true)->exists()) {
            return false;
        }
        $tables = config('permission.table_names');
        $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $modelKey = config('permission.column_names.model_morph_key', 'model_id');
        $scope = config('permission.column_names.team_foreign_key', 'team_id');
        $query = DB::table($tables['model_has_roles'].' as assignments')
            ->join($tables['roles'].' as roles', 'roles.id', '=', 'assignments.'.$roleKey)
            ->where('assignments.'.$modelKey, $actor->getKey())->where('assignments.model_type', $actor->getMorphClass())
            ->where('roles.name', 'owner')->where('roles.guard_name', 'web');
        foreach ([$tables['roles'] => 'roles', $tables['model_has_roles'] => 'assignments'] as $table => $alias) {
            if (DB::getSchemaBuilder()->hasColumn($table, $scope)) {
                $query->whereNull($alias.'.'.$scope);
            } elseif ($this->teamsEnabled()) {
                throw new LogicException('Platform owner context requires prepared role and pivot scope columns.');
            }
        }
        $owners = $query->limit(2)->get(['roles.name', 'roles.guard_name']);

        return $owners->count() === 1 && $owners->first()->name === 'owner' && $owners->first()->guard_name === 'web';
    }

    /** Trusted job/command input must use the portable UUID, never a remote ID. */
    public function gymUuid(string $uuid, Closure $work, User ...$users): mixed
    {
        abort_unless(Str::isUuid($uuid), 403);
        $gyms = Gym::query()->where('uuid', strtolower($uuid))->limit(2)->get();
        abort_unless($gyms->count() === 1, 403);

        return $this->gym($gyms->first(), $work, ...$users);
    }

    public function gym(Gym $gym, Closure $work, User ...$users): mixed
    {
        abort_unless($gym->exists && $gym->getConnection()->getName() === DB::getDefaultConnection()
            && (! $this->teamsEnabled() || $gym->getConnectionName() === DB::getDefaultConnection())
            && (int) $gym->getKey() > 0 && Gym::query()->whereKey($gym->getKey())->exists(), 403);

        return $this->within((int) $gym->getKey(), $work, $users);
    }

    public function platform(Closure $work, User ...$users): mixed
    {
        return $this->within(null, $work, $users);
    }

    public function isolated(Closure $work): mixed
    {
        $token = $this->beginBoundary();
        try {
            return $work();
        } finally {
            $this->finish($token);
        }
    }

    /** Start a request/job/command with no inherited authorization context. */
    public function beginBoundary(): int
    {
        $token = $this->push($this->managed);
        $this->managed = false;
        $this->setTeam(null);

        return $token;
    }

    /** Unwind abandoned nested frames too; repeated completion is harmless. */
    public function finish(int $token): void
    {
        foreach ($this->frames as $index => $frame) {
            if ($frame['token'] !== $token) {
                continue;
            }
            $this->frames = array_slice($this->frames, 0, $index);
            $sameConnection = $frame['connection'] === DB::getDefaultConnection();
            $this->managed = $sameConnection && $frame['managed'];
            $this->setTeam($sameConnection ? $frame['previous'] : null);

            return;
        }
    }

    public function reset(): void
    {
        $this->frames = [];
        $this->managed = false;
        $this->setTeam(null);
    }

    private function within(?int $id, Closure $work, array $users): mixed
    {
        $enabled = $this->teamsEnabled();
        foreach ($users as $user) {
            $this->users[$user] = true;
        }
        $token = $this->push(true);
        $this->managed = true;
        try {
            $this->setTeam($enabled ? $id : $this->team());
            return $work();
        } finally {
            $this->finish($token);
        }
    }

    private function push(bool $restore): int
    {
        $token = ++$this->sequence;
        $this->frames[] = ['token' => $token, 'previous' => $restore ? $this->team() : null,
            'managed' => $this->managed, 'connection' => DB::getDefaultConnection()];

        return $token;
    }

    private function team(): int|string|null
    {
        return app()->resolved(PermissionRegistrar::class) ? app(PermissionRegistrar::class)->getPermissionsTeamId() : null;
    }

    private function setTeam(int|string|null $id): void
    {
        if (app()->resolved(PermissionRegistrar::class) || config('permission.teams')) {
            app(GymRolePublicationCache::class)->refresh();
            $registrar = app(PermissionRegistrar::class);
            foreach ($this->users as $user => $_) {
                $user->unsetRelation('roles')->unsetRelation('permissions');
                $registrar->forgetWildcardPermissionIndex($user);
            }
            $registrar->setPermissionsTeamId($id);
        }
    }
}
