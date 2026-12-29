<?php

namespace App\Services\Access;

use App\Models\Gym;
use App\Models\InventoryCategory;
use App\Models\InventoryProduct;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Catalog management is separate from selecting references in an authorized product form. */
class InventoryAccessService
{
    public const PERMISSIONS = ['warehouses' => 'warehouses.manage', 'categories' => 'inventory_categories.manage',
        'products' => 'products.access', 'consumption' => 'stock.adjust'];

    public function capabilities(?User $actor): array
    {
        if ($actor !== null && app(GymPermissionContext::class)->isPlatformOwner($actor)) {
            return array_fill_keys(array_keys(self::PERMISSIONS), true);
        }
        $gym = $actor?->gym_id === null ? null : Gym::query()->find($actor->gym_id);
        $decisions = app(AccessService::class)->decisions($actor, array_values(self::PERMISSIONS), $gym);

        return array_map(fn ($permission) => $decisions[$permission], self::PERMISSIONS);
    }

    public function authorize(string $section, ?int $gymId = null): void
    {
        if (! config('permission.teams')) return;
        $actor = auth()->user();
        if ($gymId === null) {
            abort_unless($this->capabilities($actor)[$section] ?? false, 403);
        } else {
            abort_unless(isset(self::PERMISSIONS[$section]), 403);
            app(AccessService::class)->authorize($actor, self::PERMISSIONS[$section], Gym::query()->find($gymId));
        }
    }

    public function catalogConditions(string $section): array
    {
        $this->authorize($section);
        if (! config('permission.teams')) return ['gym_id' => auth()->user()->gym_id];

        return app(GymPermissionContext::class)->forUser(auth()->user(), fn (User $current, bool $owner) =>
            $owner ? [] : ['gym_id' => $current->gym_id]);
    }

    /** Only used by parent product operations; never exposes another gym's references. */
    public function selectionGymId(): ?int
    {
        if (! config('permission.teams')) return auth()->user()?->gym_id;

        return app(GymPermissionContext::class)->forUser(auth()->user(), fn (User $current) => $current->gym_id);
    }

    public function creationGym(string $section): int
    {
        $this->authorize($section);
        $gymId = $this->selectionGymId();
        if ($gymId === null) {
            throw ValidationException::withMessages(['gym_id' => __('backend_messages.your_user_account_not_linked_gym')]);
        }
        $this->authorize($section, $gymId);

        return $gymId;
    }

    public function record(string $section, int $id): Model
    {
        $class = match ($section) {
            'warehouses' => Warehouse::class, 'categories' => InventoryCategory::class,
            'products', 'consumption' => InventoryProduct::class,
            default => abort(403),
        };
        $query = $class::query();
        if (DB::transactionLevel() > 0) $query->lockForUpdate();
        $record = $query->findOrFail($id);
        $this->authorize($section, (int) $record->gym_id);

        return $record;
    }

    public function categoryParent(int $parentId, int $gymId): void
    {
        $parent = InventoryCategory::query()->lockForUpdate()->findOrFail($parentId);
        abort_unless((int) $parent->gym_id === $gymId, 403);
        if ($parent->parent_id !== null) {
            throw ValidationException::withMessages(['parent_id' => 'Select a top-level category from this gym.']);
        }
    }

    /** Validate the whole cascade before deleting any node, including legacy malformed trees. */
    public function authorizeCategoryTree(int $id): void
    {
        $root = $this->record('categories', $id);
        $pending = [$id];
        $seen = [$id => true];
        while ($pending !== []) {
            $children = InventoryCategory::query()->whereIn('parent_id', $pending)->orderBy('id')->lockForUpdate()->get();
            $pending = [];
            foreach ($children as $child) {
                abort_unless((int) $child->gym_id === (int) $root->gym_id, 403);
                if (isset($seen[$child->id])) {
                    throw ValidationException::withMessages(['category' => 'Category hierarchy contains a cycle.']);
                }
                $seen[$child->id] = true;
                $pending[] = $child->id;
            }
        }
    }

    /** Do not require catalog management when issuing a product's stock record. */
    public function validateProductReferences(array $data): int
    {
        $gymId = $this->selectionGymId();
        abort_unless($gymId !== null, 403);
        $warehouse = Warehouse::query()->lockForUpdate()->findOrFail($data['warehouse_id']);
        $category = InventoryCategory::query()->lockForUpdate()->findOrFail($data['category_id']);
        $child = InventoryCategory::query()->lockForUpdate()->findOrFail($data['sub_category_id']);
        abort_unless((int) $warehouse->gym_id === $gymId && (int) $category->gym_id === $gymId
            && (int) $child->gym_id === $gymId && $category->parent_id === null
            && (int) $child->parent_id === (int) $category->id, 403);

        return $gymId;
    }

    public function scopedProduct(InventoryProduct $product): InventoryProduct
    {
        if (! config('permission.teams')) return $product;
        $product->loadMissing(['warehouseStocks.warehouse', 'category', 'subCategory']);
        $product->setRelation('warehouseStocks', $product->warehouseStocks->filter(fn ($stock) =>
            (int) $stock->gym_id === (int) $product->gym_id && $stock->warehouse !== null
            && (int) $stock->warehouse->gym_id === (int) $product->gym_id)->values());
        foreach (['category', 'subCategory'] as $relation) {
            if ($product->$relation !== null && (int) $product->$relation->gym_id !== (int) $product->gym_id) {
                $product->setRelation($relation, null);
            }
        }
        if ($product->relationLoaded('qrCodes')) {
            $warehouseIds = array_map('intval', $product->warehouseStocks->pluck('warehouse_id')->all());
            $product->setRelation('qrCodes', $product->qrCodes->filter(fn ($code) => in_array((int) $code->warehouse_id, $warehouseIds, true))->values());
        }

        return $product;
    }
}
