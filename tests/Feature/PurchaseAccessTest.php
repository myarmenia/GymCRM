<?php

namespace Tests\Feature;

use App\Models\{Gym, GymModule, HdmConfig, HdmOperation, InventoryCategory, InventoryProduct, MeasurementUnit, PaymentMethod, Person, Purchase, PurchaseItem, PurchaseRefund, User, Warehouse, WarehouseStock};
use App\Repositories\Purchase\PurchaseRepository;
use App\Services\Access\{GymRoleDraftService, GymRolePublicationService, PurchaseAccessService};
use App\Services\Hdm\{HdmOperationService, HdmPurchaseReturnService};
use App\Services\Purchase\PurchaseService;
use App\Support\Access\GymRoleDraftSnapshot;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, DB};
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PurchaseAccessTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;
    private Gym $other;
    private User $owner;
    private User $super;
    private User $actor;
    private PaymentMethod $cash;
    private array $own;
    private array $foreign;

    protected function setUp(): void
    {
        parent::setUp(); $this->withoutVite(); Bus::fake();
        config()->set(['sync.enabled' => false, 'permission.teams' => false]);
        $this->seed(RoleSeeder::class);
        $this->gym = Gym::create(['name' => 'Own sales gym']);
        $this->other = Gym::create(['name' => 'Foreign sales gym']);
        $this->owner = User::factory()->create(['gym_id' => null, 'active' => true]); $this->owner->assignRole('owner');
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            GymModule::create(['gym_id' => $gym->id, 'module_key' => 'inventory', 'enabled' => true]);
        }
        $this->maintenance(true); config()->set('permission.teams', true); app(PermissionRegistrar::class)->teams = true;
        foreach ([$this->gym, $this->other] as $gym) {
            $publisher = app(GymRolePublicationService::class); $publisher->publish($gym->uuid, $publisher->plan($gym->uuid)['fingerprint']);
        }
        $this->super = $this->employee('super_admin'); $this->actor = $this->employee('admin');
        $this->cash = PaymentMethod::create(['slug' => 'cash']);
        $this->own = $this->fixture($this->gym, 'Own'); $this->foreign = $this->fixture($this->other, 'Foreign');
        $this->maintenance(false); $this->actingAs($this->actor);
    }

    protected function tearDown(): void
    {
        config()->set('permission.teams', false); app(PermissionRegistrar::class)->teams = false;
        app(PermissionRegistrar::class)->setPermissionsTeamId(null); parent::tearDown();
    }

    public function test_editor_adds_three_translated_inventory_rows_without_read_writes_or_automatic_grants(): void
    {
        $before = $this->state();
        foreach (['en', 'hy', 'ru'] as $locale) {
            $this->actingAs($this->super)->get('/'.$locale.'/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
                ->has('permissions', 70)->where('permissions', function ($rows) {
                    $items = collect($rows)->whereIn('key', array_values(PurchaseAccessService::PERMISSIONS));
                    return $items->pluck('key')->all() === array_values(PurchaseAccessService::PERMISSIONS)
                        && $items->every(fn ($row) => $row['module'] === 'inventory' && $row['label'] !== $row['key']);
                })->etc());
        }
        $this->assertSame($before, $this->state());
        $this->assertSame(['staff'], config('access_role_template.modules'));
        foreach ($this->draft()['roles'] as $role) $this->assertSame([], array_intersect(array_values(PurchaseAccessService::PERMISSIONS), $role['permissions']));
    }

    public function test_existing_inventory_configuration_opens_without_writes_and_expands_only_after_explicit_save(): void
    {
        $current = config('access.modules.inventory'); $old = $current;
        foreach (['permissions', 'editor_permissions'] as $field) $old[$field] = array_values(array_diff($old[$field], ['products.sales.view']));
        config()->set('access.modules.inventory', $old);
        $this->grant(['products.access', 'products.sell', 'products.refund']);
        $historical = $this->draft();
        config()->set('access.modules.inventory', $current); $before = $this->state();
        $this->actingAs($this->super)->get('/en/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('readProblem', null)->has('permissions', 70)->has('roles', 8)->etc());
        $this->assertSame($before, $this->state());
        $decoded = $this->draft(); $this->assertSame($historical, $decoded);
        $this->actingAs($this->actor)->get('/en/purchase/history')->assertForbidden();
        $this->grant(array_values(PurchaseAccessService::PERMISSIONS));
        $saved = $this->draft(); $this->assertSame($historical['version'] + 1, $saved['version']);
        $this->assertContains('products.sales.view', $saved['roles']['admin']['permissions']);
        foreach ($historical['revision_history'] as $version => $hash) $this->assertSame($hash, $saved['revision_history'][$version]);
        $this->get('/en/purchase/history')->assertOk();
    }

    public static function grants(): array
    {
        return ['none' => [[], false, false, false], 'view' => [['view'], true, false, false],
            'sell alone' => [['sell'], false, true, false], 'refund alone' => [['refund'], false, false, false],
            'sell and refund without history' => [['sell', 'refund'], false, true, false],
            'sell' => [['view', 'sell'], true, true, false], 'refund' => [['view', 'refund'], true, false, true],
            'all' => [['view', 'sell', 'refund'], true, true, true]];
    }

    #[DataProvider('grants')]
    public function test_http_actions_use_saved_permissions_and_only_refund_requires_history(array $actions, bool $view, bool $sell, bool $refund): void
    {
        $this->grant(array_map(fn ($a) => PurchaseAccessService::PERMISSIONS[$a], $actions));
        $this->assertSame(compact('view', 'sell', 'refund'), app(PurchaseAccessService::class)->capabilities($this->actor));
        $this->get('/en/purchase/history')->assertStatus($view ? 200 : 403);
        $this->get('/en/purchase')->assertStatus($sell ? 200 : 403);
        $this->postJson('/en/purchase/sell', $this->salePayload())->assertStatus($sell ? 201 : 403);
        $this->assertSame($sell ? 9.0 : 10.0, (float) $this->own['stock']->fresh()->quantity);
        $this->postJson('/en/purchase/'.$this->own['purchase']->id.'/refund', $this->refundPayload())->assertStatus($refund ? 200 : 403);
        $this->assertDatabaseCount('purchase_refunds', $refund ? 1 : 0);
        $this->assertSame(10.0 - ($sell ? 1 : 0) + ($refund ? 1 : 0), (float) $this->own['stock']->fresh()->quantity);
    }

    public function test_view_scopes_history_and_options_and_does_not_expose_fiscal_credentials_or_refund_actions(): void
    {
        $this->grant(['products.sales.view']); $before = $this->state();
        $this->get('/en/purchase/history?gym_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('purchases.data', 1)->where('purchases.data.0.id', $this->own['purchase']->id)
            ->where('purchases.data.0.can_refund', false)->has('peoples', 1)->has('warehouses', 1)
            ->where('gateway', [])->where('purchaseCapabilities', ['view' => true, 'sell' => false, 'refund' => false])->etc());
        $this->get('/en/purchase/history?warehouse_id='.$this->foreign['warehouse']->id)->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('purchases.data', 0)->etc());
        $this->assertSame($before, $this->state());
    }

    public function test_revoking_history_keeps_sales_available_and_revokes_refunds(): void
    {
        $this->grant(array_values(PurchaseAccessService::PERMISSIONS));
        $this->get('/en/purchase/history')->assertOk();
        $this->grant(['products.sell', 'products.refund']);
        $before = $this->state();
        $this->get('/en/purchase')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('purchaseCapabilities', ['view' => false, 'sell' => true, 'refund' => false])->etc());
        $this->get('/en/purchase/history')->assertForbidden();
        $this->postJson('/en/purchase/'.$this->own['purchase']->id.'/refund', $this->refundPayload())->assertForbidden();
        $this->assertSame($before, $this->state());
        $this->postJson('/en/purchase/sell', $this->salePayload())->assertCreated();
        $this->assertSame(9.0, (float) $this->own['stock']->fresh()->quantity);
    }

    public function test_sale_form_scopes_categories_children_products_and_customers_without_catalog_management(): void
    {
        $this->grant(['products.sell']);
        $this->foreign['child']->update(['parent_id' => $this->own['category']->id]);
        $this->get('/en/purchase?gym_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('products.data', 1)->has('categories', 1)->has('categories.0.children', 1)->has('peoples', 1)
            ->where('categories.0.id', $this->own['category']->id)->where('categories.0.children.0.id', $this->own['child']->id)
            ->where('purchaseCapabilities', ['view' => false, 'sell' => true, 'refund' => false])
            ->where('inventoryCapabilities.products', false)->etc());
        $before = $this->state();
        $this->postJson('/en/purchase/sell', [...$this->salePayload(), 'person_id' => $this->foreign['person']->id])->assertUnprocessable();
        $this->postJson('/en/purchase/sell', [...$this->salePayload(), 'items' => [['product_id' => $this->foreign['product']->id,
            'quantity' => 1, 'price' => 100, 'total' => 100]]])->assertUnprocessable();
        $this->assertSame($before, $this->state());
    }

    public function test_foreign_sales_refunds_and_submitted_service_gym_or_operator_ids_are_rejected_before_writes(): void
    {
        $this->grant(array_values(PurchaseAccessService::PERMISSIONS)); $before = $this->state();
        $this->postJson('/en/purchase/'.$this->foreign['purchase']->id.'/refund', $this->refundPayload())->assertNotFound();
        $refund = PurchaseRefund::create(['purchase_id' => $this->foreign['purchase']->id, 'payment_method_id' => $this->cash->id,
            'refunded_by' => $this->actor->id, 'amount' => 100, 'refunded_at' => now()]);
        $this->postJson('/en/purchase/refunds/'.$refund->id.'/retry-hdm')->assertNotFound(); $refund->delete();
        $this->forbidden(fn () => app(PurchaseService::class)->sell($this->salePayload(), $this->other->id, $this->actor->id));
        $this->forbidden(fn () => app(PurchaseService::class)->sell($this->salePayload(), $this->gym->id, $this->super->id));
        $this->forbidden(fn () => app(PurchaseService::class)->getHistoryData('en', $this->other->id));
        $this->forbidden(fn () => app(PurchaseRepository::class)->paginateHistory($this->other->id, 'en'));
        $this->assertSame($before, $this->state());
    }

    public function test_malformed_cross_gym_history_references_are_hidden_and_cannot_be_refunded(): void
    {
        $this->grant(array_values(PurchaseAccessService::PERMISSIONS));
        $this->own['purchase']->update(['people_id' => $this->foreign['person']->id, 'warehouse_id' => $this->foreign['warehouse']->id]);
        $this->own['item']->update(['product_id' => $this->foreign['product']->id]);
        $this->get('/en/purchase/history')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('purchases.data', 1)->where('purchases.data.0.person', null)->where('purchases.data.0.warehouse', null)
            ->where('purchases.data.0.items.0.product_name', '-')->where('purchases.data.0.items.0.sku', null)->etc());
        $before = $this->state();
        $this->postJson('/en/purchase/'.$this->own['purchase']->id.'/refund', $this->refundPayload())->assertUnprocessable();
        $this->assertSame($before, $this->state());
        $this->own['purchase']->update(['warehouse_id' => $this->own['warehouse']->id]); $before = $this->state();
        $this->postJson('/en/purchase/'.$this->own['purchase']->id.'/refund', $this->refundPayload())->assertUnprocessable();
        $this->assertSame($before, $this->state());
    }

    public function test_retry_hdm_requires_refund_right_and_does_not_repeat_money_or_stock_changes(): void
    {
        $refund = PurchaseRefund::create(['purchase_id' => $this->own['purchase']->id, 'payment_method_id' => $this->cash->id,
            'refunded_by' => $this->actor->id, 'amount' => 100, 'refunded_at' => now()]);
        $this->mock(HdmPurchaseReturnService::class)->shouldReceive('prepare')->once()->andReturn(['success' => true, 'need_print' => false]);
        $this->grant(['products.sales.view', 'products.sell']); $before = $this->state();
        $this->postJson('/en/purchase/refunds/'.$refund->id.'/retry-hdm')->assertForbidden(); $this->assertSame($before, $this->state());
        $this->grant(['products.sales.view', 'products.refund']); $before = $this->state();
        $this->postJson('/en/purchase/refunds/'.$refund->id.'/retry-hdm')->assertOk(); $this->assertSame($before, $this->state());
    }

    public function test_fiscal_callbacks_require_the_correct_action_and_device_gym(): void
    {
        $device = HdmConfig::create(['gym_id' => $this->gym->id, 'name' => 'Test', 'ip' => '127.0.0.1', 'port' => 8080, 'password' => 'test', 'status' => true]);
        $operation = HdmOperation::create(['operationable_type' => Purchase::class, 'operationable_id' => $this->own['purchase']->id,
            'user_id' => $this->actor->id, 'hdm_config_id' => $device->id, 'transaction_type' => 'sale', 'status' => 'pending']);
        $this->mock(HdmOperationService::class)->shouldReceive('updateStatus')->twice()->andReturn(['success' => true, 'message' => 'test']);
        $input = ['operation_id' => $operation->id, 'status' => 'success'];
        $this->grant(['products.sales.view']); $this->postJson('/en/hdm/update-operation-status', $input)->assertForbidden();
        $this->grant(['products.sell']); $this->postJson('/en/hdm/update-operation-status', $input)->assertOk();
        $refund = PurchaseRefund::create(['purchase_id' => $this->own['purchase']->id, 'payment_method_id' => $this->cash->id,
            'refunded_by' => $this->actor->id, 'amount' => 100, 'refunded_at' => now()]);
        $operation->update(['operationable_type' => PurchaseRefund::class, 'operationable_id' => $refund->id, 'transaction_type' => 'refund']);
        $this->postJson('/en/hdm/update-operation-status', $input)->assertForbidden();
        $this->grant(['products.refund']); $this->postJson('/en/hdm/update-operation-status', $input)->assertForbidden();
        $this->grant(['products.sales.view', 'products.refund']); $this->postJson('/en/hdm/update-operation-status', $input)->assertOk();
        DB::table('hdm_configs')->where('id', $device->id)->update(['gym_id' => $this->other->id]); $this->postJson('/en/hdm/update-operation-status', $input)->assertForbidden();
        DB::table('hdm_configs')->where('id', $device->id)->update(['gym_id' => $this->gym->id]); $operation->update(['transaction_type' => 'sale']);
        $this->postJson('/en/hdm/update-operation-status', $input)->assertForbidden();
    }

    public function test_module_disable_revocation_and_inactive_identity_block_routes_and_lock_role_changes(): void
    {
        $this->grant(array_values(PurchaseAccessService::PERMISSIONS));
        GymModule::where('gym_id', $this->gym->id)->update(['enabled' => false]); $draft = $this->draft(); $before = $this->state();
        $this->get('/en/purchase/history')->assertForbidden(); $this->get('/en/purchase')->assertForbidden();
        $this->postJson('/en/purchase/sell', $this->salePayload())->assertForbidden();
        $this->postJson('/en/purchase/'.$this->own['purchase']->id.'/refund', $this->refundPayload())->assertForbidden();
        $this->actingAs($this->super)->patchJson('/en/gym/'.$this->gym->id.'/roles', ['version' => $draft['version'],
            'draft_uuid' => $draft['uuid'], 'roles' => ['admin' => []]])->assertUnprocessable()->assertJsonValidationErrors('roles.admin');
        $this->assertSame($before, $this->state()); $this->actingAs($this->actor);
        GymModule::where('gym_id', $this->gym->id)->update(['enabled' => true]);
        $stale = clone $this->actor; $stale->gym_id = $this->other->id;
        $this->assertTrue(app(PurchaseAccessService::class)->capabilities($stale)['view']);
        $this->grant([]); $this->get('/en/purchase/history')->assertForbidden();
        $this->grant(array_values(PurchaseAccessService::PERMISSIONS)); User::whereKey($this->actor->id)->update(['active' => false]);
        $this->get('/en/purchase/history')->assertForbidden();
        $this->forbidden(fn () => app(PurchaseService::class)->sell($this->salePayload(), $this->gym->id, $this->actor->id));
    }

    public function test_newly_granted_roles_are_not_restricted_by_old_cashier_role_lists(): void
    {
        foreach (['trainer', 'founder', 'super_admin'] as $role) {
            $this->grant(array_values(PurchaseAccessService::PERMISSIONS), $role);
            $user = $role === 'super_admin' ? $this->super : $this->employee($role);
            $this->actingAs($user)->get('/en/purchase')->assertOk();
            $this->get('/en/purchase/history')->assertOk()->assertInertia(fn (Assert $p) => $p->where('purchaseCapabilities.refund', true)->etc());
        }
    }

    private function fixture(Gym $gym, string $prefix): array
    {
        $warehouse = Warehouse::create(['gym_id' => $gym->id, 'name' => $prefix.' cashier', 'type' => 'cashier']);
        $category = InventoryCategory::create(['gym_id' => $gym->id, 'status' => true]);
        $child = InventoryCategory::create(['gym_id' => $gym->id, 'parent_id' => $category->id, 'status' => true]);
        foreach ([$category, $child] as $c) $c->translations()->create(['locale' => 'en', 'name' => $prefix.' category']);
        $unit = MeasurementUnit::firstOrCreate(['code' => 'pcs'], ['name' => 'Pieces', 'type' => 'count', 'status' => true]);
        $product = InventoryProduct::create(['gym_id' => $gym->id, 'category_id' => $category->id, 'sub_category_id' => $child->id,
            'measurement_unit_id' => $unit->id, 'sku' => $prefix.'-SKU', 'default_purchase_price' => 50, 'default_sale_price' => 100, 'status' => true]);
        $product->translations()->create(['locale' => 'en', 'name' => $prefix.' product']);
        $stock = WarehouseStock::create(['gym_id' => $gym->id, 'warehouse_id' => $warehouse->id, 'inventory_product_id' => $product->id,
            'quantity' => 10, 'reserved_quantity' => 0, 'average_cost' => 50]);
        $person = Person::create(['name' => $prefix.' customer', 'type' => 'visitor']); $person->gyms()->attach($gym->id);
        $purchase = Purchase::create(['gym_id' => $gym->id, 'warehouse_id' => $warehouse->id, 'people_id' => $person->id,
            'user_id' => $this->actor->id, 'token' => (string) Str::uuid(), 'subtotal' => 200, 'total' => 200,
            'status' => 'completed', 'payment_method_id' => $this->cash->id, 'is_hdm' => false]);
        $item = PurchaseItem::create(['purchase_id' => $purchase->id, 'purchase_token' => $purchase->token, 'product_id' => $product->id,
            'quantity' => 2, 'unit_price' => 100, 'discount_percent' => 0, 'discount_amount' => 0, 'final_price' => 200]);
        return compact('warehouse', 'category', 'child', 'product', 'stock', 'person', 'purchase', 'item');
    }

    private function salePayload(): array
    {
        return ['is_hdm' => false, 'person_id' => $this->own['person']->id, 'payment_method_id' => $this->cash->id,
            'subtotal' => 100, 'total' => 100, 'discount_percent' => 0, 'cash_received' => 100, 'items' => [['product_id' => $this->own['product']->id, 'quantity' => 1, 'price' => 100, 'total' => 100]]];
    }
    private function refundPayload(): array { return ['payment_method_id' => $this->cash->id, 'items' => [['purchase_item_id' => $this->own['item']->id, 'quantity' => 1]]]; }
    private function draft(): array { return app(GymRoleDraftSnapshot::class)->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole()); }
    private function grant(array $permissions, string $role = 'admin'): void
    {
        $draft = $this->draft(); $keep = array_values(array_diff($draft['roles'][$role]['permissions'], array_values(PurchaseAccessService::PERMISSIONS)));
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'], [$role => [...$keep, ...$permissions]], $draft['uuid']);
    }
    private function employee(string $role): User
    {
        $user = User::factory()->create(['gym_id' => $this->gym->id, 'active' => true]);
        DB::table('model_has_roles')->insert(['role_id' => DB::table('roles')->where('team_id', $this->gym->id)->where('name', $role)->value('id'),
            'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $this->gym->id]); return $user;
    }
    private function state(): string
    {
        return json_encode(array_map(fn ($t) => DB::table($t)->get(), ['gym_modules', 'gym_role_drafts', 'gym_role_publications', 'roles', 'permissions',
            'role_has_permissions', 'model_has_roles', 'purchases', 'purchase_items', 'purchase_refunds', 'purchase_refund_items', 'warehouse_stocks', 'financial_transactions', 'hdm_operations']), JSON_THROW_ON_ERROR);
    }
    private function forbidden(callable $operation): void
    {
        try { $operation(); $this->fail('Expected denied access'); } catch (HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
    }
    private function maintenance(bool $active): void
    {
        $mode = Mockery::mock(MaintenanceMode::class); $mode->shouldReceive('active')->andReturn($active); $this->app->instance(MaintenanceMode::class, $mode);
    }
}
