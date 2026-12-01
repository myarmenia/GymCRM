<?php

namespace App\Services\Products;

use App\Models\InventoryProduct;
use App\Models\InventoryProductQrCode;
use Illuminate\Validation\ValidationException;

class ProductQrService
{
    /** @param list<string> $codes */
    public function register(InventoryProduct $product, int $warehouseId, array $codes): void
    {
        $normalized = $this->normalized($codes, count($codes));
        $hashes = array_map(fn (string $code): string => hash('sha256', $code), $normalized);

        if (InventoryProductQrCode::query()->whereIn('code_hash', $hashes)->exists()) {
            throw ValidationException::withMessages(['qr_codes' => 'One of the scanned QR codes is already registered.']);
        }

        foreach ($normalized as $index => $code) {
            $product->qrCodes()->create([
                'warehouse_id' => $warehouseId,
                'code' => $code,
                'code_hash' => $hashes[$index],
                'status' => 'available',
            ]);
        }
    }

    /** @param list<string> $codes */
    public function claim(
        InventoryProduct $product,
        int $quantity,
        array $codes,
        string $destination,
        string $referenceUuid,
        ?int $warehouseId = null,
    ): void {
        if (! $product->is_qr_type) {
            return;
        }

        if (! in_array($destination, ['sold', 'consumed'], true)) {
            throw new \InvalidArgumentException('Unsupported QR destination.');
        }

        $normalized = $this->normalized($codes, $quantity);
        $hashes = array_map(fn (string $code): string => hash('sha256', $code), $normalized);
        $rows = InventoryProductQrCode::query()
            ->where('inventory_product_id', $product->id)
            ->when($warehouseId !== null, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->where('status', 'available')
            ->whereIn('code_hash', $hashes)
            ->lockForUpdate()
            ->get();

        if ($rows->count() !== $quantity) {
            throw ValidationException::withMessages(['qr_codes' => __('backend_messages.qr_code_not_available_for_product_warehouse')]);
        }

        foreach ($rows as $row) {
            $row->update([
                'status' => $destination,
                'sold_purchase_item_uuid' => $destination === 'sold' ? $referenceUuid : null,
                'consumed_product_consumption_uuid' => $destination === 'consumed' ? $referenceUuid : null,
            ]);
        }
    }

    /** @param list<string> $codes */
    public function releaseSold(InventoryProduct $product, string $purchaseItemUuid, int $quantity, array $codes): void
    {
        if (! $product->is_qr_type) {
            return;
        }
        $hashes = array_map(fn (string $code): string => hash('sha256', $code), $this->normalized($codes, $quantity));
        $rows = InventoryProductQrCode::query()
            ->where('inventory_product_id', $product->id)
            ->where('sold_purchase_item_uuid', $purchaseItemUuid)
            ->where('status', 'sold')
            ->whereIn('code_hash', $hashes)
            ->lockForUpdate()->get();
        if ($rows->count() !== $quantity) {
            throw ValidationException::withMessages(['qr_codes' => 'Scan the sold QR codes being returned.']);
        }
        foreach ($rows as $row) {
            $row->update(['status' => 'available']);
        }
    }

    /** @param list<string> $codes
     *  @return list<string>
     */
    private function normalized(array $codes, int $quantity): array
    {
        $normalized = array_map(fn ($code): string => trim((string) $code), $codes);

        if ($quantity < 0 || count($normalized) !== $quantity || in_array('', $normalized, true)
            || count(array_unique($normalized)) !== count($normalized)) {
            throw ValidationException::withMessages(['qr_codes' => 'Scan one different QR code for each item.']);
        }

        return $normalized;
    }
}
