<?php

namespace App\Support\Access;

use Illuminate\Support\Str;
use InvalidArgumentException;

/** Portable live-role identity, independent of database IDs and draft versions. */
final readonly class GymRoleIdentity
{
    private function __construct(
        public ?string $gymUuid,
        public string $name,
        public string $guard,
    ) {}

    public static function gym(string $gymUuid, string $name, string $guard = 'web'): self
    {
        if (! Str::isUuid($gymUuid) || $name === '' || trim($name) !== $name
            || strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/', $name)
            || strcasecmp($name, 'owner') === 0 || $guard !== 'web') {
            throw new InvalidArgumentException('Expected a gym UUID and a reviewed web gym-role identity.');
        }

        return new self(strtolower($gymUuid), $name, $guard);
    }

    public static function platformOwner(): self
    {
        return new self(null, 'owner', 'web');
    }

    public function toArray(): array
    {
        return ['scope' => $this->gymUuid === null ? 'platform' : 'gym',
            'gym_uuid' => $this->gymUuid, 'name' => $this->name, 'guard_name' => $this->guard];
    }

    public function key(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR);
    }
}
