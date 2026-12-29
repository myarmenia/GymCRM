<?php

namespace App\Console\Commands;

use App\Services\Access\GymRoleAssignmentConversionService;
use Illuminate\Console\Command;
use Throwable;

class AccessAssignmentConversionPlan extends Command
{
    protected $signature = 'access:assignment-conversion-plan {gym_uuid : Shared gym UUID} {--rollback : Review the local receipt rollback}';

    protected $description = 'Review an offline employee conversion or rollback without changing data';

    public function handle(GymRoleAssignmentConversionService $conversions): int
    {
        try {
            $plan = $conversions->plan($this->argument('gym_uuid'), (bool) $this->option('rollback'));
            $this->line(json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
