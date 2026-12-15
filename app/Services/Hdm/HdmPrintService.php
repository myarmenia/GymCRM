<?php

namespace App\Services\Hdm;

use App\Models\HdmConfig;
use App\Models\MembershipPlanPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class HdmPrintService extends HdmBaseService
{
    public function prepareVisitorServicePrintData(\App\Models\VisitorServiceSale $sale, bool $processedExternally = false): array
    {
        if ($sale->is_hdm !== true) {
            return ['success' => true, 'need_print' => false];
        }

        try {
            if ($sale->hdmOperations()->where('transaction_type', 'sale')->exists()) {
                return ['success' => false, 'message' => 'The fiscal receipt has already been prepared.'];
            }
            if (blank($sale->adg_code)) {
                return ['success' => false, 'message' => 'The service ADG code is required for an HDM receipt.'];
            }

            $external = $processedExternally || $this->isExternalProcessing();
            $device = $external ? null : $this->getDevice((int) $sale->gym_id, 'reception');
            if (! $external && ! $device) {
                return ['success' => false, 'message' => 'Active HDM device was not found for the gym.'];
            }
            $cashier = $external ? null : $this->getCurrentCashier($device->id);
            if (! $external && ! $cashier) {
                return ['success' => false, 'message' => __('backend.membership_sales.current_hdm_cashier_missing')];
            }

            $items = [[
                'qty' => 1,
                'price' => round((float) $sale->price, 2),
                'productCode' => str_pad((string) $sale->visitor_service_id, 3, '0', STR_PAD_LEFT),
                'productName' => $sale->name,
                'dep' => $this->deviceDepartment($device),
                'adgCode' => $sale->adg_code,
                'unit' => __('backend_messages.pcs'),
                'additionalDiscount' => 0,
                'additionalDiscountType' => 0,
                'discount' => 0,
                'discountType' => 0,
            ]];
            $receipt = $this->buildReceiptData($items, (float) $sale->price, $sale->payment_method_id);
            $paymentType = $this->getPaymentType($sale->payment_method_id);
            $operation = $this->createOperation(
                deviceId: $device?->id,
                cashierId: $cashier?->id,
                userId: $this->operatorId(),
                operationableType: \App\Models\VisitorServiceSale::class,
                operationableId: $sale->id,
                transactionType: 'sale',
                cashierNumber: $cashier?->login,
                payments: [['method' => $paymentType === 'cash' ? 'cash' : 'card', 'amount' => (float) $sale->price]],
                request: $receipt,
                status: $external ? 'external' : 'pending',
            );
            if ($external) {
                return ['success' => true, 'need_print' => false, 'operation_id' => $operation->id];
            }
            return $this->formatResponse($operation, $device, $cashier, $receipt, [
                'id' => $sale->id,
                'number' => $sale->id,
                'total' => (float) $sale->price,
            ]);
        } catch (\Throwable $exception) {
            Log::error('HDM: Failed to prepare visitor service receipt.', [
                'visitor_service_sale_id' => $sale->id,
                'error' => $exception->getMessage(),
            ]);
            return ['success' => false, 'message' => 'Failed to prepare HDM receipt: '.$exception->getMessage()];
        }
    }

    public function prepareVisitorServiceReturnData(\App\Models\VisitorServiceSale $sale): array
    {
        if (! $sale->is_hdm) {
            return ['success' => true, 'need_print' => false];
        }

        $previousReturn = $sale->hdmOperations()->where('transaction_type', 'refund')->latest('id')->first();
        if (in_array($previousReturn?->status, ['success', 'external'], true)) {
            return ['success' => true, 'need_print' => false];
        }
        if ($previousReturn?->status === 'pending') {
            return ['success' => false, 'message' => 'The fiscal return is still pending.'];
        }

        $original = $sale->hdmOperations()->where('transaction_type', 'sale')
            ->where(fn ($query) => $query->where('status', 'external')
                ->orWhere(fn ($printed) => $printed->where('status', 'success')
                    ->whereNotNull('crn')->whereNotNull('rseq')))
            ->latest('id')->first();
        if (! $original) {
            if ($sale->hdmOperations()->where('transaction_type', 'sale')->where('status', 'pending')->exists()) {
                return ['success' => false, 'message' => 'The original fiscal receipt is still pending.'];
            }
            return ['success' => true, 'need_print' => false];
        }

        $amount = round((float) $sale->price, 2);
        $paymentType = $this->getPaymentType($sale->payment_method_id);
        $payments = [['method' => $paymentType === 'cash' ? 'cash' : 'card', 'amount' => $amount]];
        if ($original->status === 'external' || $this->isExternalProcessing()) {
            $operation = $this->createOperation(
                null, null, $this->operatorId(), \App\Models\VisitorServiceSale::class, $sale->id,
                'refund', null, $payments,
                ['external' => true, 'amount' => $amount, 'original_operation_uuid' => $original->uuid],
                'external', $original->id,
            );
            return ['success' => true, 'need_print' => false, 'operation_id' => $operation->id];
        }

        $device = $this->getDevice((int) $sale->gym_id, 'reception');
        $cashier = $device ? $this->getCurrentCashier($device->id) : null;
        if (! $device || ! $cashier) {
            return ['success' => false, 'message' => 'Active HDM device or cashier was not found.'];
        }

        // The sale receipt has one item with quantity 1 and the full sale price.
        // Returning the whole original ticket reverses that same single item.
        $receipt = ['crn' => $original->crn, 'returnTicketId' => (int) $original->rseq];
        $operation = $this->createOperation(
            $device->id, $cashier->id, $this->operatorId(), \App\Models\VisitorServiceSale::class,
            $sale->id, 'refund', $cashier->login, $payments, $receipt, 'pending', $original->id,
        );
        return $this->formatResponse($operation, $device, $cashier, $receipt, [
            'id' => $sale->id, 'number' => $sale->id, 'total' => $amount,
        ], 'return');
    }

    public function preparePurchasePrintData(\App\Models\Purchase $purchase, bool $processedExternally = false): array
    {
        if ($purchase->is_hdm !== true) {
            return ['success' => true, 'need_print' => false];
        }

        try {
            return $this->buildPurchasePrintData($purchase, $processedExternally);
        } catch (\Throwable $exception) {
            Log::error('HDM: Failed to prepare purchase receipt.', [
                'purchase_id' => $purchase->id,
                'error' => $exception->getMessage(),
            ]);

            return ['success' => false, 'message' => 'Failed to prepare HDM receipt: '.$exception->getMessage()];
        }
    }

    private function buildPurchasePrintData(\App\Models\Purchase $purchase, bool $processedExternally): array
    {
        $existing = \App\Models\HdmOperation::query()
            ->where('operationable_type', \App\Models\Purchase::class)
            ->where('operationable_id', $purchase->id)
            ->where('transaction_type', 'sale')
            ->first();
        if ($existing) {
            return ['success' => false, 'message' => 'The fiscal receipt has already been prepared.'];
        }

        $external = $processedExternally || $this->isExternalProcessing();
        $device = $external ? null : $this->getDevice((int) $purchase->gym_id, 'reception');
        if (! $external && ! $device) {
            return ['success' => false, 'message' => 'Active HDM device was not found for the gym.'];
        }
        $cashier = $external ? null : $this->getCurrentCashier($device->id);
        if (! $external && ! $cashier) {
            return ['success' => false, 'message' => __('backend.membership_sales.current_hdm_cashier_missing')];
        }

        $purchase->load('items.product.translations');
        $items = $purchase->items->sortBy('id')->values()->map(function ($line) use ($device): array {
            $product = $line->product;
            if (blank($product?->adg_code)) {
                throw new \RuntimeException(__('backend_messages.product_hdm_adg_code_required', ['sku' => $product?->sku ?? $line->product_id]));
            }
            $name = $product?->translations?->firstWhere('locale', 'hy')?->name
                ?? $product?->translations?->first()?->name
                ?? ('Product #'.$line->product_id);
            return [
                'qty' => (float) $line->quantity,
                'price' => round((float) $line->unit_price, 2),
                'productCode' => str_pad((string) $line->product_id, 3, '0', STR_PAD_LEFT),
                'productName' => $name,
                'dep' => $this->deviceDepartment($device),
                'adgCode' => $product->adg_code,
                'unit' => __('backend_messages.pcs'),
                'additionalDiscount' => (float) $line->discount_percent,
                'additionalDiscountType' => (float) $line->discount_percent > 0 ? 8 : 0,
                'discount' => 0,
                'discountType' => 0,
            ];
        })->all();

        $receiptData = $this->buildReceiptData($items, (float) $purchase->total, $purchase->payment_method_id);
        $paymentType = $this->getPaymentType($purchase->payment_method_id);
        $operation = $this->createOperation(
            deviceId: $device?->id,
            cashierId: $cashier?->id,
            userId: $this->operatorId(),
            operationableType: \App\Models\Purchase::class,
            operationableId: $purchase->id,
            transactionType: 'sale',
            cashierNumber: $cashier?->login,
            payments: [['method' => $paymentType === 'cash' ? 'cash' : 'card', 'amount' => (float) $purchase->total]],
            request: $receiptData,
            status: $external ? 'external' : 'pending',
        );

        if ($external) {
            return ['success' => true, 'need_print' => false, 'operation_id' => $operation->id];
        }

        return $this->formatResponse($operation, $device, $cashier, $receiptData, [
            'id' => $purchase->id,
            'number' => $purchase->id,
            'total' => (float) $purchase->total,
        ]);
    }
    public function preparePrintData($entity, bool $processedExternally = false): array
    {
        if (! $entity instanceof MembershipPlanPayment) {
            return $this->unsupportedEntityResponse($entity);
        }

        return DB::transaction(function () use ($entity, $processedExternally): array {
            $payment = MembershipPlanPayment::query()->lockForUpdate()->findOrFail($entity->id);

            return $this->prepareLockedPrintData($payment, $processedExternally);
        });
    }

    private function prepareLockedPrintData($entity, bool $processedExternally): array
    {
        try {
            if (! $entity instanceof MembershipPlanPayment) {
                return $this->unsupportedEntityResponse($entity);
            }

            if ($entity->type !== 'payment') {
                return [
                    'success' => false,
                    'message' => 'Refund payments must be processed by HdmReturnService.',
                ];
            }

            if (! $this->isHdmEnabled($entity)) {
                return [
                    'success' => true,
                    'need_print' => false,
                    'message' => 'HDM is not required.',
                ];
            }

            $pendingCard = $entity->status === 'pending'
                && HdmCardPaymentService::requiresConfirmation(true, $entity->paymentMethod, $processedExternally);
            if (! ($entity->status === 'paid' || $pendingCard) || (float) $entity->amount <= 0) {
                return [
                    'success' => false,
                    'message' => 'Only a paid payment or a pending integrated card payment with a positive amount can be printed.',
                ];
            }

            if ($entity->hdmOperations()->where('transaction_type', 'sale')->exists()) {
                return ['success' => false, 'message' => __('backend.membership_sales.hdm_operation_exists')];
            }

            $entity->loadMissing([
                'membershipSale.membershipPlan.translations',
                'membershipSale.discounts',
                'membershipSale.payments.refunds',
                'membershipSale.payments.hdmOperations',
                'paymentMethod',
            ]);

            $sale = $entity->membershipSale;
            if (! $sale) {
                return [
                    'success' => false,
                    'message' => 'Membership sale was not found for the payment.',
                ];
            }

            $external = $processedExternally || $this->isExternalProcessing();
            $device = $external ? null : $this->getDevice((int) $sale->gym_id, 'reception');
            if (! $external && ! $device) {
                return [
                    'success' => false,
                    'message' => 'Active HDM device was not found for the gym.',
                ];
            }

            $cashier = $external ? null : $this->getCurrentCashier($device->id);
            if (! $external && ! $cashier) {
                return [
                    'success' => false,
                    'message' => __('backend.membership_sales.current_hdm_cashier_missing'),
                ];
            }

            $amount = (float) $entity->amount;
            $paymentType = $this->getPaymentType($entity->payment_method_id);
            $prePaymentAmount = $this->paidBefore($entity);
            $isFinalPayment = round($prePaymentAmount + $amount, 2) >= round((float) $sale->final_price, 2);

            if ($isFinalPayment) {
                $prepaymentError = $this->validatePrintedPrepayments($entity, $prePaymentAmount);

                if ($prepaymentError) {
                    return $prepaymentError;
                }
            }

            $receiptData = $isFinalPayment
                ? $this->buildReceiptData(
                    items: [$this->buildMembershipPlanItem($entity, $device)],
                    totalAmount: $amount,
                    paymentMethodId: $entity->payment_method_id,
                    mode: 2,
                    prePaymentAmount: $prePaymentAmount,
                )
                : $this->buildReceiptData(
                    items: null,
                    totalAmount: $amount,
                    paymentMethodId: $entity->payment_method_id,
                    mode: 3,
                );

            $operation = $this->createOperation(
                deviceId: $device?->id,
                cashierId: $cashier?->id,
                userId: $this->operatorId(),
                operationableType: MembershipPlanPayment::class,
                operationableId: $entity->id,
                transactionType: 'sale',
                cashierNumber: $cashier?->login,
                payments: [[
                    'method' => $this->operationPaymentMethod($paymentType),
                    'amount' => $amount,
                ]],
                request: $receiptData,
                status: $external ? 'external' : 'pending',
            );

            if ($external) {
                return [
                    'success' => true,
                    'need_print' => false,
                    'external' => true,
                    'operation_id' => $operation->id,
                    'message' => 'The fiscal receipt is processed outside CRM.',
                ];
            }

            return $this->formatResponse($operation, $device, $cashier, $receiptData, [
                'id' => $entity->id,
                'number' => $sale->id,
                'total' => $amount,
            ]);
        } catch (\Throwable $e) {
            Log::error('HDM: Failed to prepare membership receipt data.', [
                'payment_id' => $entity instanceof MembershipPlanPayment ? $entity->id : null,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Failed to prepare HDM receipt data: '.$e->getMessage(),
            ];
        }
    }

    public function printReceipt($entity, int $attempt = 1): array
    {
        return $this->preparePrintData($entity);
    }

    public function prepareRetryData(MembershipPlanPayment $payment): array
    {
        try {
            $pendingCard = $payment->status === 'pending'
                && HdmCardPaymentService::requiresConfirmation($payment->is_hdm, $payment->paymentMethod);
            if ($payment->type !== 'payment' || ! $payment->is_hdm
                || ! ($payment->status === 'paid' || $pendingCard) || (float) $payment->amount <= 0) {
                return [
                    'success' => false,
                    'message' => 'Only a paid HDM payment with a positive amount can be printed.',
                ];
            }

            $payment->loadMissing([
                'membershipSale.membershipPlan.translations',
                'hdmOperations.config',
            ]);
            $successfulOperation = $payment->hdmOperations
                ->where('transaction_type', 'sale')
                ->first(fn ($operation) => $operation->status === 'success'
                    && $operation->crn
                    && $operation->rseq);

            if ($successfulOperation) {
                return [
                    'success' => true,
                    'need_print' => false,
                    'message' => 'The HDM receipt is already printed.',
                ];
            }

            $externalOperation = $payment->hdmOperations
                ->where('transaction_type', 'sale')
                ->first(fn ($operation) => $operation->status === 'external');

            if ($externalOperation) {
                return [
                    'success' => true,
                    'need_print' => false,
                    'external' => true,
                    'message' => 'The fiscal receipt is processed outside CRM.',
                ];
            }

            $saleOperations = $payment->hdmOperations->where('transaction_type', 'sale');
            if ($saleOperations->contains(fn ($operation) => HdmCardPaymentService::isIntegratedRequest($operation->request))
                || ($payment->status === 'paid' && $payment->paymentMethod?->slug === 'card' && $saleOperations->isEmpty())) {
                return ['success' => false, 'message' => __('backend.membership_sales.card_payment_check_before_retry')];
            }

            $pendingOperation = $payment->hdmOperations
                ->where('transaction_type', 'sale')
                ->where('status', 'pending')
                ->sortByDesc('id')
                ->first();
            if ($pendingOperation) {
                return [
                    'success' => false,
                    'message' => 'The HDM operation is still pending. Check its status before printing again.',
                ];
            }

            $operation = $payment->hdmOperations
                ->where('transaction_type', 'sale')
                ->where('status', 'failed')
                ->filter(fn ($operation) => ! empty($operation->request))
                ->sortByDesc('id')
                ->first();

            if (! $operation) {
                return $this->preparePrintData($payment);
            }

            $sale = $payment->membershipSale;
            $device = $operation->config;
            if (! $sale || ! $device || ! $device->status) {
                return [
                    'success' => false,
                    'message' => 'The HDM device of the failed operation is unavailable.',
                ];
            }

            $cashier = $this->getCurrentCashier($device->id);
            if (! $cashier) {
                return [
                    'success' => false,
                    'message' => __('backend.membership_sales.current_hdm_cashier_missing'),
                ];
            }

            $this->assignCurrentCashier($operation, $cashier);

            return $this->formatResponse(
                operation: $operation,
                device: $device,
                cashier: $cashier,
                receiptData: (array) $operation->request,
                entityData: [
                    'id' => $payment->id,
                    'number' => $sale->id,
                    'total' => (float) $payment->amount,
                ],
            );
        } catch (\Throwable $e) {
            Log::error('HDM: Failed to prepare membership receipt retry.', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Failed to prepare HDM receipt retry: '.$e->getMessage(),
            ];
        }
    }

    private function buildMembershipPlanItem(MembershipPlanPayment $payment, ?HdmConfig $device): array
    {
        $sale = $payment->membershipSale;
        $plan = $sale->membershipPlan;
        $name = $plan?->translations
            ?->firstWhere('locale', 'hy')?->name
            ?? $plan?->translations?->first()?->name
            ?? ('Membership plan #'.($plan?->id ?? $payment->membership_sale_id));

        $totalPrice = (float) $sale->total_price;

        $item = [
            'qty' => 1,
            'price' => round($totalPrice, 2),
            'productCode' => str_pad((string) ($plan?->id ?? 0), 3, '0', STR_PAD_LEFT),
            'productName' => $name,
            'dep' => $this->deviceDepartment($device),
            'adgCode' => $plan?->adg_code ?? '93.13',
            'unit' => $plan?->armenian_unit ?? __('backend_messages.pcs'),
        ];

        $this->applyMembershipPlanDiscount($item, $sale);
        $this->applyManualDiscount($item, $sale);

        return $item;
    }

    private function applyMembershipPlanDiscount(array &$item, $sale): void
    {
        $discounts = $sale->discounts
            ->filter(fn ($discount) => (float) $discount->discount_amount > 0)
            ->values();

        if ($discounts->isEmpty()) {
            return;
        }

        if ($discounts->count() === 1 && $discounts->first()->discount_type === 'percent') {
            $item['discount'] = round((float) $discounts->first()->discount_value, 2);
            $item['discountType'] = 1;

            return;
        }

        $discountAmount = round((float) $sale->discount_membership_amount, 2);

        if ($discountAmount > 0) {
            $item['discount'] = $discountAmount;
            $item['discountType'] = 4;
        }
    }

    private function applyManualDiscount(array &$item, $sale): void
    {
        if ((float) $sale->discount_amount <= 0 || ! $sale->discount_type) {
            return;
        }

        if ($sale->discount_type === 'percent') {
            $item['additionalDiscount'] = round((float) $sale->discount_value, 2);
            $item['additionalDiscountType'] = 8;

            return;
        }

        $discountAmount = round((float) $sale->discount_amount, 2);

        if ($discountAmount > 0) {
            $item['additionalDiscount'] = $discountAmount;
            $item['additionalDiscountType'] = 16;
        }
    }

    private function operationPaymentMethod(string $paymentType): string
    {
        return $paymentType === 'cash' ? 'cash' : 'card';
    }

    private function paidBefore(MembershipPlanPayment $payment): float
    {
        $payments = $payment->membershipSale->payments
            ->where('type', 'payment')
            ->where('status', 'paid')
            ->where('id', '<', $payment->id);

        $paid = $payments->sum(fn (MembershipPlanPayment $previousPayment) => (float) $previousPayment->amount);
        $refunded = $payments->sum(fn (MembershipPlanPayment $previousPayment) => $previousPayment->refunds
            ->where('status', 'paid')
            ->sum(fn (MembershipPlanPayment $refund) => (float) $refund->amount));

        return round(max($paid - $refunded, 0), 2);
    }

    private function validatePrintedPrepayments(MembershipPlanPayment $payment, float $expectedAmount): ?array
    {
        if ($expectedAmount <= 0) {
            return null;
        }

        $hdmOperations = $payment->membershipSale->payments->flatMap->hdmOperations;
        $returnedFinalPaymentId = $hdmOperations
            ->where('transaction_type', 'sale')
            ->where('status', 'success')
            ->filter(fn ($operation) => (int) data_get($operation->request, 'mode') === 2
                && $hdmOperations->contains(fn ($refundOperation) => $refundOperation->transaction_type === 'refund'
                    && $refundOperation->status === 'success'
                    && (int) $refundOperation->parent_operation_id === (int) $operation->id))
            ->max('operationable_id');

        $printedAmount = $payment->membershipSale->payments
            ->where('type', 'payment')
            ->where('status', 'paid')
            ->where('id', '<', $payment->id)
            ->when($returnedFinalPaymentId, fn ($payments) => $payments->where('id', '>', $returnedFinalPaymentId))
            ->sum(function (MembershipPlanPayment $previousPayment): float {
                $hasSuccessfulPrepayment = $previousPayment->is_hdm
                    && $previousPayment->hdmOperations->contains(fn ($operation) => $operation->transaction_type === 'sale'
                        && in_array($operation->status, ['success', 'external'], true)
                        && (int) data_get($operation->request, 'mode') === 3
                        && ($operation->status === 'external' || ($operation->crn && $operation->rseq)));

                if (! $hasSuccessfulPrepayment) {
                    return 0;
                }

                $refunded = $previousPayment->refunds
                    ->where('status', 'paid')
                    ->sum(fn (MembershipPlanPayment $refund) => (float) $refund->amount);

                return max((float) $previousPayment->amount - $refunded, 0);
            });

        if (round($printedAmount, 2) !== round($expectedAmount, 2)) {
            return [
                'success' => false,
                'message' => 'All previous payments must have successful HDM prepayment receipts before printing the final receipt.',
            ];
        }

        return null;
    }

    private function unsupportedEntityResponse($entity): array
    {
        return [
            'success' => false,
            'message' => 'Unsupported entity type: '.(is_object($entity) ? get_class($entity) : gettype($entity)),
        ];
    }
}
