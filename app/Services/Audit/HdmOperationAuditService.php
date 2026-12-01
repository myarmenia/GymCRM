<?php

namespace App\Services\Audit;

use App\Models\HdmOperation;
use App\Models\MembershipPlanPayment;
use App\Services\Audit\Snapshots\HdmOperationSnapshotFactory;
use Illuminate\Support\Facades\Auth;

class HdmOperationAuditService
{
    public function __construct(
        protected AuditManager $auditManager,
        protected HdmOperationSnapshotFactory $snapshotFactory,
    ) {}

    public function snapshot(HdmOperation $operation): array
    {
        return $this->snapshotFactory->make($operation);
    }

    public function afterStatusChanged(HdmOperation $operation, array $oldSnapshot): void
    {
        $operation->load('operationable');
        $payment = $operation->operationable instanceof MembershipPlanPayment
            ? $operation->operationable
            : null;
        $gymId = $payment?->membershipSale?->gym_id;
        $action = match ($operation->status) {
            'success' => 'hdm.operation_succeeded',
            'failed' => 'hdm.operation_failed',
            default => 'hdm.operation_status_changed',
        };

        $this->auditManager->updated(
            entity: $operation,
            action: $action,
            oldSnapshot: $oldSnapshot,
            newSnapshot: $this->snapshot($operation),
            message: "HDM operation #{$operation->id} changed to {$operation->status}",
            gymId: $gymId,
            userId: Auth::id() ?? $operation->user_id,
        );
    }
}
