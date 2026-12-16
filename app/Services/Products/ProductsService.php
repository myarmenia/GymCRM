<?php

namespace App\Services\Products;

use App\Interfaces\Products\ProductsInterface;
use App\Interfaces\ProductTranslations\ProductTranslationInterface;
use App\Interfaces\RoomTypes\RoomTypeInterface;
use App\Interfaces\RoomTypeTranslations\RoomTypeTranslationRepositoryInterface;
use App\Interfaces\WarehouseStock\WarehouseStockInterface;
use Illuminate\Support\Facades\DB;

class ProductsService
{

    public function __construct(protected ProductsInterface $productRepository, protected ProductTranslationInterface $productTranslationsRepository, protected WarehouseStockInterface $warehouseStockRepository, protected ProductQrService $productQrService) {}


    public function getProducts(array $filters, string $locale, int $perPage = 10)
    {
        $access = app(\App\Services\Access\InventoryAccessService::class);
        if (config('permission.teams')) $filters['gym_id'] = $access->catalogConditions('products')['gym_id'] ?? null;
        $products = $this->productRepository->getProductsByFilter(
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

        if (config('permission.teams')) $products->setCollection($products->getCollection()->map(fn ($product) => $access->scopedProduct($product)));

        return $products;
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
            app(\App\Services\Access\InventoryAccessService::class)->authorize('products');
            $hotelId = config('permission.teams')
                ? app(\App\Services\Access\InventoryAccessService::class)->validateProductReferences($data)
                : auth()->user()->gym_id;
            $product = $this->productRepository->create([
                'gym_id' => $hotelId,
                'category_id' => $data['category_id'],
                'sub_category_id' => $data['sub_category_id'] ?? null,
                'measurement_unit_id' => $data['measurement_unit_id'],
                'sku' => $data['sku'] ?? null,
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
        if (config('permission.teams')) app(\App\Services\Access\InventoryAccessService::class)->record('products', $id);
        $product = $this->productRepository->findProductForEdit($id);
        if (config('permission.teams')) app(\App\Services\Access\InventoryAccessService::class)->scopedProduct($product);

        return $product;
    }

    public function updateProduct(int $id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            if (config('permission.teams')) app(\App\Services\Access\InventoryAccessService::class)->record('products', $id);
            $product = $this->productRepository->findOrFail($id);
            $imagePath = $product->image;

            if (isset($data['image'])) {
                $imagePath = $this->storeImage($data['image'], $product->uuid);
            }

            $product->update([
                'sku' => $data['sku'] ?? null,
                'barcode' => $data['barcode'] ?? null,
                'adg_code' => $data['adg_code'] ?? null,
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

            // Translations live in a separate table. Bump the product version
            // when only translations changed so synchronization sees the edit.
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
        return DB::transaction(function () use ($id) {
            if (config('permission.teams')) app(\App\Services\Access\InventoryAccessService::class)->record('products', $id);
            $product = $this->productRepository->findOrFail($id);

            $deleted = $this->productRepository->delete($id);

            return $deleted;
        });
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
