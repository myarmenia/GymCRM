<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\InventoryCategory;
use App\Models\InventoryProduct;
use App\Models\MeasurementUnit;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductSalePriceByWarehouseTest extends TestCase
{
    use RefreshDatabase;

    public function test_initial_product_quantity_is_limited_to_30(): void
    {
        [$payload, $gym] = $this->productPayload();
        $warehouse = Warehouse::query()->create(['gym_id' => $gym->id, 'name' => 'Main', 'type' => 'main']);
        $payload['warehouse_id'] = $warehouse->id;

        $this->post(route('products.store', ['locale' => 'en']), [
            ...$payload, 'quantity' => 30,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->post(route('products.store', ['locale' => 'en']), [
            ...$payload, 'sku' => 'MAIN-2', 'quantity' => 31,
        ])->assertSessionHasErrors('quantity');

        $this->assertSame(1, InventoryProduct::query()->count());
        $this->assertSame(30.0, (float) InventoryProduct::query()->sole()->warehouseStocks()->sole()->quantity);
    }

    public function test_sku_can_be_empty_for_multiple_products_and_removed_on_edit(): void
    {
        [$payload, $gym] = $this->productPayload();
        $warehouse = Warehouse::query()->create([
            'gym_id' => $gym->id, 'name' => 'Main', 'type' => 'main',
        ]);
        $payload['warehouse_id'] = $warehouse->id;

        $this->post(route('products.store', ['locale' => 'en']), [
            ...$payload, 'sku' => '',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('products.store', ['locale' => 'en']), [
            ...$payload, 'sku' => null,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, InventoryProduct::query()->whereNull('sku')->count());

        $this->post(route('products.store', ['locale' => 'en']), $payload)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('products.store', ['locale' => 'en']), $payload)
            ->assertSessionHasErrors('sku');
        $product = InventoryProduct::query()->where('sku', 'MAIN-1')->sole();
        $this->put(route('products.update', ['locale' => 'en', 'id' => $product->id]), [
            'name' => ['en' => 'Without SKU'],
            'sku' => '',
            'min_stock_alert' => 0,
            'status' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($product->fresh()->sku);
        $this->assertSame(3, InventoryProduct::query()->whereNull('sku')->count());
    }

    public function test_main_warehouse_does_not_require_or_store_a_sale_price(): void
    {
        [$payload, $gym] = $this->productPayload();
        $warehouse = Warehouse::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Main',
            'type' => 'main',
        ]);

        $this->post(route('products.store', ['locale' => 'en']), [
            ...$payload,
            'warehouse_id' => $warehouse->id,
        ])->assertRedirect();

        $this->assertNull(InventoryProduct::query()->sole()->default_sale_price);

        $this->post(route('products.store', ['locale' => 'en']), [
            ...$payload,
            'sku' => 'MAIN-2',
            'warehouse_id' => $warehouse->id,
            'default_sale_price' => 999,
        ])->assertRedirect();

        $this->assertNull(InventoryProduct::query()->where('sku', 'MAIN-2')->sole()->default_sale_price);
    }

    public function test_sales_warehouse_requires_sale_price_and_checks_purchase_price(): void
    {
        [$payload, $gym] = $this->productPayload();
        $warehouse = Warehouse::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Sales',
            'type' => 'cashier',
        ]);
        $payload['warehouse_id'] = $warehouse->id;

        $this->post(route('products.store', ['locale' => 'en']), $payload)
            ->assertSessionHasErrors('default_sale_price');

        $this->post(route('products.store', ['locale' => 'en']), [
            ...$payload,
            'default_sale_price' => 5,
        ])->assertSessionHasErrors('default_purchase_price');

        $this->post(route('products.store', ['locale' => 'en']), [
            ...$payload,
            'default_sale_price' => 15,
        ])->assertRedirect();

        $this->assertEquals(15, InventoryProduct::query()->sole()->default_sale_price);
    }

    public function test_edit_keeps_inventory_values_and_allows_descriptive_changes(): void
    {
        [$payload, $gym] = $this->productPayload();
        $warehouse = Warehouse::query()->create([
            'gym_id' => $gym->id, 'name' => 'Sales', 'type' => 'cashier',
        ]);
        $payload['warehouse_id'] = $warehouse->id;
        $payload['default_sale_price'] = 15;
        $this->post(route('products.store', ['locale' => 'en']), $payload)
            ->assertRedirect()->assertSessionHasNoErrors();
        $product = InventoryProduct::query()->sole();

        $this->put(route('products.update', ['locale' => 'en', 'id' => $product->id]), [
            'name' => ['en' => 'Renamed product'],
            'description' => ['en' => 'Updated description'],
            'sku' => 'EDITED',
            'barcode' => '123456',
            'adg_code' => '47.01',
            'min_stock_alert' => 1,
            'status' => false,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame('EDITED', $product->sku);
        $this->assertSame('123456', $product->barcode);
        $this->assertSame('47.01', $product->adg_code);
        $this->assertFalse($product->status);
        $this->assertSame('Renamed product', $product->translations()->where('locale', 'en')->value('name'));
        $this->assertSame('Updated description', $product->translations()->where('locale', 'en')->value('description'));
        $this->assertSame($payload['category_id'], $product->category_id);
        $this->assertSame($payload['sub_category_id'], $product->sub_category_id);
        $this->assertSame($payload['measurement_unit_id'], $product->measurement_unit_id);
        $this->assertEquals(10, $product->default_purchase_price);
        $this->assertEquals(15, $product->default_sale_price);
        $this->assertSame($warehouse->id, $product->warehouseStocks()->sole()->warehouse_id);
        $this->assertEquals(5, $product->warehouseStocks()->sole()->quantity);
        $this->assertEquals(0, $product->warehouseStocks()->sole()->reserved_quantity);
    }

    public function test_edit_rejects_inventory_and_qr_changes(): void
    {
        [$payload, $gym] = $this->productPayload();
        $warehouse = Warehouse::query()->create([
            'gym_id' => $gym->id, 'name' => 'Sales', 'type' => 'cashier',
        ]);
        $other = Warehouse::query()->create([
            'gym_id' => $gym->id, 'name' => 'Other', 'type' => 'main',
        ]);
        $payload['warehouse_id'] = $warehouse->id;
        $payload['default_sale_price'] = 15;
        $this->post(route('products.store', ['locale' => 'en']), $payload)
            ->assertRedirect()->assertSessionHasNoErrors();
        $product = InventoryProduct::query()->sole();
        $locked = [
            'category_id' => $payload['sub_category_id'],
            'sub_category_id' => $payload['category_id'],
            'measurement_unit_id' => $payload['measurement_unit_id'] + 1,
            'warehouse_id' => $other->id,
            'quantity' => 99,
            'reserved_quantity' => 2,
            'default_purchase_price' => 12,
            'default_sale_price' => 25,
            'average_cost' => 12,
            'is_qr_type' => true,
            'qr_codes' => ['NEW-QR'],
        ];

        $this->put(route('products.update', ['locale' => 'en', 'id' => $product->id]), [
            'name' => ['en' => 'Rejected name'],
            'sku' => 'REJECTED',
            'adg_code' => '47.00',
            'min_stock_alert' => 1,
            'status' => true,
            ...$locked,
        ])->assertSessionHasErrors(array_keys($locked));

        $product->refresh();
        $this->assertSame('MAIN-1', $product->sku);
        $this->assertSame($payload['category_id'], $product->category_id);
        $this->assertSame($warehouse->id, $product->warehouseStocks()->sole()->warehouse_id);
        $this->assertEquals(5, $product->warehouseStocks()->sole()->quantity);
        $this->assertEquals(15, $product->default_sale_price);
        $this->assertFalse($product->is_qr_type);
    }

    private function productPayload(): array
    {
        $gym = Gym::query()->create(['name' => 'Product gym']);
        $user = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $user->assignRole(Role::query()->firstOrCreate([
            'name' => 'sales_manager',
            'guard_name' => 'web',
            'g_name' => 'sales_manager',
        ]));
        $this->actingAs($user);

        $category = InventoryCategory::query()->create([
            'gym_id' => $gym->id,
            'status' => true,
        ]);
        $subcategory = InventoryCategory::query()->create([
            'gym_id' => $gym->id,
            'parent_id' => $category->id,
            'status' => true,
        ]);
        $unit = MeasurementUnit::query()->create([
            'code' => 'pcs',
            'name' => 'Pieces',
            'type' => 'count',
            'status' => true,
        ]);

        return [[
            'category_id' => $category->id,
            'sub_category_id' => $subcategory->id,
            'measurement_unit_id' => $unit->id,
            'name' => ['en' => 'Test product'],
            'sku' => 'MAIN-1',
            'adg_code' => '47.00',
            'is_qr_type' => false,
            'default_purchase_price' => 10,
            'min_stock_alert' => 0,
            'status' => true,
            'quantity' => 5,
            'reserved_quantity' => 0,
        ], $gym];
    }
}
