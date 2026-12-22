<?php

namespace App\Services\Access;

use App\Models\Gym;
use App\Models\User;

/** Financial forms share the ledger screen; personal cashbox never grants gym-wide visibility. */
class FinanceAccessService
{
    public const PERMISSIONS = [
        'view' => 'finance.view',
        'create' => 'finance.transactions.create',
        'reverse' => 'finance.transactions.reverse',
        'categories' => 'finance.categories.manage',
        'ownCashbox' => 'finance.cashbox.view_own',
    ];

    public function capabilities(?User $actor): array
    {
        $current = $actor?->exists ? User::query()->find($actor->id) : null;
        $owner = $actor !== null && app(GymPermissionContext::class)->isPlatformOwner($actor);
        if ($owner) {
            return [...array_fill_keys(array_keys(self::PERMISSIONS), true), 'ownCashbox' => $current?->gym_id !== null];
        }
        $gym = $current?->gym_id === null ? null : Gym::query()->find($current->gym_id);
        $decisions = app(AccessService::class)->decisions($actor, array_values(self::PERMISSIONS), $gym);
        $result = array_map(fn ($permission) => $decisions[$permission], self::PERMISSIONS);
        foreach (['create', 'reverse', 'categories'] as $action) $result[$action] = $result[$action] && $result['view'];

        return $result;
    }

    public function isOwner(User $actor): bool
    {
        return config('permission.teams') ? app(GymPermissionContext::class)->isPlatformOwner($actor) : $actor->hasRole('owner');
    }

    /** Refresh identity and gym before every financial read/write; route input never selects an employee's gym. */
    public function authorize(User $actor, string $action, ?int $gymId = null): User
    {
        if (! config('permission.teams')) return $actor;
        abort_unless(isset(self::PERMISSIONS[$action]), 403);

        return app(GymPermissionContext::class)->forUser($actor, function (User $current, bool $owner) use ($action, $gymId) {
            if ($action === 'ownCashbox') abort_unless($current->gym_id !== null, 403);
            if ($owner && $gymId === null) return $current;
            $gym = Gym::query()->find($gymId ?? $current->gym_id);
            $access = app(AccessService::class);
            $access->authorize($current, self::PERMISSIONS[$action], $gym);
            if (in_array($action, ['create', 'reverse', 'categories'], true)) {
                $access->authorize($current, self::PERMISSIONS['view'], $gym);
            }

            return $current;
        });
    }
}
