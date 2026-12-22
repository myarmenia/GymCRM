<?php

namespace App\Services\Gyms;

use App\Models\Gym;
use App\Models\GymModule;
use App\Support\Access\AccessCatalog;

/** Reads future module entitlements; current access does not enforce them yet. */
class GymModuleService
{
    public function __construct(private AccessCatalog $catalog) {}

    /** @return array<string, bool> Explicit settings; missing rows are false. */
    public function statesForGym(int $gymId): array
    {
        Gym::query()->findOrFail($gymId);

        return $this->states($gymId);
    }

    /** Also checks dependencies, including those added to the catalog later. */
    public function enabledForGym(int $gymId, string $module): bool
    {
        if (! isset($this->gymModules()[$module])) {
            return false;
        }

        $states = $this->statesForGym($gymId);
        foreach ([$module, ...$this->catalog->dependenciesFor($module)] as $required) {
            if (! ($states[$required] ?? false)) {
                return false;
            }
        }

        return true;
    }

    private function gymModules(): array
    {
        return array_filter($this->catalog->modules(), fn (array $module) => $module['assignment_scope'] === 'gym');
    }

    private function states(int $gymId): array
    {
        $saved = GymModule::query()->where('gym_id', $gymId)->pluck('enabled', 'module_key');
        $states = [];
        foreach ($this->gymModules() as $key => $module) {
            $states[$key] = (bool) ($saved[$key] ?? false);
        }

        return $states;
    }
}
