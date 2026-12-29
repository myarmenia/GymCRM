<?php

namespace App\Services\Reports;

use App\Support\ListPagination;
use App\Models\Gym;
use App\Models\MembershipSale;
use App\Models\Partner;
use App\Models\User;
use App\Repositories\Reports\PartnerMembershipSalesReportRepository;
use Illuminate\Support\Collection;

class PartnerMembershipSalesReportService
{
    public function __construct(
        private readonly PartnerMembershipSalesReportRepository $repository,
        private readonly PartnerMembershipInvoiceService $invoices,
    ) {}

    private function filters(array $filters): array
    {
        return [
            'start_date' => $filters['start_date'] ?? now()->startOfMonth()->toDateString(),
            'end_date' => $filters['end_date'] ?? now()->endOfMonth()->toDateString(),
            'partner_id' => $filters['partner_id'] ?? '',
            'gym_id' => $filters['gym_id'] ?? '',
            'payment_status' => $filters['payment_status'] ?? '',
            'search' => trim($filters['search'] ?? ''),
        ];
    }

    public function report(User $user, array $filters): array
    {
        $access = app(\App\Services\Access\SectionAccessService::class);
        $user = $access->reportActor($user, 'partner_reports');
        $filters = $this->filters($filters);
        $query = $this->repository->query($user, $filters);
        $allRows = (clone $query)->get()->map(fn ($sale) => $this->row($sale));
        $sales = $query->orderByDesc('sold_at')->orderByDesc('id')->paginate(ListPagination::size())->withQueryString();
        $sales->getCollection()->transform(fn ($sale) => $this->row($sale));

        return [
            'filters' => $filters,
            'sales' => $sales,
            'summary' => $this->summary($allRows),
            'invoiceForm' => $this->invoices->form($user, $filters),
            'partners' => Partner::withTrashed()
                ->when(! $access->isOwner($user), fn ($query) => $query->where('gym_id', $user->gym_id))
                ->orderBy('name')->get(['id', 'name', 'gym_id']),
            'gyms' => $access->isOwner($user) ? Gym::orderBy('name')->get(['id', 'name']) : [],
        ];
    }

    public function exportData(User $user, array $filters): array
    {
        $filters = $this->filters($filters);
        $rows = $this->repository->query($user, $filters)->orderByDesc('sold_at')->orderByDesc('id')
            ->get()->map(fn ($sale) => $this->row($sale));
        $summary = $this->summary($rows);
        $keys = ['id', 'sold_at', 'partner', 'customer', 'membership', 'gym', 'total', 'transferred', 'other_paid', 'refunded', 'net_paid', 'balance', 'status'];

        return [
            'rows' => $rows,
            'columns' => array_map(fn ($key) => ['key' => $key, 'title' => $key === 'id' ? 'ID' : __('partner_sales.'.$key)], $keys),
            'filters' => [__('partner_sales.from') => $filters['start_date'], __('partner_sales.to') => $filters['end_date'],
                __('partner_sales.date_help') => ''],
            'filename' => 'partner-membership-sales-'.now()->format('Y-m-d-H-i-s').'.xls',
            'title' => __('partner_sales.report_title'),
            'summary' => ['title' => __('partner_sales.report_title'), 'rows' => collect($summary)->map(
                fn ($value, $key) => ['label' => __('partner_sales.'.$key), 'value' => $value]
            )->values()->all()],
        ];
    }

    private function summary(Collection $rows): array
    {
        $totals = ['count' => $rows->where('sold_in_period', true)->count()];
        foreach (['total', 'transferred', 'other_paid', 'refunded', 'net_paid', 'balance'] as $field) {
            $totals[$field] = round((float) $rows->sum($field), 2);
        }

        return $totals;
    }

    private function row(MembershipSale $sale): array
    {
        $payments = $sale->periodPayments;
        $paid = (float) $payments->where('type', 'payment')->sum('amount');
        $transferred = (float) $payments->where('type', 'payment')
            ->filter(fn ($payment) => $payment->paymentMethod?->slug === 'transfer')->sum('amount');
        $refunded = (float) $payments->where('type', 'refund')->sum('amount');
        $lifetimePaid = (float) $sale->payments->where('type', 'payment')->sum('amount');
        $lifetimeRefunded = (float) $sale->payments->where('type', 'refund')->sum('amount');
        $soldInPeriod = (bool) $sale->sold_in_period;
        $total = (float) ($sale->is_hdm === false ? ($sale->main_final_price ?? $sale->final_price) : $sale->final_price);
        $cancelled = $sale->payment_status === 'cancelled'
            || $sale->personMemberships->contains('status', 'cancelled');
        $status = $cancelled ? 'cancelled' : $sale->payment_status;
        $refundAdjustment = max($lifetimeRefunded - max($lifetimePaid - $total, 0), 0);
        $netSaleValue = max($total - $refundAdjustment, 0);

        return [
            'id' => $sale->id,
            'sold_in_period' => $soldInPeriod,
            'sold_at' => $sale->sold_at?->format('Y-m-d H:i'),
            'partner' => $sale->partner?->name ?? __('partner_sales.without_partner'),
            'customer' => trim(($sale->person?->name ?? '').' '.($sale->person?->surname ?? '')),
            'membership' => $sale->membershipPlan?->name ?? '#'.$sale->membership_plan_id,
            'gym' => $sale->gym?->name ?? '',
            'total' => $soldInPeriod ? round($total, 2) : 0,
            'transferred' => round($transferred, 2),
            'other_paid' => round($paid - $transferred, 2),
            'refunded' => round($refunded, 2),
            'net_paid' => round($paid - $refunded, 2),
            'balance' => $cancelled ? 0 : round(max($netSaleValue - ($lifetimePaid - $lifetimeRefunded), 0), 2),
            'status' => __('partner_sales.'.($status === 'refunded' ? 'refunded_status' : $status)),
        ];
    }
}
