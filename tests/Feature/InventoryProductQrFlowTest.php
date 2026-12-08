<?php

namespace Tests\Feature;

use App\Http\Requests\Products\ProductStoreRequest;
use App\Models\Gym;
use App\Models\InventoryProduct;
use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\ProductConsumption\ProductConsumptionService;
use App\Services\Products\ProductQrService;
use App\Services\Products\ProductsService;
use App\Services\Purchase\PurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InventoryProductQrFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_qr_units_are_required_for_sale_and_consumption_and_cannot_be_used_twice(): void
    {
        config()->set('sync.enabled', false);
        $gym = Gym::query()->create(['name' => 'QR gym']);
        $warehouse = Warehouse::query()->create(['gym_id' => $gym->id, 'name' => 'Sales', 'type' => 'cashier']);
        $user = User::factory()->create(['gym_id' => $gym->id]);
        $cash = PaymentMethod::query()->create(['slug' => 'cash']);
        $categoryId = DB::table('inventory_categories')->insertGetId(['uuid' => (string) Str::uuid(), 'gym_id' => $gym->id]);
        $unitId = DB::table('measurement_units')->insertGetId([
            'uuid' => (string) Str::uuid(), 'code' => 'pcs', 'name' => 'Piece', 'type' => 'count',
        ]);
        $product = InventoryProduct::query()->create([
            'gym_id' => $gym->id, 'category_id' => $categoryId, 'sub_category_id' => $categoryId,
            'measurement_unit_id' => $unitId, 'sku' => 'QR-1', 'default_sale_price' => 100,
            'default_purchase_price' => 50, 'status' => true, 'is_qr_type' => true,
        ]);
        WarehouseStock::query()->create([
            'gym_id' => $gym->id, 'warehouse_id' => $warehouse->id,
            'inventory_product_id' => $product->id, 'quantity' => 2, 'reserved_quantity' => 0,
        ]);
        app(ProductQrService::class)->register($product, $warehouse->id, ['QR-001', 'QR-002']);

        $originalLocale = app()->getLocale();
        foreach ([
            'hy' => 'Սկանավորեք այս ապրանքին և պահեստին պատկանող առկա QR կոդերը։',
            'en' => 'Scan available QR codes belonging to this product and warehouse.',
            'ru' => 'Отсканируйте доступные QR-коды, принадлежащие этому товару и складу.',
        ] as $locale => $expected) {
            app()->setLocale($locale);
            try {
                app(ProductQrService::class)->claim($product, 1, ['UNKNOWN-QR'], 'sold', (string) Str::uuid(), $warehouse->id);
                $this->fail('Unknown QR code must fail.');
            } catch (ValidationException $exception) {
                $this->assertSame(
                    $expected,
                    $exception->errors()['qr_codes'][0],
                );
            }
        }
        app()->setLocale($originalLocale);

        $sale = [
            'is_hdm' => false, 'payment_method_id' => $cash->id, 'discount_percent' => 0,
            'cash_received' => 100,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'price' => 100, 'qr_codes' => []]],
        ];
        try {
            app(PurchaseService::class)->sell($sale, $gym->id, $user->id);
            $this->fail('Sale without a QR code must fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('qr_codes', $exception->errors());
        }
        $this->assertSame(2.0, (float) WarehouseStock::query()->firstOrFail()->quantity);

        $sale['items'][0]['qr_codes'] = ['QR-001'];
        $purchase = app(PurchaseService::class)->sell($sale, $gym->id, $user->id);
        $this->assertSame('sold', $product->qrCodes()->where('code', 'QR-001')->value('status'));
        $this->assertSame($purchase->items()->firstOrFail()->uuid, $product->qrCodes()->where('code', 'QR-001')->value('sold_purchase_item_uuid'));

        try {
            app(ProductConsumptionService::class)->store([[
                'id' => $product->id, 'quantity' => 1, 'qr_codes' => ['QR-001'],
            ]]);
            $this->fail('A sold QR code cannot be consumed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('qr_codes', $exception->errors());
        }

        app(ProductConsumptionService::class)->store([[
            'id' => $product->id, 'quantity' => 1, 'qr_codes' => ['QR-002'],
        ]]);
        $this->assertSame('consumed', $product->qrCodes()->where('code', 'QR-002')->value('status'));
        $this->assertSame(0.0, (float) WarehouseStock::query()->firstOrFail()->quantity);

        $user->assignRole(Role::query()->firstOrCreate([
            'name' => 'sales_manager',
            'guard_name' => 'web',
            'g_name' => 'sales_manager',
        ]));
        $this->actingAs($user)
            ->get(route('products.edit', ['locale' => 'en', 'id' => $product->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Products/Edit')
                ->where('product.is_qr_type', true)
                ->has('product.qr_codes', 2)
                ->where('product.qr_codes.0.code', 'QR-001')
                ->where('product.qr_codes.0.status', 'sold')
                ->where('product.qr_codes.1.code', 'QR-002')
                ->where('product.qr_codes.1.status', 'consumed')
                ->etc());

        try {
            app(PurchaseService::class)->refund($purchase, [
                'payment_method_id' => $cash->id,
                'items' => [['purchase_item_id' => $purchase->items()->firstOrFail()->id, 'quantity' => 1]],
            ], $gym->id, $user->id);
            $this->fail('QR refund without a scan must fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('qr_codes', $exception->errors());
        }
        app(PurchaseService::class)->refund($purchase, [
            'payment_method_id' => $cash->id,
            'items' => [[
                'purchase_item_id' => $purchase->items()->firstOrFail()->id,
                'quantity' => 1,
                'qr_codes' => ['QR-001'],
            ]],
        ], $gym->id, $user->id);
        $this->assertSame('available', $product->qrCodes()->where('code', 'QR-001')->value('status'));
        $this->assertSame(1.0, (float) WarehouseStock::query()->firstOrFail()->quantity);

        $plain = $product->replicate();
        $plain->uuid = null;
        $plain->sku = 'PLAIN-1';
        $plain->is_qr_type = false;
        $plain->save();
        WarehouseStock::query()->create([
            'gym_id' => $gym->id, 'warehouse_id' => $warehouse->id,
            'inventory_product_id' => $plain->id, 'quantity' => 2, 'reserved_quantity' => 0,
        ]);
        $sale['items'][0] = ['product_id' => $plain->id, 'quantity' => 1, 'price' => 100];
        app(PurchaseService::class)->sell($sale, $gym->id, $user->id);
        app(ProductConsumptionService::class)->store([['id' => $plain->id, 'quantity' => 1]]);
        $this->assertSame(0.0, (float) WarehouseStock::query()->where('inventory_product_id', $plain->id)->value('quantity'));

        $this->be($user);
        $request = ProductStoreRequest::create('/products', 'POST', [
            'category_id' => $categoryId, 'sub_category_id' => $categoryId,
            'measurement_unit_id' => $unitId, 'warehouse_id' => $warehouse->id,
            'name' => ['hy' => 'Reserved QR product'], 'sku' => 'QR-RESERVED', 'adg_code' => '47.00',
            'default_purchase_price' => 50, 'default_sale_price' => 100,
            'min_stock_alert' => 0, 'status' => true, 'quantity' => 2,
            'reserved_quantity' => 1, 'is_qr_type' => true,
            'qr_codes' => ['QR-RES-001', 'QR-RES-002'],
        ]);
        $request->setUserResolver(fn () => $user);
        $validator = Validator::make($request->all(), $request->rules());
        $request->withValidator($validator);
        $this->assertTrue($validator->passes(), json_encode($validator->errors()->toArray()));
        $reservedProduct = app(ProductsService::class)->createProduct($validator->validated());
        $this->assertSame(1.0, (float) $reservedProduct->warehouseStocks()->firstOrFail()->reserved_quantity);
        $this->assertSame(2, $reservedProduct->qrCodes()->count());
    }
}
