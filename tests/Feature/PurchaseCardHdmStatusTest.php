<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\HdmConfig;
use App\Models\HdmOperation;
use App\Models\InventoryProduct;
use App\Models\PaymentMethod;
use App\Models\Purchase;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\Finance\FinancialLedgerService;
use App\Services\Hdm\HdmOperationService;
use App\Services\Purchase\PurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchaseCardHdmStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_integrated_card_sale_starts_pending_without_income(): void
    {
        $gym = Gym::query()->create(['name' => 'Card gym']);
        $user = User::factory()->create(['gym_id' => $gym->id]);
        $card = PaymentMethod::query()->create(['slug' => 'card']);
        $warehouse = Warehouse::query()->create(['gym_id' => $gym->id, 'name' => 'Cashier', 'type' => 'cashier']);
        $categoryId = DB::table('inventory_categories')->insertGetId(['uuid' => (string) Str::uuid(), 'gym_id' => $gym->id]);
        $unitId = DB::table('measurement_units')->insertGetId([
            'uuid' => (string) Str::uuid(), 'code' => 'pcs', 'name' => 'Piece', 'type' => 'count',
        ]);
        $product = InventoryProduct::query()->create([
            'gym_id' => $gym->id, 'category_id' => $categoryId, 'sub_category_id' => $categoryId,
            'measurement_unit_id' => $unitId, 'sku' => 'CARD-1', 'adg_code' => '1234567890',
            'default_sale_price' => 100, 'default_purchase_price' => 50, 'status' => true,
        ]);
        WarehouseStock::query()->create([
            'gym_id' => $gym->id, 'warehouse_id' => $warehouse->id,
            'inventory_product_id' => $product->id, 'quantity' => 2, 'reserved_quantity' => 0,
        ]);

        $purchase = app(PurchaseService::class)->sell([
            'is_hdm' => true, 'payment_method_id' => $card->id, 'discount_percent' => 0,
            'cash_received' => 0,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'price' => 100]],
        ], $gym->id, $user->id);

        $this->assertSame('pending', $purchase->status);
        $this->assertSame(0, $this->incomeCount($purchase));
    }

    public function test_card_purchase_waits_for_hdm_and_only_posts_confirmed_income(): void
    {
        Bus::fake();
        [$purchase, $operation] = $this->cardPurchase('pending');
        $service = app(HdmOperationService::class);

        $pending = $service->updateStatus([
            'operation_id' => $operation->id,
            'status' => 'pending',
            'response' => ['error' => 'GATEWAY_CONNECTION_FAILED'],
        ]);
        $this->assertTrue($pending['success']);
        $this->assertSame('pending', $pending['payment_status']);
        $this->assertSame('pending', $purchase->fresh()->status);
        $this->assertSame(0, $this->incomeCount($purchase));

        $failed = $service->updateStatus([
            'operation_id' => $operation->id,
            'status' => 'failed',
            'response' => ['pos_response' => ['amount' => 100, 'approved' => true, 'currencyCode' => '051']],
        ]);
        $this->assertTrue($failed['success']);
        $this->assertSame('pending', $failed['payment_status']);
        $this->assertSame('pending', $purchase->fresh()->status);
        $this->assertSame(0, $this->incomeCount($purchase));

        $completed = $service->updateStatus([
            'operation_id' => $operation->id,
            'status' => 'success',
            'response' => ['pos_response' => ['amount' => 100, 'approved' => true, 'currencyCode' => '051']],
            'crn' => 'receipt-1',
            'rseq' => '1',
        ]);
        $this->assertTrue($completed['success']);
        $this->assertSame('completed', $completed['payment_status']);
        $this->assertSame('completed', $purchase->fresh()->status);
        $this->assertSame(1, $this->incomeCount($purchase));

        $service->updateStatus([
            'operation_id' => $operation->id,
            'status' => 'failed',
            'response' => ['error' => 'LATE_FAILURE'],
        ]);
        $this->assertSame('completed', $purchase->fresh()->status);
        $this->assertSame(1, $this->incomeCount($purchase));
    }

    public function test_ambiguous_receipt_reverses_an_older_premature_income(): void
    {
        Bus::fake();
        [$purchase, $operation] = $this->cardPurchase('completed');
        app(FinancialLedgerService::class)->recordProductSale($purchase);
        $this->assertSame(1, $this->incomeCount($purchase));

        $result = app(HdmOperationService::class)->updateStatus([
            'operation_id' => $operation->id,
            'status' => 'failed',
            'response' => ['error' => 'FISCAL_FAILED'],
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame('pending', $purchase->fresh()->status);
        $this->assertSame(0, $this->incomeCount($purchase));
    }

    public function test_explicit_bank_decline_marks_card_sale_failed(): void
    {
        Bus::fake();
        [$purchase, $operation] = $this->cardPurchase('pending');

        $result = app(HdmOperationService::class)->updateStatus([
            'operation_id' => $operation->id,
            'status' => 'failed',
            'response' => ['pos_response' => ['amount' => 100, 'approved' => false, 'currencyCode' => '051']],
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame('failed', $purchase->fresh()->status);
        $this->assertSame(0, $this->incomeCount($purchase));
    }

    private function cardPurchase(string $status): array
    {
        $gym = Gym::query()->create(['name' => 'Card gym']);
        $user = User::factory()->create(['gym_id' => $gym->id]);
        $this->actingAs($user);
        $card = PaymentMethod::query()->create(['slug' => 'card']);
        $device = HdmConfig::query()->create([
            'gym_id' => $gym->id, 'name' => 'reception', 'ip' => '127.0.0.1',
            'port' => 8080, 'password' => 'test', 'status' => true,
        ]);
        $purchase = Purchase::query()->create([
            'gym_id' => $gym->id, 'user_id' => $user->id,
            'payment_method_id' => $card->id, 'token' => (string) Str::uuid(),
            'subtotal' => 100, 'tax' => 0, 'discount' => 0, 'total' => 100,
            'status' => $status, 'is_hdm' => true,
        ]);
        $operation = HdmOperation::query()->create([
            'hdm_config_id' => $device->id,
            'operationable_type' => Purchase::class,
            'operationable_id' => $purchase->id,
            'user_id' => $user->id,
            'transaction_type' => 'sale',
            'status' => 'pending',
            'request' => ['mode' => 2, 'useExtPOS' => false, 'paidAmountCard' => 100],
        ]);

        return [$purchase, $operation];
    }

    private function incomeCount(Purchase $purchase): int
    {
        return DB::table('financial_transactions')
            ->where('source_type', 'purchase')
            ->where('source_id', $purchase->id)
            ->where('status', 'posted')
            ->count();
    }
}
