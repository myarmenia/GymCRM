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
        return $user?->hasAnyRole(['owner', 'super_admin', 'admin', 'sales_manager', 'manager']) === true;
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
            $payment = $sale->payments()->lockForUpdate()->findOrFail($paymentId);
            $operation = $payment->hdmOperations()->where('transaction_type', 'sale')->latest('id')->first();
            if ($payment->type !== 'payment' || $payment->status !== 'pending' || ! $payment->is_hdm
                || (float) $payment->amount <= 0 || ! self::isIntegratedRequest($operation?->request)
                || $payment->hdmOperations()->where('transaction_type', self::RESOLUTION_TYPE)->exists()
                || ! in_array($data['outcome'] ?? null, ['charged', 'not_charged'], true)) {
                throw ValidationException::withMessages(['outcome' => __('backend.membership_sales.card_resolution_unavailable')]);
            }
            // A fiscal receipt already exists: do not declare that no payment occurred.
            if ($data['outcome'] === 'not_charged' && in_array($operation->status, ['success', 'external'], true)) {
                throw ValidationException::withMessages(['outcome' => __('backend.membership_sales.card_resolution_receipt_exists')]);
            }

            $resolution = [
                'outcome' => $data['outcome'],
                'evidence_source' => $data['evidence_source'] ?? null,
                'reason' => $data['reason'] ?? null,
                'actor_uuid' => $actor->uuid,
                'actor_name' => trim($actor->name.' '.$actor->surname),
                'resolved_at' => now()->toIso8601String(),
                'original_operation_uuid' => $operation->uuid,
            ];
            // A CRM decision is a separate event, never a successful fiscal receipt.
            $payment->hdmOperations()->create([
                'hdm_config_id' => $operation->hdm_config_id,
                'user_id' => $actor->id,
                'transaction_type' => self::RESOLUTION_TYPE,
                'parent_operation_id' => $operation->id,
                'status' => 'success',
                'response' => $resolution,
            ]);
            $this->applyResult($sale, $payment, $data['outcome'] === 'charged', $actor->id);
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

        if ($approved) {
            $this->contracts->issueAfterPayment($sale->fresh());
        }
    }
}
