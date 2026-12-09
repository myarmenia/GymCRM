<?php

namespace App\Services\Access;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class GymRoleEditorAccess
{
    public function actor(?User $actor): User
    {
        abort_unless($actor?->exists && $actor->getConnection()->getName() === DB::getDefaultConnection(), 403);
        $current = User::query()->find($actor->getKey());
        abort_unless($current?->active && $current->hasRole(['owner', 'super_admin'], 'web'), 403);

        return $current;
    }

    public function forGym(?User $actor, int $gymId): User
    {
        $current = $this->actor($actor);
        abort_unless($current->hasRole('owner', 'web')
            || ($current->gym_id !== null && (int) $current->gym_id === $gymId), 403);

        return $current;
    }
}
