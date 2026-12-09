<?php

namespace App\Console\Commands;

use App\Services\Access\RoleMigrationReadinessService;
use Illuminate\Console\Command;
use Throwable;

class AccessRolesReport extends Command
{
    protected $signature = 'access:roles-report';

    protected $description = 'Read-only inventory for gym-specific role migration; changes no assignments';

    public function handle(RoleMigrationReadinessService $service): int
    {
        try {
            $this->line(json_encode($service->report(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
