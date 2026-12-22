<?php

namespace App\Support\Access;

use InvalidArgumentException;
use LogicException;
use ReflectionException;
use ReflectionMethod;

/** Read-only transition candidates. Nothing in this class grants runtime access. */
class LegacyPermissionPlan
{
    private array $definitions;
    private array $rules = [];

    public function __construct(private readonly AccessCatalog $catalog, ?array $definitions = null)
    {
        $this->definitions = $definitions ?? config('access_migration', []);
        $roles = $this->definitions['roles'] ?? null;
        if (! is_array($roles) || ! array_is_list($roles) || $roles === []
            || count($roles) !== count(array_unique($roles)) || ! in_array('owner', $roles, true)) {
            throw new LogicException('Permission plan roles are missing/invalid; reload the application configuration.');
        }
        foreach ($roles as $role) {
            if (! is_string($role) || ! preg_match('/^[a-z][a-z0-9_]*$/D', $role)) {
                throw new LogicException('Invalid role in permission plan.');
            }
        }
        if (! is_array($this->definitions['groups'] ?? null) || ! is_array($this->definitions['needs_review'] ?? null)) {
            throw new LogicException('Invalid permission plan definitions.');
        }
        foreach ($this->definitions['groups'] as $group) {
            foreach (['permissions', 'roles', 'evidence', 'constraints'] as $field) {
                if (! is_array($group[$field] ?? null) || ! array_is_list($group[$field]) || $group[$field] === []) {
                    throw new LogicException('Incomplete permission migration rule.');
                }
            }
            if (array_diff($group['roles'], $roles) !== [] || count($group['roles']) !== count(array_unique($group['roles']))) {
                throw new LogicException('Unknown or duplicate legacy role in permission rule.');
            }
            foreach ($group['evidence'] as $evidence) {
                if (! is_string($evidence['class'] ?? null) || ! is_string($evidence['method'] ?? null)
                    || $evidence['class'] === '' || $evidence['method'] === '') {
                    throw new LogicException('Invalid permission rule evidence.');
                }
            }
            foreach ($group['constraints'] as $constraint) {
                if (! is_string($constraint) || trim($constraint) === '') {
                    throw new LogicException('Invalid permission rule constraint.');
                }
            }
            foreach ($group['permissions'] as $permission) {
                $module = is_string($permission) ? $this->catalog->moduleForPermission($permission) : null;
                if ($module === null || $this->catalog->module($module)['assignment_scope'] !== 'gym'
                    || isset($this->rules[$permission])) {
                    throw new LogicException('Unknown, platform or duplicate permission in migration rule.');
                }
                $this->rules[$permission] = $group;
            }
        }
        foreach ($this->definitions['needs_review'] as $permission => $reason) {
            if ($this->catalog->moduleForPermission($permission) === null || isset($this->rules[$permission])
                || ! is_string($reason) || trim($reason) === '') {
                throw new LogicException('Invalid pending permission rule.');
            }
        }
    }

    public function report(?string $module = null): array
    {
        if ($module !== null && ! isset($this->catalog->modules()[$module])) {
            throw new InvalidArgumentException('Unknown module: '.$module);
        }
        $rows = [];
        $counts = ['legacy_rule_recorded' => 0, 'needs_review' => 0, 'platform_reserved' => 0];
        $gymRoles = array_fill_keys(array_values(array_diff($this->definitions['roles'], ['owner'])), []);
        foreach ($this->catalog->permissions($module) as $permission) {
            $moduleKey = $this->catalog->moduleForPermission($permission);
            $platform = $this->catalog->module($moduleKey)['assignment_scope'] === 'platform';
            $rule = $this->rules[$permission] ?? null;
            $available = $rule !== null && $this->evidenceAvailable($rule['evidence']);
            $state = $platform ? 'platform_reserved' : ($available ? 'legacy_rule_recorded' : 'needs_review');
            $counts[$state]++;
            $roles = $platform ? ['owner'] : ($available ? $rule['roles'] : []);
            $candidates = $platform ? [] : array_values(array_diff($roles, ['owner']));
            foreach ($candidates as $role) {
                $gymRoles[$role][] = $permission;
            }
            $rows[] = [
                'permission' => $permission, 'module' => $moduleKey, 'state' => $state,
                'legacy_roles' => $roles, 'candidate_gym_roles' => $candidates,
                'constraints' => $rule['constraints'] ?? [], 'evidence' => $rule['evidence'] ?? [],
                'reason' => $platform ? 'Platform owner is handled separately; never clone these grants into gym roles.'
                    : ($available ? null : ($rule !== null ? 'Legacy guard evidence is unavailable in this application.'
                        : ($this->definitions['needs_review'][$permission] ?? 'No legacy rule recorded yet.'))),
            ];
        }

        return [
            'mode' => 'read_only', 'applies_changes' => false, 'guard_name' => 'web', 'module' => $module,
            'catalog_permissions_total' => count($this->catalog->permissions()), 'summary' => $counts,
            'permissions' => $rows, 'candidate_permissions_by_gym_role' => $gymRoles,
        ];
    }

    private function evidenceAvailable(array $evidence): bool
    {
        foreach ($evidence as $reference) {
            try {
                new ReflectionMethod($reference['class'], $reference['method']);
            } catch (ReflectionException) {
                return false;
            }
        }

        return true;
    }
}
