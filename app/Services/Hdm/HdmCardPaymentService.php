<?php

namespace App\Services\Hdm;

use App\Models\HdmOperation;
use App\Models\MembershipPlanPayment;
use App\Models\MembershipSale;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Audit\MembershipSaleAuditService;
use App\Services\Finance\FinancialLedgerService;
use App\Services\Reminders\ReminderService;
use App\Services\SaleContracts\SaleContractService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HdmCardPaymentService
{
    public const RESOLUTION_TYPE = 'card_resolution';

    public function __construct(
        private FinancialLedgerService $ledger,
        private ReminderService $reminders,
        private SaleContractService $contracts,
        private MembershipSaleAuditService $audit,
    ) {}

    public static function requiresConfirmation(bool $isHdm, ?PaymentMethod $method, bool $external = false): bool
    {
        return $isHdm && $method?->slug === 'card' && ! $external
            && config('hdm.processing_mode', 'integrated') !== 'external';
    }

    public static function isIntegratedRequest(?array $receipt): bool
    {
        return ($receipt['useExtPOS'] ?? null) === false
            && (float) ($receipt['paidAmountCard'] ?? 0) > 0;
    }

    public static function hasPendingPayment(MembershipSale $sale): bool
    {
        return $sale->payments()->where('type', 'payment')->where('status', 'pending')
            ->where('is_hdm', true)->where('amount', '>', 0)
            ->exists();
    }

    public static function assertNoPendingPayment(MembershipSale $sale): void
    {
        if (self::hasPendingPayment($sale)) {
            throw ValidationException::withMessages([
                'amount' => __('backend.membership_sales.card_payment_pending'),
            ]);
        }
    }

    public static function canResolve(?User $user): bool
    {
        if (config('permission.teams')) {
            return app(\App\Services\MembershipSales\MembershipAccessService::class)->capabilities($user)['pay'];
        }
        return $user?->hasAnyRole(['owner', 'super_admin', 'admin', 'sales_manager', 'manager']) === true;
    }

    /** Available decisions for an unresolved attempt or an old, already recorded card payment. */
    public static function resolutionOutcomes(MembershipPlanPayment $payment, ?MembershipSale $sale = null): array
    {
        if ($payment->type !== 'payment' || ! $payment->is_hdm || (float) $payment->amount <= 0
            || ! in_array($payment->status, ['pending', 'paid'], true)) {
            return [];
        }
        $payment->loadMissing('hdmOperations', 'paymentMethod', 'refunds');
        $operations = $payment->hdmOperations->where('transaction_type', 'sale');
        $operation = $operations->sortByDesc('id')->first();
        $resolution = $payment->hdmOperations->where('transaction_type', self::RESOLUTION_TYPE)->sortByDesc('id')->first();
        $hasReceipt = $operations->contains(fn ($item) => in_array($item->status, ['success', 'external'], true)
            || $item->crn || $item->rseq);
        if ($payment->status === 'pending') {
            return $resolution === null && self::isIntegratedRequest($operation?->request)
                ? ($hasReceipt ? ['charged'] : ['charged', 'not_charged']) : [];
        }
        if ($payment->paymentMethod?->slug !== 'card' || $hasReceipt
            || ($operation?->request && ! self::isIntegratedRequest($operation->request))
            || $payment->refunds()->withTrashed()->whereIn('status', ['pending', 'paid'])->exists()
            || ($resolution !== null && data_get($resolution->response, 'outcome') !== 'charged')) {
            return [];
        }

        // A later final receipt may already include this payment as an advance.
        $sale ??= $payment->membershipSale;
        $sale->loadMissing('payments.hdmOperations');
        if ($sale->payments->contains(fn ($other) => $other->id > $payment->id
            && $other->hdmOperations->contains(fn ($item) => $item->transaction_type === 'sale'
                && in_array($item->status, ['success', 'external'], true)
                && (int) data_get($item->request, 'mode') === 2
                && (float) data_get($item->request, 'prePaymentAmount', 0) > 0))) {
            return [];
        }

        return $resolution === null ? ['charged', 'not_charged', 'refunded_externally'] : ['refunded_externally'];
    }

    /** Interpret the unencrypted header without changing the original gateway error. */
    public static function normalizeResponse(array $response): array
    {
        $hex = $response['raw_hex'] ?? $response['hdm_hex'] ?? null;
        if (is_string($hex) && strlen($hex) === 22 && ctype_xdigit($hex)) {
            $header = hex2bin($hex);
            $code = unpack('n', substr($header, 5, 2))[1];
            $length = unpack('n', substr($header, 7, 2))[1];
            if ($code === 164 && $length === 0) {
                $response['hdm_response_code'] = 164;
            }
        }

        return $response;
    }

    public function resolveManually(int $saleId, int $paymentId, array $data): MembershipPlanPayment
    {
        $actor = auth()->user();
        abort_unless(self::canResolve($actor), 403);

        return DB::transaction(function () use ($saleId, $paymentId, $data, $actor) {
            $sale = MembershipSale::query()->lockForUpdate()->findOrFail($saleId);
            abort_unless($actor->hasRole('owner') || (int) $actor->gym_id === (int) $sale->gym_id, 403);
            app(\App\Services\MembershipSales\MembershipAccessService::class)->authorize('pay', $sale);
            if (($data['outcome'] ?? null) === 'refunded_externally') {
                app(\App\Services\MembershipSales\MembershipAccessService::class)->authorize('refund', $sale);
            }
            $payment = $sale->payments()->lockForUpdate()->findOrFail($paymentId);
            $operation = $payment->hdmOperations()->where('transaction_type', 'sale')->latest('id')->first();
            // A fiscal receipt already exists: do not declare that no payment occurred.
            if (($data['outcome'] ?? null) === 'not_charged' && $payment->hdmOperations()
                ->where('transaction_type', 'sale')->whereIn('status', ['success', 'external'])->exists()) {
                throw ValidationException::withMessages(['outcome' => __('backend.membership_sales.card_resolution_receipt_exists')]);
            }
            if (! in_array($data['outcome'] ?? null, self::resolutionOutcomes($payment, $sale), true)) {
                throw ValidationException::withMessages(['outcome' => __('backend.membership_sales.card_resolution_unavailable')]);
            }

            $resolution = [
                'outcome' => $data['outcome'],
                'previous_payment_status' => $payment->status,
                'evidence_source' => $data['evidence_source'] ?? null,
                'reason' => $data['reason'] ?? null,
                'actor_uuid' => $actor->uuid,
                'actor_name' => trim($actor->name.' '.$actor->surname),
                'resolved_at' => now()->toIso8601String(),
                'original_operation_uuid' => $operation?->uuid,
            ];
            if ($data['outcome'] === 'refunded_externally') {
                // Record a full refund that the operator has already performed outside CRM.
                // No gateway request and no fiscal success are manufactured here.
                $this->ledger->recordMembershipPayment($payment, $actor->id);
                $refund = $sale->payments()->create([
                    'amount' => $payment->amount,
                    'payment_method_id' => $payment->payment_method_id,
                    'card_type_id' => $payment->card_type_id,
                    'status' => 'paid', 'type' => 'refund', 'is_hdm' => true,
                    'parent_payment_id' => $payment->id, 'notes' => $data['reason'] ?? null,
                ]);
                $resolution['refund_payment_uuid'] = $refund->uuid;
                $this->ledger->recordMembershipPayment($refund, $actor->id);
            }
            // A CRM decision is a separate event, never a successful fiscal receipt.
            $event = $payment->hdmOperations()->create([
                'hdm_config_id' => $operation?->hdm_config_id,
                'user_id' => $actor->id,
                'transaction_type' => self::RESOLUTION_TYPE,
                'parent_operation_id' => $operation?->id,
                'status' => 'success',
                'response' => $resolution,
            ]);
            if ($data['outcome'] === 'not_charged' && $payment->status === 'paid') {
                $this->ledger->reverseUnchargedMembershipPayment($payment, $event);
            }
            if ($data['outcome'] !== 'refunded_externally') {
                $this->applyResult($sale, $payment, $data['outcome'] === 'charged', $actor->id);
            } else {
                $this->recalculateSale($sale);
            }
            $this->audit->recordAction(
                $sale, 'membership_sale.card_payment_manually_resolved',
                "Card payment #{$payment->id} manually resolved as {$data['outcome']}",
                ['payment_uuid' => $payment->uuid, ...$resolution],
            );

            return $payment->fresh();
        });
    }

    /** Called inside the operation status transaction; a transport error is never a bank decline. */
    public function settleFromResponse(HdmOperation $operation, array $response): void
    {
        if ($operation->transaction_type !== 'sale' || ! self::isIntegratedRequest($operation->request)
            || ! $operation->operationable instanceof MembershipPlanPayment) {
            return;
        }

        $originalPayment = $operation->operationable;
        $sale = MembershipSale::query()->lockForUpdate()->findOrFail($originalPayment->membership_sale_id);
        $payment = MembershipPlanPayment::query()->lockForUpdate()->findOrFail($originalPayment->id);
        if ($payment->type !== 'payment' || $payment->status !== 'pending') {
            return;
        }

        $pos = $response['pos_response'] ?? null;
        if (! is_array($pos) || ! is_numeric($pos['amount'] ?? null)
            || round((float) $pos['amount'], 2) !== round((float) $payment->amount, 2)
            || (isset($pos['currencyCode']) && (string) $pos['currencyCode'] !== '051')) {
            return;
        }

        $approved = match ($pos['approved'] ?? null) {
            true, 1, '1', 'true' => true,
            false, 0, '0', 'false' => false,
            default => null,
        };
        if ($approved === null) {
            return;
        }

        $oldSnapshot = $this->audit->snapshot($sale);
        $this->applyResult($sale, $payment, $approved, $operation->user_id);
        $this->audit->afterChanged(
            $sale,
            $oldSnapshot,
            $approved ? 'membership_sale.card_payment_confirmed' : 'membership_sale.card_payment_declined',
            "Card payment #{$payment->id} ".($approved ? 'approved' : 'declined')." by POS for membership sale #{$sale->id}",
        );
    }

    private function applyResult(MembershipSale $sale, MembershipPlanPayment $payment, bool $approved, ?int $actorId): void
    {
        $payment->update(['status' => $approved ? 'paid' : 'cancelled']);
        if ($approved) {
            $this->ledger->recordMembershipPayment($payment, $actorId);
        }

        $this->recalculateSale($sale);

        if ($approved) {
            $this->contracts->issueAfterPayment($sale->fresh());
        }
    }

    private function recalculateSale(MembershipSale $sale): void
    {
        // Aggregate observers may have bumped the version while payments/events were saved.
        $sale->refresh();
        $paid = (float) $sale->payments()->where('type', 'payment')->where('status', 'paid')->sum('amount');
        $refunded = (float) $sale->payments()->where('type', 'refund')->where('status', 'paid')->sum('amount');
        $net = max($paid - $refunded, 0);
        $status = $paid > 0 && $refunded >= $paid ? 'refunded'
            : ($net >= $sale->final_price && $sale->final_price > 0 ? 'paid' : ($net > 0 ? 'partial' : 'unpaid'));
        $sale->update(['payment_status' => $status]);
        if ($status === 'paid') {
            $this->reminders->cancelForMembershipSale($sale->id);
            $sale->trainerCommissions()->get()->each(fn ($commission) => $commission->update(['is_kept' => true]));
        }
    }
}
