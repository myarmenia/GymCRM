<?php

namespace App\Services\Products;

use App\Models\InventoryProduct;
use App\Models\InventoryProductBatch;
use App\Models\WarehouseStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductBatchService
{
    public function __construct(private ProductQrService $qrCodes) {}

    public function receive(int $productId, int $gymId, int $warehouseId, int $quantity, array $codes = [], ?string $receiverUuid = null): InventoryProductBatch
    {
        return DB::transaction(function () use ($productId, $gymId, $warehouseId, $quantity, $codes, $receiverUuid): InventoryProductBatch {
            $product = InventoryProduct::query()
                ->whereKey($productId)->where('gym_id', $gymId)->lockForUpdate()->firstOrFail();
            $stock = WarehouseStock::query()
                ->where('inventory_product_id', $product->id)
                ->where('gym_id', $gymId)
                ->orderBy('created_at')->orderBy('id')
                ->lockForUpdate()->first();

            if ($stock === null || (int) $stock->warehouse_id !== $warehouseId) {
                throw ValidationException::withMessages(['warehouse_id' => 'This product can only receive batches in its original warehouse.']);
            }
            if ($quantity < 1 || $quantity > 30) {
                throw ValidationException::withMessages(['quantity' => 'Enter a quantity between 1 and 30.']);
            }
            if (($product->is_qr_type && count($codes) !== $quantity)
                || (! $product->is_qr_type && count($codes) > 0)) {
                throw ValidationException::withMessages([
                    $product->is_qr_type ? 'qr_codes' : 'quantity' => $product->is_qr_type
                        ? 'Scan one QR code for each received item.'
                        : 'Enter a positive quantity without QR codes.',
                ]);
            }

            $codes = array_map(fn ($code): string => trim((string) $code), $codes);

            $batch = InventoryProductBatch::query()->create([
                'inventory_product_id' => $product->id,
                'warehouse_id' => $warehouseId,
                'quantity' => $quantity,
                'qr_codes' => $product->is_qr_type ? array_values($codes) : null,
                'received_by_uuid' => $receiverUuid,
            ]);

            if ($product->is_qr_type) {
                $this->qrCodes->register($product, $warehouseId, $codes);
            }

            $stock->update(['quantity' => round((float) $stock->quantity + $quantity, 3)]);
            // A product version change queues the stock, QR codes and batch for SEV -> SPITAK sync.
            $product->version = ((int) $product->version) + 1;
            $product->save();

            return $batch;
        });
    }
}
