<?php

namespace App\Http\Controllers\Purchase;

use App\Support\ListPagination;
use App\Http\Controllers\Controller;
use App\Models\InventoryCategory;
use App\Models\InventoryProduct;
use App\Models\Person;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\Category\CategoryService;
use App\Services\Purchase\PurchaseService;
use App\Services\Hdm\HdmPrintService;
use App\Services\Hdm\HdmPurchaseReturnService;
use App\Models\PurchaseRefund;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PurchaseController extends Controller
{
    public function __construct(
        protected CategoryService $categoryService,
        protected PurchaseService $purchaseService,
        protected HdmPrintService $hdmPrintService,
        protected HdmPurchaseReturnService $hdmPurchaseReturnService,
    ) {}

    // public function index(Request $request, string $locale)
    // {
    //    $gymId = auth()->user()->gym_id ?? auth()->user()->gym?->id;
    //
    //    $search = $request->get('search');
    //    $categoryId = $request->get('category_id');
    //    $subCategoryId = $request->get('sub_category_id');
    //
    //    $cashierWarehouse = Warehouse::query()
    //        ->where('gym_id', $gymId)
    //        ->where('type', 'cashier')
    //        ->first();
    //
    //
    //    if (!$cashierWarehouse) {
    //        return back()->withErrors([
    //            'warehouse' => 'Cashier պահեստը գտնված չէ։',
    //        ]);
    //    }
    //
    //    $products = InventoryProduct::query()
    //        ->with([
    //            'translations' => function ($query) use ($locale) {
    //                $query->where('locale', $locale);
    //            },
    //            'category.translations' => function ($query) use ($locale) {
    //                $query->where('locale', $locale);
    //            },
    //            'subCategory.translations' => function ($query) use ($locale) {
    //                $query->where('locale', $locale);
    //            },
    //            'warehouseStocks' => function ($query) use ($cashierWarehouse) {
    //                $query->where('warehouse_id', $cashierWarehouse->id);
    //            },
    //        ])
    //        ->where('gym_id', $gymId)
    //        ->whereHas('warehouseStocks', function ($query) use ($cashierWarehouse) {
    //            $query->where('warehouse_id', $cashierWarehouse->id);
    //        })
    //        ->when($search, function ($query) use ($search, $locale) {
    //            $query->where(function ($q) use ($search, $locale) {
    //                $q->where('sku', 'like', "%{$search}%")
    //                    ->orWhereHas('translations', function ($translationQuery) use ($search, $locale) {
    //                        $translationQuery
    //                            ->where('locale', $locale)
    //                            ->where('name', 'like', "%{$search}%");
    //                    });
    //            });
    //        })
    //        ->when($categoryId, function ($query) use ($categoryId) {
    //            $query->where('category_id', $categoryId);
    //        })
    //        ->when($subCategoryId, function ($query) use ($subCategoryId) {
    //            $query->where('sub_category_id', $subCategoryId);
    //        })
    //        ->latest()
    //        ->paginate(10)
    //        ->withQueryString();
    //
    //    $products->getCollection()->transform(function ($product) use ($cashierWarehouse) {
    //        $product->quantity = WarehouseStock::query()
    //            ->where('inventory_product_id', $product->id)
    //            ->where('warehouse_id', $cashierWarehouse->id)
    //            ->sum('quantity');
    //
    //        $product->name = $product->translations->first()?->name ?? '';
    //        $product->category_name = $product->category?->translations?->first()?->name ?? '';
    //        $product->sub_category_name = $product->subCategory?->translations?->first()?->name ?? '';
    //
    //        return $product;
    //    });
    //
    //    $categories = InventoryCategory::query()
    //        ->with([
    //            'translations' => function ($query) use ($locale) {
    //                $query->where('locale', $locale);
    //            },
    //            'children.translations' => function ($query) use ($locale) {
    //                $query->where('locale', $locale);
    //            },
    //        ])
    //        ->whereNull('parent_id')
    //        ->get()
    //        ->map(function ($category) {
    //            return [
    //                'id' => $category->id,
    //                'name' => $category->translations->first()?->name ?? '',
    //                'children' => $category->children->map(function ($child) {
    //                    return [
    //                        'id' => $child->id,
    //                        'name' => $child->translations->first()?->name ?? '',
    //                    ];
    //                })->values(),
    //            ];
    //        });
    //
    //    $peoples = Person::query()
    //        ->whereHas('gyms', function ($query) use ($gymId) {
    //            $query->where('gyms.id', $gymId);
    //        })
    //        ->get()
    //        ->map(function ($person) {
    //            return [
    //                'id' => $person->id,
    //                'name' => $person->name,
    //                'surname' => $person->surname,
    //            ];
    //        });
    //
    //    return Inertia::render('Purchase/Index', [
    //        'products' => $products,
    //        'categories' => $categories,
    //        'warehouses' => [$cashierWarehouse],
    //        'filters' => $request->only([
    //            'name',
    //            'category_id',
    //            'sub_category_id',
    //            'warehouse_id',
    //        ]),
    //        'peoples' => $peoples,
    //    ]);
    // }

    public function index(Request $request, string $locale)
    {
        $access = app(\App\Services\Access\PurchaseAccessService::class);
        $gymId = $access->gymId(auth()->user(), $access->action(__FUNCTION__));

        $data = $this->purchaseService->getIndexData(
            request: $request,
            locale: $locale,
            gymId: $gymId
        );

        if (isset($data['error'])) {
            return back()->withErrors([
                'warehouse' => $data['error'],
            ]);
        }

        return ListPagination::render('Purchase/Index', [
            ...$data,
            'gateway' => ! config('permission.teams') || $access->capabilities(auth()->user())['sell']
                ? ['url' => config('hdm.gateway.url'), 'token' => config('hdm.gateway.token')] : [],
        ], 'products');
    }

    // public function history(Request $request, string $locale)
    // {
    //    $gymId = auth()->user()->gym_id ?? auth()->user()->gym?->id;
    //
    //    $search = trim((string) $request->get('search', ''));
    //    $startDate = $request->get('start_date');
    //    $endDate = $request->get('end_date');
    //    $paymentMethod = $request->get('payment_method');
    //    $personId = $request->get('person_id');
    //    $warehouseId = $request->get('warehouse_id');
    //
    //    $purchases = Purchase::query()
    //        ->with([
    //            'person:id,name,surname',
    //            'warehouse:id,name',
    //            'items.product.translations' => function ($query) use ($locale) {
    //                $query->where('locale', $locale);
    //            },
    //        ])
    //        ->where('gym_id', $gymId)
    //        ->when($search, function ($query) use ($search, $locale) {
    //            $query->where(function ($q) use ($search, $locale) {
    //                $q->where('id', $search)
    //                    ->orWhereHas('person', function ($personQuery) use ($search) {
    //                        $personQuery
    //                            ->where('name', 'like', "%{$search}%")
    //                            ->orWhere('surname', 'like', "%{$search}%");
    //                    })
    //                    ->orWhereHas('items.product', function ($productQuery) use ($search, $locale) {
    //                        $productQuery
    //                            ->where('sku', 'like', "%{$search}%")
    //                            ->orWhereHas('translations', function ($translationQuery) use ($search, $locale) {
    //                                $translationQuery
    //                                    ->where('locale', $locale)
    //                                    ->where('name', 'like', "%{$search}%");
    //                            });
    //                    });
    //            });
    //        })
    //        ->when($startDate, function ($query) use ($startDate) {
    //            $query->whereDate('created_at', '>=', $startDate);
    //        })
    //        ->when($endDate, function ($query) use ($endDate) {
    //            $query->whereDate('created_at', '<=', $endDate);
    //        })
    //        ->when($paymentMethod, function ($query) use ($paymentMethod) {
    //            $query->where('payment_method', $paymentMethod);
    //        })
    //        ->when($personId, function ($query) use ($personId) {
    //            $query->where('people_id', $personId);
    //        })
    //        ->when($warehouseId, function ($query) use ($warehouseId) {
    //            $query->where('warehouse_id', $warehouseId);
    //        })
    //        ->latest()
    //        ->paginate(10)
    //        ->withQueryString();
    //
    //    $purchases->getCollection()->transform(function ($purchase) {
    //        return [
    //            'id' => $purchase->id,
    //            'token' => $purchase->token,
    //            'date' => $purchase->created_at?->format('Y-m-d H:i'),
    //            'person' => $purchase->person ? [
    //                'id' => $purchase->person->id,
    //                'name' => $purchase->person->name,
    //                'surname' => $purchase->person->surname,
    //            ] : null,
    //            'warehouse' => $purchase->warehouse ? [
    //                'id' => $purchase->warehouse->id,
    //                'name' => $purchase->warehouse->name,
    //            ] : null,
    //            'payment_method' => $purchase->payment_method,
    //            'subtotal' => (float) $purchase->subtotal,
    //            'discount' => (float) $purchase->discount,
    //            'discount_percent' => (float) ($purchase->discount_percent ?? 0),
    //            'discount_amount' => (float) ($purchase->discount_amount ?? $purchase->discount),
    //            'total' => (float) $purchase->total,
    //            'cash_received' => (float) ($purchase->cash_received ?? 0),
    //            'change_amount' => (float) ($purchase->change_amount ?? 0),
    //            'items' => $purchase->items->map(function ($item) {
    //                return [
    //                    'id' => $item->id,
    //                    'product_id' => $item->product_id,
    //                    'product_name' => $item->product?->translations?->first()?->name
    //                        ?? $item->product?->name
    //                        ?? '-',
    //                    'sku' => $item->product?->sku,
    //                    'quantity' => (float) $item->quantity,
    //                    'price' => (float) $item->unit_price,
    //                    'total' => (float) $item->final_price,
    //                ];
    //            })->values(),
    //        ];
    //    });
    //
    //    $peoples = Person::query()
    //        ->whereHas('gyms', function ($query) use ($gymId) {
    //            $query->where('gyms.id', $gymId);
    //        })
    //        ->get(['id', 'name', 'surname']);
    //
    //    $warehouses = Warehouse::query()
    //        ->where('gym_id', $gymId)
    //        ->get(['id', 'name']);
    //
    //    return Inertia::render('Purchase/History', [
    //        'purchases' => $purchases,
    //        'filters' => $request->only([
    //            'search',
    //            'start_date',
    //            'end_date',
    //            'payment_method',
    //            'person_id',
    //            'warehouse_id',
    //        ]),
    //        'peoples' => $peoples,
    //        'warehouses' => $warehouses,
    //    ]);
    // }

    public function history(Request $request, string $locale)
    {
        $access = app(\App\Services\Access\PurchaseAccessService::class);
        $gymId = $access->gymId(auth()->user(), $access->action(__FUNCTION__));

        $data = $this->purchaseService->getHistoryData(
            locale: $locale,
            gymId: $gymId,
            filters: [
                'search' => trim((string) $request->get('search', '')),
                'start_date' => $request->get('start_date'),
                'end_date' => $request->get('end_date'),
                'payment_method_id' => $request->get('payment_method_id'),
                'person_id' => $request->get('person_id'),
                'warehouse_id' => $request->get('warehouse_id'),
            ]
        );

        return ListPagination::render('Purchase/History', [
            ...$data,
            'gateway' => ! config('permission.teams') || $access->capabilities(auth()->user())['refund']
                ? ['url' => config('hdm.gateway.url'), 'token' => config('hdm.gateway.token')] : [],
            'filters' => $request->only([
                'search',
                'start_date',
                'end_date',
                'payment_method_id',
                'person_id',
                'warehouse_id',
            ]),
        ], 'purchases');
    }

    public function refund(Request $request, string $locale, Purchase $purchase)
    {
        $validated = $request->validate([
            'payment_method_id' => [
                'required',
                'integer',
                Rule::exists('payment_methods', 'id')->where(
                    fn ($query) => $query->where('slug', '!=', 'free')
                ),
            ],
            'card_type_id' => ['nullable', 'integer', 'exists:card_types,id'],
            'reference' => ['nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_item_id' => ['required', 'integer', 'distinct', 'exists:purchase_items,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.qr_codes' => ['nullable', 'array'],
            'items.*.qr_codes.*' => ['required', 'string', 'distinct', 'max:2048'],
        ]);

        $access = app(\App\Services\Access\PurchaseAccessService::class);
        $gymId = $access->gymId(auth()->user(), $access->action(__FUNCTION__));
        if ((int) $purchase->gym_id !== (int) $gymId) {
            abort(404);
        }
        $this->hdmPurchaseReturnService->assertReady($purchase);
        $refund = $this->purchaseService->refund($purchase, $validated, (int) $gymId, (int) auth()->id());
        try {
            $printData = $this->hdmPurchaseReturnService->prepare($refund);
        } catch (\Throwable $exception) {
            report($exception);
            $printData = ['success' => false, 'message' => __('backend_messages.product_hdm_return_prepare_failed')];
        }

        return response()->json([
            'success' => $printData['success'],
            'refund_id' => $refund->id,
            'print_data' => $printData['need_print'] ?? false ? $printData['data'] : null,
            'message' => $printData['message'] ?? __('backend_messages.product_refund_recorded_successfully'),
        ]);
    }

    public function retryRefund(string $locale, PurchaseRefund $refund)
    {
        $access = app(\App\Services\Access\PurchaseAccessService::class);
        $gymId = $access->gymId(auth()->user(), $access->action(__FUNCTION__));
        if ((int) $refund->purchase?->gym_id !== (int) $gymId) {
            abort(404);
        }
        $printData = $this->hdmPurchaseReturnService->prepare($refund);

        return response()->json([
            'success' => $printData['success'],
            'print_data' => $printData['need_print'] ?? false ? $printData['data'] : null,
            'message' => $printData['message'] ?? null,
        ]);
    }

    // public function sell(Request $request, string $locale)
    // {
    //    $validated = $request->validate([
    //        'person_id' => ['nullable', 'exists:people,id'],
    //
    //        'payment_method' => ['required', 'in:cash,card'],
    //        'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
    //        'subtotal' => ['required', 'numeric', 'min:0'],
    //        'total' => ['required', 'numeric', 'min:0'],
    //        'cash_received' => ['nullable', 'numeric', 'min:0'],
    //        'change_amount' => ['nullable', 'numeric', 'min:0'],
    //
    //        'items' => ['required', 'array', 'min:1'],
    //        'items.*.product_id' => ['required', 'exists:inventory_products,id'],
    //        'items.*.quantity' => ['required', 'numeric', 'min:1'],
    //        'items.*.price' => ['required', 'numeric', 'min:0'],
    //        'items.*.total' => ['required', 'numeric', 'min:0'],
    //    ]);
    //
    //    $gymId = auth()->user()->gym_id ?? auth()->user()->gym?->id;
    //
    //    $cashierWarehouse = Warehouse::query()
    //        ->where('gym_id', $gymId)
    //        ->where('type', 'cashier')
    //        ->first();
    //
    //    if (!$cashierWarehouse) {
    //        return back()->withErrors([
    //            'sell' => 'Դրամարկղի պահեստը գտնված չէ։',
    //        ]);
    //    }
    //
    //    try {
    //        DB::transaction(function () use ($validated, $gymId, $cashierWarehouse) {
    //            $discountPercent = (float) ($validated['discount_percent'] ?? 0);
    //            $subtotal = 0;
    //            $purchaseItems = [];
    //
    //            foreach ($validated['items'] as $item) {
    //                $product = InventoryProduct::query()
    //                    ->where('gym_id', $gymId)
    //                    ->where('id', $item['product_id'])
    //                    ->firstOrFail();
    //
    //                $warehouseStock = WarehouseStock::query()
    //                    ->where('inventory_product_id', $product->id)
    //                    ->where('warehouse_id', $cashierWarehouse->id)
    //                    ->lockForUpdate()
    //                    ->first();
    //
    //                if (!$warehouseStock) {
    //                    throw ValidationException::withMessages([
    //                        'quantity' => 'Այս ապրանքը դրամարկղի պահեստում առկա չէ։',
    //                    ]);
    //                }
    //
    //                $quantity = (float) $item['quantity'];
    //
    //                if ($quantity > (float) $warehouseStock->quantity) {
    //                    throw ValidationException::withMessages([
    //                        'quantity' => 'Վաճառքի քանակը չի կարող մեծ լինել հասանելի քանակից։',
    //                    ]);
    //                }
    //
    //                $unitPrice = (float) $item['price'];
    //                $itemSubtotal = round($unitPrice * $quantity, 2);
    //                $itemDiscountAmount = round(($itemSubtotal * $discountPercent) / 100, 2);
    //                $itemFinalPrice = max(round($itemSubtotal - $itemDiscountAmount, 2), 0);
    //
    //                $subtotal += $itemSubtotal;
    //
    //                $purchaseItems[] = [
    //                    'product_id' => $product->id,
    //                    'quantity' => $quantity,
    //                    'unit_price' => $unitPrice,
    //                    'discount_percent' => $discountPercent,
    //                    'discount_amount' => $itemDiscountAmount,
    //                    'final_price' => $itemFinalPrice,
    //                ];
    //
    //                $warehouseStock->update([
    //                    'quantity' => (float) $warehouseStock->quantity - $quantity,
    //                ]);
    //            }
    //
    //            $subtotal = round($subtotal, 2);
    //            $discountAmount = round(($subtotal * $discountPercent) / 100, 2);
    //            $total = max(round($subtotal - $discountAmount, 2), 0);
    //            $cashReceived = (float) ($validated['cash_received'] ?? 0);
    //
    //            if ($validated['payment_method'] === 'cash' && $cashReceived < $total) {
    //                throw ValidationException::withMessages([
    //                    'cash_received' => 'Ստացված կանխիկ գումարը պետք է բավարար լինի վճարման համար։',
    //                ]);
    //            }
    //
    //            if ($validated['payment_method'] === 'card') {
    //                $cashReceived = 0;
    //            }
    //
    //            $changeAmount = $validated['payment_method'] === 'cash'
    //                ? max(round($cashReceived - $total, 2), 0)
    //                : 0;
    //
    //            $purchaseToken = (string) Str::uuid();
    //
    //            $purchase = Purchase::query()->create([
    //                'user_id' => auth()->id(),
    //                'gym_id' => $gymId,
    //                'warehouse_id' => $cashierWarehouse->id,
    //                'people_id' => $validated['person_id'] ?? null,
    //                'token' => $purchaseToken,
    //                'subtotal' => $subtotal,
    //                'tax' => 0,
    //                'discount' => $discountAmount,
    //                'discount_percent' => $discountPercent,
    //                'discount_amount' => $discountAmount,
    //                'total' => $total,
    //                'cash_received' => $cashReceived,
    //                'change_amount' => $changeAmount,
    //                'status' => 'completed',
    //                'payment_method' => $validated['payment_method'],
    //            ]);
    //
    //            foreach ($purchaseItems as $purchaseItem) {
    //                PurchaseItem::query()->create([
    //                    'purchase_id' => $purchase->id,
    //                    'purchase_token' => $purchaseToken,
    //                    'product_id' => $purchaseItem['product_id'],
    //                    'quantity' => $purchaseItem['quantity'],
    //                    'unit_price' => $purchaseItem['unit_price'],
    //                    'discount_percent' => $purchaseItem['discount_percent'],
    //                    'discount_amount' => $purchaseItem['discount_amount'],
    //                    'final_price' => $purchaseItem['final_price'],
    //                ]);
    //            }
    //        });
    //
    //        return back()->with('success', 'Վաճառքը հաջողությամբ ավարտվեց։');
    //    } catch (ValidationException $e) {
    //        throw $e;
    //    } catch (\Throwable $e) {
    //        report($e);
    //
    //        return back()->withErrors([
    //            'sell' => 'Վաճառքը չհաջողվեց կատարել։',
    //        ]);
    //    }
    // }

    public function sell(Request $request, string $locale)
    {
        $validated = $request->validate([
            'is_hdm' => ['required', 'boolean'],
            'hdm_processed_externally' => ['nullable', 'boolean'],
            'person_id' => ['nullable', 'exists:people,id'],

            'payment_method_id' => [
                'required',
                'integer',
                Rule::exists('payment_methods', 'id')->where(
                    fn ($query) => $query->where('slug', '!=', 'free')
                ),
            ],
            'card_type_id' => ['nullable', 'integer', 'exists:card_types,id'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'subtotal' => ['required', 'numeric', 'min:0'],
            'total' => ['required', 'numeric', 'min:0'],
            'cash_received' => ['nullable', 'numeric', 'min:0'],
            'change_amount' => ['nullable', 'numeric', 'min:0'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:inventory_products,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:1'],
            'items.*.price' => ['required', 'numeric', 'min:0'],
            'items.*.total' => ['required', 'numeric', 'min:0'],
            'items.*.qr_codes' => ['nullable', 'array'],
            'items.*.qr_codes.*' => ['required', 'string', 'max:2048', 'distinct'],
        ]);

        $access = app(\App\Services\Access\PurchaseAccessService::class);
        $gymId = $access->gymId(auth()->user(), $access->action(__FUNCTION__));

        try {
            $purchase = $this->purchaseService->sell(
                validated: $validated,
                gymId: $gymId,
                userId: auth()->id()
            );

            $printResult = $purchase->is_hdm
                ? $this->hdmPrintService->preparePurchasePrintData(
                    $purchase,
                    (bool) ($validated['hdm_processed_externally'] ?? false),
                )
                : ['success' => true, 'need_print' => false];
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'purchase_id' => $purchase->id,
                    'purchase_status' => $purchase->status,
                    'need_print' => ($printResult['success'] ?? false) && ($printResult['need_print'] ?? false),
                    'print_data' => $printResult['data'] ?? null,
                    'print_error' => ($printResult['success'] ?? false) ? null : $printResult,
                ], 201);
            }

            return back()->with('success', __('backend_messages.sale_completed_successfully'));
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors([
                'sell' => __('backend_messages.sale_could_not_be_completed'),
            ]);
        }
    }
}
