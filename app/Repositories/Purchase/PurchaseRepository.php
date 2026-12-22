<?php

namespace App\Repositories\Purchase;

use App\Interfaces\Purchase\PurchaseInterface;
use App\Models\Purchase;
use App\Repositories\BaseRepository;

class PurchaseRepository extends BaseRepository implements PurchaseInterface
{
    public function __construct(Purchase $model)
    {
        parent::__construct($model);
    }

    public function paginateHistory(
        int $gymId,
        string $locale,
        ?string $search = null,
        ?string $startDate = null,
        ?string $endDate = null,
        ?int $paymentMethodId = null,
        ?int $personId = null,
        ?int $warehouseId = null,
        int $perPage = 10
    ) {
        app(\App\Services\Access\PurchaseAccessService::class)->authorizeGym('view', $gymId);
        return Purchase::query()
            ->with([
                'person:id,name,surname',
                'user' => fn ($query) => $query->withTrashed()->select('id', 'name', 'surname'),
                'warehouse:id,name',
                'paymentMethod.translations',
                'cardType:id,name',
                'items.product.translations' => function ($query) use ($locale) {
                    $query->where('locale', $locale);
                },
                'items.refundItems:id,purchase_refund_id,purchase_item_id,quantity,amount',
                'refunds' => fn ($query) => $query
                    ->with([
                        'paymentMethod.translations',
                        'cardType:id,name',
                        'refunder:id,name,surname',
                        'hdmOperations:id,operationable_type,operationable_id,status,transaction_type',
                        'items:id,purchase_refund_id,purchase_item_id,quantity,amount',
                    ])
                    ->latest('refunded_at'),
            ])
            ->where('gym_id', $gymId)
            ->when(config('permission.teams'), fn ($query) => $query->with([
                'warehouse' => fn ($warehouse) => $warehouse->where('gym_id', $gymId),
                'person' => fn ($person) => $person->whereHas('gyms', fn ($gyms) => $gyms->where('gyms.id', $gymId)),
                'items.product' => fn ($product) => $product->where('gym_id', $gymId),
            ]))
            ->when($search, function ($query) use ($search, $locale) {
                $query->where(function ($q) use ($search, $locale) {
                    $q->where('id', $search)
                        ->orWhereHas('person', function ($personQuery) use ($search) {
                            $personQuery
                                ->where('name', 'like', "%{$search}%")
                                ->orWhere('surname', 'like', "%{$search}%");
                        })
                        ->orWhereHas('items.product', function ($productQuery) use ($search, $locale) {
                            $productQuery
                                ->where('sku', 'like', "%{$search}%")
                                ->orWhereHas('translations', function ($translationQuery) use ($search, $locale) {
                                    $translationQuery
                                        ->where('locale', $locale)
                                        ->where('name', 'like', "%{$search}%");
                                });
                        });
                });
            })
            ->when($startDate, function ($query) use ($startDate) {
                $query->whereDate('created_at', '>=', $startDate);
            })
            ->when($endDate, function ($query) use ($endDate) {
                $query->whereDate('created_at', '<=', $endDate);
            })
            ->when($paymentMethodId, function ($query) use ($paymentMethodId) {
                $query->where('payment_method_id', $paymentMethodId);
            })
            ->when($personId, function ($query) use ($personId) {
                $query->where('people_id', $personId);
            })
            ->when($warehouseId, function ($query) use ($warehouseId) {
                $query->where('warehouse_id', $warehouseId);
            })
            ->latest()
            ->paginate($perPage)
            ->withQueryString();
    }
}
