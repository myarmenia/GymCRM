<?php

// app/Services/Hdm/HdmOperationService.php

namespace App\Services\Hdm;

use App\Interfaces\Hdm\HdmOperationInterface;
use App\Models\HdmCashier;
use App\Models\HdmOperation;
use App\Models\MembershipPlanPayment;
use App\Models\Purchase;
use App\Services\Audit\HdmOperationAuditService;
use App\Services\Finance\FinancialLedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class HdmOperationService
{
    public function __construct(
        private HdmOperationInterface $operationRepository,
        private FinancialLedgerService $financialLedgerService,
        private HdmPrepaymentTerminationService $prepaymentTerminationService,
        private HdmOperationAuditService $hdmOperationAuditService,
        private HdmCardPaymentService $cardPayments,
    ) {}

    /**
     * Обновление статуса операции
     */
    public function updateStatus(array $data): array
    {
        try {
            $visitorServiceOperationChanged = false;
            DB::transaction(function () use ($data, &$visitorServiceOperationChanged) {
                $responseText = strtolower(json_encode($data['response'] ?? []));
                $operation = HdmOperation::query()->lockForUpdate()->findOrFail($data['operation_id']);
                if ($operation->transaction_type === HdmCardPaymentService::RESOLUTION_TYPE) {
                    throw new \LogicException('A manual card resolution cannot be changed through an HDM callback.');
                }
                if (! empty($data['receipt_check'])) {
                    throw new \LogicException(__('backend.membership_sales.card_receipt_check_deferred'));
                }
                $data['response'] = HdmCardPaymentService::normalizeResponse($data['response'] ?? []);
                if (in_array($operation->status, ['success', 'external'], true) && $data['status'] !== $operation->status) {
                    return;
                }
                if ($operation->operationable_type === \App\Models\VisitorServiceSale::class) {
                    $visitorServiceOperationChanged = $operation->status !== $data['status']
                        || $operation->crn !== ($data['crn'] ?? $operation->crn)
                        || $operation->rseq !== ($data['rseq'] ?? $operation->rseq)
                        || $operation->response !== $data['response'];
                }
                $oldSnapshot = $operation ? $this->hdmOperationAuditService->snapshot($operation) : null;

                // 1. Обновляем операцию
                $this->operationRepository->update($data['operation_id'], [
                    'status' => $data['status'],
                    'response' => $data['response'] ?? null,
                    'crn' => $data['crn'] ?? $operation->crn,
                    'rseq' => $data['rseq'] ?? $operation->rseq,
                    'error_message' => $data['status'] !== 'success' ? json_encode($data['response'] ?? null) : null,
                ]);

                $operation->refresh();
                $this->cardPayments->settleFromResponse($operation, $data['response'] ?? []);
                $this->reconcilePurchaseCardSale($operation);
                if ($operation->operationable_type === \App\Models\VisitorServiceSale::class
                    && $operation->transaction_type === 'refund') {
                    $serviceSale = $operation->operationable;
                    if ($serviceSale?->status === 'cancellation_pending'
                        && $serviceSale->hdmOperations()->where('transaction_type', 'refund')
                            ->latest('id')->value('id') === $operation->id) {
                        if ($operation->status === 'success') {
                            $serviceSale->update(['status' => 'cancelled']);
                        } elseif ($operation->status === 'failed') {
                            $serviceSale->update(['status' => 'active']);
                        }
                    }
                }

                if ($operation?->transaction_type === 'refund'
                    && $operation->operationable instanceof MembershipPlanPayment) {
                    $refund = $operation->operationable;

                    if ($data['status'] === 'success' && $refund->status === 'pending') {
                        $refund->update(['status' => 'paid']);
                        $this->financialLedgerService->recordMembershipPayment($refund, $operation->user_id);
                    }

                    if ($data['status'] === 'failed'
                        && $refund->status === 'pending'
                        && ! $this->prepaymentTerminationService->isOperationPartOfPendingWorkflow($operation)) {
                        $refund->update(['status' => 'cancelled']);
                    }

                    $this->recalculateMembershipSalePaymentStatus($refund);
                }

                if ($operation) {
                    $this->prepaymentTerminationService->refreshWorkflowForOperation($operation);
                    $operation->refresh();

                    if ($oldSnapshot !== null) {
                        $this->hdmOperationAuditService->afterStatusChanged($operation, $oldSnapshot);
                    }
                }

                // 2. Gateway can return a fresh cashier key even for DECRYPT_FAILED.
                // Store it so the next retry/check starts synchronized with the HDM device.
                $cashierId = $data['cashier_id'] ?? $operation?->hdm_cashier_id;

                if ($cashierId && isset($data['new_session_key']) && ! empty($data['new_session_key'])) {
                    HdmCashier::query()->find($cashierId)?->update([
                        'session_key' => $data['new_session_key'],
                        'session_expires_at' => now()->addHours(24),
                    ]);

                    Log::info('HDM: Обновлен session_key кассира', [
                        'cashier_id' => $cashierId,
                        'operation_id' => $data['operation_id'],
                        'status' => $data['status'],
                        'new_key' => substr($data['new_session_key'], 0, 20).'...',
                    ]);
                }

                if (
                    $data['status'] === 'failed'
                    && $cashierId
                    && str_contains($responseText, 'decrypt_failed')
                    && empty($data['new_session_key'])
                ) {
                    HdmCashier::query()->find($cashierId)?->update([
                        'session_key' => null,
                        'session_expires_at' => null,
                    ]);

                    Log::info('HDM: session_key кассира очищен после decrypt_failed', [
                        'cashier_id' => $cashierId,
                        'operation_id' => $data['operation_id'],
                    ]);
                }
            });

            if ($visitorServiceOperationChanged) {
                $serviceOperation = HdmOperation::query()->find($data['operation_id']);
                $serviceSale = $serviceOperation?->operationable;
                if ($serviceSale?->is_hdm === true) {
                    $serviceSale->update(['version' => ((int) $serviceSale->version) + 1]);
                }
            }

            Log::info('HDM: Ответ gateway', [
                'operation_id' => $data['operation_id'],
                'status' => $data['status'],
                'response' => $data['response'] ?? null,
            ]);

            Log::info('HDM: Операция обновлена', [
                'operation_id' => $data['operation_id'],
                'status' => $data['status'],
                'crn' => $data['crn'] ?? null,
                'rseq' => $data['rseq'] ?? null,
            ]);

            $savedOperation = HdmOperation::find($data['operation_id']);

            return [
                'success' => true,
                'message' => 'Статус операции обновлен',
                'payment_status' => $savedOperation?->operationable?->status,
                'hdm_response_code' => $savedOperation?->response['hdm_response_code'] ?? null,
            ];
        } catch (\Exception $e) {
            Log::error('HDM: Ошибка обновления операции', [
                'operation_id' => $data['operation_id'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Ошибка обновления операции: '.$e->getMessage(),
            ];
        }
    }

    private function reconcilePurchaseCardSale(HdmOperation $operation): void
    {
        if ($operation->transaction_type !== 'sale'
            || $operation->operationable_type !== Purchase::class
            || ! HdmCardPaymentService::isIntegratedRequest($operation->request)) {
            return;
        }

        $purchase = Purchase::query()->lockForUpdate()->findOrFail($operation->operationable_id);
        if (in_array($purchase->status, ['cancelled', 'refunded'], true)) {
            return;
        }

        $pos = $operation->response['pos_response'] ?? null;
        $validPos = is_array($pos)
            && is_numeric($pos['amount'] ?? null)
            && round((float) $pos['amount'], 2) === round((float) $purchase->total, 2)
            && (! isset($pos['currencyCode']) || (string) $pos['currencyCode'] === '051');
        $approved = $validPos ? match ($pos['approved'] ?? null) {
            true, 1, '1', 'true' => true,
            false, 0, '0', 'false' => false,
            default => null,
        } : null;
        $status = match (true) {
            $approved === false => 'failed',
            $approved === true && $operation->status === 'success' => 'completed',
            default => 'pending',
        };

        if ($purchase->status !== $status) {
            $purchase->update(['status' => $status]);
        }
        $this->financialLedgerService->reconcileProductSale($purchase);
    }

    private function recalculateMembershipSalePaymentStatus(MembershipPlanPayment $refund): void
    {
        $sale = $refund->membershipSale;
        if (! $sale) {
            return;
        }

        $paid = (float) $sale->payments()->where('type', 'payment')->where('status', 'paid')->sum('amount');
        $refunded = (float) $sale->payments()->where('type', 'refund')->where('status', 'paid')->sum('amount');
        $netPaid = max($paid - $refunded, 0);

        $status = $paid > 0 && $refunded >= $paid
            ? 'refunded'
            : ($netPaid >= (float) $sale->final_price && (float) $sale->final_price > 0
                ? 'paid'
                : ($netPaid > 0 ? 'partial' : 'unpaid'));

        $sale->update(['payment_status' => $status]);
    }
}
