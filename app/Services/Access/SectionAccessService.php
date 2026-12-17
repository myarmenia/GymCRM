<?php

namespace App\Services\Access;

use App\Models\Gym;
use App\Models\ScheduleName;
use App\Models\User;

/** One gym-role capability per reviewed section; ownership/business checks remain mandatory. */
class SectionAccessService
{
    public const PERMISSIONS = [
        'trainers' => 'trainers.access', 'contact_notes' => 'contact_notes.access',
        'schedules' => 'schedules.access', 'trainer_occupancy' => 'trainer_occupancy.access',
        'entry_reports' => 'reports.entry.access', 'discounts' => 'discounts.manage',
        'audit' => 'audit.view',
        'sales_reports' => 'reports.sales.view', 'salary_reports' => 'reports.salaries.view',
        'partner_reports' => 'reports.partners.view', 'partner_invoice_settings' => 'reports.partners.settings.update',
        'synchronization' => 'sync.reconcile',
    ];

    public function capabilities(?User $actor): array
    {
        $owner = $actor !== null && app(GymPermissionContext::class)->isPlatformOwner($actor);
        if ($owner) {
            return [...array_fill_keys(array_keys(self::PERMISSIONS), true), 'contact_notes' => $actor->gym_id !== null];
        }
        $gym = $actor?->gym_id === null ? null : Gym::query()->find($actor->gym_id);
        $decisions = app(AccessService::class)->decisions($actor, array_values(self::PERMISSIONS), $gym);
        $capabilities = array_map(fn ($permission) => $decisions[$permission], self::PERMISSIONS);
        $capabilities['partner_invoice_settings'] = $capabilities['partner_reports'] && $capabilities['partner_invoice_settings'];
        return $capabilities;
    }

    public function allows(string $section, ?User $actor = null, ?int $gymId = null): bool
    {
        $actor ??= auth()->user();
        $permission = self::PERMISSIONS[$section] ?? null;
        if ($permission === null) return false;
        if ($gymId === null) return $this->capabilities($actor)[$section];
        if ($section === 'partner_invoice_settings') {
            $decisions = app(AccessService::class)->decisions($actor, [$permission, 'reports.partners.view'], Gym::query()->find($gymId));
            return $decisions[$permission] && $decisions['reports.partners.view'];
        }
        return app(AccessService::class)->allows($actor, $permission, Gym::query()->find($gymId));
    }

    public function authorize(string $section, ?int $gymId = null): void
    {
        if (config('permission.teams')) abort_unless($this->allows($section, gymId: $gymId), 403);
    }

    /** Report queries must use persisted identity and gym, including direct service calls. */
    public function reportActor(User $actor, string $section): User
    {
        abort_unless(in_array($section, ['sales_reports', 'salary_reports', 'partner_reports', 'partner_invoice_settings'], true), 403);
        if (! config('permission.teams')) return $actor;

        return app(GymPermissionContext::class)->forUser($actor, function (User $current) use ($section): User {
            abort_unless($this->allows($section, $current), 403);

            return $current;
        });
    }

    public function isOwner(User $actor): bool
    {
        return config('permission.teams')
            ? app(GymPermissionContext::class)->isPlatformOwner($actor)
            : $actor->hasRole('owner');
    }

    public function trainerOnly(?User $actor = null): bool
    {
        return config('permission.teams') && ($actor ?? auth()->user())?->hasOnlyRole('trainer') === true;
    }

    public function trainer(int $id): User
    {
        $trainer = User::query()->withTrainerRole()->findOrFail($id);
        $this->authorize('trainers', (int) $trainer->gym_id);
        if ($this->trainerOnly()) abort_unless((int) auth()->id() === $id, 403);
        return $trainer;
    }

    public function schedule(int $id, bool $mutation = false): ScheduleName
    {
        $schedule = ScheduleName::query()->findOrFail($id);
        $this->authorize('schedules');
        $actor = auth()->user();
        if (config('permission.teams') && ! app(GymPermissionContext::class)->isPlatformOwner($actor)) {
            abort_unless($actor->gym_id !== null && $schedule->gymSchedules()->where('gym_id', $actor->gym_id)->exists(), 403);
            if ($this->trainerOnly($actor)) {
                abort_unless(! $mutation && \App\Models\TrainerSchedule::query()
                    ->where('user_id', $actor->id)->where('schedule_name_id', $id)->exists(), 403);
            }
            if ($mutation) abort_if($schedule->gymSchedules()->where('gym_id', '!=', $actor->gym_id)->exists(), 403);
        }
        if ($mutation && $schedule->is_locked) abort(422, $schedule->lock_reason ?? 'This schedule cannot be changed.');
        return $schedule;
    }

    public function canViewTrainerSalary(?int $trainerId = null): bool
    {
        if (! config('permission.teams')) return auth()->user()?->hasAnyRole(['owner', 'super_admin', 'admin', 'sales_manager']) === true;
        $caps = app(SalaryAccessService::class)->capabilities(auth()->user());

        return $caps['view'] || ($caps['own'] && ($trainerId === null || $trainerId === (int) auth()->id()));
    }
}
