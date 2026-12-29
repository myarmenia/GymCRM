<?php

namespace App\Support\Access;

use LogicException;

/** Validates a complete module template, not partial legacy-plan candidates. */
class GymRoleTemplate
{
    public const ROLES = ['super_admin', 'admin', 'sales_manager', 'manager', 'founder', 'accountant', 'trainer', 'cleaner'];

    public function __construct(private readonly AccessCatalog $catalog, private readonly ?array $definitions = null) {}

    public function snapshot(): array
    {
        $data = $this->definitions ?? config('access_role_template', []);
        if (! is_string($data['key'] ?? null) || ! preg_match('/^[a-z][a-z0-9_]{0,99}$/D', $data['key'])
            || ! is_int($data['version'] ?? null) || $data['version'] < 1
            || ($data['guard_name'] ?? null) !== 'web') {
            throw new LogicException('Invalid gym-role template identity.');
        }
        $modules = $data['modules'] ?? null;
        $scope = $data['permission_scope'] ?? null;
        $roles = $data['roles'] ?? null;
        if (! $this->uniqueStrings($modules) || $modules === [] || ! $this->uniqueStrings($scope) || $scope === []
            || ! is_array($roles) || count($roles) !== count(self::ROLES)
            || array_diff(self::ROLES, array_keys($roles)) !== []) {
            throw new LogicException('Invalid gym-role template structure.');
        }
        $expected = [];
        foreach ($modules as $module) {
            if (! isset($this->catalog->modules()[$module]) || $this->catalog->module($module)['assignment_scope'] !== 'gym') {
                throw new LogicException('Template modules must belong to gyms.');
            }
            $expected = [...$expected, ...$this->catalog->permissions($module)];
        }
        if (array_diff($expected, $scope) !== [] || array_diff($scope, $expected) !== []) {
            throw new LogicException('Template must explicitly review every permission of its modules.');
        }
        foreach ($roles as $role => $definition) {
            if (! is_array($definition) || ($definition['g_name'] ?? null) !== ($role === 'super_admin' ? 'owner' : 'super_admin')
                || ! $this->uniqueStrings($definition['permissions'] ?? null)
                || array_diff($definition['permissions'], $scope) !== []) {
                throw new LogicException('Invalid or out-of-scope role grants in template.');
            }
            sort($data['roles'][$role]['permissions'], SORT_STRING);
        }
        sort($data['permission_scope'], SORT_STRING);
        sort($data['modules'], SORT_STRING);

        return array_intersect_key($data, array_flip(['key', 'version', 'guard_name', 'modules', 'permission_scope', 'roles']));
    }

    private function uniqueStrings(mixed $values): bool
    {
        return is_array($values) && array_is_list($values)
            && count(array_filter($values, fn ($value) => is_string($value) && $value !== '')) === count($values)
            && count(array_unique($values)) === count($values);
    }
}
