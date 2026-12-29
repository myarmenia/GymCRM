<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\AccessCatalog;
use Database\Seeders\PermissionTableSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccessCatalogCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_loading_the_catalog_preserves_existing_permissions_assignments_and_teams_configuration(): void
    {
        config()->set('sync.enabled', false);
        $this->seed([RoleSeeder::class, PermissionTableSeeder::class]);
        $gym = Gym::query()->create(['name' => 'Assigned gym']);
        $user = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $user->assignRole('admin');
        $user->givePermissionTo('product-list');
        Role::query()->where('name', 'admin')->sole()->givePermissionTo('product-edit');
        $before = $this->permissionTables();

        $catalog = app(AccessCatalog::class);
        $this->assertSame('partners', $catalog->moduleForPermission('partners.view'));
        $this->assertSame(['members', 'memberships'], $catalog->dependenciesFor('sales_reports'));
        $this->assertNotEmpty($catalog->modules());
        $this->assertNotEmpty($catalog->permissions());

        $this->assertSame($before, $this->permissionTables());
        $this->assertFalse(config('permission.teams'));
        $this->assertFalse(DB::table('permissions')->where('name', 'partners.view')->exists());
        $this->assertTrue($user->fresh()->hasPermissionTo('product-list'));
        $this->assertTrue($user->fresh()->hasPermissionTo('product-edit'));
    }

    private function permissionTables(): array
    {
        $tables = [];
        foreach (['roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'model_has_permissions'] as $table) {
            $tables[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }

        return $tables;
    }
}
