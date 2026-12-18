<?php

namespace App\Http\Controllers\Trainer;

use App\Support\ListPagination;
use App\Http\Controllers\Controller;
use App\Models\AttendanceSheet;
use App\Models\Person;
use App\Models\TrainerMonthlySalary;
use App\Models\TrainerSchedule;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TrainerPortalController extends Controller
{
    public function mySchedules(Request $request)
    {
        $trainer = $this->trainer($request);

        $schedules = TrainerSchedule::query()
            ->with([
                'schedule.schedule_details',
                'sessionDurations.slots',
            ])
            ->where('user_id', $trainer->id)
            ->when(config('permission.teams'), fn ($q) => $q->whereHas('schedule.gymSchedules', fn ($q) => $q->where('gym_id', $trainer->gym_id)))
            ->orderBy('id')->paginate(ListPagination::size());

        return ListPagination::render('Trainer/MySchedules', [
            'schedules' => $schedules,
        ], 'schedules');
    }

    public function myCustomers(Request $request)
    {
        $trainer = $this->trainer($request);

        $assignedMemberships = $this->currentMembershipsForTrainer($trainer->id);
        $membershipsWithDetails = function ($query) use ($assignedMemberships): void {
            $assignedMemberships($query);
            $query->with('membershipPlan.translations')->latest('id');
        };

        $customers = Person::query()
            ->when(config('permission.teams'), fn ($q) => $q->select(['id','name','surname','email','phone','birth_date','image','type','is_blocked']))
            ->whereHas('memberships', $assignedMemberships)
            ->with([
                'memberships' => $membershipsWithDetails,
            ])
            ->orderBy('name')
            ->orderBy('surname')
            ->orderBy('id')
            ->paginate(ListPagination::size())
            ->withQueryString();

        return ListPagination::render('Trainer/MyCustomers', [
            'customers' => $customers,
        ], 'customers');
    }

    public function todayVisits(Request $request)
    {
        $trainer = $this->trainer($request);
        $today = today();
        $dayStart = $today->copy()->startOfDay();
        $dayEnd = $dayStart->copy()->addDay();
        $gymId = (int) $trainer->gym_id;
        $validMemberships = $this->todayMembershipsForTrainer($trainer->id, $gymId);
        $entriesToday = static function ($query) use ($dayStart, $dayEnd): void {
            $query->where('direction', 'entry')
                ->where('relation_type', Person::class)
                ->whereColumn('relation_id', 'person_memberships.person_id')
                ->whereColumn('gym_id', 'person_memberships.gym_id')
                ->where('date', '>=', $dayStart)
                ->where('date', '<', $dayEnd);
        };
        $enteredMemberships = static function ($query) use ($validMemberships, $entriesToday): void {
            $validMemberships($query);
            $query->whereHas('attendanceSheets', $entriesToday);
        };
        $canVisitMemberships = static function ($query) use ($validMemberships): void {
            $validMemberships($query);
            $query->where(function ($query): void {
                $query->whereNull('visits_left')->orWhere('visits_left', '>', 0);
            });
        };
        $withMembershipDetails = static function ($filter, $entryFilter = null): \Closure {
            return static function ($query) use ($filter, $entryFilter): void {
                $filter($query);
                $query->with('membershipPlan.translations')->latest('id');
                if ($entryFilter !== null) {
                    $query->withMin(['attendanceSheets as first_entry_at' => $entryFilter], 'date');
                }
            };
        };

        $canVisit = Person::query()
            ->whereHas('gyms', fn ($gyms) => $gyms->where('gyms.id', $gymId)
                ->where('gym_person.is_blocked', false))
            ->whereHas('memberships', $canVisitMemberships)
            ->whereDoesntHave('memberships', $enteredMemberships)
            ->with(['memberships' => $withMembershipDetails($canVisitMemberships)])
            ->orderBy('name')->orderBy('surname')->orderBy('id')
            ->paginate(ListPagination::size('can_page'), ['*'], 'can_page')
            ->withQueryString();
        $alreadyVisited = Person::query()
            ->whereHas('gyms', fn ($gyms) => $gyms->where('gyms.id', $gymId))
            ->whereHas('memberships', $enteredMemberships)
            ->with(['memberships' => $withMembershipDetails($enteredMemberships, $entriesToday)])
            ->orderBy('name')->orderBy('surname')->orderBy('id')
            ->paginate(ListPagination::size('visited_page'), ['*'], 'visited_page')
            ->withQueryString();

        return ListPagination::render('Trainer/TodayVisits', [
            'canVisit' => $canVisit,
            'alreadyVisited' => $alreadyVisited,
            'activeView' => $request->query('view') === 'visited' ? 'visited' : 'can',
        ], 'canVisit', 'alreadyVisited');
    }

    public function myCustomer(Request $request, string $locale, string $personId)
    {
        $trainer = $this->trainer($request);
        $personId = (int) $personId;
        $assignedMemberships = $this->currentMembershipsForTrainer($trainer->id);
        $membershipsWithDetails = function ($query) use ($assignedMemberships): void {
            $assignedMemberships($query);
            $query->with([
                'membershipPlan.translations',
                'membershipPlan.schedules.schedule_details',
                'freezes',
            ])->latest('id');
        };

        $customer = Person::query()
            ->when(config('permission.teams'), fn ($q) => $q->select(['id','name','surname','email','phone','birth_date','image','type','is_blocked']))
            ->whereKey($personId)
            ->whereHas('memberships', $assignedMemberships)
            ->with([
                'memberships' => $membershipsWithDetails,
            ])
            ->firstOrFail();
        $selectedMembership = $customer->memberships
            ->firstWhere('id', (int) $request->query('membership'))
            ?? $customer->memberships->first();
        $selectedMonth = $this->calendarMonth($request->query('month'));

        return ListPagination::render('Trainer/MyCustomer', [
            'customer' => $customer,
            'membershipHistory' => ListPagination::collection($customer->memberships->map->only(['id'])),
            'selectedMembershipId' => $selectedMembership->id,
            'calendar' => $this->membershipCalendar($customer, $selectedMembership, $selectedMonth),
        ], 'membershipHistory');
    }

    private function calendarMonth(mixed $value): Carbon
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}$/', $value)) {
            return now()->startOfMonth();
        }

        try {
            return Carbon::createFromFormat('!Y-m', $value)->startOfMonth();
        } catch (\Throwable) {
            return now()->startOfMonth();
        }
    }

    private function membershipCalendar(Person $customer, $membership, Carbon $month): array
    {
        $monthStart = $month->copy()->startOfMonth();
        $monthEnd = $month->copy()->endOfMonth();
        $membershipStart = $membership->start_date?->toDateString();
        $membershipEnd = ($membership->valid_at ?? $membership->end_date)?->toDateString();
        $scheduleByWeekday = [];

        foreach ($membership->membershipPlan?->schedules ?? [] as $schedule) {
            foreach ($schedule->schedule_details ?? [] as $detail) {
                if (!$detail->day_start_time || !$detail->day_end_time) {
                    continue;
                }

                $startTime = substr((string) $detail->day_start_time, 0, 5);
                $endTime = substr((string) $detail->day_end_time, 0, 5);
                $breakStart = $detail->break_start_time ? substr((string) $detail->break_start_time, 0, 5) : null;
                $breakEnd = $detail->break_end_time ? substr((string) $detail->break_end_time, 0, 5) : null;
                $scheduleByWeekday[$detail->week_day][] = [
                    'schedule_name' => $schedule->name,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'break_start_time' => $breakStart,
                    'break_end_time' => $breakEnd,
                    'minutes' => $this->scheduleMinutes($startTime, $endTime, $breakStart, $breakEnd),
                ];
            }
        }

        $attendancesByDate = AttendanceSheet::query()
            ->where('relation_type', Person::class)
            ->where('relation_id', $customer->id)
            ->where('gym_id', $membership->gym_id)
            ->whereBetween('date', [$monthStart, $monthEnd])
            ->whereHas('personMemberships', fn ($query) => $query->where('person_memberships.id', $membership->id))
            ->orderBy('date')
            ->orderBy('id')
            ->get(['id', 'date', 'direction'])
            ->groupBy(fn (AttendanceSheet $attendance) => $attendance->date->format('Y-m-d'))
            ->map(fn ($attendances) => $attendances
                ->map(fn (AttendanceSheet $attendance) => [
                    'id' => $attendance->id,
                    'direction' => $attendance->direction,
                    'time' => $attendance->date->format('H:i'),
                ])
                ->values()
                ->all())
            ->all();
        $freezes = $membership->freezes ?? collect();
        $days = collect(range(0, $monthEnd->day - 1))
            ->map(function (int $offset) use ($monthStart, $membershipStart, $membershipEnd, $scheduleByWeekday, $freezes, $attendancesByDate): array {
                $date = $monthStart->copy()->addDays($offset);
                $dateKey = $date->toDateString();
                $isMembershipActive = (!$membershipStart || $dateKey >= $membershipStart)
                    && (!$membershipEnd || $dateKey <= $membershipEnd);
                $isFrozen = $isMembershipActive && $freezes->contains(function ($freeze) use ($dateKey): bool {
                    $freezeStart = $freeze->start_date?->toDateString();
                    $freezeEnd = $freeze->end_date?->toDateString();

                    return $freezeStart && $freezeEnd && $dateKey >= $freezeStart && $dateKey <= $freezeEnd;
                });
                $slots = $isMembershipActive && !$isFrozen
                    ? ($scheduleByWeekday[$date->format('l')] ?? [])
                    : [];

                return [
                    'date' => $dateKey,
                    'day' => $date->day,
                    'is_membership_active' => $isMembershipActive,
                    'is_frozen' => $isFrozen,
                    'slots' => $slots,
                    'work_minutes' => array_sum(array_column($slots, 'minutes')),
                    'attendances' => $attendancesByDate[$dateKey] ?? [],
                ];
            })
            ->all();

        return [
            'month' => $monthStart->format('Y-m'),
            'starts_on' => $monthStart->dayOfWeekIso - 1,
            'days' => $days,
        ];
    }

    private function scheduleMinutes(string $start, string $end, ?string $breakStart, ?string $breakEnd): int
    {
        $toMinutes = static function (string $time): int {
            [$hours, $minutes] = array_map('intval', explode(':', $time));

            return ($hours * 60) + $minutes;
        };

        $minutes = max($toMinutes($end) - $toMinutes($start), 0);

        if ($breakStart && $breakEnd) {
            $minutes -= max($toMinutes($breakEnd) - $toMinutes($breakStart), 0);
        }

        return max($minutes, 0);
    }

    public function mySalaries(Request $request)
    {
        if (config('permission.teams')) {
            $trainer = app(\App\Services\Access\SalaryAccessService::class)->authorize($request->user(), payeeId: (int) $request->user()->id);
            abort_unless($trainer->hasStoredRoleName('trainer'), 403);
        } else {
            $trainer = $this->trainer($request);
        }

        $salaries = TrainerMonthlySalary::query()
            ->with([
                'personMembership.person',
                'personMembership.membershipPlan.translations',
            ])
            ->where('trainer_id', $trainer->id)
            ->when(config('permission.teams'), fn ($q) => $q->whereHas('personMembership', fn ($q) => $q->where('gym_id', $trainer->gym_id)))
            ->orderByDesc('salary_month')
            ->orderByDesc('id')
            ->paginate(ListPagination::size())
            ->withQueryString();

        return ListPagination::render('Trainer/MySalaries', [
            'salaries' => $salaries,
        ], 'salaries');
    }

    private function trainer(Request $request)
    {
        $user = $request->user();

        app(\App\Services\Access\SectionAccessService::class)->authorize('trainers');
        abort_unless($user?->hasRole('trainer'), 403);

        return $user;
    }

    private function currentMembershipsForTrainer(int $trainerId): \Closure
    {
        return function ($query) use ($trainerId): void {
            $query
                ->where('trainer_id', $trainerId)
                ->when(config('permission.teams'), fn ($q) => $q->where('gym_id', auth()->user()->gym_id))
                ->whereIn('status', ['waiting', 'active', 'frozen', 'trainer_frozen'])
                ->where(function ($query): void {
                    $query
                        ->whereDate('valid_at', '>=', today())
                        ->orWhere(function ($query): void {
                            $query
                                ->whereNull('valid_at')
                                ->where(function ($query): void {
                                    $query
                                        ->whereNull('end_date')
                                        ->orWhereDate('end_date', '>=', today());
                                });
                        });
                });
        };
    }

    private function todayMembershipsForTrainer(int $trainerId, int $gymId): \Closure
    {
        $currentMemberships = $this->currentMembershipsForTrainer($trainerId);
        $today = today()->toDateString();

        return function ($query) use ($currentMemberships, $today, $gymId): void {
            $currentMemberships($query);
            $query
                ->where('gym_id', $gymId)
                ->whereIn('status', ['active', 'waiting'])
                ->where(function ($query) use ($today): void {
                    $query->whereDate('start_date', '<=', $today)
                        ->orWhere(function ($query): void {
                            $query->where('status', 'waiting')->whereNull('start_date');
                        });
                })
                ->whereDoesntHave('freezes', fn ($query) => $query->effectiveOn($today));
        };
    }
}
