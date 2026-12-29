<?php

namespace App\Support\Access;

use InvalidArgumentException;
use LogicException;

final class AccessCatalog
{
    private array $modules;

    private array $permissionModules = [];

    public function __construct(?array $modules = null)
    {
        $this->modules = $modules ?? config('access.modules', []);

        foreach ($this->modules as $key => $module) {
            if (! is_string($key) || ! preg_match('/^[a-z][a-z0-9_]*$/D', $key)
                || ! is_array($module)
                || ! is_string($module['label'] ?? null) || trim($module['label']) === ''
                || ! in_array($module['assignment_scope'] ?? null, ['gym', 'platform'], true)
                || ! is_array($module['requires'] ?? null) || ! array_is_list($module['requires'])
                || ! is_array($module['permissions'] ?? null) || ! array_is_list($module['permissions'])
                || $module['permissions'] === []) {
                throw new LogicException('Invalid access module definition.');
            }

            if (isset($module['editor_permissions']) && (! is_array($module['editor_permissions'])
                || ! array_is_list($module['editor_permissions']) || $module['editor_permissions'] === []
                || array_diff($module['editor_permissions'], $module['permissions']) !== []
                || count($module['editor_permissions']) !== count(array_unique($module['editor_permissions'])))) {
                throw new LogicException('Invalid editor permission selection for module '.$key.'.');
            }

            foreach ($module['permissions'] as $permission) {
                if (! is_string($permission) || ! preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/D', $permission)) {
                    throw new LogicException('Invalid permission name in module '.$key.'.');
                }

                if (isset($this->permissionModules[$permission])) {
                    throw new LogicException('Duplicate permission '.$permission.'.');
                }

                if ($module['assignment_scope'] === 'gym' && str_starts_with($permission, 'platform.')) {
                    throw new LogicException('Platform permissions cannot belong to a gym module.');
                }

                $this->permissionModules[$permission] = $key;
            }
        }

        foreach ($this->modules as $key => $module) {
            foreach ($module['requires'] as $required) {
                if (! is_string($required) || ! isset($this->modules[$required])) {
                    throw new LogicException('Unknown dependency in module '.$key.'.');
                }

                if ($module['assignment_scope'] === 'gym' && $this->modules[$required]['assignment_scope'] === 'platform') {
                    throw new LogicException('A gym module cannot require platform administration.');
                }
            }
        }

        foreach (array_keys($this->modules) as $key) {
            $this->resolveDependencies($key, []);
        }
    }

    public function modules(): array
    {
        return $this->modules;
    }

    public function module(string $key): array
    {
        if (! isset($this->modules[$key])) {
            throw new InvalidArgumentException('Unknown access module '.$key.'.');
        }

        return $this->modules[$key];
    }

    public function permissions(?string $module = null): array
    {
        return $module === null ? array_keys($this->permissionModules) : $this->module($module)['permissions'];
    }

    public function editorPermissions(string $module): array
    {
        $definition = $this->module($module);
        return $definition['editor_permissions'] ?? $definition['permissions'];
    }

    public function moduleForPermission(string $permission): ?string
    {
        return $this->permissionModules[$permission] ?? null;
    }

    public function dependenciesFor(string $module): array
    {
        $this->module($module);

        return $this->resolveDependencies($module, []);
    }

    private function resolveDependencies(string $module, array $path): array
    {
        if (in_array($module, $path, true)) {
            throw new LogicException('Cyclic access module dependency: '.implode(' -> ', [...$path, $module]).'.');
        }

        $dependencies = [];
        foreach ($this->modules[$module]['requires'] as $required) {
            $dependencies = [...$dependencies, ...$this->resolveDependencies($required, [...$path, $module]), $required];
        }

        return array_values(array_unique($dependencies));
    }
}
