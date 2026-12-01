<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\HdmConfig;
use App\Models\HdmCashier;
use App\Models\HdmOperation;
use App\Models\PaymentMethod;
use App\Models\Purchase;
use App\Models\User;
use App\Services\Hdm\HdmPrintService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PurchaseHdmOperationTest extends TestCase
{
    use RefreshDatabase;

    public function test_integrated_purchase_receipt_contains_the_sold_product(): void
    {
        config()->set('hdm.processing_mode', 'integrated');
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = User::factory()->create();
        $operator = User::factory()->create();
        $this->actingAs($operator);
        $cash = PaymentMethod::query()->create(['slug' => 'cash']);
        $device = HdmConfig::query()->create([
            'gym_id' => $gym->id, 'name' => 'reception', 'ip' => '127.0.0.1',
            'port' => 8080, 'password' => 'test', 'status' => true,
        ]);
        $cashier = HdmCashier::query()->create([
            'gym_id' => $gym->id, 'user_id' => $operator->id,
            'hdm_config_id' => $device->id, 'name' => 'Current cashier',
            'login' => 'current', 'pin' => '1234', 'status' => true,
        ]);
        HdmCashier::query()->create([
            'gym_id' => $gym->id, 'user_id' => $user->id,
            'hdm_config_id' => $device->id, 'name' => 'Cashier',
            'login' => 'test', 'pin' => '1234', 'status' => true,
        ]);
        $categoryId = DB::table('inventory_categories')->insertGetId([
            'uuid' => '50000000-0000-4000-8000-000000000001', 'gym_id' => $gym->id,
        ]);
        $unitId = DB::table('measurement_units')->insertGetId([
            'uuid' => '50000000-0000-4000-8000-000000000002',
            'code' => 'pcs', 'name' => 'Piece', 'type' => 'count',
        ]);
        $productId = DB::table('inventory_products')->insertGetId([
            'uuid' => '50000000-0000-4000-8000-000000000003',
            'gym_id' => $gym->id, 'category_id' => $categoryId,
            'sub_category_id' => $categoryId, 'measurement_unit_id' => $unitId,
            'sku' => 'PRODUCT-1',
        ]);
        DB::table('inventory_product_translations')->insert([
            'uuid' => '50000000-0000-4000-8000-000000000004',
            'inventory_product_id' => $productId, 'locale' => 'hy', 'name' => 'Ապրանք',
        ]);
        $purchase = Purchase::query()->create([
            'gym_id' => $gym->id, 'user_id' => $user->id,
            'payment_method_id' => $cash->id, 'token' => 'integrated-purchase',
            'subtotal' => 150, 'tax' => 0, 'discount' => 15, 'total' => 135,
            'status' => 'completed', 'is_hdm' => true,
        ]);
        DB::table('purchase_items')->insert([
            'uuid' => '50000000-0000-4000-8000-000000000005',
            'purchase_id' => $purchase->id, 'purchase_token' => $purchase->token,
            'product_id' => $productId, 'quantity' => 1, 'unit_price' => 150,
            'discount_percent' => 10, 'discount_amount' => 15, 'final_price' => 135,
        ]);

        $result = app(HdmPrintService::class)->preparePurchasePrintData($purchase);
        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertTrue($result['need_print']);
        $this->assertSame(135.0, (float) $result['data']['receipt']['paidAmount']);
        $this->assertSame('Ապրանք', $result['data']['receipt']['items'][0]['productName']);
        $this->assertSame(10.0, $result['data']['receipt']['items'][0]['additionalDiscount']);
        $operation = HdmOperation::query()->firstOrFail();
        $this->assertSame($purchase->id, $operation->operationable_id);
        $this->assertSame($cashier->id, $operation->hdm_cashier_id);
        $this->assertSame($operator->id, $operation->user_id);
        $this->assertSame($cashier->id, $result['data']['cashier']['id']);
        $this->assertSame($user->id, $purchase->fresh()->user_id);
    }

    public function test_purchase_receipt_cannot_use_another_users_cashier(): void
    {
        config()->set('hdm.processing_mode', 'integrated');
        $gym = Gym::query()->create(['name' => 'Gym']);
        $author = User::factory()->create();
        $this->actingAs(User::factory()->create());
        $cash = PaymentMethod::query()->create(['slug' => 'cash']);
        $device = HdmConfig::query()->create([
            'gym_id' => $gym->id, 'name' => 'reception', 'ip' => '127.0.0.1',
            'port' => 8080, 'password' => 'test', 'status' => true,
        ]);
        HdmCashier::query()->create([
            'gym_id' => $gym->id, 'user_id' => $author->id,
            'hdm_config_id' => $device->id, 'name' => 'Sale author',
            'login' => 'author', 'pin' => '1234', 'status' => true,
        ]);
        $purchase = Purchase::query()->create([
            'gym_id' => $gym->id, 'user_id' => $author->id,
            'payment_method_id' => $cash->id,
            'token' => 'purchase-without-current-cashier',
            'subtotal' => 150, 'tax' => 0, 'discount' => 0, 'total' => 150,
            'status' => 'completed', 'is_hdm' => true,
        ]);

        $result = app(HdmPrintService::class)->preparePurchasePrintData($purchase);

        $this->assertFalse($result['success']);
        $this->assertSame(__('backend.membership_sales.current_hdm_cashier_missing'), $result['message']);
        $this->assertDatabaseCount('hdm_operations', 0);
    }

    public function test_only_an_hdm_purchase_creates_a_purchase_linked_operation(): void
    {
        config()->set('hdm.processing_mode', 'external');
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = User::factory()->create();
        $this->actingAs($user);
        $cash = PaymentMethod::query()->create(['slug' => 'cash']);

        $purchase = Purchase::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $user->id,
            'payment_method_id' => $cash->id,
            'token' => 'purchase-hdm-test',
            'subtotal' => 150,
            'tax' => 0,
            'discount' => 0,
            'total' => 150,
            'status' => 'completed',
            'is_hdm' => true,
        ]);

        $result = app(HdmPrintService::class)->preparePurchasePrintData($purchase);
        $this->assertTrue($result['success']);
        $this->assertFalse($result['need_print']);
        $operation = HdmOperation::query()->firstOrFail();
        $this->assertSame(Purchase::class, $operation->operationable_type);
        $this->assertSame($purchase->id, $operation->operationable_id);
        $this->assertSame('external', $operation->status);
        $this->assertSame(150.0, (float) $operation->payments()->sum('amount'));

        $purchase->update(['is_hdm' => false]);
        $this->assertFalse(app(HdmPrintService::class)->preparePurchasePrintData($purchase)['need_print']);
        $this->assertDatabaseCount('hdm_operations', 1);
    }
}
