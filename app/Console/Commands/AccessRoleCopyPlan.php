<?php

namespace App\Console\Commands;

use App\Services\Access\GymRoleCopyService;
use Illuminate\Console\Command;
use Throwable;

class AccessRoleCopyPlan extends Command
{
    protected $signature = 'access:role-copy-plan {gym_uuid : Shared UUID of an existing gym}';

    protected $description = 'Preview role copies from a saved gym draft without changing roles or assignments';

    public function handle(GymRoleCopyService $copies): int
    {
        try {
            $this->line(json_encode($copies->plan($this->argument('gym_uuid')), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
