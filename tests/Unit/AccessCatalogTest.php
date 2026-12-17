<?php

namespace Tests\Unit;

use App\Support\Access\AccessCatalog;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AccessCatalogTest extends TestCase
{
    public function test_permission_lookup_uses_explicit_module_ownership_and_does_not_guess_unknown_permissions(): void
    {
        $catalog = new AccessCatalog($this->definitions());

        $this->assertSame('inventory', $catalog->moduleForPermission('products.view'));
        $this->assertSame('sales_reports', $catalog->moduleForPermission('reports.sales.export'));
        $this->assertSame('platform', $catalog->moduleForPermission('platform.access.manage'));
        $this->assertNull($catalog->moduleForPermission('products.unknown'));
        $this->assertNull($catalog->moduleForPermission('unknown.view'));
        $this->assertContains('products.view', $catalog->permissions('inventory'));
        $this->assertSame('platform', $catalog->module('platform')['assignment_scope']);
    }

    public function test_new_future_partner_reports_can_be_added_without_replacing_existing_module_definitions(): void
    {
        $modules = $this->definitions();
        $existing = new AccessCatalog($modules);
        $modules['future_partner_reports'] = $this->definition('partners.reports.view', ['partners']);
        $extended = new AccessCatalog($modules);

        $this->assertSame(['partners'], $extended->dependenciesFor('future_partner_reports'));
        $this->assertSame('future_partner_reports', $extended->moduleForPermission('partners.reports.view'));
        $this->assertSame($existing->module('partners'), $extended->module('partners'));
        $this->assertSame($existing->module('inventory'), $extended->module('inventory'));
        $this->assertSame([...$existing->permissions(), 'partners.reports.view'], $extended->permissions());
        $this->assertNull($existing->moduleForPermission('partners.reports.view'));
    }

    public function test_report_dependencies_are_transitive_and_shared_dependencies_are_returned_once(): void
    {
        $modules = $this->definitions();
        $modules['combined_reports'] = $this->definition('reports.combined.view', ['sales_reports', 'entry_reports']);
        $catalog = new AccessCatalog($modules);

        $this->assertSame(['members', 'memberships'], $catalog->dependenciesFor('sales_reports'));
        $this->assertSame(['members', 'memberships', 'sales_reports', 'entry_control', 'entry_reports'], $catalog->dependenciesFor('combined_reports'));
    }

    public function test_unknown_module_requests_are_rejected(): void
    {
        $catalog = new AccessCatalog($this->definitions());

        $this->expectException(InvalidArgumentException::class);
        $catalog->dependenciesFor('missing_module');
    }

    #[DataProvider('invalidDefinitions')]
    public function test_invalid_module_graphs_and_platform_boundaries_are_rejected(array $definitions): void
    {
        $this->expectException(LogicException::class);
        new AccessCatalog($definitions);
    }

    public static function invalidDefinitions(): array
    {
        $module = static fn (string $permission, array $requires = [], string $scope = 'gym'): array => [
            'label' => 'Test module', 'assignment_scope' => $scope, 'requires' => $requires, 'permissions' => [$permission],
        ];

        return [
            'duplicate permission ownership' => [[
                'first' => $module('members.view'), 'second' => $module('members.view'),
            ]],
            'unregistered dependency' => [['reports' => $module('reports.view', ['missing'])]],
            'circular dependency' => [[
                'first' => $module('first.view', ['second']),
                'second' => $module('second.view', ['third']),
                'third' => $module('third.view', ['first']),
            ]],
            'self dependency' => [['first' => $module('first.view', ['first'])]],
            'unknown assignment scope' => [['first' => $module('first.view', [], 'all')]],
            'wildcard permission' => [['first' => $module('members.*')]],
            'platform permission in gym module' => [['first' => $module('platform.access.manage')]],
            'gym depending on platform module' => [[
                'first' => $module('members.view', ['platform']),
                'platform' => $module('platform.access.manage', [], 'platform'),
            ]],
        ];
    }

    private function definitions(): array
    {
        return (require __DIR__.'/../../config/access.php')['modules'];
    }

    private function definition(string $permission, array $requires): array
    {
        return ['label' => 'New report', 'assignment_scope' => 'gym', 'requires' => $requires, 'permissions' => [$permission]];
    }
}
