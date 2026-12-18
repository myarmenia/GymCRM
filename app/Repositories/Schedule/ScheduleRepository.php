<?php

namespace App\Repositories\Schedule;

use App\Interfaces\Schedule\ScheduleInterface;
use App\Models\GymSchedule;
use App\Repositories\BaseRepository;

class ScheduleRepository extends BaseRepository implements ScheduleInterface
{

    public function __construct(GymSchedule $model)
    {
        parent::__construct($model);
    }

    public function index($gymId, ?int $perPage = null)
    {
        $query = $this->query()->with([
            'gym',
            'schedule_name.schedule_details',
        ])->when(app(\App\Services\Access\SectionAccessService::class)->trainerOnly(), fn ($q) => $q->whereIn('schedule_name_id',
            \App\Models\TrainerSchedule::query()->where('user_id', auth()->id())->select('schedule_name_id')))
            ->where('gym_id', $gymId)
            ->whereHas('schedule_name')
            ->orderBy('id');

        return $perPage === null ? $query->get() : $query->paginate($perPage);
    }

    public function store($request)
    {
        $schedule = new $this->model();
        $schedule->gym_id = $request->gym_id;
        $schedule->day_of_week = $request->day_of_week;
        $schedule->start_time = $request->start_time;
        $schedule->end_time = $request->end_time;
        $schedule->save();

        return $schedule;
    }

    public function getAvailableFor($user)
    {
        // Assuming you have a relationship set up between User and GymSchedule
        return $this->model->whereHas('gym', function ($query) use ($user) {
            $query->where('id', $user->gym_id);
        })->get();
    }
}
