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

    public function test_historical_customer_scope_is_read_without_rewriting_history_but_incomplete_scope_is_rejected(): void
    {
        $row = $this->row();
        $row['modules'][] = 'members';
        $row['permission_scope'] = [...$row['permission_scope'], ...array_diff(config('access.modules.members.permissions'), ['members.profile.view'])];
        $row['roles']['admin']['permissions'][] = 'members.view';
        $service = app(GymRoleDraftSnapshot::class);
        $snapshot = $service->decode((object) $row);
        $this->assertNotContains('members.profile.view', $snapshot['permission_scope']);
        $this->assertSame(['members.view'], array_values(array_filter($snapshot['roles']['admin']['permissions'], fn ($p) => str_starts_with($p, 'members.'))));
        $this->assertSame($service->fingerprint($snapshot), $service->fingerprint($service->decode((object) $service->payload($snapshot))));
        $row['permission_scope'] = array_values(array_diff($row['permission_scope'], ['members.create']));
        $this->expectException(InvalidArgumentException::class);
        $service->decode((object) $row);
    }

    public function test_historical_membership_scope_is_read_without_rewriting_history_but_incomplete_scope_is_rejected(): void
    {
        $row = $this->row();
        $row['modules'][] = 'memberships';
        $row['permission_scope'] = [...$row['permission_scope'], ...array_diff(config('access.modules.memberships.permissions'), ['memberships.profile.view', 'memberships.payments.create'])];
        $row['roles']['admin']['permissions'][] = 'memberships.view';
        $service = app(GymRoleDraftSnapshot::class);
        $snapshot = $service->decode((object) $row);
        $this->assertNotContains('memberships.profile.view', $snapshot['permission_scope']);
        $this->assertSame(['memberships.view'], array_values(array_filter($snapshot['roles']['admin']['permissions'], fn ($p) => str_starts_with($p, 'memberships.'))));
        $this->assertSame($service->fingerprint($snapshot), $service->fingerprint($service->decode((object) $service->payload($snapshot))));
        $row['permission_scope'] = array_values(array_diff($row['permission_scope'], ['memberships.sell']));
        $this->expectException(InvalidArgumentException::class);
        $service->decode((object) $row);
    }

    public function test_historical_coarse_section_scopes_keep_their_original_fingerprint(): void
    {
        foreach (['trainers'=>'trainers.access','schedules'=>'schedules.access','entry_reports'=>'reports.entry.access'] as $module=>$permission) {
            $row=$this->row(); $row['modules'][]=$module;
            $row['permission_scope']=[...$row['permission_scope'],...array_diff(config('access.modules.'.$module.'.permissions'),[$permission])];
            $service=app(GymRoleDraftSnapshot::class); $snapshot=$service->decode((object)$row);
            $this->assertNotContains($permission,$snapshot['permission_scope']);
            $this->assertSame($service->fingerprint($snapshot),$service->fingerprint($service->decode((object)$service->payload($snapshot))));
        }
    }

    public function test_historical_code_scope_keeps_history_but_partial_split_is_rejected(): void
    {
        $row = $this->row();
        $row['modules'][] = 'entry_control';
        $row['permission_scope'] = [...$row['permission_scope'], 'entry.view', 'entry.codes.manage', 'entry.scan.manual'];
        $row['roles']['admin']['permissions'][] = 'entry.codes.manage';
        $service = app(GymRoleDraftSnapshot::class);
        $snapshot = $service->decode((object) $row);
        $this->assertNotContains('entry.codes.view', $snapshot['permission_scope']);
        $this->assertSame($service->fingerprint($snapshot), $service->fingerprint($service->decode((object) $service->payload($snapshot))));
        $row['permission_scope'][] = 'entry.codes.create';
        $this->expectException(InvalidArgumentException::class);
        $service->decode((object) $row);
    }

    public function test_historical_inventory_scope_keeps_its_history_without_a_product_access_grant(): void
    {
        $row = $this->row();
        $row['modules'][] = 'inventory';
        $row['permission_scope'] = [...$row['permission_scope'], ...array_diff(config('access.modules.inventory.permissions'), ['products.access'])];
        $row['roles']['admin']['permissions'][] = 'warehouses.manage';
        $service = app(GymRoleDraftSnapshot::class);
        $snapshot = $service->decode((object) $row);
        $this->assertNotContains('products.access', $snapshot['permission_scope']);
        $this->assertSame($service->fingerprint($snapshot), $service->fingerprint($service->decode((object) $service->payload($snapshot))));
    }

    public function test_inventory_snapshots_before_sales_view_keep_grants_history_and_fingerprint(): void
    {
        foreach ([['products.sales.view'], ['products.access', 'products.sales.view']] as $absent) {
            $definitions = config('access.modules');
            $definitions['inventory']['permissions'] = array_values(array_diff($definitions['inventory']['permissions'], $absent));
            unset($definitions['inventory']['editor_permissions']);
            $oldReader = new GymRoleDraftSnapshot(new \App\Support\Access\AccessCatalog($definitions));
            $row = $this->row(); $row['modules'][] = 'inventory';
            $row['permission_scope'] = [...$row['permission_scope'], ...$definitions['inventory']['permissions']];
            $row['roles']['admin']['permissions'] = ['products.sell', 'products.refund'];
            $old = $oldReader->decode((object) $row); $payload = $oldReader->payload($old);
            $reader = app(GymRoleDraftSnapshot::class); $current = $reader->decode((object) $payload);
            $this->assertSame($old, $current);
            $this->assertSame($oldReader->fingerprint($old), $reader->fingerprint($current));
            $this->assertNotContains('products.sales.view', $current['permission_scope']);
            $this->assertSame(['products.refund', 'products.sell'], $current['roles']['admin']['permissions']);
        }
    }

    public function test_pre_sales_inventory_snapshot_with_missing_base_permission_is_still_rejected(): void
    {
        $row = $this->row(); $row['modules'][] = 'inventory';
        $row['permission_scope'] = [...$row['permission_scope'], ...array_diff(config('access.modules.inventory.permissions'), ['products.sales.view', 'stock.adjust'])];
        $this->expectException(InvalidArgumentException::class);
        app(GymRoleDraftSnapshot::class)->decode((object) $row);
    }

    private function row(): array
    {
        $template = app(GymRoleTemplate::class)->snapshot();

        return ['uuid' => (string) Str::uuid(), 'version' => 1, 'template_key' => $template['key'],
            'template_version' => 1, 'guard_name' => 'web', 'modules' => $template['modules'],
            'permission_scope' => $template['permission_scope'], 'roles' => $template['roles']];
    }
}
