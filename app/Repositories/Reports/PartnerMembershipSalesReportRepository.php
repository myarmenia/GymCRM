<?php

namespace App\Repositories\Reports;

use App\Models\MembershipSale;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class PartnerMembershipSalesReportRepository
{
    public function query(User $user, array $filters): Builder
    {
        return $this->baseQuery($user, $filters)
            ->forReportPeriod($filters['start_date'], $filters['end_date']);
    }

    public function queryForInvoice(User $user, array $filters): Builder
    {
        return $this->baseQuery($user, $filters)
            ->whereBetween('sold_at', [$filters['start_date'].' 00:00:00', $filters['end_date'].' 23:59:59']);
    }

    private function baseQuery(User $user, array $filters): Builder
    {
        $access = app(\App\Services\Access\SectionAccessService::class);
        $user = $access->reportActor($user, 'partner_reports');
        $owner = $access->isOwner($user);

        return MembershipSale::query()
            ->with(['partner', 'gym:id,name', 'person:id,name,surname,phone', 'membershipPlan.translations',
                'payments' => fn ($query) => $query->where('status', 'paid')->with('paymentMethod'),
                'personMemberships:id,membership_sale_id,status'])
            ->when(config('permission.teams') && ! $owner, fn ($query) => $query->with([
                'partner' => fn ($query) => $query->where('gym_id', $user->gym_id),
                'membershipPlan' => fn ($query) => $query->where('gym_id', $user->gym_id)->with('translations'),
            ]))
            ->when(! $owner, fn ($query) => $query->where('gym_id', $user->gym_id))
            ->when($owner && ! empty($filters['gym_id']),
                fn ($query) => $query->where('gym_id', $filters['gym_id']))
            ->whereHas('payments.paymentMethod', fn ($query) => $query->where('slug', 'transfer'))
            ->when(($filters['partner_id'] ?? '') === '', fn ($query) => $query->whereNotNull('partner_id'))
            ->when(($filters['partner_id'] ?? '') === 'none', fn ($query) => $query->whereNull('partner_id'))
            ->when(is_numeric($filters['partner_id'] ?? null),
                fn ($query) => $query->where('partner_id', $filters['partner_id']))
            ->when(($filters['payment_status'] ?? '') === 'cancelled', fn ($query) => $query->where(
                fn ($query) => $query->where('payment_status', 'cancelled')
                    ->orWhereHas('personMemberships', fn ($query) => $query->where('status', 'cancelled'))
            ))
            ->when(! empty($filters['payment_status']) && $filters['payment_status'] !== 'cancelled',
                fn ($query) => $query->where('payment_status', $filters['payment_status'])
                    ->whereDoesntHave('personMemberships', fn ($query) => $query->where('status', 'cancelled')))
            ->when(! empty($filters['search']), function ($query) use ($filters): void {
                $query->whereHas('person', fn ($people) => $people->where(function ($people) use ($filters): void {
                    $term = '%'.$filters['search'].'%';
                    $people->where('name', 'like', $term)->orWhere('surname', 'like', $term)->orWhere('phone', 'like', $term);
                }));
            });
    }
}

