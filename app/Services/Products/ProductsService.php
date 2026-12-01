<?php

namespace App\Services\Products;

use App\Interfaces\Products\ProductsInterface;
use App\Interfaces\ProductTranslations\ProductTranslationInterface;
use App\Interfaces\RoomTypes\RoomTypeInterface;
use App\Interfaces\RoomTypeTranslations\RoomTypeTranslationRepositoryInterface;
use App\Interfaces\WarehouseStock\WarehouseStockInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductsService
{

    public function __construct(protected ProductsInterface $productRepository, protected ProductTranslationInterface $productTranslationsRepository, protected WarehouseStockInterface $warehouseStockRepository, protected ProductQrService $productQrService) {}


    public function getProducts(array $filters, string $locale, int $perPage = 10)
    {
        return $this->productRepository->getProductsByFilter(
            $filters,
            [
                'translations' => function ($query) use ($locale) {
                    $query->where('locale', $locale);
                },

                'category.translations' => function ($query) use ($locale) {
                    $query->where('locale', $locale);
                },

                'subCategory.translations' => function ($query) use ($locale) {
                    $query->where('locale', $locale);
                },

                'measurementUnit',
                'warehouseStocks',
            ],
            $perPage
        );
    }

    public function getCategoriesWithTranslations(string $locale, int $perPage = 100)
    {
        return $this->productRepository->wherePaginateCategory(['gym_id' => auth()->user()->gym_id], [
            'translations' => function ($query) use ($locale) {
                $query->where('locale', $locale);
            },
            'children.translations' => function ($query) use ($locale) {
                $query->where('locale', $locale);
            },
        ], $perPage);;
    }


    public function createProduct(array $data)
    {
        return DB::transaction(function () use ($data) {
            $hotelId = auth()->user()->gym_id;
            $product = $this->productRepository->create([
                'gym_id' => $hotelId,
                'category_id' => $data['category_id'],
                'sub_category_id' => $data['sub_category_id'] ?? null,
                'measurement_unit_id' => $data['measurement_unit_id'],
                'sku' => $data['sku'] ?? "",
                'barcode' => $data['barcode'] ?? null,
                'adg_code' => $data['adg_code'] ?? null,
                'default_purchase_price' => $data['default_purchase_price'] ?? 0,
                'default_sale_price' => $data['default_sale_price'] ?? null,
                'min_stock_alert' => $data['min_stock_alert'] ?? 0,
                'image' => null,
                'status' => $data['status'] ?? true,
                'is_qr_type' => (bool) ($data['is_qr_type'] ?? false),
            ]);

            if (isset($data['image'])) {
                $product->update(['image' => $this->storeImage($data['image'], $product->uuid)]);
            }

            foreach (($data['name'] ?? []) as $locale => $name) {
                if ($name === null || $name === '') {
                    continue;
                }

                $product->translations()->create([
                    'locale' => $locale,
                    'name' => $name,
                    'description' => $data['description'][$locale] ?? null,
                ]);
            }

            $this->warehouseStockRepository->create([
                'gym_id' => $hotelId,
                'warehouse_id' => $data['warehouse_id'],
                'inventory_product_id' => $product->id,
                'quantity' => $data['quantity'] ?? 0,
                'reserved_quantity' => $data['reserved_quantity'] ?? 0,
                'average_cost' => $data['average_cost'] ?? 0,
            ]);

            if ($product->is_qr_type) {
                $this->productQrService->register($product, (int) $data['warehouse_id'], $data['qr_codes']);
            }

            return $product;
        });
    }

    public function findProduct(int $id, string $locale)
    {
        return $this->productRepository->findBy('id', $id, [
            'translations',
            'category',
            'subCategory',
            'measurementUnit',
            'warehouseStocks',
        ]);
    }

    public function getProductForEdit(int $id)
    {
        return $this->productRepository->findProductForEdit($id);
    }

    public function updateProduct(int $id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            $product = $this->productRepository->findOrFail($id);
            if ($product->is_qr_type) {
                $currentStock = $product->warehouseStocks()->orderBy('id')->first();
                if ($currentStock && ((int) ($data['warehouse_id'] ?? $currentStock->warehouse_id) !== (int) $currentStock->warehouse_id
                    || (int) ($data['quantity'] ?? $currentStock->quantity) !== (int) $currentStock->quantity)) {
                    throw ValidationException::withMessages(['quantity' => 'QR product stock must be adjusted with scanned codes.']);
                }
            }

            $imagePath = $product->image;

            if (isset($data['image'])) {
                $imagePath = $this->storeImage($data['image'], $product->uuid);
            }

            $product->update([
                'category_id' => $data['category_id'],
                'sub_category_id' => $data['sub_category_id'] ?? null,
                'measurement_unit_id' => $data['measurement_unit_id'],
                'sku' => $data['sku'] ?? "",
                'barcode' => $data['barcode'] ?? null,
                'adg_code' => $data['adg_code'] ?? null,
                'default_purchase_price' => $data['default_purchase_price'] ?? 0,
                'default_sale_price' => $data['default_sale_price'] ?? 0,
                'min_stock_alert' => $data['min_stock_alert'] ?? 0,
                'image' => $imagePath,
                'status' => filter_var($data['status'], FILTER_VALIDATE_BOOLEAN),
            ]);

            foreach (($data['name'] ?? []) as $locale => $name) {
                $product->translations()->updateOrCreate(
                    ['locale' => $locale],
                    [
                        'name' => $name,
                        'description' => $data['description'][$locale] ?? null,
                    ],
                );
            }

            if (!empty($data['warehouse_id'])) {
                $stockData = [
                    'gym_id' => $product->gym_id,
                    'warehouse_id' => $data['warehouse_id'],
                    'quantity' => $data['quantity'] ?? 0,
                    'reserved_quantity' => $data['reserved_quantity'] ?? 0,
                ];
                $currentStock = $product->warehouseStocks()
                    ->lockForUpdate()
                    ->orderBy('id')
                    ->first();

                if (! $currentStock) {
                    $product->warehouseStocks()->create($stockData);
                } elseif ((int) $currentStock->warehouse_id === (int) $data['warehouse_id']) {
                    $currentStock->update($stockData);
                } else {
                    $targetStock = $product->warehouseStocks()
                        ->where('warehouse_id', $data['warehouse_id'])
                        ->lockForUpdate()
                        ->first();

                    if ($targetStock) {
                        $targetStock->update($stockData);
                        $currentStock->delete();
                    } else {
                        $currentStock->update($stockData);
                    }
                }
            }

            // Translations and stock are stored separately.  When those are the
            // only edited values, bump the product version so SEV reconciliation
            // can detect the SPITAK-side change.
            if (! $product->wasChanged()) {
                $product->touch();
            }

            return $product;
        });
    }

    public function updateTranslation(array $conditions, array $data)
    {
        return $this->productTranslationsRepository->updateTranslation($conditions, $data);
    }

    public function delete(int $id)
    {
        return $this->productRepository->delete($id);
    }

    public function getAllTypes()
    {
        return $this->productRepository->getAll(['translation', 'extraPrices']);
    }

    private function storeImage(mixed $image, string $productUuid): string
    {
        return $image->store("products/{$productUuid}", 'public');
    }
}
