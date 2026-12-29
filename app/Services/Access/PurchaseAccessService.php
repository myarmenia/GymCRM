<?php

namespace App\Services\Access;

use App\Models\Gym;
use App\Models\User;

/** Product sales use their own actions within the inventory module. */
class PurchaseAccessService
{
    public const PERMISSIONS = ['view' => 'products.sales.view', 'sell' => 'products.sell', 'refund' => 'products.refund'];

    public function capabilities(?User $actor): array
    {
        $denied = array_fill_keys(array_keys(self::PERMISSIONS), false);
        if (! $actor?->exists) return $denied;
        $current = User::query()->find($actor->getKey());
        if ($current?->gym_id === null) return $denied;
        $decisions = app(AccessService::class)->decisions($actor, array_values(self::PERMISSIONS), Gym::find($current->gym_id));
        return [
            'view' => $decisions['products.sales.view'],
            'sell' => $decisions['products.sell'],
            'refund' => $decisions['products.sales.view'] && $decisions['products.refund'],
        ];
    }

    public function authorize(?User $actor, string $action): void
    {
        abort_unless(isset(self::PERMISSIONS[$action]), 403);
        if (config('permission.teams')) abort_unless($this->capabilities($actor)[$action], 403);
    }

    public function gymId(?User $actor, string $action): int
    {
        $this->authorize($actor, $action);
        $gymId = config('permission.teams')
            ? app(GymPermissionContext::class)->forUser($actor, fn (User $current) => $current->gym_id)
            : $actor?->gym_id;
        abort_unless($gymId !== null && (int) $gymId > 0, 403);
        return (int) $gymId;
    }

    /** Submitted gym/operator IDs must agree with the authenticated, persisted identity. */
    public function authorizeGym(string $action, int $gymId, ?int $userId = null): void
    {
        if (! config('permission.teams')) return;
        $actor = auth()->user();
        abort_unless($this->gymId($actor, $action) === $gymId, 403);
        if ($userId !== null) abort_unless((int) $actor->getKey() === $userId, 403);
    }

    public function action(string $method): string
    {
        return match ($method) {
            'history' => 'view', 'index', 'sell' => 'sell', 'refund', 'retryRefund' => 'refund', default => abort(403),
        };
    }
}
