<?php

namespace App\Services\Finance;

use App\Models\MembershipSale;
use App\Models\User;
use App\Repositories\Finance\DailyCashboxRepository;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;

class DailyCashboxService
{
    public function __construct(protected DailyCashboxRepository $repository) {}

    public function pageData(User $actor): array
    {
        if (config('permission.teams')) {
            $actor = app(\App\Services\Access\FinanceAccessService::class)->authorize($actor, 'ownCashbox');
        } else {
            abort_unless($actor->hasAnyRole(['sales_manager', 'manager']) && $actor->gym_id !== null, 403);
        }

        $day = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $payments = $this->repository->receivedPayments($actor, $day);
        $manualIncome = $this->repository->manualIncome($actor, $day);
        $expenses = $this->repository->expenses($actor, $day);
        $refunds = $this->repository->membershipRefunds(
            $actor, $expenses->where('source_type', 'membership_plan_payment')->pluck('source_id')->all(),
        );
        $sales = $this->repository->salesWithoutReceivedPayment(
            $actor, $day, $payments->pluck('membership_sale_id')->unique()->all(),
        );

        // Return only the fields this personal cashbox is allowed to display.
        $rows = $payments->map(function ($payment) use ($day): array {
            return [
                'id' => 'payment-'.$payment->id,
                'occurred_at' => CarbonImmutable::parse($payment->received_at)->format('Y-m-d H:i:s'),
                ...$this->saleLabels($payment->membershipSale),
                'previous_sale' => ! $payment->membershipSale->sold_at?->isSameDay($day),
                'amount' => (float) $payment->received_amount,
                'payment_method' => $payment->paymentMethod?->name ?? $payment->paymentMethod?->slug ?? '-',
                'card_type' => $payment->cardType?->name,
                'direction' => 'income',
                'kind' => 'payment',
                'description' => null,
            ];
        })->concat($manualIncome->map(fn ($transaction): array => [
            'id' => 'income-'.$transaction->id,
            'occurred_at' => $transaction->occurred_at->format('Y-m-d H:i:s'),
            'customer' => '-',
            'membership' => $transaction->category?->name ?? __('backend_messages.other_income'),
            'previous_sale' => null,
            'amount' => (float) $transaction->amount,
            'payment_method' => $transaction->paymentMethod?->name ?? $transaction->paymentMethod?->slug ?? '-',
            'card_type' => $transaction->cardType?->name,
            'direction' => 'income',
            'kind' => 'payment',
            'description' => $transaction->description,
        ]))->concat($expenses->map(function ($expense) use ($refunds, $day): array {
            $sale = $expense->source_type === 'membership_plan_payment'
                ? $refunds->get($expense->source_id)?->membershipSale
                : null;

            return [
                'id' => 'expense-'.$expense->id,
                'occurred_at' => $expense->occurred_at->format('Y-m-d H:i:s'),
                ...($sale ? $this->saleLabels($sale) : [
                    'customer' => '-',
                    'membership' => $expense->category?->name ?? __('backend_messages.other_expense'),
                ]),
                'previous_sale' => $sale ? ! $sale->sold_at?->isSameDay($day) : null,
                'amount' => (float) $expense->amount,
                'payment_method' => $expense->paymentMethod?->name ?? $expense->paymentMethod?->slug ?? '-',
                'card_type' => $expense->cardType?->name,
                'direction' => 'expense',
                'kind' => $sale || $expense->source_type === 'purchase_refund' ? 'refund' : 'expense',
                'description' => $sale ? null : $expense->description,
            ];
        }))->concat($sales->map(fn (MembershipSale $sale): array => [
            'id' => 'sale-'.$sale->id,
            'occurred_at' => $sale->sold_at->format('Y-m-d H:i:s'),
            ...$this->saleLabels($sale),
            'previous_sale' => false,
            'amount' => 0,
            'payment_method' => '-',
            'card_type' => null,
            'direction' => 'income',
            'kind' => 'sale',
            'description' => null,
        ]))->sortBy([['occurred_at', 'desc'], ['id', 'desc']])->values();

        $cashflows = $payments->map(fn ($payment): array => [
            'id' => $payment->payment_method_id,
            'name' => $payment->paymentMethod?->name ?? $payment->paymentMethod?->slug ?? '-',
            'income' => (float) $payment->received_amount,
            'expense' => 0,
        ])->concat($manualIncome->map(fn ($transaction): array => [
            'id' => $transaction->payment_method_id,
            'name' => $transaction->paymentMethod?->name ?? $transaction->paymentMethod?->slug ?? '-',
            'income' => (float) $transaction->amount,
            'expense' => 0,
        ]))->concat($expenses->map(fn ($expense): array => [
            'id' => $expense->payment_method_id,
            'name' => $expense->paymentMethod?->name ?? $expense->paymentMethod?->slug ?? '-',
            'income' => 0,
            'expense' => (float) $expense->amount,
        ]));
        $byMethod = $cashflows->groupBy('id')->map(function ($group): array {
            $income = round((float) $group->sum('income'), 2);
            $expense = round((float) $group->sum('expense'), 2);

            return [
                'id' => $group->first()['id'],
                'name' => $group->first()['name'],
                'amount' => $income,
                'expense_amount' => $expense,
                'net_amount' => round($income - $expense, 2),
            ];
        })->values();

        $income = round((float) $payments->sum('received_amount') + (float) $manualIncome->sum('amount'), 2);
        $expense = round((float) $expenses->sum('amount'), 2);
        $page = LengthAwarePaginator::resolveCurrentPage();

        return [
            'date' => $day->toDateString(),
            'summary' => [
                'received_amount' => $income,
                'expense_amount' => $expense,
                'net_amount' => round($income - $expense, 2),
                'payments_count' => $payments->count() + $manualIncome->count(),
                'expenses_count' => $expenses->count(),
                'today_sales_count' => $sales->count() + $payments
                    ->filter(fn ($payment) => (int) $payment->membershipSale->user_id === (int) $actor->id
                        && $payment->membershipSale->sold_at?->isSameDay($day))
                    ->pluck('membership_sale_id')->unique()->count(),
                'payment_methods' => $byMethod,
            ],
            'entries' => new LengthAwarePaginator(
                $rows->forPage($page, 25)->values(), $rows->count(), 25, $page,
                ['path' => LengthAwarePaginator::resolveCurrentPath()],
            ),
        ];
    }

    private function saleLabels(MembershipSale $sale): array
    {
        return [
            'customer' => trim(($sale->person?->name ?? '').' '.($sale->person?->surname ?? '')) ?: '-',
            'membership' => $sale->membershipPlan?->name ?? '-',
        ];
    }
}
