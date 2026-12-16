<?php

namespace App\Repositories\Finance;

use App\Models\FinancialTransaction;
use App\Models\MembershipPlanPayment;
use App\Models\MembershipSale;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

class DailyCashboxRepository
{
    public function manualIncome(User $actor, CarbonImmutable $day): Collection
    {
        return FinancialTransaction::query()
            ->where('created_by', $actor->id)
            ->where('gym_id', $actor->gym_id)
            ->where('source_type', 'manual')
            ->where('direction', 'income')
            ->where('status', 'posted')
            ->whereNull('reversal_of_id')
            ->where('occurred_at', '>=', $day)
            ->where('occurred_at', '<', $day->addDay())
            ->where('amount', '>', 0)
            ->with(['category', 'paymentMethod.translations', 'cardType'])
            ->get();
    }

    public function receivedPayments(User $actor, CarbonImmutable $day): Collection
    {
        return MembershipPlanPayment::query()
            ->join('financial_transactions as ledger', function ($join) {
                $join->on('ledger.source_id', '=', 'membership_plan_payments.id')
                    ->where('ledger.source_type', 'membership_plan_payment');
            })
            ->where('ledger.created_by', $actor->id)
            ->where('ledger.gym_id', $actor->gym_id)
            ->where('ledger.direction', 'income')
            ->where('ledger.status', 'posted')
            ->where('ledger.occurred_at', '>=', $day)
            ->where('ledger.occurred_at', '<', $day->addDay())
            ->where('ledger.amount', '>', 0)
            ->where('membership_plan_payments.type', 'payment')
            ->where('membership_plan_payments.status', 'paid')
            ->whereHas('membershipSale', fn ($query) => $query->withTrashed()->where('gym_id', $actor->gym_id))
            ->with([
                'membershipSale' => fn ($query) => $query->withTrashed(),
                'membershipSale.person' => fn ($query) => $query->withTrashed(),
                'membershipSale.membershipPlan' => fn ($query) => $query->withTrashed()->with('translations'),
                'paymentMethod.translations',
                'cardType',
            ])
            ->select([
                'membership_plan_payments.id',
                'membership_plan_payments.membership_sale_id',
                'membership_plan_payments.payment_method_id',
                'membership_plan_payments.card_type_id',
                'ledger.id as transaction_id',
                'ledger.amount as received_amount',
                'ledger.occurred_at as received_at',
            ])
            ->get();
    }

    public function expenses(User $actor, CarbonImmutable $day): Collection
    {
        return FinancialTransaction::query()
            ->where('created_by', $actor->id)
            ->where('gym_id', $actor->gym_id)
            ->where('direction', 'expense')
            ->where('status', 'posted')
            ->whereNull('reversal_of_id')
            ->where('occurred_at', '>=', $day)
            ->where('occurred_at', '<', $day->addDay())
            ->where('amount', '>', 0)
            ->where(function ($query) use ($actor) {
                $query->whereNull('source_type')
                    ->orWhere('source_type', '!=', 'membership_plan_payment')
                    ->orWhereExists(function ($refund) use ($actor) {
                        $refund->selectRaw('1')
                            ->from('membership_plan_payments as refunds')
                            ->join('membership_sales as sales', 'sales.id', '=', 'refunds.membership_sale_id')
                            ->whereColumn('refunds.id', 'financial_transactions.source_id')
                            ->where('sales.gym_id', $actor->gym_id)
                            ->where('refunds.type', 'refund')
                            ->where('refunds.status', 'paid')
                            ->whereNull('refunds.deleted_at');
                    });
            })
            ->with(['category', 'paymentMethod.translations', 'cardType'])
            ->get();
    }

    public function membershipRefunds(User $actor, array $ids): Collection
    {
        return MembershipPlanPayment::query()
            ->whereKey($ids)
            ->where('type', 'refund')
            ->where('status', 'paid')
            ->whereHas('membershipSale', fn ($query) => $query->withTrashed()->where('gym_id', $actor->gym_id))
            ->with([
                'membershipSale' => fn ($query) => $query->withTrashed(),
                'membershipSale.person' => fn ($query) => $query->withTrashed(),
                'membershipSale.membershipPlan' => fn ($query) => $query->withTrashed()->with('translations'),
            ])
            ->get()->keyBy('id');
    }

    public function salesWithoutReceivedPayment(User $actor, CarbonImmutable $day, array $receivedSaleIds): Collection
    {
        return MembershipSale::query()
            ->where('user_id', $actor->id)
            ->where('gym_id', $actor->gym_id)
            ->where('sold_at', '>=', $day)
            ->where('sold_at', '<', $day->addDay())
            ->whereNotIn('id', $receivedSaleIds)
            ->whereNotIn('payment_status', ['cancelled', 'refunded'])
            ->with([
                'person' => fn ($query) => $query->withTrashed(),
                'membershipPlan' => fn ($query) => $query->withTrashed()->with('translations'),
            ])
            ->get();
    }
}
