<?php

namespace App\Services\Access;

use App\Models\Gym;
use App\Models\SalaryPayableAssignment;
use App\Models\User;

class SalaryAccessService
{
    public const PERMISSIONS = [
        'view' => 'salaries.view', 'own' => 'salaries.view_own', 'pay' => 'salaries.pay',
        'refund' => 'salaries.refund', 'void' => 'salaries.void', 'transfer' => 'salaries.transfer',
    ];

    public function capabilities(?User $actor): array
    {
        $current = $actor?->exists ? User::query()->find($actor->id) : null;
        if ($actor !== null && $this->isOwner($actor)) {
            return [...array_fill_keys(array_keys(self::PERMISSIONS), true), 'own' => $current?->gym_id !== null, 'read' => true];
        }
        $gym = $current?->gym_id === null ? null : Gym::query()->find($current->gym_id);
        $decisions = app(AccessService::class)->decisions($actor, array_values(self::PERMISSIONS), $gym);
        $result = array_map(fn ($permission) => $decisions[$permission], self::PERMISSIONS);
        foreach (['pay', 'refund', 'void', 'transfer'] as $action) $result[$action] = $result[$action] && $result['view'];

        return [...$result, 'read' => $result['view'] || $result['own']];
    }

    public function isOwner(User $actor): bool
    {
        return config('permission.teams') ? app(GymPermissionContext::class)->isPlatformOwner($actor) : $actor->hasRole('owner');
    }

    public function ownOnly(User $actor): bool
    {
        return config('permission.teams') && ! $this->capabilities($actor)['view'];
    }

    /** Always return the persisted active identity, including its current gym. */
    public function authorize(User $actor, string $action = 'read', ?int $gymId = null, ?int $payeeId = null): User
    {
        if (! config('permission.teams')) return $actor;

        return app(GymPermissionContext::class)->forUser($actor, function (User $current, bool $owner) use ($action, $gymId, $payeeId) {
            if ($owner && $gymId === null) return $current;
            $gym = Gym::query()->find($gymId ?? $current->gym_id);
            $permissions = $action === 'read' ? ['salaries.view', 'salaries.view_own']
                : ['salaries.view', self::PERMISSIONS[$action] ?? abort(403)];
            $decisions = app(AccessService::class)->decisions($current, $permissions, $gym);
            if ($action === 'read') {
                abort_unless($decisions['salaries.view'] || ($decisions['salaries.view_own']
                    && ($payeeId === null || $payeeId === (int) $current->id)), 403);
            } else {
                abort_if(in_array(false, $decisions, true), 403);
            }

            return $current;
        });
    }

    public function trainer(int $id, string $action = 'read'): User
    {
        $trainer = User::query()->withTrainerRole()->findOrFail($id);
        $this->authorize(auth()->user(), $action, (int) $trainer->gym_id, $id);

        return $trainer;
    }

    /** A local assignment cannot authorize mutations of another gym's source or commission. */
    public function assignment(SalaryPayableAssignment $assignment): void
    {
        if (! config('permission.teams')) return;
        $assignment->loadMissing(['trainerMonthlySalary.personMembership.membershipSale', 'salespersonCommission.membershipSale',
            'trainerCommission.personMembership']);
        $membership = $assignment->trainerMonthlySalary?->personMembership;
        $sale = match ($assignment->source_type) {
            'trainer_monthly_salary' => $membership?->membershipSale,
            'salesperson_commission' => $assignment->salespersonCommission?->membershipSale,
            default => null,
        };
        abort_unless($sale !== null && (int) $sale->gym_id === (int) $assignment->gym_id, 403);
        if ($assignment->source_type === 'trainer_monthly_salary') {
            abort_unless($membership !== null && (int) $membership->gym_id === (int) $assignment->gym_id, 403);
        }
        if ($assignment->trainer_commission_id !== null) {
            $commission = $assignment->trainerCommission;
            abort_unless($commission !== null && $commission->personMembership !== null
                && (int) $commission->personMembership->gym_id === (int) $assignment->gym_id
                && (int) $commission->membership_sale_id === (int) $sale->id, 403);
        }
    }
}
