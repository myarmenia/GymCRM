<?php

namespace App\Support\Access;

use Illuminate\Support\Str;
use RuntimeException;

/** Portable full role definitions. Draft and publication revisions have separate clocks. */
class GymRolePublicationSnapshot
{
    public const HISTORY_LIMIT = 128;

    public function __construct(private readonly AccessCatalog $catalog) {}

    public function normalize(array $packet): array
    {
        if (! $this->keys($packet, ['schema', 'uuid', 'version', 'gym_uuid', 'draft', 'permission_scope', 'roles', 'revision_history'])
            || $packet['schema'] !== 'gym_role_publication_v1' || ! $this->uuid($packet['uuid'])
            || ! $this->uuid($packet['gym_uuid']) || ! is_int($packet['version']) || $packet['version'] < 1
            || ! is_array($packet['draft']) || ! $this->keys($packet['draft'], ['uuid', 'version', 'fingerprint'])
            || ! $this->uuid($packet['draft']['uuid']) || $packet['uuid'] !== $packet['draft']['uuid']
            || ! is_int($packet['draft']['version']) || $packet['draft']['version'] < 1
            || ! $this->hash($packet['draft']['fingerprint'])) {
            throw new RuntimeException('Invalid publication identity or draft provenance.');
        }
        $packet['permission_scope'] = $this->permissions($packet['permission_scope']);
        if ($packet['permission_scope'] === []) {
            throw new RuntimeException('Publication must contain a reviewed permission scope.');
        }
        $packet['roles'] = $this->roles($packet['roles']);
        $history = $packet['revision_history'];
        if (! is_array($history) || $history === [] || count($history) > self::HISTORY_LIMIT) {
            throw new RuntimeException('Invalid publication revision history.');
        }
        foreach ($history as $version => $hash) {
            if (! preg_match('/^[1-9][0-9]*$/D', (string) $version) || (int) $version > $packet['version'] || ! $this->hash($hash)) {
                throw new RuntimeException('Invalid publication history entry.');
            }
        }
        if (($history[$packet['version']] ?? null) !== $this->fingerprint($packet)) {
            throw new RuntimeException('Publication history does not match its contents.');
        }
        ksort($packet['revision_history'], SORT_NUMERIC);

        return $this->canonical($packet);
    }

    public function roles(mixed $roles): array
    {
        if (! is_array($roles) || ! $this->keys($roles, GymRoleTemplate::ROLES)) {
            throw new RuntimeException('Publication must contain all eight reviewed gym roles.');
        }
        foreach ($roles as $name => &$role) {
            if (! is_array($role) || ! $this->keys($role, ['g_name', 'permissions'])
                || $role['g_name'] !== ($name === 'super_admin' ? 'owner' : 'super_admin')) {
                throw new RuntimeException('Invalid published role delegation.');
            }
            $role['permissions'] = $this->permissions($role['permissions']);
        }
        unset($role);

        return $this->canonical($roles);
    }

    public function create(string $gymUuid, array $draft, string $draftFingerprint, array $roles, ?array $previous): array
    {
        $packet = ['schema' => 'gym_role_publication_v1', 'uuid' => $draft['uuid'],
            'version' => ($previous['version'] ?? 0) + 1, 'gym_uuid' => $gymUuid,
            'draft' => ['uuid' => $draft['uuid'], 'version' => $draft['version'], 'fingerprint' => $draftFingerprint],
            'permission_scope' => $draft['permission_scope'], 'roles' => $roles,
            'revision_history' => $previous['revision_history'] ?? []];
        $packet['revision_history'][$packet['version']] = $this->fingerprint($packet);
        ksort($packet['revision_history'], SORT_NUMERIC);
        $packet['revision_history'] = array_slice($packet['revision_history'], -self::HISTORY_LIMIT, preserve_keys: true);

        return $this->normalize($packet);
    }

    public function decode(object $row, string $gymUuid): array
    {
        $packet = $this->normalize(json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR));
        if ($row->uuid !== $packet['uuid'] || (int) $row->version !== $packet['version'] || $packet['gym_uuid'] !== $gymUuid
            || $row->fingerprint !== $this->fingerprint($packet)) {
            throw new RuntimeException('Publication metadata and saved payload differ.');
        }

        return $packet;
    }

    public function fingerprint(array $packet): string
    {
        unset($packet['revision_history']);

        return hash('sha256', json_encode($this->canonical($packet), JSON_THROW_ON_ERROR));
    }

    private function permissions(mixed $names): array
    {
        if (! is_array($names) || ! array_is_list($names)) {
            throw new RuntimeException('Expected a permission list.');
        }
        foreach ($names as $name) {
            $module = is_string($name) ? $this->catalog->moduleForPermission($name) : null;
            if ($module === null || $this->catalog->module($module)['assignment_scope'] !== 'gym') {
                throw new RuntimeException('Unknown or platform permissions cannot be published for gyms.');
            }
        }
        if (count(array_unique($names)) !== count($names)) {
            throw new RuntimeException('Duplicate published permissions.');
        }
        sort($names, SORT_STRING);

        return $names;
    }

    private function keys(array $value, array $keys): bool
    {
        return count($value) === count($keys) && array_diff($keys, array_keys($value)) === [];
    }

    private function uuid(mixed $value): bool
    {
        return is_string($value) && Str::isUuid($value) && strtolower($value) === $value;
    }

    private function hash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private function canonical(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as &$child) {
            if (is_array($child)) {
                $child = $this->canonical($child);
            }
        }

        return $value;
    }
}
