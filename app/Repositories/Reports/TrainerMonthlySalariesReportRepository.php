<?php

namespace App\Repositories\Reports;

use App\Interfaces\Reports\TrainerMonthlySalariesReportRepositoryInterface;
use App\Models\Person;
use App\Models\SalaryPayableAssignment;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TrainerMonthlySalariesReportRepository implements TrainerMonthlySalariesReportRepositoryInterface
{
    public function paginatedSalaries(User $user, array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        return $this->salaryRowsQuery($user, $filters)
            ->paginate($perPage)
            ->withQueryString();
    }

    public function salariesForSummary(User $user, array $filters = []): Collection
    {
        return $this->salariesQuery($user, $filters)->get();
    }

    public function salariesForExport(User $user, array $filters = []): Collection
    {
        return $this->salaryRowsQuery($user, $filters)->get();
    }

    public function trainerOptions(User $user): Collection
    {
        return User::query()
            ->whereIn('id', SalaryPayableAssignment::query()
                ->where('source_type', 'trainer_monthly_salary')
                ->when(! app(\App\Services\Access\SectionAccessService::class)->isOwner($user), fn (Builder $query) => $this->scopeByGym($query, $user))
                ->select('payee_id'))
            ->orderBy('name')
            ->orderBy('surname')
            ->get(['id', 'name', 'surname', 'email']);
    }

    protected function salaryRowsQuery(User $user, array $filters): Builder
    {
        return $this->salariesQuery($user, $filters)
            ->addSelect(['visit_count' => $this->visitCountQuery()])
            ->orderByDesc('salary_month_sort')
            ->orderByDesc('id');
    }

    protected function visitCountQuery(): QueryBuilder
    {
        $visits = DB::table('trainer_monthly_salaries as salary')
            ->join('person_memberships as membership', 'membership.id', '=', 'salary.person_membership_id')
            ->join('attendance_person_memberships as link', 'link.person_membership_id', '=', 'membership.id')
            ->join('attendance_sheets as visit', 'visit.id', '=', 'link.attendance_sheet_id')
            ->whereColumn('salary.id', 'salary_payable_assignments.trainer_monthly_salary_id')
            ->whereColumn('membership.gym_id', 'salary_payable_assignments.gym_id')
            ->whereNull('membership.deleted_at')
            ->whereColumn('visit.gym_id', 'membership.gym_id')
            ->where('visit.relation_type', Person::class)
            ->whereColumn('visit.relation_id', 'membership.person_id')
            ->where('visit.direction', 'entry')
            // Legacy salaries without cycle dates only identify the calendar month.
            ->whereRaw('(
                DATE(visit.date) BETWEEN DATE(salary.period_start) AND DATE(salary.period_end)
                OR ((salary.period_start IS NULL OR salary.period_end IS NULL)
                    AND SUBSTR(visit.date, 1, 7) = SUBSTR(salary.salary_month, 1, 7))
            )');

        foreach (['person_membership_freezes', 'trainer_membership_freezes'] as $table) {
            $visits->whereNotExists(function (QueryBuilder $freeze) use ($table): void {
                $freeze->selectRaw('1')->from($table.' as freeze')
                    ->whereColumn('freeze.person_membership_id', 'membership.id')
                    ->whereRaw('DATE(visit.date) BETWEEN DATE(freeze.start_date) AND DATE(freeze.end_date)')
                    ->whereRaw('(freeze.cancel_effective_date IS NULL OR DATE(visit.date) < DATE(freeze.cancel_effective_date))');
            });
        }

        return $visits->selectRaw('COUNT(*)');
    }

    protected function salariesQuery(User $user, array $filters = []): Builder
    {
        $payoutAmountSql = '(SELECT COALESCE(SUM(monthly_payout_items.amount), 0)
            FROM salary_payout_items AS monthly_payout_items
            WHERE monthly_payout_items.salary_payable_assignment_id = salary_payable_assignments.id)';
        $refundedAmountSql = '(SELECT COALESCE(SUM(monthly_refund_items.amount), 0)
            FROM salary_payout_refund_items AS monthly_refund_items
            INNER JOIN salary_payout_items AS monthly_refunded_payout_items
                ON monthly_refunded_payout_items.id = monthly_refund_items.salary_payout_item_id
            WHERE monthly_refunded_payout_items.salary_payable_assignment_id = salary_payable_assignments.id)';
        $transferredOutSql = '(SELECT COALESCE(SUM(monthly_transfers.amount), 0)
            FROM salary_payable_transfers AS monthly_transfers
            WHERE monthly_transfers.from_assignment_id = salary_payable_assignments.id)';
        $netPaidSql = "({$payoutAmountSql} - {$refundedAmountSql})";

        return SalaryPayableAssignment::query()
            ->where('source_type', 'trainer_monthly_salary')
            ->whereNotNull('trainer_monthly_salary_id')
            ->addSelect([
                'salary_month_sort' => DB::table('trainer_monthly_salaries as monthly_salary_sort')
                    ->whereColumn(
                        'monthly_salary_sort.id',
                        'salary_payable_assignments.trainer_monthly_salary_id'
                    )
                    ->select('monthly_salary_sort.salary_month')
                    ->limit(1),
                'payout_amount' => DB::table('salary_payout_items as monthly_report_payout_items')
                    ->whereColumn(
                        'monthly_report_payout_items.salary_payable_assignment_id',
                        'salary_payable_assignments.id'
                    )
                    ->selectRaw('COALESCE(SUM(monthly_report_payout_items.amount), 0)'),
                'refunded_amount' => DB::table('salary_payout_refund_items as monthly_report_refund_items')
                    ->join(
                        'salary_payout_items as monthly_report_refunded_payout_items',
                        'monthly_report_refunded_payout_items.id',
                        '=',
                        'monthly_report_refund_items.salary_payout_item_id'
                    )
                    ->whereColumn(
                        'monthly_report_refunded_payout_items.salary_payable_assignment_id',
                        'salary_payable_assignments.id'
                    )
                    ->selectRaw('COALESCE(SUM(monthly_report_refund_items.amount), 0)'),
                'transferred_out_amount' => DB::table('salary_payable_transfers as monthly_report_transfers')
                    ->whereColumn(
                        'monthly_report_transfers.from_assignment_id',
                        'salary_payable_assignments.id'
                    )
                    ->selectRaw('COALESCE(SUM(monthly_report_transfers.amount), 0)'),
            ])
            ->with([
                'payee',
                'trainerMonthlySalary.personMembership.person',
                'trainerMonthlySalary.personMembership.membershipPlan.translations',
            ])
            ->whereRaw(
                "(salary_payable_assignments.available_amount + {$netPaidSql} > 0
                OR {$transferredOutSql} > 0)"
            )
            ->when(! app(\App\Services\Access\SectionAccessService::class)->isOwner($user), fn (Builder $query) => $this->scopeByGym($query, $user))
            ->when($filters['start_date'] ?? null, fn (Builder $query, $startDate) => $query->whereHas(
                'trainerMonthlySalary',
                fn (Builder $salaryQuery) => $salaryQuery->whereDate('salary_month', '>=', $startDate)
            ))
            ->when($filters['end_date'] ?? null, fn (Builder $query, $endDate) => $query->whereHas(
                'trainerMonthlySalary',
                fn (Builder $salaryQuery) => $salaryQuery->whereDate('salary_month', '<=', $endDate)
            ))
            ->when($filters['trainer_id'] ?? null, fn (Builder $query, $trainerId) => $query->where('payee_id', $trainerId))
            ->when($filters['status'] ?? null, function (Builder $query, $status) use ($netPaidSql, $transferredOutSql) {
                if (in_array($status, ['cancel', 'reject'], true)) {
                    $query->whereHas(
                        'trainerMonthlySalary',
                        fn (Builder $salaryQuery) => $salaryQuery->where('status', $status)
                    );

                    return;
                }

                $query->whereHas(
                    'trainerMonthlySalary',
                    fn (Builder $salaryQuery) => $salaryQuery->whereNotIn('status', ['cancel', 'reject'])
                );

                match ($status) {
                    'paid' => $query->whereRaw(
                        "salary_payable_assignments.available_amount <= 0 AND {$netPaidSql} > 0"
                    ),
                    'partial' => $query->whereRaw(
                        "salary_payable_assignments.available_amount > 0 AND {$netPaidSql} > 0"
                    ),
                    'transferred' => $query->whereRaw(
                        "salary_payable_assignments.available_amount <= 0
                        AND {$netPaidSql} <= 0
                        AND {$transferredOutSql} > 0"
                    ),
                    default => $query->whereRaw(
                        "salary_payable_assignments.available_amount > 0 AND {$netPaidSql} <= 0"
                    ),
                };
            });
    }

    protected function scopeByGym(Builder $query, User $user): void
    {
        $query->where('gym_id', $user->gym_id);
        if (config('permission.teams')) {
            $query->whereHas('trainerMonthlySalary.personMembership', fn (Builder $membership) => $membership
                ->where('gym_id', $user->gym_id)
                ->whereHas('membershipSale', fn (Builder $sale) => $sale->where('gym_id', $user->gym_id)));
        }
    }
}
