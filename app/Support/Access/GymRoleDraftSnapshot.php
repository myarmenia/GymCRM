<?php

namespace App\Support\Access;

use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use LogicException;

/** Canonical portable configuration and bounded ancestry, without local IDs. */
class GymRoleDraftSnapshot
{
    public const HISTORY_LIMIT = 128;

    public function __construct(private readonly AccessCatalog $catalog) {}

    public function decode(object $row): array
    {
        if (! is_string($row->uuid ?? null) || ! Str::isUuid($row->uuid)
            || ! preg_match('/^[1-9][0-9]*$/D', (string) ($row->version ?? ''))
            || (int) $row->version < 1) {
            throw new InvalidArgumentException('Invalid draft identity/version.');
        }
        try {
            $modules = $this->json($row->modules);
            $scope = $this->json($row->permission_scope);
            $catalog = $this->storedCatalog($modules, $scope);
            $configuration = (new GymRoleTemplate($catalog, [
                'key' => $row->template_key, 'version' => (int) $row->template_version,
                'guard_name' => $row->guard_name, 'modules' => $modules,
                'permission_scope' => $scope, 'roles' => $this->json($row->roles),
            ]))->snapshot();
        } catch (LogicException|JsonException $error) {
            throw new InvalidArgumentException('Invalid draft configuration.', previous: $error);
        }
        $snapshot = ['uuid' => $row->uuid, 'version' => (int) $row->version,
            'template_key' => $configuration['key'], 'template_version' => $configuration['version'],
            'guard_name' => $configuration['guard_name'], 'modules' => $configuration['modules'],
            'permission_scope' => $configuration['permission_scope'], 'roles' => $configuration['roles']];
        $fingerprint = $this->fingerprint($snapshot);
        try {
            $history = ($row->revision_history ?? null) === null
                ? [$snapshot['version'] => $fingerprint] : $this->json($row->revision_history);
        } catch (JsonException $error) {
            throw new InvalidArgumentException('Invalid draft history JSON.', previous: $error);
        }
        if (! is_array($history) || $history === [] || count($history) > self::HISTORY_LIMIT) {
            throw new InvalidArgumentException('Invalid draft revision history.');
        }
        foreach ($history as $version => $hash) {
            if (! preg_match('/^[1-9][0-9]*$/D', (string) $version) || (int) $version > $snapshot['version']
                || ! is_string($hash) || ! preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                throw new InvalidArgumentException('Invalid draft revision history entry.');
            }
        }
        if (($history[$snapshot['version']] ?? null) !== $fingerprint) {
            throw new InvalidArgumentException('Draft history does not match the saved configuration.');
        }
        ksort($history, SORT_NUMERIC);

        return [...$snapshot, 'revision_history' => $history,
            'created_at' => $row->created_at ?? null, 'updated_at' => $row->updated_at ?? null];
    }

    public function nextHistory(array $before, object $changed): array
    {
        $after = $this->decode((object) [...(array) $changed, 'revision_history' => null]);
        $history = $before['revision_history'];
        $history[$after['version']] = $this->fingerprint($after);
        ksort($history, SORT_NUMERIC);

        return array_slice($history, -self::HISTORY_LIMIT, preserve_keys: true);
    }

    public function fingerprint(array $snapshot): string
    {
        $configuration = array_intersect_key($snapshot, array_flip(['uuid', 'version', 'template_key',
            'template_version', 'guard_name', 'modules', 'permission_scope', 'roles']));

        return hash('sha256', json_encode($this->canonical($configuration), JSON_THROW_ON_ERROR));
    }

    /** Only these fields may cross databases; gym IDs are mapped separately. */
    public function payload(array $snapshot): array
    {
        $payload = array_intersect_key($snapshot, array_flip(['uuid', 'version', 'template_key', 'template_version',
            'guard_name', 'modules', 'permission_scope', 'roles', 'revision_history', 'created_at', 'updated_at']));
        foreach (['modules', 'permission_scope', 'roles', 'revision_history'] as $field) {
            $payload[$field] = json_encode($payload[$field], JSON_THROW_ON_ERROR);
        }

        return $payload;
    }

    /** Recognize complete historical modules without rewriting saved history. */
    private function storedCatalog(mixed $modules, mixed $scope): AccessCatalog
    {
        if (! is_array($modules) || ! is_array($scope)) return $this->catalog;
        $definitions = $this->catalog->modules();
        // Inventory has two complete historical generations; neither includes sales viewing.
        if (in_array('inventory', $modules, true) && isset($definitions['inventory'])) {
            foreach ([['products.sales.view'], ['products.access', 'products.sales.view']] as $absent) {
                if (array_intersect($absent, $scope) !== []) continue;
                $previous = array_values(array_diff($definitions['inventory']['permissions'], $absent));
                if (array_diff($previous, $scope) !== []) continue;
                $definitions['inventory']['permissions'] = $previous;
                unset($definitions['inventory']['editor_permissions']);
                break;
            }
        }
        foreach (['members' => ['members.profile.view'],
            'memberships' => ['memberships.profile.view', 'memberships.payments.create'],
            'inventory' => ['products.access'],
            'entry_control' => array_values(\App\Services\Access\EntryControlAccessService::CODE_PERMISSIONS),
            'trainers' => ['trainers.access'], 'schedules' => ['schedules.access'], 'entry_reports' => ['reports.entry.access']] as $module => $added) {
            if (! in_array($module, $modules, true) || ! isset($definitions[$module])
                || array_intersect($added, $scope) !== []) continue;
            $previous = array_values(array_diff($definitions[$module]['permissions'], $added));
            if (array_diff($previous, $scope) === []) {
                $definitions[$module]['permissions'] = $previous;
                unset($definitions[$module]['editor_permissions']);
            }
        }
        return new AccessCatalog($definitions);
    }

    private function json(mixed $value): mixed
    {
        return is_string($value) ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : $value;
    }

    private function canonical(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }
        foreach ($data as &$value) {
            if (is_array($value)) {
                $value = $this->canonical($value);
            }
        }

        return $data;
    }
}
