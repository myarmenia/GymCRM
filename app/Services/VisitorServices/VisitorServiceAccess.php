<?php

namespace App\Services\VisitorServices;

use App\Models\AttendanceSheet;
use App\Models\Person;
use App\Models\VisitorServiceSale;
use App\Models\VisitorServiceUse;
use Carbon\Carbon;

class VisitorServiceAccess
{
    private function eligibleSales(Person $person, int $gymId, Carbon $at)
    {
        $date = $at->copy()->timezone('Asia/Yerevan')->toDateString();

        return VisitorServiceSale::query()
            ->where('gym_id', $gymId)
            ->where('person_id', $person->id)
            ->where('status', 'active')
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date);
    }

    public function activeUse(Person $person, int $gymId, Carbon $at): ?VisitorServiceUse
    {
        return VisitorServiceUse::query()
            ->whereHas('sale', fn ($query) => $query
                ->where('gym_id', $gymId)
                ->where('person_id', $person->id)
                ->where('status', 'active'))
            ->where(function ($query) use ($at) {
                $query->where('expires_at', '>', $at)
                    ->orWhere(function ($recent) use ($at) {
                        $recent->whereNull('expires_at')
                            ->where('started_at', '>', $at->copy()->subSeconds(30));
                    });
            })
            ->latest('id')
            ->first();
    }

    public function selectableSales(Person $person, int $gymId, Carbon $at)
    {
        return $this->eligibleSales($person, $gymId, $at)
            ->where(fn ($query) => $query->whereNull('visits_limit')
                ->orWhereColumn('visits_used', '<', 'visits_limit'))
            ->orderBy('ends_on')->orderBy('id')->get()
            ->map(fn (VisitorServiceSale $sale) => [
                'id' => $sale->id,
                'name' => $sale->name,
                'duration_minutes' => $sale->duration_minutes,
                'visits_left' => $sale->visits_limit === null ? null : $sale->visits_limit - $sale->visits_used,
                'ends_on' => $sale->ends_on->toDateString(),
            ]);
    }

    public function availableSale(Person $person, int $gymId, Carbon $at): ?VisitorServiceSale
    {
        return $this->eligibleSales($person, $gymId, $at)
            ->where(fn ($query) => $query->whereNull('visits_limit')
                ->orWhereColumn('visits_used', '<', 'visits_limit'))
            ->orderBy('ends_on')
            ->orderBy('id')
            ->first();
    }

    public function hasSoldService(Person $person, int $gymId): bool
    {
        return VisitorServiceSale::query()
            ->where('gym_id', $gymId)
            ->where('person_id', $person->id)
            ->exists();
    }

    public function canEnter(Person $person, int $gymId, Carbon $at): bool
    {
        return $this->activeUse($person, $gymId, $at) !== null
            || $this->availableSale($person, $gymId, $at) !== null;
    }

    public function useForEntry(Person $person, int $gymId, Carbon $at, AttendanceSheet $attendance, ?int $saleId = null): ?VisitorServiceUse
    {
        $sale = $this->eligibleSales($person, $gymId, $at)
            ->when($saleId, fn ($query) => $query->whereKey($saleId))
            ->where(fn ($query) => $query->whereNull('visits_limit')
                ->orWhereColumn('visits_used', '<', 'visits_limit'))
            ->orderBy('ends_on')
            ->orderBy('id')
            ->lockForUpdate()
            ->first();

        if (! $sale) {
            return null;
        }

        $sale->update(['visits_used' => $sale->visits_used + 1]);

        $use = VisitorServiceUse::query()->create([
            'visitor_service_sale_id' => $sale->id,
            'attendance_id' => $attendance->id,
            'started_at' => $at,
            'expires_at' => $sale->duration_minutes ? $at->copy()->addMinutes($sale->duration_minutes) : null,
        ]);

        $attendance->visitorServiceSales()->syncWithoutDetaching([$sale->id]);

        return $use;
    }
}
