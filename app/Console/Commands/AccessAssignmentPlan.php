<?php

namespace App\Console\Commands;

use App\Services\Access\GymAssignmentPlanService;
use Illuminate\Console\Command;
use Throwable;

class AccessAssignmentPlan extends Command
{
    protected $signature = 'access:assignment-plan {gym_uuid : Shared UUID of an existing gym}';

    protected $description = 'Review employee role mapping and blockers without changing assignments';

    public function handle(GymAssignmentPlanService $plans): int
    {
        try {
            $plan = $plans->plan($this->argument('gym_uuid'));
            $this->line(json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return $plan['mapping_ready'] ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
