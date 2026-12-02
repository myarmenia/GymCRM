<?php

namespace App\Services\Hdm;

use App\Models\HdmOperation;
use App\Models\Purchase;
use App\Models\PurchaseRefund;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HdmPurchaseReturnService extends HdmBaseService
{
    public function preparePrintData($entity): array
    {
        return $entity instanceof PurchaseRefund
            ? $this->prepare($entity)
            : ['success' => false, 'message' => 'A product refund is required.'];
    }

    public function printReceipt($entity, int $attempt = 1): array
    {
        return $this->preparePrintData($entity);
    }

    public function assertReady(Purchase $purchase): void
    {
        if ($purchase->is_hdm !== true) {
            return;
        }

        $original = $this->originalOperation($purchase);
        if (! $original) {
            throw ValidationException::withMessages(['refund' => __('backend_messages.product_hdm_original_not_confirmed')]);
        }
        if ($original->status === 'external') {
            return;
        }
        $device = $this->getDevice((int) $purchase->gym_id, 'reception');
        if (! $device || ! $this->getCurrentCashier($device->id)) {
            throw ValidationException::withMessages(['refund' => __('backend.membership_sales.current_hdm_cashier_missing')]);
        }
    }

    public function prepare(PurchaseRefund $refund): array
    {
        return DB::transaction(function () use ($refund): array {
            $refund = PurchaseRefund::query()->lockForUpdate()->findOrFail($refund->id);
            $refund->loadMissing('purchase.items', 'items.purchaseItem');
            $purchase = $refund->purchase;
            if ($purchase->is_hdm !== true) {
                return ['success' => true, 'need_print' => false];
            }
            $original = $this->originalOperation($purchase);
            if (! $original) {
                return ['success' => false, 'message' => __('backend_messages.product_hdm_original_not_confirmed')];
            }

            $operation = HdmOperation::query()->where('operationable_type', PurchaseRefund::class)
                ->where('operationable_id', $refund->id)->where('transaction_type', 'refund')->latest('id')->lockForUpdate()->first();
            if ($operation?->status === 'success' || $operation?->status === 'external') {
                return ['success' => true, 'need_print' => false];
            }
            if ($operation?->status === 'pending') {
                return ['success' => false, 'message' => 'The fiscal return is pending. Check its status before trying again.'];
            }

            if ($original->status === 'external') {
                $operation = $this->createOperation(
                    null, null, $this->operatorId(), PurchaseRefund::class, $refund->id,
                    'refund', null, [['method' => $this->getPaymentType($refund->payment_method_id) === 'cash' ? 'cash' : 'card', 'amount' => (float) $refund->amount]],
                    ['external' => true, 'original_operation_uuid' => $original->uuid], 'external', $original->id,
                );
                return ['success' => true, 'need_print' => false, 'operation_id' => $operation->id];
            }

            $device = $this->getDevice((int) $purchase->gym_id, 'reception');
            $cashier = $device ? $this->getCurrentCashier($device->id) : null;
            if (! $device || ! $cashier) {
                return ['success' => false, 'message' => __('backend.membership_sales.current_hdm_cashier_missing')];
            }

            $amount = round((float) $refund->amount, 2);
            $paymentType = $this->getPaymentType($refund->payment_method_id);
            $otherRefunds = $purchase->refunds()->where('id', '!=', $refund->id)->exists();
            $fullReturn = ! $otherRefunds && $amount === round((float) $purchase->total, 2);
            $receipt = ['crn' => $original->crn, 'returnTicketId' => (int) $original->rseq];
            if (! $fullReturn) {
                $receipt['cashAmountForReturn'] = $paymentType === 'cash' ? $amount : 0;
                $receipt['cardAmountForReturn'] = $paymentType === 'cash' ? 0 : $amount;
                $receipt['prePaymentAmountForReturn'] = 0;
                $indexes = $purchase->items->sortBy('id')->values()->pluck('id')->flip();
                $receipt['returnItemList'] = $refund->items->map(fn ($item): array => [
                    'rpid' => (int) $indexes->get($item->purchase_item_id),
                    'quantity' => number_format((float) $item->quantity, 3, '.', ''),
                ])->all();
            }

            if ($operation) {
                $operation->update([
                    'status' => 'pending', 'hdm_config_id' => $device->id,
                    'hdm_cashier_id' => $cashier->id, 'cashier_number' => $cashier->login,
                    'user_id' => $this->operatorId(), 'request' => $receipt,
                    'error_message' => null,
                ]);
            } else {
                $operation = $this->createOperation(
                    $device->id, $cashier->id, $this->operatorId(), PurchaseRefund::class,
                    $refund->id, 'refund', $cashier->login,
                    [['method' => $paymentType === 'cash' ? 'cash' : 'card', 'amount' => $amount]],
                    $receipt, 'pending', $original->id,
                );
            }

            return $this->formatResponse($operation, $device, $cashier, $receipt, [
                'id' => $refund->id, 'number' => $purchase->id, 'total' => $amount,
            ], 'return');
        });
    }

    private function originalOperation(Purchase $purchase): ?HdmOperation
    {
        return HdmOperation::query()->where('operationable_type', Purchase::class)
            ->where('operationable_id', $purchase->id)->where('transaction_type', 'sale')
            ->where(function ($query): void {
                $query->where('status', 'external')->orWhere(function ($query): void {
                    $query->where('status', 'success')->whereNotNull('crn')->whereNotNull('rseq');
                });
            })->latest('id')->first();
    }
}
