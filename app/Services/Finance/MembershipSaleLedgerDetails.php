<?php

namespace App\Services\Finance;

use App\Models\FinancialTransaction;
use App\Models\HdmOperation;
use App\Models\MembershipPlanPayment;
use App\Models\MembershipSale;
use App\Models\MembershipSaleDiscount;
use App\Models\PersonMembership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class MembershipSaleLedgerDetails
{
    private const PAYMENT = 'membership_plan_payment';

    private const CORRECTION = 'membership_payment_correction';

    public function attach(Collection $transactions): void
    {
        $linked = $transactions->filter(fn (FinancialTransaction $transaction): bool =>
            in_array($transaction->source_type, [self::PAYMENT, self::CORRECTION], true)
            && $transaction->source_id !== null);

        if ($linked->isEmpty()) {
            return;
        }

        $gymIds = $linked->pluck('gym_id')->unique()->values();
        $saleIdsByPayment = MembershipPlanPayment::withTrashed()
            ->whereKey($linked->pluck('source_id')->unique()->values()->all())
            ->pluck('membership_sale_id', 'id');

        $sales = MembershipSale::withTrashed()
            ->whereKey($saleIdsByPayment->unique()->values()->all())
            ->whereIn('gym_id', $gymIds)
            ->with([
                'person' => fn ($query) => $query->withTrashed()->select('id', 'name', 'surname'),
                'user' => fn ($query) => $query->withTrashed()->select('id', 'name', 'surname'),
                'partner:id,name',
                'membershipPlan' => fn ($query) => $query->withTrashed(),
                'membershipPlan.translations',
                'personMemberships' => fn ($query) => $query->withTrashed()->orderBy('id'),
                'personMemberships.trainer' => fn ($query) => $query->withTrashed()->select('id', 'name', 'surname'),
                'discounts.discount' => fn ($query) => $query->withTrashed(),
                'discounts.discount.translations',
                'payments' => fn ($query) => $query->withTrashed()->orderBy('id'),
                'payments.paymentMethod.translations',
                'payments.cardType:id,name',
                'payments.hdmOperations' => fn ($query) => $query
                    ->select('id', 'operationable_type', 'operationable_id', 'transaction_type', 'status', 'crn', 'rseq', 'created_at')
                    ->latest('id'),
            ])
            ->get()
            ->keyBy('id');

        $paymentIds = $sales->flatMap(fn (MembershipSale $sale) => $sale->payments->modelKeys());
        $ledgerByGym = FinancialTransaction::query()
            ->whereIn('gym_id', $gymIds)
            ->whereIn('source_type', [self::PAYMENT, self::CORRECTION])
            ->whereIntegerInRaw('source_id', $paymentIds)
            ->with(['creator' => fn ($query) => $query->withTrashed()->select('id', 'name', 'surname')])
            ->orderBy('id')
            ->get()
            ->groupBy(['gym_id', 'source_id']);

        $details = [];
        foreach ($linked as $transaction) {
            $sale = $sales->get($saleIdsByPayment->get($transaction->source_id));

            if ($sale === null || (int) $sale->gym_id !== (int) $transaction->gym_id) {
                continue;
            }

            $details[$sale->id] ??= $this->saleDetails($sale, $ledgerByGym->get($sale->gym_id, collect()));
            $transaction->setAttribute('membership_sale_details', $details[$sale->id]);
        }
    }

    private function saleDetails(MembershipSale $sale, Collection $ledgerByPayment): array
    {
        $activeMembership = $sale->personMemberships->first(fn (PersonMembership $membership) => ! $membership->trashed());
        $cancelled = $sale->payment_status === 'cancelled' || $activeMembership?->status === 'cancelled';
        $paidPayments = $sale->payments->filter(fn (MembershipPlanPayment $payment) => $payment->status === 'paid' && ! $payment->trashed());
        $paid = $paidPayments->where('type', 'payment');
        $refunds = $paidPayments->where('type', 'refund');

        $history = $sale->payments->flatMap(function (MembershipPlanPayment $payment) use ($ledgerByPayment): array {
            $ledger = $ledgerByPayment->get($payment->id, collect());
            $entry = $ledger->firstWhere('source_type', self::PAYMENT);

            $items = [[
                'key' => 'payment-'.$payment->id,
                'payment_id' => $payment->id,
                'parent_payment_id' => $payment->parent_payment_id,
                'transaction_id' => $entry?->id,
                'type' => $payment->type,
                'status' => $payment->status,
                'ledger_status' => $entry?->status,
                'deleted' => $payment->trashed(),
                'occurred_at' => ($entry?->occurred_at ?? $payment->created_at)?->toIso8601String(),
                'payment_method' => $payment->paymentMethod?->name ?? $payment->paymentMethod?->slug,
                'card_type' => $payment->cardType?->name,
                'recorded_by' => $this->fullName($entry?->creator),
                'amount' => (float) $payment->amount,
                'main_amount' => null,
                'notes' => $payment->notes,
                'is_hdm' => $payment->is_hdm,
                'receipts' => $payment->hdmOperations->map(fn (HdmOperation $operation): array => [
                    'id' => $operation->id,
                    'type' => $operation->transaction_type,
                    'status' => $operation->status,
                    'receipt_number' => $operation->crn,
                    'sequence_number' => $operation->rseq,
                ])->all(),
            ]];

            foreach ($ledger->where('source_type', self::CORRECTION) as $correction) {
                $items[] = [
                    'key' => 'correction-'.$correction->id,
                    'payment_id' => $payment->id,
                    'parent_payment_id' => null,
                    'transaction_id' => $correction->id,
                    'reversal_of_id' => $correction->reversal_of_id,
                    'type' => 'correction',
                    'status' => $correction->status,
                    'ledger_status' => $correction->status,
                    'deleted' => false,
                    'occurred_at' => $correction->occurred_at?->toIso8601String(),
                    'payment_method' => $payment->paymentMethod?->name ?? $payment->paymentMethod?->slug,
                    'card_type' => $payment->cardType?->name,
                    'recorded_by' => $this->fullName($correction->creator),
                    'amount' => (float) $correction->amount,
                    'main_amount' => null,
                    'notes' => $correction->description,
                    'is_hdm' => false,
                    'receipts' => [],
                ];
            }

            return $items;
        })->sortByDesc('occurred_at')->values()->all();

        return [
            'id' => $sale->id,
            'deleted' => $sale->trashed(),
            'customer' => $this->fullName($sale->person),
            'customer_id' => $sale->person?->trashed() === false ? $sale->person->id : null,
            'plan' => $this->translatedName($sale->membershipPlan),
            'seller' => $this->fullName($sale->user),
            'partner' => $sale->partner?->name,
            'payment_status' => $sale->payment_status,
            'is_hdm' => $sale->is_hdm,
            'notes' => $sale->notes,
            'manual_discount_type' => $sale->discount_type,
            'manual_discount_value' => $sale->discount_value,
            'discounts' => $sale->discounts->map(fn (MembershipSaleDiscount $discount): array => [
                'id' => $discount->id,
                'name' => $this->translatedName($discount->discount),
                'type' => $discount->discount_type,
                'value' => $discount->discount_value,
                'amount' => (float) $discount->discount_amount,
            ])->all(),
            'memberships' => $sale->personMemberships->map(fn (PersonMembership $membership): array => [
                'id' => $membership->id,
                'trainer' => $this->fullName($membership->trainer),
            ])->all(),
            'pricing' => $this->pricing(
                (float) $sale->total_price,
                (float) $sale->discount_amount,
                (float) $sale->discount_membership_amount,
                (float) $sale->final_price,
                (float) $paid->sum('amount'),
                (float) $refunds->sum('amount'),
                $cancelled,
            ),
            'history' => $history,
        ];
    }

    private function pricing(float $original, float $manualDiscount, float $membershipDiscount, float $final, float $paid, float $refunded, bool $cancelled): array
    {
        $netPaid = max(round($paid - $refunded, 2), 0.0);

        return [
            'original' => $original,
            'manual_discount' => $manualDiscount,
            'membership_discount' => $membershipDiscount,
            'final' => $final,
            'paid' => $paid,
            'refunded' => $refunded,
            'net_paid' => $netPaid,
            'remaining' => $cancelled ? 0.0 : max(round($final - $netPaid, 2), 0.0),
        ];
    }

    private function fullName(?Model $person): ?string
    {
        return $person === null ? null : trim($person->name.' '.$person->surname);
    }

    private function translatedName(?Model $item): ?string
    {
        return $item?->translations->firstWhere('locale', app()->getLocale())?->name
            ?? $item?->translations->first()?->name
            ?? $item?->name
            ?? $item?->slug;
    }
}
