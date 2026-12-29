<?php

namespace App\Services\Audit;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Access\GymPermissionContext;
use Illuminate\Database\Eloquent\Model;

class ActivityLogService
{
    public function log(
        string $action,
        string $message,
        Model $entity,
        ?array $changes = null,
        ?array $meta = null,
        ?int $gymId = null,
        ?int $userId = null,
    ): ActivityLog {
        $actorId = $userId ?? auth()->id();
        $actor = $actorId === auth()->id()
            ? auth()->user()
            : User::withTrashed()->find($actorId);

        $currentActor = config('permission.teams') ? $actor?->fresh() : $actor;

        return ActivityLog::query()->create([
            'gym_id' => $gymId ?? auth()->user()?->gym_id,
            'user_id' => $actorId,
            'action' => $action,
            'loggable_type' => $entity::class,
            'loggable_id' => $entity->getKey(),
            'message' => $message,
            'changes' => $changes,
            'meta' => [...($meta ?? []), 'actor_is_owner' => $currentActor && config('permission.teams')
                ? app(GymPermissionContext::class)->isPlatformOwner($currentActor)
                : (bool) $actor?->hasRole('owner')],
        ]);
    }
}
