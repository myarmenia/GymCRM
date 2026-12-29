<?php

namespace Tests\Unit;

use App\Support\Access\GymRoleIdentity;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GymRoleIdentityTest extends TestCase
{
    public function test_identity_uses_gym_uuid_and_role_name_without_local_ids(): void
    {
        $uuid = 'A29BC8AF-3C2F-46D7-A917-71A31A2D097D';
        $admin = GymRoleIdentity::gym($uuid, 'admin');
        $this->assertSame(['scope' => 'gym', 'gym_uuid' => strtolower($uuid), 'name' => 'admin', 'guard_name' => 'web'], $admin->toArray());
        $this->assertSame($admin->key(), GymRoleIdentity::gym(strtolower($uuid), 'admin')->key());
        $this->assertNotSame($admin->key(), GymRoleIdentity::gym('b29bc8af-3c2f-46d7-a917-71a31a2d097d', 'admin')->key());
        $this->assertNotSame($admin->key(), GymRoleIdentity::gym($uuid, 'founder')->key());
        $this->assertNotSame($admin->key(), GymRoleIdentity::platformOwner()->key());
        $this->assertSame(['scope' => 'platform', 'gym_uuid' => null, 'name' => 'owner', 'guard_name' => 'web'], GymRoleIdentity::platformOwner()->toArray());
    }

    #[DataProvider('invalidIdentities')]
    public function test_invalid_or_platform_identities_cannot_become_gym_roles(string $uuid, string $name, string $guard): void
    {
        $this->expectException(InvalidArgumentException::class);
        GymRoleIdentity::gym($uuid, $name, $guard);
    }

    public static function invalidIdentities(): array
    {
        $uuid = 'a29bc8af-3c2f-46d7-a917-71a31a2d097d';

        return [
            ['7', 'admin', 'web'], ['', 'admin', 'web'], [$uuid, 'owner', 'web'], [$uuid, 'OWNER', 'web'],
            [$uuid, '', 'web'], [$uuid, ' admin', 'web'], [$uuid, "admin\n", 'web'],
            [$uuid, "admin\0", 'web'], [$uuid, str_repeat('a', 256), 'web'], [$uuid, 'admin', 'api'],
        ];
    }
}
