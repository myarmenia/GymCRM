<?php

namespace App\Services\MembershipSales;

use App\Models\Gym;
use App\Models\MembershipSale;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Services\Access\GymPermissionContext;
use Illuminate\Support\Facades\DB;

/** Authorization only; amounts, fiscalization and settlement keep their business rules. */
class MembershipAccessService
{
    public const ACTIONS = [
        'view' => 'memberships.view', 'profile' => 'memberships.profile.view',
        'sell' => 'memberships.sell', 'update' => 'memberships.update', 'delete' => 'memberships.delete',
        'pay' => 'memberships.payments.create', 'refund' => 'memberships.refund',
        'freeze' => 'memberships.freeze', 'cancel' => 'memberships.cancel',
        'plans' => 'membership_plans.manage', 'categories' => 'membership_categories.manage', 'discount' => 'discounts.apply',
    ];

    public function capabilities(?User $actor, ?int $gymId = null): array
    {
        if ($actor && app(GymPermissionContext::class)->isPlatformOwner($actor)) {
            return array_fill_keys(array_keys(self::ACTIONS), true);
        }
        $gymId ??= $actor?->gym_id;
        $gym = $gymId === null ? null : Gym::query()->find($gymId);
        $decisions = app(AccessService::class)->decisions($actor, array_values(self::ACTIONS), $gym);

        return array_map(fn ($permission) => $decisions[$permission], self::ACTIONS);
    }

    public function authorize(string $action, ?MembershipSale $sale = null, ?int $gymId = null): void
    {
        if (! config('permission.teams')) return;
        if ($sale !== null) {
            abort_unless($sale->exists && $sale->getConnection()->getName() === DB::getDefaultConnection(), 403);
            $gymId = (int) MembershipSale::query()->findOrFail($sale->id)->gym_id;
        }
        abort_unless($this->capabilities(auth()->user(), $gymId)[$action] ?? false, 403);
    }

    public function canOpenPayments(?User $actor): bool
    {
        $flags = $this->capabilities($actor);
        return $flags['profile'] || $flags['pay'] || $flags['refund'] || $flags['cancel'];
    }
}
