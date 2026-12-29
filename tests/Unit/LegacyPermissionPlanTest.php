<?php

namespace Tests\Unit;

use App\Support\Access\AccessCatalog;
use App\Support\Access\LegacyPermissionPlan;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LegacyPermissionPlanTest extends TestCase
{
    public function test_every_catalog_permission_has_an_explicit_recorded_pending_or_platform_state(): void
    {
        $report = app(LegacyPermissionPlan::class)->report();
        $this->assertSame('read_only', $report['mode']);
        $this->assertFalse($report['applies_changes']);
        $this->assertSame('web', $report['guard_name']);
        $this->assertSame(app(AccessCatalog::class)->permissions(), array_column($report['permissions'], 'permission'));
        $this->assertSame(['legacy_rule_recorded' => 21, 'needs_review' => 72, 'platform_reserved' => 4], $report['summary']);
        $this->assertArrayNotHasKey('owner', $report['candidate_permissions_by_gym_role']);
        $this->assertSame([], $report['candidate_permissions_by_gym_role']['cleaner']);
        foreach ($report['permissions'] as $row) {
            $this->assertNotContains('owner', $row['candidate_gym_roles']);
            if ($row['state'] === 'needs_review') {
                $this->assertSame([], $row['candidate_gym_roles']);
                $this->assertNotEmpty($row['reason']);
            } elseif ($row['state'] === 'platform_reserved') {
                $this->assertSame(['owner'], $row['legacy_roles']);
                $this->assertSame([], $row['candidate_gym_roles']);
            } else {
                $this->assertNotEmpty($row['evidence']);
                $this->assertNotEmpty($row['constraints']);
            }
        }
    }

    public function test_staff_matrix_preserves_delegation_limits_and_founder_attendance_without_granting_management(): void
    {
        $report = app(LegacyPermissionPlan::class)->report('staff');
        $this->assertCount(8, $report['permissions']);
        $this->assertSame(['legacy_rule_recorded' => 8, 'needs_review' => 0, 'platform_reserved' => 0], $report['summary']);
        $rows = collect($report['permissions'])->keyBy('permission');
        $this->assertSame(['super_admin', 'admin'], $rows['staff.view']['candidate_gym_roles']);
        $this->assertSame(['super_admin', 'admin', 'sales_manager'], $rows['staff.roles.assign']['candidate_gym_roles']);
        $this->assertContains('role_changes_limited_to_available_roles', $rows['staff.roles.assign']['constraints']);
        $this->assertSame(['staff.profile.view', 'staff.attendance.record'], $report['candidate_permissions_by_gym_role']['founder']);
        $this->assertSame(['staff.profile.view', 'staff.attendance.record'], $report['candidate_permissions_by_gym_role']['manager']);
        $this->assertSame(['super_admin', 'admin', 'sales_manager', 'manager', 'founder'], $rows['staff.profile.view']['candidate_gym_roles']);
        $this->assertContains('read_does_not_grant_attendance_recording_or_profile_updates', $rows['staff.profile.view']['constraints']);
    }

    public function test_modules_or_guards_missing_in_an_application_never_produce_candidates(): void
    {
        $definitions = config('access_migration');
        $definitions['groups']['reconciliation']['evidence'][0]['class'] = 'App\\MissingLegacySyncController';
        $report = (new LegacyPermissionPlan(app(AccessCatalog::class), $definitions))->report('synchronization');
        $row = collect($report['permissions'])->firstWhere('permission', 'sync.reconcile');
        $this->assertSame('needs_review', $row['state']);
        $this->assertSame([], $row['candidate_gym_roles']);
        $this->assertStringContainsString('unavailable', $row['reason']);
    }

    public function test_future_modules_remain_pending_without_implicit_grants(): void
    {
        $definitions = config('access.modules');
        $definitions['future_partner_reports'] = ['label' => 'Partner reports', 'assignment_scope' => 'gym',
            'requires' => ['partners'], 'permissions' => ['partners.reports.view']];
        $report = (new LegacyPermissionPlan(new AccessCatalog($definitions)))->report('future_partner_reports');
        $this->assertSame(98, $report['catalog_permissions_total']);
        $this->assertSame('needs_review', $report['permissions'][0]['state']);
        foreach ($report['candidate_permissions_by_gym_role'] as $permissions) {
            $this->assertSame([], $permissions);
        }
    }

    public static function invalidRules(): array
    {
        return [['unknown permission'], ['platform grant'], ['duplicate permission'], ['unknown role'], ['overlapping pending']];
    }

    #[DataProvider('invalidRules')]
    public function test_invalid_or_ambiguous_rules_are_rejected(string $kind): void
    {
        $definitions = config('access_migration');
        switch ($kind) {
            case 'unknown permission':
                $definitions['groups']['staff_management']['permissions'][] = 'imagined.manage';
                break;
            case 'platform grant':
                $definitions['groups']['staff_management']['permissions'][] = 'platform.access.manage';
                break;
            case 'duplicate permission':
                $definitions['groups']['audit_read']['permissions'][] = 'staff.create';
                break;
            case 'unknown role':
                $definitions['groups']['audit_read']['roles'][] = 'unreviewed_role';
                break;
            case 'overlapping pending':
                $definitions['needs_review']['staff.create'] = 'Conflict';
                break;
        }
        $this->expectException(LogicException::class);
        new LegacyPermissionPlan(app(AccessCatalog::class), $definitions);
    }

    public function test_unknown_module_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(LegacyPermissionPlan::class)->report('missing_module');
    }

    public function test_missing_configuration_is_an_explicit_error(): void
    {
        $this->expectException(LogicException::class);
        new LegacyPermissionPlan(app(AccessCatalog::class), []);
    }
}
