<?php

namespace App\Services\Finance;

use App\Support\ListPagination;
use App\Models\FinancialCategory;
use App\Models\FinancialTransaction;
use App\Models\Gym;
use App\Models\HdmOperation;
use App\Models\MembershipPlanPayment;
use App\Models\MembershipSale;
use App\Models\PaymentMethod;
use App\Models\Person;
use App\Models\Purchase;
use App\Models\PurchaseRefund;
use App\Models\SalaryPayout;
use App\Models\SalaryPayoutRefund;
use App\Models\User;
use App\Services\Access\FinanceAccessService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FinancialLedgerService
{
    private const MEMBERSHIP_CATEGORIES = ['membership_payment', 'membership_refund'];

    private const MANAGER_ROLES = ['owner', 'admin', 'super_admin', 'accountant', 'manager'];

    public function recordMembershipPayment(MembershipPlanPayment $payment, ?int $createdBy = null): FinancialTransaction
    {
        $connectionName = $payment->getConnectionName();
        $membershipSale = (new MembershipSale)
            ->setConnection($connectionName)
            ->newQuery()
            ->withTrashed()
            ->findOrFail($payment->membership_sale_id);
        $isRefund = $payment->type === 'refund';
        $idempotencyKey = "membership-plan-payment:{$payment->uuid}";
        $legacyKey = "membership-plan-payment:{$payment->id}";
        $transactionQuery = (new FinancialTransaction)
            ->setConnection($connectionName)
            ->newQuery();

        $existing = (clone $transactionQuery)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $legacy = (clone $transactionQuery)
            ->where('idempotency_key', $legacyKey)
            ->where('source_type', 'membership_plan_payment')
            ->where('source_id', $payment->id)
            ->first();
        if ($legacy !== null) {
            $legacy->update(['idempotency_key' => $idempotencyKey]);

            return $legacy;
        }

        return $this->record([
            'gym_id' => $membershipSale->gym_id,
            'category_code' => $isRefund ? 'membership_refund' : 'membership_payment',
            'direction' => $isRefund ? 'expense' : 'income',
            'amount' => $payment->amount,
            'payment_method_id' => $payment->payment_method_id,
            'card_type_id' => $payment->card_type_id,
            'source_type' => 'membership_plan_payment',
            'source_id' => $payment->id,
            'occurred_at' => $payment->created_at ?? now(),
            'created_by' => $createdBy,
            'description' => __('backend_messages.membership_genitive_prefix').($isRefund ? __('backend_messages.refund_lowercase') : __('backend_messages.payment_lowercase'))." #{$payment->membership_sale_id}",
            'idempotency_key' => $idempotencyKey,
        ], $connectionName);
    }

    /** Correct an old income entry only when an audited card decision confirms no charge. */
    public function reverseUnchargedMembershipPayment(MembershipPlanPayment $payment, HdmOperation $resolution): ?FinancialTransaction
    {
        if ($payment->type !== 'payment' || $resolution->transaction_type !== 'card_resolution'
            || $resolution->status !== 'success'
            || $resolution->operationable_type !== $payment->getMorphClass()
            || (int) $resolution->operationable_id !== (int) $payment->id
            || data_get($resolution->response, 'outcome') !== 'not_charged'
            || data_get($resolution->response, 'previous_payment_status') !== 'paid') {
            throw new \InvalidArgumentException('An audited correction of a previously paid card payment is required.');
        }

        $connectionName = $payment->getConnectionName();

        return DB::connection($connectionName)->transaction(function () use ($payment, $resolution, $connectionName) {
            $income = (new FinancialTransaction)->setConnection($connectionName)->newQuery()
                ->where('source_type', 'membership_plan_payment')->where('source_id', $payment->id)
                ->whereIn('idempotency_key', ["membership-plan-payment:{$payment->uuid}", "membership-plan-payment:{$payment->id}"])
                ->where('direction', 'income')->lockForUpdate()->first();
            // A fresh mirror may never have recorded the incorrect income.
            if ($income === null) {
                return null;
            }
            $reversal = $income->reversal()->first();
            if ($reversal !== null) {
                return $reversal;
            }
            $reversal = $this->record([
                'gym_id' => $income->gym_id, 'category_id' => $income->financial_category_id,
                'direction' => 'expense', 'amount' => $income->amount,
                'payment_method_id' => $income->payment_method_id, 'card_type_id' => $income->card_type_id,
                'source_type' => 'membership_payment_correction', 'source_id' => $payment->id,
                'reversal_of_id' => $income->id,
                'occurred_at' => data_get($resolution->response, 'resolved_at') ?? $resolution->created_at,
                'created_by' => $resolution->user_id,
                'description' => __('backend_messages.card_payment_income_correction', ['id' => $payment->id]),
                'metadata' => ['payment_uuid' => $payment->uuid, 'resolution_uuid' => $resolution->uuid],
                'idempotency_key' => "membership-plan-payment-correction:{$payment->uuid}",
            ], $connectionName);
            $income->update(['status' => 'reversed']);

            return $reversal;
        });
    }

    public function recordProductSale(Purchase $purchase): FinancialTransaction
    {
        $connectionName = $purchase->getConnectionName();
        $idempotencyKey = "purchase:{$purchase->uuid}";
        $legacyKey = "purchase:{$purchase->id}";
        $transactionQuery = (new FinancialTransaction)
            ->setConnection($connectionName)
            ->newQuery();

        $existing = (clone $transactionQuery)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $legacy = (clone $transactionQuery)
            ->where('idempotency_key', $legacyKey)
            ->where('source_type', 'purchase')
            ->where('source_id', $purchase->id)
            ->first();
        if ($legacy !== null) {
            $legacy->update(['idempotency_key' => $idempotencyKey]);

            return $legacy;
        }

        return $this->record([
            'gym_id' => $purchase->gym_id,
            'category_code' => 'product_sale',
            'direction' => 'income',
            'amount' => $purchase->total,
            'payment_method_id' => $purchase->payment_method_id,
            'card_type_id' => $purchase->card_type_id,
            'source_type' => 'purchase',
            'source_id' => $purchase->id,
            'occurred_at' => $purchase->created_at ?? now(),
            'created_by' => $purchase->user_id,
            'description' => __('backend_messages.product_sale_id', ['id' => $purchase->id]),
            'reference' => $purchase->token,
            'idempotency_key' => $idempotencyKey,
        ], $connectionName);
    }

    public function reconcileProductSale(Purchase $purchase): void
    {
        if (in_array($purchase->status, ['completed', 'refunded'], true)) {
            $income = $this->recordProductSale($purchase);
            if ($income->status === 'reversed') {
                $income->update(['status' => 'posted']);
            }

            return;
        }

        (new FinancialTransaction)->setConnection($purchase->getConnectionName())
            ->newQuery()
            ->where('source_type', 'purchase')
            ->where('source_id', $purchase->id)
            ->where('status', 'posted')
            ->update(['status' => 'reversed']);
    }

    public function recordProductRefund(PurchaseRefund $refund): FinancialTransaction
    {
        $refund->loadMissing('purchase');

        return $this->record([
            'gym_id' => $refund->purchase->gym_id,
            'category_code' => 'product_refund',
            'direction' => 'expense',
            'amount' => $refund->amount,
            'payment_method_id' => $refund->payment_method_id,
            'card_type_id' => $refund->card_type_id,
            'source_type' => 'purchase_refund',
            'source_id' => $refund->id,
            'occurred_at' => $refund->refunded_at,
            'created_by' => $refund->refunded_by,
            'description' => __('backend_messages.product_refund_id', ['id' => $refund->id]),
            'reference' => $refund->reference ?? $refund->purchase->token,
            'idempotency_key' => "purchase-refund:{$refund->uuid}",
        ], $refund->getConnectionName());
    }

    public function recordSalaryPayout(SalaryPayout $payout): FinancialTransaction
    {
        return $this->record([
            'gym_id' => $payout->gym_id,
            'category_code' => 'salary_payout',
            'direction' => 'expense',
            'amount' => $payout->amount,
            'payment_method_id' => $payout->payment_method_id,
            'source_type' => 'salary_payout',
            'source_id' => $payout->id,
            'occurred_at' => $payout->paid_at,
            'created_by' => $payout->paid_by,
            'description' => __('backend_messages.salary_payment_id', ['id' => $payout->id]),
            'reference' => $payout->reference,
            'idempotency_key' => "salary-payout:{$payout->uuid}",
        ], $payout->getConnectionName());
    }

    public function recordSalaryRefund(SalaryPayoutRefund $refund): FinancialTransaction
    {
        $refund->loadMissing('payout');

        return $this->record([
            'gym_id' => $refund->payout->gym_id,
            'category_code' => 'salary_refund',
            'direction' => 'income',
            'amount' => $refund->amount,
            'payment_method_id' => $refund->payment_method_id,
            'source_type' => 'salary_payout_refund',
            'source_id' => $refund->id,
            'occurred_at' => $refund->refunded_at,
            'created_by' => $refund->refunded_by,
            'description' => __('backend_messages.salary_refund_id', ['id' => $refund->id]),
            'reference' => $refund->reference,
            'idempotency_key' => "salary-payout-refund:{$refund->uuid}",
        ], $refund->getConnectionName());
    }

    public function createManual(User $actor, array $data): FinancialTransaction
    {
        $actor = app(FinanceAccessService::class)->authorize($actor, 'create');
        if (! config('permission.teams')) $this->authorizeManager($actor);
        $gymId = app(FinanceAccessService::class)->isOwner($actor) ? (int) $data['gym_id'] : (int) $actor->gym_id;
        $this->ensureGymAccess($actor, $gymId, 'create');

        $paymentMethod = PaymentMethod::query()
            ->with('cardTypes')
            ->findOrFail($data['payment_method_id']);
        $cardTypeId = $this->resolveCardTypeId($paymentMethod, $data['card_type_id'] ?? null);
        $direction = $data['direction'];
        $category = FinancialCategory::query()
            ->whereKey($data['category_id'])
            ->where('is_active', true)
            ->where('direction', $direction)
            ->where('is_system', false)
            ->where(fn (Builder $query) => $query->whereNull('gym_id')->orWhere('gym_id', $gymId))
            ->first();

        if (! $category) {
            throw ValidationException::withMessages([
                'category_id' => __('backend_messages.select_category_that_matches_transaction_type'),
            ]);
        }

        return DB::transaction(fn () => $this->record([
            'gym_id' => $gymId,
            'category_id' => $category->id,
            'direction' => $direction,
            'amount' => $data['amount'],
            'payment_method_id' => $paymentMethod->id,
            'card_type_id' => $cardTypeId,
            'source_type' => 'manual',
            'occurred_at' => ! empty($data['occurred_at']) ? Carbon::parse($data['occurred_at']) : now(),
            'created_by' => $actor->id,
            'description' => $data['description'] ?? null,
            'reference' => $data['reference'] ?? null,
            'idempotency_key' => 'manual:'.Str::uuid(),
        ]));
    }

    public function createCategory(User $actor, array $data): FinancialCategory
    {
        $actor = app(FinanceAccessService::class)->authorize($actor, 'categories');
        if (! config('permission.teams')) $this->authorizeManager($actor);
        $gymId = app(FinanceAccessService::class)->isOwner($actor) ? (int) $data['gym_id'] : (int) $actor->gym_id;
        $this->ensureGymAccess($actor, $gymId, 'categories');

        return FinancialCategory::query()->create([
            'gym_id' => $gymId,
            'code' => 'custom:'.Str::uuid(),
            'name' => $data['name'],
            'direction' => $data['direction'],
            'is_system' => false,
            'is_active' => true,
        ]);
    }

    public function reverse(User $actor, FinancialTransaction $transaction, string $reason): FinancialTransaction
    {
        $actor = app(FinanceAccessService::class)->authorize($actor, 'reverse');
        if (! config('permission.teams')) $this->authorizeManager($actor);

        return DB::transaction(function () use ($actor, $transaction, $reason) {
            $locked = FinancialTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            $this->ensureGymAccess($actor, (int) $locked->gym_id, 'reverse');

            if ($locked->reversal_of_id || $locked->reversal()->exists() || $locked->source_type !== 'manual') {
                throw ValidationException::withMessages([
                    'reason' => __('backend_messages.only_unreversed_manual_transaction_can_be_reversed'),
                ]);
            }

            $reversal = $this->record([
                'gym_id' => $locked->gym_id,
                'category_id' => $locked->financial_category_id,
                'direction' => $locked->direction === 'income' ? 'expense' : 'income',
                'amount' => $locked->amount,
                'payment_method_id' => $locked->payment_method_id,
                'card_type_id' => $locked->card_type_id,
                'source_type' => 'manual_reversal',
                'source_id' => $locked->id,
                'reversal_of_id' => $locked->id,
                'occurred_at' => now(),
                'created_by' => $actor->id,
                'description' => __('backend_messages.reversal_id_reason', [
                    'id' => $locked->id,
                    'reason' => $reason,
                ]),
                'idempotency_key' => "manual-reversal:{$locked->id}",
            ]);

            $locked->update(['status' => 'reversed']);

            return $reversal;
        });
    }

    public function pageData(User $actor, array $filters): array
    {
        $filters = $this->filtersFor($actor, $filters);
        $owner = app(FinanceAccessService::class)->isOwner($actor);

        $base = FinancialTransaction::query()
            ->with(['gym:id,name', 'category:id,code,name,direction', 'paymentMethod.translations', 'cardType:id,name', 'creator:id,name,surname'])
            ->when($filters['gym_id'] ?? null, fn (Builder $query, $gymId) => $query->where('gym_id', $gymId));

        $balanceQuery = clone $base;
        $balanceRow = $balanceQuery
            ->leftJoin('payment_methods', 'payment_methods.id', '=', 'financial_transactions.payment_method_id')
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'income' THEN amount ELSE -amount END), 0) as total_balance")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_methods.slug = 'cash' THEN CASE WHEN direction = 'income' THEN amount ELSE -amount END ELSE 0 END), 0) as cash_balance")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_methods.slug <> 'cash' THEN CASE WHEN direction = 'income' THEN amount ELSE -amount END ELSE 0 END), 0) as noncash_balance")
            ->first();

        $filtered = $this->applyFilters($base, $filters);
        $periodRow = (clone $filtered)
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'income' THEN amount ELSE 0 END), 0) as income")
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'expense' THEN amount ELSE 0 END), 0) as expense")
            ->first();

        $transactions = $filtered
            ->latest('occurred_at')
            ->latest('id')
            ->paginate(ListPagination::size())
            ->withQueryString();

        app(MembershipSaleLedgerDetails::class)->attach($transactions->getCollection());

        return [
            'transactions' => $transactions,
            'filters' => $filters,
            'selectedCustomer' => $this->selectedCustomer($filters),
            'summary' => [
                'balance' => round((float) $balanceRow->total_balance, 2),
                'cash_balance' => round((float) $balanceRow->cash_balance, 2),
                'noncash_balance' => round((float) $balanceRow->noncash_balance, 2),
                'income' => round((float) $periodRow->income, 2),
                'expense' => round((float) $periodRow->expense, 2),
                'period_net' => round((float) $periodRow->income - (float) $periodRow->expense, 2),
            ],
            'categories' => FinancialCategory::query()
                ->where('is_active', true)
                ->when(
                    $filters['gym_id'] ?? null,
                    fn (Builder $query, $gymId) => $query->where(
                        fn (Builder $nested) => $nested->whereNull('gym_id')->orWhere('gym_id', $gymId),
                    ),
                )
                ->orderBy('name')
                ->get(),
            'paymentMethods' => PaymentMethod::query()->with(['translations', 'cardTypes'])->where('slug', '!=', 'free')->orderBy('id')->get(),
            'creators' => User::query()
                ->whereIn(
                    'id',
                    FinancialTransaction::query()
                        ->select('created_by')
                        ->whereNotNull('created_by')
                        ->when(
                            $filters['gym_id'] ?? null,
                            fn (Builder $query, $gymId) => $query->where('gym_id', $gymId),
                        ),
                )
                ->orderBy('name')
                ->orderBy('surname')
                ->get(['id', 'name', 'surname']),
            'gyms' => $owner ? Gym::query()->orderBy('name')->get(['id', 'name']) : [],
            'canManage' => config('permission.teams') ? false : $actor->hasAnyRole(self::MANAGER_ROLES),
        ];
    }

    public function reportData(User $actor, array $filters): array
    {
        $filters = $this->filtersFor($actor, $filters);

        $transactions = $this->applyFilters(
            FinancialTransaction::query()
                ->with(['gym:id,name', 'category:id,code,name,direction', 'paymentMethod.translations', 'cardType:id,name', 'creator:id,name,surname'])
                ->when($filters['gym_id'] ?? null, fn (Builder $query, $gymId) => $query->where('gym_id', $gymId)),
            $filters,
        )
            ->latest('occurred_at')
            ->latest('id')
            ->get();

        $rows = $transactions->values()->map(function (FinancialTransaction $transaction, int $index) {
            $creator = $transaction->creator
                ? trim("{$transaction->creator->name} {$transaction->creator->surname}")
                : __('backend_messages.system');
            $payment = $transaction->paymentMethod?->name ?? $transaction->paymentMethod?->slug ?? '-';

            if ($transaction->cardType) {
                $payment .= " ({$transaction->cardType->name})";
            }

            return [
                'number' => $index + 1,
                'occurred_at' => $transaction->occurred_at?->format('d.m.Y H:i'),
                'category' => $transaction->category?->name ?? '-',
                'payment' => $payment,
                'description' => $transaction->description ?? '-',
                'reference' => $transaction->reference ?? '',
                'income' => $transaction->direction === 'income' ? (float) $transaction->amount : null,
                'expense' => $transaction->direction === 'expense' ? (float) $transaction->amount : null,
                'creator' => $creator,
            ];
        });

        return [
            'rows' => $rows,
            'columns' => [
                ['key' => 'number', 'title' => '#'],
                ['key' => 'occurred_at', 'title' => __('backend_messages.date')],
                ['key' => 'category', 'title' => __('backend_messages.category')],
                ['key' => 'payment', 'title' => __('backend_messages.payment')],
                ['key' => 'description', 'title' => __('backend_messages.description')],
                ['key' => 'reference', 'title' => __('backend_messages.reference_document')],
                ['key' => 'income', 'title' => __('backend_messages.log')],
                ['key' => 'expense', 'title' => __('backend_messages.exit')],
                ['key' => 'creator', 'title' => __('backend_messages.recorded_by')],
            ],
            'filters' => $this->reportFilterLabels($filters, $this->selectedCustomer($filters)),
            'summary' => [
                'title' => __('backend_messages.summary'),
                'rows' => [
                    [
                        'label' => __('backend_messages.log'),
                        'value' => round((float) $transactions->where('direction', 'income')->sum('amount'), 2),
                    ],
                    [
                        'label' => __('backend_messages.exit'),
                        'value' => round((float) $transactions->where('direction', 'expense')->sum('amount'), 2),
                    ],
                    [
                        'label' => __('backend_messages.difference'),
                        'value' => round(
                            (float) $transactions->where('direction', 'income')->sum('amount')
                            - (float) $transactions->where('direction', 'expense')->sum('amount'),
                            2,
                        ),
                    ],
                ],
            ],
        ];
    }

    public function backfill(): int
    {
        $count = 0;

        MembershipPlanPayment::query()->where('status', 'paid')->withTrashed()->chunkById(200, function ($payments) use (&$count) {
            foreach ($payments as $payment) {
                if ($this->recordMembershipPayment($payment)->wasRecentlyCreated) {
                    $count++;
                }
            }
        });
        Purchase::query()->whereIn('status', ['completed', 'refunded'])->chunkById(200, function ($purchases) use (&$count) {
            foreach ($purchases as $purchase) {
                if ($this->recordProductSale($purchase)->wasRecentlyCreated) {
                    $count++;
                }
            }
        });
        PurchaseRefund::query()->chunkById(200, function ($refunds) use (&$count) {
            foreach ($refunds as $refund) {
                if ($this->recordProductRefund($refund)->wasRecentlyCreated) {
                    $count++;
                }
            }
        });
        SalaryPayout::query()->chunkById(200, function ($payouts) use (&$count) {
            foreach ($payouts as $payout) {
                if ($this->recordSalaryPayout($payout)->wasRecentlyCreated) {
                    $count++;
                }
            }
        });
        SalaryPayoutRefund::query()->chunkById(200, function ($refunds) use (&$count) {
            foreach ($refunds as $refund) {
                if ($this->recordSalaryRefund($refund)->wasRecentlyCreated) {
                    $count++;
                }
            }
        });

        return $count;
    }

    protected function record(array $data, ?string $connectionName = null): FinancialTransaction
    {
        $categoryId = $data['category_id']
            ?? (new FinancialCategory)
                ->setConnection($connectionName)
                ->newQuery()
                ->where('code', $data['category_code'])
                ->value('id');

        if (! $categoryId || (float) $data['amount'] <= 0) {
            throw new \InvalidArgumentException('Financial transaction category and positive amount are required.');
        }

        return (new FinancialTransaction)
            ->setConnection($connectionName)
            ->newQuery()
            ->firstOrCreate(
                ['idempotency_key' => $data['idempotency_key']],
                [
                    'gym_id' => $data['gym_id'],
                    'financial_category_id' => $categoryId,
                    'payment_method_id' => $data['payment_method_id'],
                    'card_type_id' => $data['card_type_id'] ?? null,
                    'direction' => $data['direction'],
                    'amount' => round((float) $data['amount'], 2),
                    'currency' => 'AMD',
                    'source_type' => $data['source_type'] ?? null,
                    'source_id' => $data['source_id'] ?? null,
                    'transaction_group_id' => $data['transaction_group_id'] ?? null,
                    'reversal_of_id' => $data['reversal_of_id'] ?? null,
                    'status' => 'posted',
                    'occurred_at' => $data['occurred_at'],
                    'created_by' => $data['created_by'] ?? null,
                    'description' => $data['description'] ?? null,
                    'reference' => $data['reference'] ?? null,
                    'metadata' => $data['metadata'] ?? null,
                ],
            );
    }

    public function searchMembershipCustomers(User $actor, array $filters, string $search): Collection
    {
        $filters = $this->filtersFor($actor, $filters);

        if (! $this->supportsCustomerFilter($filters)) {
            return collect();
        }

        $people = $this->searchCustomerNames($this->membershipCustomers($filters), $search);

        return $people->orderBy('name')->orderBy('surname')->orderBy('id')
            ->limit(20)->get(['id', 'name', 'surname'])
            ->map(fn (Person $person): array => $this->customerOption($person));
    }

    private function filtersFor(User $actor, array $filters): array
    {
        $actor = app(FinanceAccessService::class)->authorize($actor, 'view');
        $filters = collect($filters)->only([
            'gym_id', 'direction', 'payment_method_id', 'category_id', 'creator_id', 'start_date', 'end_date', 'search',
            'person_id', 'customer_search',
        ])->filter(fn ($value) => $value !== null && $value !== '')->all();

        if (! $actor->hasRole('owner')) {
            $filters['gym_id'] = $actor->gym_id;
        }

        if (isset($filters['person_id']) && ! filter_var($filters['person_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            unset($filters['person_id']);
        }

        $search = $filters['customer_search'] ?? null;
        unset($filters['customer_search']);
        if (is_string($search) && trim($search) !== '') {
            $filters['customer_search'] = mb_substr(trim($search), 0, 100);
        }

        if ((isset($filters['person_id']) || isset($filters['customer_search'])) && ! $this->supportsCustomerFilter($filters)) {
            unset($filters['person_id'], $filters['customer_search']);
        }

        return $filters;
    }

    private function supportsCustomerFilter(array $filters): bool
    {
        $categoryId = $filters['category_id'] ?? null;

        return filter_var($categoryId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            && FinancialCategory::query()->whereKey($categoryId)
                ->whereIn('code', self::MEMBERSHIP_CATEGORIES)->exists();
    }

    private function membershipMovements(): QueryBuilder
    {
        return DB::table('financial_transactions')
            ->join('membership_plan_payments', 'membership_plan_payments.id', '=', 'financial_transactions.source_id')
            ->join('membership_sales', function ($join) {
                $join->on('membership_sales.id', '=', 'membership_plan_payments.membership_sale_id')
                    ->on('membership_sales.gym_id', '=', 'financial_transactions.gym_id');
            })
            ->whereIn('financial_transactions.source_type', ['membership_plan_payment', 'membership_payment_correction']);
    }

    private function searchCustomerNames(Builder $people, string $search): Builder
    {
        foreach (preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $pattern = '%'.strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $people->where(fn (Builder $query) => $query
                ->whereRaw("people.name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("people.surname LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("people.phone LIKE ? ESCAPE '!'", [$pattern]));
        }

        return $people;
    }

    private function membershipCustomers(array $filters): Builder
    {
        $sales = $this->membershipMovements()
            ->where('financial_transactions.financial_category_id', $filters['category_id'])
            ->when(array_key_exists('gym_id', $filters), fn (QueryBuilder $query) => $query
                ->where('financial_transactions.gym_id', $filters['gym_id']))
            ->select('membership_sales.person_id');

        return Person::withTrashed()->whereIn('people.id', $sales);
    }

    private function selectedCustomer(array $filters): ?array
    {
        if (! isset($filters['person_id'])) {
            return null;
        }

        $person = $this->membershipCustomers($filters)->find($filters['person_id'], ['id', 'name', 'surname']);

        return $person ? $this->customerOption($person) : null;
    }

    private function customerOption(Person $person): array
    {
        return ['id' => $person->id, 'name' => trim($person->name.' '.$person->surname)];
    }

    protected function applyFilters(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['direction'] ?? null, fn (Builder $q, $value) => $q->where('direction', $value))
            ->when($filters['payment_method_id'] ?? null, fn (Builder $q, $value) => $q->where('payment_method_id', $value))
            ->when($filters['category_id'] ?? null, fn (Builder $q, $value) => $q->where('financial_category_id', $value))
            ->when(isset($filters['person_id']) || isset($filters['customer_search']), fn (Builder $q) => $q->whereIn(
                'financial_transactions.id',
                $this->membershipMovements()
                    ->when(array_key_exists('gym_id', $filters), fn (QueryBuilder $movements) => $movements
                        ->where('financial_transactions.gym_id', $filters['gym_id']))
                    ->when(isset($filters['person_id']), fn (QueryBuilder $movements) => $movements
                        ->where('membership_sales.person_id', $filters['person_id']))
                    ->when(isset($filters['customer_search']), fn (QueryBuilder $movements) => $movements->whereIn(
                        'membership_sales.person_id',
                        $this->searchCustomerNames(Person::withTrashed(), $filters['customer_search'])->select('people.id'),
                    ))
                    ->select('financial_transactions.id'),
            ))
            ->when($filters['creator_id'] ?? null, fn (Builder $q, $value) => $q->where('created_by', $value))
            ->when($filters['start_date'] ?? null, fn (Builder $q, $value) => $q->whereDate('occurred_at', '>=', $value))
            ->when($filters['end_date'] ?? null, fn (Builder $q, $value) => $q->whereDate('occurred_at', '<=', $value))
            ->when($filters['search'] ?? null, function (Builder $q, $value) {
                $q->where(fn (Builder $nested) => $nested
                    ->where('description', 'like', "%{$value}%")
                    ->orWhere('reference', 'like', "%{$value}%")
                    ->orWhere('id', $value));
            });
    }

    protected function reportFilterLabels(array $filters, ?array $customer): array
    {
        $labels = [];

        if ($gymId = $filters['gym_id'] ?? null) {
            $labels[__('backend_messages.gym')] = Gym::query()->whereKey($gymId)->value('name');
        }
        if ($direction = $filters['direction'] ?? null) {
            $labels[__('backend_messages.direction')] = $direction === 'income' ? __('backend_messages.log') : __('backend_messages.exit');
        }
        if ($paymentMethodId = $filters['payment_method_id'] ?? null) {
            $labels[__('backend_messages.payment_method')] = PaymentMethod::query()
                ->with('translations')
                ->find($paymentMethodId)?->name;
        }
        if ($categoryId = $filters['category_id'] ?? null) {
            $labels[__('backend_messages.category')] = FinancialCategory::query()
                ->when($filters['gym_id'] ?? null, fn ($q, $gymId) => $q->where(fn ($nested) => $nested->whereNull('gym_id')->orWhere('gym_id', $gymId)))
                ->find($categoryId)?->name;
        }
        if (isset($filters['customer_search']) || $customer !== null) {
            $labels[__('backend_messages.customer')] = $filters['customer_search'] ?? $customer['name'];
        }
        if ($creatorId = $filters['creator_id'] ?? null) {
            $creator = User::query()
                ->whereIn('id', FinancialTransaction::query()->select('created_by')
                    ->when($filters['gym_id'] ?? null, fn ($q, $gymId) => $q->where('gym_id', $gymId)))
                ->find($creatorId);
            $labels[__('backend_messages.recorded_by')] = $creator
                ? trim("{$creator->name} {$creator->surname}")
                : null;
        }
        if ($startDate = $filters['start_date'] ?? null) {
            $labels[__('backend_messages.from')] = $startDate;
        }
        if ($endDate = $filters['end_date'] ?? null) {
            $labels[__('backend_messages.message')] = $endDate;
        }
        if ($search = $filters['search'] ?? null) {
            $labels[__('backend_messages.search')] = $search;
        }

        return array_filter($labels, fn ($value) => $value !== null && $value !== '');
    }

    protected function resolveCardTypeId(PaymentMethod $method, mixed $cardTypeId): ?int
    {
        if ($method->cardTypes->isEmpty()) {
            return null;
        }

        if (! $cardTypeId || ! $method->cardTypes->contains('id', (int) $cardTypeId)) {
            throw ValidationException::withMessages([
                'card_type_id' => __('backend_messages.select_matching_card_type_alternate'),
            ]);
        }

        return (int) $cardTypeId;
    }

    protected function authorizeManager(User $actor): void
    {
        abort_unless($actor->hasAnyRole(self::MANAGER_ROLES), 403);
    }

    protected function ensureGymAccess(User $actor, int $gymId, string $action): void
    {
        if (config('permission.teams')) {
            app(FinanceAccessService::class)->authorize($actor, $action, $gymId);
            return;
        }
        if (! $actor->hasRole('owner') && (int) $actor->gym_id !== $gymId) {
            abort(403);
        }
    }
}
