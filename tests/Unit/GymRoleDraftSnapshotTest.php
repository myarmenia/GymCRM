<?php

namespace Tests\Unit;

use App\Support\Access\GymRoleDraftSnapshot;
use App\Support\Access\GymRoleTemplate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class GymRoleDraftSnapshotTest extends TestCase
{
    public function test_fingerprints_ignore_local_ids_timestamps_and_json_object_or_permission_order(): void
    {
        $service = app(GymRoleDraftSnapshot::class);
        $row = $this->row();
        $first = $service->decode((object) $row);
        $row['id'] = 99;
        $row['gym_id'] = 55;
        $row['created_at'] = '2026-12-01 00:00:00';
        $row['roles'] = array_reverse($row['roles'], preserve_keys: true);
        $row['roles']['admin']['permissions'] = array_reverse($row['roles']['admin']['permissions']);
        $second = $service->decode((object) $row);
        $this->assertSame($service->fingerprint($first), $service->fingerprint($second));
        $this->assertArrayNotHasKey('id', $service->payload($first));
        $this->assertArrayNotHasKey('gym_id', $service->payload($first));
    }

    public function test_history_is_bounded_and_old_unknown_ancestry_is_never_fabricated(): void
    {
        $service = app(GymRoleDraftSnapshot::class);
        $row = $this->row();
        $snapshot = $service->decode((object) $row);
        for ($version = 2; $version <= 132; $version++) {
            $row['version'] = $version;
            $row['revision_history'] = $service->nextHistory($snapshot, (object) $row);
            $snapshot = $service->decode((object) $row);
        }
        $this->assertCount(GymRoleDraftSnapshot::HISTORY_LIMIT, $snapshot['revision_history']);
        $this->assertArrayNotHasKey(1, $snapshot['revision_history']);
        $this->assertArrayHasKey(132, $snapshot['revision_history']);
        $row['revision_history'][132] = str_repeat('a', 64);
        $this->expectException(InvalidArgumentException::class);
        $service->decode((object) $row);
    }

    private function row(): array
    {
        $template = app(GymRoleTemplate::class)->snapshot();

        return ['uuid' => (string) Str::uuid(), 'version' => 1, 'template_key' => $template['key'],
            'template_version' => 1, 'guard_name' => 'web', 'modules' => $template['modules'],
            'permission_scope' => $template['permission_scope'], 'roles' => $template['roles']];
    }
}
