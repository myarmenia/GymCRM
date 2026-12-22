<?php

namespace Tests\Feature;

use App\Models\Warehouse;
use App\Models\InventoryCategory;
use App\Models\InventoryProduct;
use App\Models\MeasurementUnit;
use App\Models\Gym;
use App\Models\GymModule;
use App\Models\User;
use App\Services\Access\GymRoleDraftService;
use App\Services\Access\GymRolePublicationService;
use App\Services\Access\InventoryAccessService;
use App\Services\Audit\ActivityLogService;
use App\Support\Access\GymRoleDraftSnapshot;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InventoryReferenceAccessTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;
    private Gym $other;
    private User $owner;
    private User $super;
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Bus::fake();
        config()->set(['sync.enabled' => false, 'permission.teams' => false]);
        $this->seed(RoleSeeder::class);
        $this->gym = Gym::query()->create(['name' => 'Inventory gym']);
        $this->other = Gym::query()->create(['name' => 'Other inventory gym']);
        $this->owner = User::factory()->create(['gym_id' => null, 'active' => true]);
        $this->owner->assignRole('owner');
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => 'inventory', 'enabled' => true]);
        }
        $this->maintenance(true);
        config()->set('permission.teams', true);
        app(PermissionRegistrar::class)->teams = true;
        foreach ([$this->gym, $this->other] as $gym) {
            $publisher = app(GymRolePublicationService::class);
            $publisher->publish($gym->uuid, $publisher->plan($gym->uuid)['fingerprint']);
        }
        $this->super = $this->employee('super_admin');
        $this->actor = $this->employee('admin');
        $this->maintenance(false);
        $this->actingAs($this->actor);
    }

    protected function tearDown(): void
    {
        config()->set('permission.teams', false);
        app(PermissionRegistrar::class)->teams = false;
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        parent::tearDown();
    }

    public function test_editor_shows_four_inventory_rows_without_granting_access(): void
    {
        $before = $this->state();
        foreach (['hy', 'ru', 'en'] as $locale) {
            $this->actingAs($this->super)->get('/'.$locale.'/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
                ->has('permissions', 70)->where('permissions', function ($items) {
                    $rows = collect($items)->where('module', 'inventory');
                    return $rows->pluck('key')->values()->all() === [...array_values(InventoryAccessService::PERMISSIONS), ...array_values(\App\Services\Access\PurchaseAccessService::PERMISSIONS)]
                        && $rows->every(fn ($row) => $row['label'] !== $row['key']);
                })->where('inventoryCapabilities', array_fill_keys(array_keys(InventoryAccessService::PERMISSIONS), false))->etc());
        }
        $this->assertSame($before, $this->state());
        $this->assertSame(['staff'], config('access_role_template.modules'));
    }

    public function test_legacy_role_without_permission_cannot_read_or_mutate_either_catalog(): void
    {
        $warehouse = $this->warehouse();
        $category = $this->category();
        $before = $this->state();
        foreach (['warehouse/list', 'warehouse/create', 'warehouse/edit/'.$warehouse->id,
            'categories', 'categories/create', 'categories/edit/'.$category->id] as $path) $this->get('/en/'.$path)->assertForbidden();
        $this->postJson('/en/warehouse/store', $this->warehousePayload())->assertForbidden();
        $this->patchJson('/en/warehouse/update/'.$warehouse->id, $this->warehousePayload())->assertForbidden();
        $this->postJson('/en/categories', $this->categoryPayload())->assertForbidden();
        $this->putJson('/en/categories/'.$category->id, $this->categoryPayload())->assertForbidden();
        $this->deleteJson('/en/categories/'.$category->id)->assertForbidden();
        foreach (['warehouses' => $warehouse, 'inventory-categories' => $category] as $model => $record) {
            $this->patchJson('/tables/'.$model.'/'.$record->id.'/toggle-active', ['column' => 'status'])->assertForbidden();
            $this->deleteJson('/tables/'.$model.'/'.$record->id)->assertForbidden();
        }
        $this->assertSame($before, $this->state());
    }

    public function test_warehouse_permission_allows_own_management_but_never_categories_or_foreign_records(): void
    {
        $own = $this->warehouse();
        $foreign = $this->warehouse($this->other);
        $this->grant(['warehouses.manage']);
        $this->get('/en/warehouse/list?gym_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('warehouses.data', 1)->where('warehouses.data.0.id', $own->id)
            ->where('inventoryCapabilities', ['warehouses' => true, 'categories' => false, 'products' => false, 'consumption' => false])->etc());
        $this->get('/en/warehouse/create')->assertOk();
        $this->post('/en/warehouse/store', [...$this->warehousePayload(), 'gym_id' => $this->other->id])->assertRedirect('/en/warehouse/list');
        $this->assertDatabaseHas('warehouses', ['name' => 'New warehouse', 'gym_id' => $this->gym->id]);
        $this->patch('/en/warehouse/update/'.$own->id, [...$this->warehousePayload(), 'gym_id' => $this->other->id])->assertRedirect();
        $this->assertSame($this->gym->id, $own->fresh()->gym_id);
        $before = $this->state();
        $this->get('/en/categories')->assertForbidden();
        $this->get('/en/warehouse/edit/'.$foreign->id)->assertForbidden();
        $this->patchJson('/en/warehouse/update/'.$foreign->id, $this->warehousePayload())->assertForbidden();
        $this->patchJson('/tables/warehouses/'.$foreign->id.'/toggle-active', ['column' => 'status'])->assertForbidden();
        $this->deleteJson('/en/warehouse/warehouses/'.$foreign->id)->assertForbidden();
        $this->assertSame($before, $this->state());
        $this->patchJson('/en/warehouse/warehouses/'.$own->id.'/toggle-active', ['column' => 'status'])->assertOk();
        $this->deleteJson('/tables/warehouses/'.$own->id)->assertOk();
        $this->assertSoftDeleted($own);
    }

    public function test_category_permission_allows_translated_crud_and_own_parent_selection(): void
    {
        $root = $this->category();
        $foreign = $this->category($this->other);
        $child = $this->category(parent: $root);
        $this->grant(['inventory_categories.manage']);
        $this->get('/en/categories')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('categories.data', 1)->where('categories.data.0.id', $root->id)
            ->has('categories.data.0.subcategories', 1)->where('categories.data.0.subcategories.0.id', $child->id)->etc());
        $this->get('/en/categories/create')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('parentCategories', 1)->where('parentCategories.0.id', $root->id)->etc());
        $this->get('/en/categories/edit/'.$child->id)->assertOk();
        $this->post('/en/categories', $this->categoryPayload($root))->assertRedirect('/en/categories');
        $this->put('/en/categories/'.$child->id, $this->categoryPayload($root))->assertRedirect();
        $this->assertDatabaseHas('inventory_category_translations', ['inventory_category_id' => $child->id, 'locale' => 'en', 'name' => 'New category']);
        $before = $this->state();
        $this->get('/en/warehouse/list')->assertForbidden();
        $this->get('/en/categories/edit/'.$foreign->id)->assertForbidden();
        $this->putJson('/en/categories/'.$foreign->id, $this->categoryPayload())->assertForbidden();
        $this->postJson('/en/categories', $this->categoryPayload($foreign))->assertForbidden();
        $this->putJson('/en/categories/'.$child->id, $this->categoryPayload($foreign))->assertForbidden();
        $this->postJson('/en/categories', $this->categoryPayload($child))->assertUnprocessable();
        $this->deleteJson('/tables/inventory-categories/'.$foreign->id)->assertForbidden();
        $this->assertSame($before, $this->state());
        $this->patchJson('/tables/inventory-categories/'.$child->id.'/toggle-active', ['column' => 'status'])->assertOk();
        $this->delete('/en/categories/'.$root->id)->assertRedirect('/en/categories');
        $this->assertSoftDeleted($root);
        $this->assertSoftDeleted($child);
    }

    public function test_foreign_descendant_is_hidden_and_blocks_both_category_delete_paths_without_partial_changes(): void
    {
        $root = $this->category();
        $child = $this->category(parent: $root);
        $foreign = $this->category($this->other, $root);
        $this->grant(['inventory_categories.manage']);
        $this->get('/en/categories')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('categories.data.0.subcategories', 1)->where('categories.data.0.subcategories.0.id', $child->id)->etc());
        $before = $this->state();
        $this->deleteJson('/en/categories/'.$root->id)->assertForbidden();
        $this->deleteJson('/tables/inventory-categories/'.$root->id)->assertForbidden();
        $this->assertSame($before, $this->state());
        $this->assertModelExists($foreign);
    }

    public function test_cyclic_legacy_category_tree_is_rejected_before_any_deletion(): void
    {
        $root = $this->category();
        $child = $this->category(parent: $root);
        $root->update(['parent_id' => $child->id]);
        $this->grant(['inventory_categories.manage']);
        $before = $this->state();
        $this->deleteJson('/tables/inventory-categories/'.$root->id)->assertUnprocessable();
        $this->assertSame($before, $this->state());
    }

    public function test_module_disable_and_permission_revocation_take_effect_without_changing_saved_grants(): void
    {
        $warehouse = $this->warehouse();
        $this->grant(array_values(InventoryAccessService::PERMISSIONS));
        $this->get('/en/warehouse/list')->assertOk();
        $this->grant(['inventory_categories.manage']);
        $this->get('/en/warehouse/list')->assertForbidden();
        $this->get('/en/categories')->assertOk();
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'inventory')->update(['enabled' => false]);
        $before = $this->state();
        $this->get('/en/categories')->assertForbidden();
        $this->deleteJson('/tables/warehouses/'.$warehouse->id)->assertForbidden();
        $draft = $this->draft();
        $this->actingAs($this->super)->patchJson('/en/gym/'.$this->gym->id.'/roles', [
            'draft_uuid' => $draft['uuid'], 'version' => $draft['version'],
            'roles' => ['admin' => array_values(array_diff($draft['roles']['admin']['permissions'], ['inventory_categories.manage']))],
        ])->assertUnprocessable()->assertJsonValidationErrors('roles.admin');
        $this->assertSame($before, $this->state());
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'inventory')->delete();
        $this->actingAs($this->actor)->get('/en/categories')->assertForbidden();
    }

    public function test_product_forms_keep_own_references_without_catalog_permission_and_reject_forged_references(): void
    {
        $warehouse = $this->warehouse();
        $root = $this->category();
        $child = $this->category(parent: $root);
        $foreign = $this->category($this->other);
        $foreignWarehouse = $this->warehouse($this->other);
        $unit = MeasurementUnit::query()->create(['code' => 'pcs', 'name' => 'Pieces', 'type' => 'count', 'status' => true]);
        $this->grant(['products.access']);
        $this->get('/en/products/create')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('warehouses.data', 1)->where('warehouses.data.0.id', $warehouse->id)
            ->has('categories.data', 1)->where('categories.data.0.id', $root->id)->etc());
        $payload = ['warehouse_id' => $warehouse->id, 'category_id' => $root->id, 'sub_category_id' => $child->id,
            'measurement_unit_id' => $unit->id, 'name' => ['en' => 'Product'], 'sku' => 'REF-1', 'is_qr_type' => false,
            'default_purchase_price' => 10, 'min_stock_alert' => 0, 'status' => true, 'quantity' => 5, 'reserved_quantity' => 0];
        $before = $this->state();
        foreach (['warehouse_id' => $foreignWarehouse->id, 'category_id' => $foreign->id, 'sub_category_id' => $foreign->id] as $key => $value) {
            $this->postJson('/en/products', [...$payload, $key => $value])->assertUnprocessable();
        }
        $this->assertSame($before, $this->state());
        $this->post('/en/products', $payload)->assertRedirect('/en/products');
        $this->assertDatabaseHas('inventory_products', ['sku' => 'REF-1', 'gym_id' => $this->gym->id]);
        $this->assertDatabaseHas('warehouse_stocks', ['warehouse_id' => $warehouse->id, 'gym_id' => $this->gym->id]);
        $this->get('/en/warehouse/list')->assertForbidden();
        $this->get('/en/categories')->assertForbidden();
    }

    public function test_cached_owner_cannot_expand_catalog_or_product_selection_queries(): void
    {
        $own = $this->warehouse();
        $this->warehouse($this->other);
        $root = $this->category();
        $this->category($this->other);
        $this->grant(array_values(InventoryAccessService::PERMISSIONS));
        $this->actor->setRelation('roles', $this->owner->roles);
        $this->assertSame([$own->id], app(\App\Services\Warehouses\WarehouseService::class)->all()->getCollection()->modelKeys());
        $this->actor->setRelation('roles', $this->owner->roles);
        $this->assertSame([$root->id], array_column(app(\App\Services\Category\CategoryService::class)->getAll('en')->items(), 'id'));
        $this->assertSame([$own->id], app(\App\Services\Warehouses\WarehouseService::class)->forProductSelection()->getCollection()->modelKeys());
    }

    public function test_owner_can_review_existing_gyms_without_entitlements(): void
    {
        $warehouse = $this->warehouse($this->other);
        $root = $this->category($this->other);
        GymModule::query()->delete();
        $this->actingAs($this->owner)->get('/en/warehouse/list')->assertOk();
        $this->get('/en/warehouse/edit/'.$warehouse->id)->assertOk();
        $this->get('/en/categories')->assertOk();
        $this->get('/en/categories/edit/'.$root->id)->assertOk();
    }

    public function test_product_management_is_independent_from_consumption_and_foreign_products_are_denied(): void
    {
        $own = $this->product();
        $foreign = $this->product($this->other);
        $this->grant(['products.access']);
        $this->get('/en/products?gym_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('products.data', 1)->where('products.data.0.id', $own->id)
            ->where('inventoryCapabilities.products', true)->where('inventoryCapabilities.consumption', false)->etc());
        $this->get('/en/products/edit/'.$own->id)->assertOk();
        $this->put('/en/products/'.$own->id, ['name' => ['en' => 'Updated product'], 'sku' => $own->sku,
            'status' => true, 'min_stock_alert' => 0])->assertRedirect('/en/products');
        $before = $this->state();
        $this->get('/en/products/edit/'.$foreign->id)->assertForbidden();
        $this->putJson('/en/products/'.$foreign->id, [])->assertForbidden();
        $this->deleteJson('/tables/inventory-products/'.$foreign->id)->assertForbidden();
        $this->get('/en/product-consumptions')->assertForbidden();
        $this->get('/en/product-consumptions/lookup')->assertForbidden();
        $this->postJson('/en/product-consumptions', ['products' => [$this->consumptionPayload($own)]])->assertForbidden();
        $this->assertSame($before, $this->state());
        $this->patchJson('/tables/inventory-products/'.$own->id.'/toggle-active', ['column' => 'status'])->assertOk();
        $this->delete('/en/products/'.$own->id)->assertRedirect('/en/products');
        $this->assertSoftDeleted($own);
    }

    public function test_consumption_can_select_own_products_without_catalog_access_and_redirects_to_its_own_list(): void
    {
        $own = $this->product();
        $foreign = $this->product($this->other);
        $this->grant(['stock.adjust']);
        $this->get('/en/products')->assertForbidden();
        $this->get('/en/product-consumptions')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('inventoryCapabilities.products', false)->where('inventoryCapabilities.consumption', true)->etc());
        $this->get('/en/product-consumptions/create')->assertOk();
        $this->getJson('/en/product-consumptions/lookup')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $own->id);
        $this->getJson('/en/product-consumptions/lookup?search='.$foreign->sku)->assertOk()->assertJsonCount(0);
        $this->get('/en/product-consumptions/create?product_ids[]='.$foreign->id)->assertForbidden();
        $before = $this->state();
        $this->deleteJson('/tables/inventory-products/'.$own->id)->assertForbidden();
        $this->patchJson('/tables/inventory-products/'.$own->id.'/toggle-active', ['column' => 'status'])->assertForbidden();
        $this->assertSame($before, $this->state());
        $this->post('/en/product-consumptions', ['products' => [$this->consumptionPayload($own)]])
            ->assertRedirect('/en/product-consumptions');
        $this->assertEquals(3, $own->warehouseStocks()->sole()->quantity);
        $this->assertDatabaseHas('product_consumptions', ['product_id' => $own->id, 'consumption_quantity' => 2]);
    }

    public function test_consumption_rolls_back_prior_items_when_a_later_item_belongs_to_another_gym(): void
    {
        $own = $this->product();
        $foreign = $this->product($this->other);
        $this->grant(['stock.adjust']);
        $before = $this->state();
        $this->postJson('/en/product-consumptions', ['products' => [$this->consumptionPayload($own), $this->consumptionPayload($foreign)]])
            ->assertForbidden();
        $this->assertSame($before, $this->state());
    }

    public function test_malformed_foreign_stock_is_hidden_and_cannot_be_consumed(): void
    {
        $own = $this->product();
        $foreignWarehouse = $this->warehouse($this->other);
        $own->warehouseStocks()->sole()->update(['warehouse_id' => $foreignWarehouse->id]);
        $this->grant(['stock.adjust']);
        $this->getJson('/en/product-consumptions/lookup')->assertOk()->assertJsonCount(0, '0.warehouse_stocks');
        $before = $this->state();
        $this->postJson('/en/product-consumptions', ['products' => [$this->consumptionPayload($own)]])->assertForbidden();
        $this->assertSame($before, $this->state());
    }

    public function test_module_and_permission_changes_revoke_all_four_sections_and_old_product_view_does_not_grant_management(): void
    {
        $this->grant(['products.view']);
        $this->get('/en/products')->assertForbidden();
        $this->grant(array_values(InventoryAccessService::PERMISSIONS));
        $this->assertNotContains(false, app(InventoryAccessService::class)->capabilities($this->actor));
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'inventory')->update(['enabled' => false]);
        $this->assertSame(array_fill_keys(array_keys(InventoryAccessService::PERMISSIONS), false), app(InventoryAccessService::class)->capabilities($this->actor));
        foreach (['warehouse/list', 'categories', 'products', 'product-consumptions', 'product-consumptions/lookup'] as $path) {
            $this->get('/en/'.$path)->assertForbidden();
        }
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'inventory')->update(['enabled' => true]);
        $this->grant(['stock.adjust']);
        $this->assertSame(['consumption'], array_keys(array_filter(app(InventoryAccessService::class)->capabilities($this->actor))));
    }

    public function test_new_batch_receipts_require_product_access_and_never_change_a_foreign_gym(): void
    {
        $own = $this->product(); $foreign = $this->product($this->other);
        $url = '/en/products/'.$own->id.'/receive';
        $warehouse = $own->warehouseStocks()->sole()->warehouse_id;
        $payload = ['warehouse_id' => $warehouse, 'quantity' => 2];
        $this->get($url)->assertForbidden();
        $this->postJson($url, $payload)->assertForbidden();
        $this->grant(['products.access']);
        $this->get($url)->assertOk();
        $this->post($url, $payload)->assertRedirect();
        $this->assertSame(7.0, (float) $own->warehouseStocks()->sole()->quantity);
        $this->assertSame(1, $own->batches()->count());
        $this->get('/en/products/'.$foreign->id.'/receive')->assertForbidden();
        $this->postJson('/en/products/'.$foreign->id.'/receive', ['warehouse_id' => $foreign->warehouseStocks()->sole()->warehouse_id, 'quantity' => 2])->assertForbidden();
        $this->assertSame(5.0, (float) $foreign->warehouseStocks()->sole()->quantity);
        $draft = $this->draft();
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'],
            ['accountant' => [...$draft['roles']['accountant']['permissions'], 'products.access']], $draft['uuid']);
        $this->actingAs($this->employee('accountant'))->post($url, $payload)->assertRedirect();
        $this->assertSame(9.0, (float) $own->warehouseStocks()->sole()->quantity);
        $this->actingAs($this->actor);
        $this->grant([]);
        $this->postJson($url, $payload)->assertForbidden();
        $this->assertSame(2, $own->batches()->count());
    }

    public function test_catalog_selection_options_use_separate_page_numbers(): void
    {
        $this->grant(['products.access']);
        $warehouse = $this->warehouse($this->gym);
        $category = $this->category($this->gym);
        $this->get('/en/products?page=2&per_page=10')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('warehouses.data', 1)->where('warehouses.data.0.id', $warehouse->id)
            ->has('categories.data', 1)->where('categories.data.0.id', $category->id)->etc());
    }

    private function product(?Gym $gym = null): InventoryProduct
    {
        $gym ??= $this->gym;
        $root = $this->category($gym);
        $child = $this->category($gym, $root);
        $warehouse = $this->warehouse($gym);
        $unit = MeasurementUnit::query()->firstOrCreate(['code' => 'pcs'], ['name' => 'Pieces', 'type' => 'count', 'status' => true]);
        $product = InventoryProduct::query()->create(['gym_id' => $gym->id, 'category_id' => $root->id,
            'sub_category_id' => $child->id, 'measurement_unit_id' => $unit->id, 'sku' => 'SKU-'.random_int(100000, 999999),
            'status' => true, 'default_purchase_price' => 10, 'is_qr_type' => false]);
        $product->translations()->create(['locale' => 'en', 'name' => $product->sku]);
        $product->warehouseStocks()->create(['gym_id' => $gym->id, 'warehouse_id' => $warehouse->id,
            'quantity' => 5, 'reserved_quantity' => 0, 'average_cost' => 10]);
        return $product;
    }

    private function consumptionPayload(InventoryProduct $product): array
    {
        return ['id' => $product->id, 'quantity' => 2, 'available_quantity' => 5, 'purchase_price' => 20, 'sale_price' => 0];
    }

    private function grant(array $permissions): void
    {
        $draft = $this->draft();
        $other = array_values(array_diff($draft['roles']['admin']['permissions'], array_values(InventoryAccessService::PERMISSIONS)));
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'],
            ['admin' => [...$other, ...$permissions]], $draft['uuid']);
    }

    private function warehouse(?Gym $gym = null): Warehouse
    {
        return Warehouse::query()->create(['gym_id' => ($gym ?? $this->gym)->id, 'name' => 'Warehouse', 'type' => 'main', 'status' => true]);
    }

    private function category(?Gym $gym = null, ?InventoryCategory $parent = null): InventoryCategory
    {
        $category = InventoryCategory::query()->create(['gym_id' => ($gym ?? $this->gym)->id, 'parent_id' => $parent?->id, 'status' => true]);
        $category->translations()->create(['locale' => 'en', 'name' => 'Category '.$category->id]);
        return $category;
    }

    private function warehousePayload(): array
    {
        return ['name' => 'New warehouse', 'type' => 'main', 'status' => true];
    }

    private function categoryPayload(?InventoryCategory $parent = null): array
    {
        return ['type' => $parent ? 'subcategory' : 'category', 'parent_id' => $parent?->id,
            'status' => true, 'translations' => ['en' => ['name' => 'New category']]];
    }

    private function state(): string
    {
        return json_encode(array_map(fn ($table) => DB::table($table)->get(), ['warehouses', 'inventory_categories',
            'inventory_category_translations', 'inventory_products', 'warehouse_stocks', 'product_consumptions', 'gym_modules', 'gym_role_drafts',
            'gym_role_publications', 'roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'activity_logs']), JSON_THROW_ON_ERROR);
    }
    private function draft(): array
    {
        return app(GymRoleDraftSnapshot::class)->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole());
    }

    private function employee(string $role, ?Gym $gym = null): User
    {
        $gym ??= $this->gym;
        $user = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $roleId = DB::table('roles')->where('team_id', $gym->id)->where('name', $role)->value('id');
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $gym->id]);
        return $user;
    }

    private function maintenance(bool $active): void
    {
        $mode = Mockery::mock(MaintenanceMode::class);
        $mode->shouldReceive('active')->andReturn($active);
        $this->app->instance(MaintenanceMode::class, $mode);
    }
}
