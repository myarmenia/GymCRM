<?php

namespace App\Services\Access;

use App\Models\Gym;
use App\Models\User;
use App\Services\People\MemberAccessService;

/** Staff authorization; paid-service eligibility at a device remains a business rule. */
class VisitorServiceAccessService
{
    public const PERMISSIONS = ['view' => 'visitor_services.view', 'manage' => 'visitor_services.manage',
        'sell' => 'visitor_services.sell', 'cancel' => 'visitor_services.cancel'];

    public function capabilities(?User $actor): array
    {
        $denied = array_fill_keys([...array_keys(self::PERMISSIONS), 'entry'], false);
        if (! config('permission.teams')) {
            if ($actor?->gym_id === null) return $denied;
            $view = $actor->hasAnyRole(['super_admin', 'sales_manager', 'manager']);
            $sell = $actor->hasAnyRole(['sales_manager', 'manager']) && ! $actor->hasRole('super_admin');
            return ['view' => $view, 'manage' => $actor->hasAnyRole(['super_admin', 'sales_manager']),
                'sell' => $sell, 'cancel' => $sell, 'entry' => $sell];
        }

        if (! $actor?->exists) return $denied;
        // Select the persisted gym; AccessService revalidates the original identity and scoped assignment.
        $current = User::query()->find($actor->getKey());
        if ($current?->gym_id === null) return $denied;
        $decisions = app(AccessService::class)->decisions($actor, array_values(self::PERMISSIONS),
            Gym::query()->find($current->gym_id));
        $flags = array_map(fn ($permission) => $decisions['visitor_services.view'] && $decisions[$permission], self::PERMISSIONS);
        $flags['entry'] = $flags['view'] && app(MemberAccessService::class)->capabilities($current)['visits'];
        return $flags;
    }

    public function authorize(?User $actor, string $action): void
    {
        if (config('permission.teams')) abort_unless($this->capabilities($actor)[$action] ?? false, 403);
    }

    public function gymId(?User $actor): int
    {
        $gymId = config('permission.teams')
            ? app(GymPermissionContext::class)->forUser($actor, fn (User $current) => $current->gym_id)
            : $actor?->gym_id;
        abort_unless($gymId !== null && (int) $gymId > 0, 403);
        return (int) $gymId;
    }

    public function action(string $method): string
    {
        return match ($method) {
            'index', 'categoriesIndex', 'salesIndex', 'pending', 'acknowledge' => 'view',
            'categoriesCreate', 'categoriesEdit', 'storeCategory', 'updateCategory',
            'createService', 'editService', 'storeService', 'updateService' => 'manage',
            'createSale', 'storeForPerson', 'searchPeople', 'storeSale' => 'sell',
            'recordEntry' => 'entry', 'cancelSale' => 'cancel', default => abort(403),
        };
    }
}
