<?php

namespace App\Services\Trainer;

use App\Interfaces\GymSchedule\GymScheduleInterface;
use App\Interfaces\Trainer\TrainerInterface;
use App\Interfaces\TrainerSchedule\TrainerScheduleInterface;
use App\Interfaces\TrainerSessionDuration\TrainerSessionDurationInterface;
use App\Interfaces\TrainerSessionDurationSlot\TrainerSessionDurationSlotInterface;
use App\Models\PersonMembership;
use App\Models\SalaryPayableAssignment;
use App\Models\TrainerMonthlySalary;
use App\Models\TrainerSchedule;
use App\Models\TrainerSessionDuration;
use App\Models\User;
use App\Services\EntryCodes\EntryCodeService;
use App\Services\SalaryPayouts\SalaryPayoutService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TrainerService
{
    public function __construct(
        protected TrainerInterface $trainerRepository,
        protected TrainerScheduleInterface $trainerScheduleRepository,
        protected EntryCodeService $entryCodeService,
        protected GymScheduleInterface $gymScheduleRepository,
        protected TrainerSessionDurationInterface $trainerSessionDurationRepository,
        protected TrainerSessionDurationSlotInterface $trainerSessionDurationSlotRepository,
        protected SalaryPayoutService $salaryPayoutService,
    ) {}

    public function getAllPaginated(array $filters = [], int $perPage = 1000)
    {
        app(\App\Services\Access\SectionAccessService::class)->authorize('trainers');

        return $this->trainerRepository
            ->paginateForUser(auth()->user(), $perPage, $filters);
    }

    public function getById($id)
    {
        if (config('permission.teams')) app(\App\Services\Access\SectionAccessService::class)->trainer((int) $id);

        return $this->trainerRepository->findOrFail($id, ['roles']);
    }

    public function profileData(int $id): array
    {
        if (config('permission.teams')) app(\App\Services\Access\SectionAccessService::class)->trainer((int) $id);

        $user = Auth::user();
        $gymId = User::query()->whereKey($id)->value('gym_id');

        $trainer = User::query()
            ->with([
                'roles',
                'gym',
                'trainedPersonMemberships' => function ($query) use ($gymId) {
                    $query->when(config('permission.teams'), fn ($q) => $q->where('gym_id', $gymId))->latest('id');
                },
                'trainedPersonMemberships.person',
                'trainedPersonMemberships.membershipPlan.translations',
                'trainerCommissions' => function ($query) use ($gymId) {
                    $query->when(config('permission.teams'), fn ($q) => $q->whereHas('personMembership', fn ($q) => $q->where('gym_id', $gymId)))->latest('id');
                },
                'trainerCommissions.personMembership.person',
                'trainerCommissions.personMembership.membershipPlan.translations',
                'trainerMonthlySalaries' => function ($query) use ($gymId) {
                    $query->when(config('permission.teams'), fn ($q) => $q->whereHas('personMembership', fn ($q) => $q->where('gym_id', $gymId)))->latest('salary_month')->latest('id');
                },
                'trainerMonthlySalaries.personMembership.person',
                'trainerMonthlySalaries.personMembership.membershipPlan.translations',
                'trainerMonthlySalaries.trainerCommission',
            ])
            ->withTrainerRole()
            ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                $query->where('gym_id', $user->gym_id);
            })
            ->findOrFail($id);

        if (config('permission.teams') && ! app(\App\Services\Access\SectionAccessService::class)->canViewTrainerSalary($id)) {
            $trainer->unsetRelation('trainerCommissions')->unsetRelation('trainerMonthlySalaries');
        }

        return [
            'trainer' => $trainer,
        ];
    }

    public function salaryPageData(int $id): array
    {
        if (config('permission.teams')) app(\App\Services\Access\SalaryAccessService::class)->trainer($id);
        $user = Auth::user();
        $gymId = User::query()->whereKey($id)->value('gym_id');

        $trainer = User::query()
            ->with([
                'roles',
                'gym',
                'trainerCommissions' => function ($query) use ($gymId) {
                    $query->when(config('permission.teams'), fn ($q) => $q->whereHas('personMembership', fn ($q) => $q->where('gym_id', $gymId)))->latest('id');
                },
                'trainerCommissions.personMembership.person',
                'trainerCommissions.personMembership.membershipPlan.translations',
                'trainerCommissions.monthlySalaries' => function ($query) use ($gymId, $id) {
                    $query->when(config('permission.teams'), fn ($q) => $q->where('trainer_id', $id)->whereHas('personMembership', fn ($q) => $q->where('gym_id', $gymId)))->latest('salary_month')->latest('id');
                },
                'trainerCommissions.monthlySalaries.personMembership.person',
                'trainerCommissions.monthlySalaries.personMembership.trainer',
                'trainerCommissions.monthlySalaries.personMembership.membershipPlan.translations',
            ])
            ->withTrainerRole()
            ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                $query->where('gym_id', $user->gym_id);
            })
            ->findOrFail($id);

        return [
            'trainer' => $trainer,
        ];
    }

    public function updateMonthlySalaryStatuses(int $trainerId, array $salaryIds, string $action): void
    {
        $salaryIds = array_values(array_unique(array_map('intval', $salaryIds)));

        DB::transaction(function () use ($trainerId, $salaryIds, $action) {
            $this->ensureTrainerIsVisible($trainerId, 'void');

            $salaries = TrainerMonthlySalary::query()
                ->whereIn('id', $salaryIds)
                ->lockForUpdate()
                ->get();

            if ($salaries->count() !== count($salaryIds)) {
                throw ValidationException::withMessages([
                    'salary_ids' => __('backend_messages.one_selected_salaries_not_found'),
                ]);
            }

            if (config('permission.teams')) {
                foreach ($salaries as $salary) {
                    $gymId = $salary->personMembership?->gym_id;
                    abort_unless($gymId !== null, 403);
                    app(\App\Services\Access\SalaryAccessService::class)->authorize(auth()->user(), 'void', (int) $gymId);
                }
            }

            $wrongTrainerExists = $salaries->contains(fn ($salary) => (int) $salary->trainer_id !== (int) $trainerId);

            if ($wrongTrainerExists) {
                throw ValidationException::withMessages([
                    'salary_ids' => __('backend_messages.selected_salary_does_not_belong_this_trainer'),
                ]);
            }

            $allowedStatuses = ['pending', 'transfer'];
            $invalidStatusExists = $salaries->contains(fn ($salary) => ! in_array($salary->status, $allowedStatuses, true));

            if ($invalidStatusExists) {
                throw ValidationException::withMessages([
                    'salary_ids' => $action === 'pay'
                        ? __('backend_messages.only_pending_or_transferred_salaries_can_be_paid')
                        : __('backend_messages.only_pending_or_transferred_salaries_can_be_cancelled'),
                ]);
            }

            TrainerMonthlySalary::query()
                ->whereIn('id', $salaryIds)
                ->update([
                    'status' => 'cancel',
                    'version' => DB::raw('version + 1'),
                ]);
        });
    }

    public function transferMonthlySalary(int $trainerId, int $salaryId): void
    {
        DB::transaction(function () use ($trainerId, $salaryId) {
            $this->ensureTrainerIsVisible($trainerId, 'transfer');

            $salary = TrainerMonthlySalary::query()
                ->with('personMembership')
                ->whereKey($salaryId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $salary->trainer_id !== (int) $trainerId) {
                throw ValidationException::withMessages([
                    'salary_id' => __('backend_messages.selected_salary_does_not_belong_this_trainer'),
                ]);
            }

            if (
                ! in_array($salary->status, ['pending', 'transfer'], true)
            ) {
                throw ValidationException::withMessages([
                    'salary_id' => __('backend_messages.only_unpaid_salary_can_be_transferred_another_trainer'),
                ]);
            }

            $personMembership = $salary->personMembership;

            if (! $personMembership || ! $personMembership->trainer_id) {
                throw ValidationException::withMessages([
                    'salary_id' => __('backend_messages.current_membership_trainer_not_found'),
                ]);
            }

            $newTrainerId = (int) $personMembership->trainer_id;

            if ($newTrainerId === (int) $salary->trainer_id) {
                throw ValidationException::withMessages([
                    'salary_id' => __('backend_messages.transfer_unavailable_because_trainer_has_not_changed'),
                ]);
            }

            $assignments = SalaryPayableAssignment::query()
                ->where('trainer_monthly_salary_id', $salary->id)
                ->where('payee_id', $trainerId)
                ->where('available_amount', '>', 0)
                ->lockForUpdate()
                ->get();

            if ($assignments->isEmpty()) {
                throw ValidationException::withMessages([
                    'salary_id' => __('backend_messages.there_no_unpaid_balance_transfer'),
                ]);
            }

            foreach ($assignments as $assignment) {
                $this->salaryPayoutService->transfer(
                    Auth::user(),
                    $assignment,
                    [
                        'amount' => (float) $assignment->available_amount,
                        'reason' => __('backend_messages.transferred_from_trainer_salaries_page'),
                    ],
                );
            }
        });
    }

    public function saveTrainerScheduleData(int $trainerId, array $data): void
    {
        if (config('permission.teams')) app(\App\Services\Access\SectionAccessService::class)->trainer((int) $trainerId);

        DB::transaction(function () use ($trainerId, $data) {
            $scheduleIds = collect($data['schedule_names'])
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            $lockedScheduleIds = $this->lockedScheduleIdsForTrainer($trainerId);
            $existingScheduleIds = TrainerSchedule::query()
                ->where('user_id', $trainerId)
                ->lockForUpdate()
                ->pluck('schedule_name_id')
                ->map(fn ($id) => (int) $id);

            $removedLockedScheduleIds = $existingScheduleIds
                ->diff($scheduleIds)
                ->intersect($lockedScheduleIds);

            if ($removedLockedScheduleIds->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'schedule_names' => __('backend_messages.this_timetable_linked_sold_or_active_membership_and_cannot_be_removed'),
                ]);
            }

            $this->trainerScheduleRepository->deleteMissingSchedules(
                $trainerId,
                $scheduleIds
            );

            foreach ($scheduleIds as $scheduleId) {
                $this->trainerScheduleRepository->firstOrCreate(
                    $trainerId,
                    $scheduleId
                );
            }

            $keptDurationIds = [];

            foreach ($data['session_durations'] ?? [] as $durationData) {
                $scheduleNameId = (int) ($durationData['schedule_name_id'] ?? 0);

                if (! $scheduleNameId) {
                    continue;
                }

                $trainerSchedule = $this->trainerScheduleRepository
                    ->findByTrainerAndScheduleName(
                        $trainerId,
                        $scheduleNameId
                    );

                if (! empty($durationData['id'])) {
                    $duration = TrainerSessionDuration::query()
                        ->with('trainerSchedule:id,schedule_name_id')
                        ->whereKey((int) $durationData['id'])
                        ->whereHas('trainerSchedule', function ($query) use ($trainerId) {
                            $query->where('user_id', $trainerId);
                        })
                        ->firstOrFail();

                    $keptDurationIds[] = $duration->id;

                    $existingScheduleNameId = (int) $duration->trainerSchedule->schedule_name_id;

                    if ($lockedScheduleIds->contains($existingScheduleNameId)) {
                        continue;
                    }
                }

                $duration = $this->trainerSessionDurationRepository->updateOrCreate(
                    [
                        'id' => $durationData['id'] ?? null,
                    ],
                    [
                        'trainer_schedule_id' => $trainerSchedule->id,
                        'title' => $durationData['title'],
                        'minutes' => $durationData['minutes'],
                        'type' => $durationData['type'],
                        'price' => $durationData['price'] ?? null,
                    ]
                );

                $keptDurationIds[] = $duration->id;
                $existingSlotIds = [];

                foreach ($durationData['slots'] ?? [] as $slotData) {
                    $slot = $this->trainerSessionDurationSlotRepository->updateOrCreate(
                        [
                            'id' => $slotData['id'] ?? null,
                        ],
                        [
                            'session_duration_id' => $duration->id,
                            'week_day' => $slotData['week_day'],
                            'start_time' => $slotData['start_time'],
                            'end_time' => $slotData['end_time'],
                        ]
                    );

                    $existingSlotIds[] = $slot->id;
                }

                $this->trainerSessionDurationSlotRepository->deleteMissingByDuration(
                    $duration->id,
                    $existingSlotIds
                );
            }

            $this->deleteMissingUnlockedDurations(
                $trainerId,
                $keptDurationIds,
                $lockedScheduleIds
            );

            TrainerSchedule::query()
                ->where('user_id', $trainerId)
                ->whereIn(
                    'schedule_name_id',
                    $scheduleIds->intersect($existingScheduleIds)->all(),
                )
                ->get()
                ->each(function (TrainerSchedule $trainerSchedule): void {
                    $trainerSchedule->version = (int) $trainerSchedule->version + 1;
                    $trainerSchedule->save();
                });
        });
    }

    protected function dataToArray($data)
    {
        $authUser = Auth::user();

        if ($authUser->hasRole('owner')) {
            if (empty($data->gym_id)) {
                throw new \Exception('Gym is required');
            }
        } else {
            $data->gym_id = $authUser->gym_id;
        }

        return $data->toArray();
    }

    public function getTrainerSessionDuration($trainerId)
    {
        if (config('permission.teams')) app(\App\Services\Access\SectionAccessService::class)->trainer((int) $trainerId);

        $trainerSchedules = $this->trainerScheduleRepository->getTrainerSessionDuration($trainerId);
        $lockedScheduleIds = $this->lockedScheduleIdsForTrainer((int) $trainerId);

        return $trainerSchedules->map(function ($trainerSchedule) use ($lockedScheduleIds) {
            $isLocked = $lockedScheduleIds->contains((int) $trainerSchedule->schedule_name_id);

            $trainerSchedule->setAttribute('is_locked', $isLocked);
            $trainerSchedule->setAttribute(
                'lock_reason',
                $isLocked
                    ? __('backend_messages.this_schedule_linked_sold_or_active_membership')
                    : null
            );

            $trainerSchedule->sessionDurations->each(function ($duration) use ($isLocked) {
                $duration->setAttribute('is_locked', $isLocked);
                $duration->setAttribute(
                    'lock_reason',
                    $isLocked
                        ? __('backend_messages.this_training_type_linked_sold_or_active_membership')
                        : null
                );
            });

            return $trainerSchedule;
        });
    }

    protected function ensureTrainerIsVisible(int $trainerId, string $action = 'read'): void
    {
        if (config('permission.teams')) {
            app(\App\Services\Access\SalaryAccessService::class)->trainer($trainerId, $action);
            return;
        }
        $user = Auth::user();

        User::query()
            ->whereKey($trainerId)
            ->withTrainerRole()
            ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                $query->where('gym_id', $user->gym_id);
            })
            ->firstOrFail();
    }

    protected function lockedScheduleIdsForTrainer(int $trainerId)
    {
        return PersonMembership::query()
            ->where('trainer_id', $trainerId)
            ->whereIn('status', ['waiting', 'active', 'frozen', 'trainer_frozen'])
            ->whereHas('membershipPlan.schedules')
            ->with('membershipPlan.schedules:id')
            ->get()
            ->flatMap(function (PersonMembership $personMembership) {
                return $personMembership->membershipPlan?->schedules?->pluck('id') ?? collect();
            })
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    protected function deleteMissingUnlockedDurations(
        int $trainerId,
        array $keptDurationIds,
        $lockedScheduleIds
    ): void {
        TrainerSessionDuration::query()
            ->whereHas('trainerSchedule', function ($query) use ($trainerId, $lockedScheduleIds) {
                $query->where('user_id', $trainerId)
                    ->when($lockedScheduleIds->isNotEmpty(), function ($q) use ($lockedScheduleIds) {
                        $q->whereNotIn('schedule_name_id', $lockedScheduleIds);
                    });
            })
            ->when(! empty($keptDurationIds), function ($query) use ($keptDurationIds) {
                $query->whereNotIn('id', $keptDurationIds);
            })
            ->delete();
    }
}
