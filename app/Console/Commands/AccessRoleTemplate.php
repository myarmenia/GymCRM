<?php

namespace App\Console\Commands;

use App\Support\Access\GymRoleTemplate;
use Illuminate\Console\Command;

class AccessRoleTemplate extends Command
{
    protected $signature = 'access:role-template {--json : Print the complete template snapshot}';

    protected $description = 'Preview the shared initial role template without initializing gyms or changing access';

    public function handle(GymRoleTemplate $template): int
    {
        $snapshot = $template->snapshot();
        if ($this->option('json')) {
            $this->line(json_encode(['mode' => 'read_only', 'runtime_access_changed' => false,
                'template' => $snapshot], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->line('Read-only starting template: '.$snapshot['key'].' v'.$snapshot['version']);
            $this->line('Reviewed modules: '.implode(', ', $snapshot['modules']));
            $this->table(['Role', 'Initial permissions'], collect($snapshot['roles'])
                ->map(fn ($role, $name) => [$name, implode(', ', $role['permissions']) ?: '-'])->values()->all());
            $this->line('No gym drafts, live grants, assignments or synchronization jobs are created.');
        }

        return self::SUCCESS;
    }
}
