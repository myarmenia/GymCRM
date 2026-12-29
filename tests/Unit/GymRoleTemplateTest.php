<?php

namespace Tests\Unit;

use App\Support\Access\AccessCatalog;
use App\Support\Access\GymRoleTemplate;
use App\Support\Access\LegacyPermissionPlan;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GymRoleTemplateTest extends TestCase
{
    public function test_initial_staff_grants_match_reviewed_rules_for_each_gym_role(): void
    {
        $template = app(GymRoleTemplate::class)->snapshot();
        $candidates = app(LegacyPermissionPlan::class)->report('staff')['candidate_permissions_by_gym_role'];
        $this->assertSame(['staff'], $template['modules']);
        $this->assertSame('web', $template['guard_name']);
        $this->assertCount(8, $template['permission_scope']);
        $this->assertSame(GymRoleTemplate::ROLES, array_keys($template['roles']));
        $this->assertArrayNotHasKey('owner', $template['roles']);
        foreach ($template['roles'] as $role => $definition) {
            $this->assertEqualsCanonicalizing($candidates[$role], $definition['permissions'], $role);
            $this->assertNotContains('platform.access.manage', $definition['permissions']);
        }
        $this->assertSame([], $template['roles']['trainer']['permissions']);
    }

    public function test_new_modules_are_not_implicitly_reviewed_or_granted(): void
    {
        $modules = config('access.modules');
        $modules['future_partner_reports'] = ['label' => 'Partner reports', 'requires' => ['partners'],
            'assignment_scope' => 'gym', 'permissions' => ['partners.reports.view']];
        $this->assertSame(app(GymRoleTemplate::class)->snapshot(), (new GymRoleTemplate(new AccessCatalog($modules)))->snapshot());
    }

    public function test_new_permission_in_a_reviewed_module_requires_explicit_template_review(): void
    {
        $modules = config('access.modules');
        $modules['staff']['permissions'][] = 'staff.export';
        $this->expectException(LogicException::class);
        (new GymRoleTemplate(new AccessCatalog($modules)))->snapshot();
    }

    public static function invalidTemplates(): array
    {
        return array_map(fn ($value) => [$value], ['owner', 'missing_role', 'platform', 'outside_scope',
            'duplicate', 'scope_incomplete', 'guard', 'version', 'delegation', 'unknown_module']);
    }

    #[DataProvider('invalidTemplates')]
    public function test_unsafe_or_incomplete_initial_templates_are_rejected(string $case): void
    {
        $definitions = config('access_role_template');
        switch ($case) {
            case 'owner': $definitions['roles']['owner'] = ['g_name' => 'owner', 'permissions' => []]; break;
            case 'missing_role': unset($definitions['roles']['founder']); break;
            case 'platform': $definitions['modules'][] = 'platform'; break;
            case 'outside_scope': $definitions['roles']['trainer']['permissions'] = ['finance.view']; break;
            case 'duplicate': $definitions['roles']['trainer']['permissions'] = ['staff.view', 'staff.view']; break;
            case 'scope_incomplete': array_pop($definitions['permission_scope']); break;
            case 'guard': $definitions['guard_name'] = 'api'; break;
            case 'version': $definitions['version'] = '1'; break;
            case 'delegation': $definitions['roles']['trainer']['g_name'] = 'owner'; break;
            case 'unknown_module': $definitions['modules'][] = 'unknown'; break;
        }
        $this->expectException(LogicException::class);
        (new GymRoleTemplate(app(AccessCatalog::class), $definitions))->snapshot();
    }
}
