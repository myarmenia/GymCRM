<?php

namespace App\Services\Access;

use App\Models\User;
use App\Services\Users\ScopedStaffRoleService;
use Illuminate\Support\Facades\DB;

class GymRoleEditorAccess
{
    public function actor(?User $actor): User
    {
        $identity = $this->identity($actor);
        abort_unless(! $identity['owner'] && in_array('super_admin', $identity['names'], true), 403);

        return $identity['user'];
    }

    public function forGym(?User $actor, int $gymId): User
    {
        $current = $this->actor($actor);
        abort_unless($current->gym_id !== null && (int) $current->gym_id === $gymId, 403);

        return $current;
    }

    /** Template-only initialization remains available when the owner creates a gym. */
    public function forInitialization(?User $actor, int $gymId): User
    {
        $identity = $this->identity($actor);
        $current = $identity['user'];
        abort_unless($identity['owner'] || (in_array('super_admin', $identity['names'], true)
            && $current->gym_id !== null && (int) $current->gym_id === $gymId), 403);

        return $current;
    }

    private function identity(?User $actor): array
    {
        if (config('permission.teams')) {
            return app(ScopedStaffRoleService::class)->identity($actor);
        }
        abort_unless($actor?->exists && $actor->getConnection()->getName() === DB::getDefaultConnection(), 403);
        $current = User::query()->find($actor->getKey());
        abort_unless($current?->active, 403);

        return ['user' => $current, 'owner' => $current->hasRole('owner', 'web'),
            'names' => $current->roles()->where('guard_name', 'web')->pluck('name')->all()];
    }
}
