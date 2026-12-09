<?php

namespace App\Console\Commands;

use App\Support\Access\LegacyPermissionPlan;
use Illuminate\Console\Command;
use InvalidArgumentException;

class AccessPermissionsPlan extends Command
{
    protected $signature = 'access:permissions-plan {--module= : Limit to one catalog module} {--json : Print JSON instead of a table}';

    protected $description = 'Show legacy permission candidates and unresolved rules; changes no grants';

    public function handle(LegacyPermissionPlan $plan): int
    {
        try {
            $report = $plan->report($this->option('module') ?: null);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $this->line('Read-only draft. No permissions, roles or module settings are changed.');
        $this->table(['Permission', 'State', 'Candidate gym roles', 'Review note'], array_map(fn ($row) => [
            $row['permission'], $row['state'], implode(', ', $row['candidate_gym_roles']) ?: '-', $row['reason'] ?? '-',
        ], $report['permissions']));
        $this->line('Recorded legacy rules: '.$report['summary']['legacy_rule_recorded']
            .'; needs review: '.$report['summary']['needs_review'].'; platform reserved: '.$report['summary']['platform_reserved']);
        $this->line('Recorded role guards alone do not authorize a cutover. Preserve each operation\'s scope and business checks.');

        return self::SUCCESS;
    }
}
