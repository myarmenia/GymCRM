<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\InventoryProduct;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InventoryProductBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_batch_quantity_is_limited_to_30(): void
    {
        [$product, $warehouse, $user] = $this->fixture(false);
        $url = route('products.batches.store', ['locale' => 'en', 'id' => $product->id]);

        $this->actingAs($user)->post($url, [
            'warehouse_id' => $warehouse->id, 'quantity' => 30,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($user)->post($url, [
            'warehouse_id' => $warehouse->id, 'quantity' => 31,
        ])->assertSessionHasErrors('quantity');

        $this->assertSame(30.0, (float) WarehouseStock::query()->where('inventory_product_id', $product->id)->value('quantity'));
        $this->assertSame(1, $product->batches()->count());
    }

    public function test_regular_product_receives_a_batch_without_qr_codes(): void
    {
        [$product, $warehouse, $user] = $this->fixture(false);
        $this->actingAs($user)
            ->get(route('products.batches.create', ['locale' => 'en', 'id' => $product->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Products/ReceiveBatch')->where('product.id', $product->id)->etc());

        $this->actingAs($user)->post(route('products.batches.store', ['locale' => 'en', 'id' => $product->id]), [
            'warehouse_id' => $warehouse->id, 'quantity' => 10,
        ])->assertRedirect(route('products.index', ['locale' => 'en']));

        $this->assertSame(10.0, (float) WarehouseStock::query()->where('inventory_product_id', $product->id)->value('quantity'));
        $this->assertDatabaseHas('inventory_product_batches', ['inventory_product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 10]);
        $this->assertSame(0, $product->qrCodes()->count());

        $otherWarehouse = Warehouse::query()->create(['gym_id' => $user->gym_id, 'name' => 'Other', 'type' => 'cashier']);
        WarehouseStock::query()->create([
            'gym_id' => $user->gym_id, 'warehouse_id' => $otherWarehouse->id,
            'inventory_product_id' => $product->id, 'quantity' => 0, 'reserved_quantity' => 0,
        ]);
        $this->actingAs($user)->post(route('products.batches.store', ['locale' => 'en', 'id' => $product->id]), [
            'warehouse_id' => $otherWarehouse->id, 'quantity' => 5,
        ])->assertSessionHasErrors('warehouse_id');
        $this->assertSame(0.0, (float) WarehouseStock::query()->where('warehouse_id', $otherWarehouse->id)->value('quantity'));
        $this->assertSame(1, $product->batches()->count());
    }

    public function test_qr_batch_requires_unique_codes_and_rolls_back_on_a_duplicate(): void
    {
        [$product, $warehouse, $user] = $this->fixture(true);
        $url = route('products.batches.store', ['locale' => 'en', 'id' => $product->id]);

        $this->actingAs($user)->post($url, [
            'warehouse_id' => $warehouse->id, 'quantity' => 2, 'qr_codes' => ['QR-A', 'QR-B'],
        ])->assertRedirect(route('products.index', ['locale' => 'en']));
        $this->assertSame(2.0, (float) WarehouseStock::query()->where('inventory_product_id', $product->id)->value('quantity'));
        $this->assertSame(2, $product->qrCodes()->where('status', 'available')->count());

        $this->actingAs($user)->post($url, [
            'warehouse_id' => $warehouse->id, 'quantity' => 2, 'qr_codes' => ['QR-B', 'QR-C'],
        ])->assertSessionHasErrors('qr_codes');
        $this->assertSame(2.0, (float) WarehouseStock::query()->where('inventory_product_id', $product->id)->value('quantity'));
        $this->assertSame(1, $product->batches()->count());
        $this->assertSame(0, $product->qrCodes()->where('code', 'QR-C')->count());

        $this->actingAs($user)->post($url, [
            'warehouse_id' => $warehouse->id, 'quantity' => 2, 'qr_codes' => ['QR-C'],
        ])->assertSessionHasErrors('qr_codes');
    }

    private function fixture(bool $qr): array
    {
        config()->set('sync.enabled', false);
        $gym = Gym::query()->create(['name' => 'Batch gym']);
        $warehouse = Warehouse::query()->create(['gym_id' => $gym->id, 'name' => 'Main', 'type' => 'cashier']);
        $categoryId = DB::table('inventory_categories')->insertGetId(['uuid' => (string) Str::uuid(), 'gym_id' => $gym->id]);
        $unitId = DB::table('measurement_units')->insertGetId([
            'uuid' => (string) Str::uuid(), 'code' => 'pcs', 'name' => 'Piece', 'type' => 'count',
        ]);
        $product = InventoryProduct::query()->create([
            'gym_id' => $gym->id, 'category_id' => $categoryId, 'sub_category_id' => $categoryId,
            'measurement_unit_id' => $unitId, 'sku' => $qr ? 'QR-BATCH' : 'PLAIN-BATCH',
            'default_sale_price' => 100, 'default_purchase_price' => 50, 'status' => true,
            'is_qr_type' => $qr,
        ]);
        WarehouseStock::query()->create([
            'gym_id' => $gym->id, 'warehouse_id' => $warehouse->id,
            'inventory_product_id' => $product->id, 'quantity' => 0, 'reserved_quantity' => 0,
        ]);
        $user = User::factory()->create(['gym_id' => $gym->id]);
        $user->assignRole(Role::query()->firstOrCreate([
            'name' => 'sales_manager', 'guard_name' => 'web', 'g_name' => 'sales_manager',
        ]));

        return [$product, $warehouse, $user];
    }
}
