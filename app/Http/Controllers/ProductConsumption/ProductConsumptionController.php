<?php

namespace App\Http\Controllers\ProductConsumption;

use App\Support\ListPagination;
use App\Helpers\MyHelper;
use App\Http\Controllers\Controller;
use App\Http\Requests\ProductConsumption\ProductConsumptionStoreRequest;
use App\Models\ProductConsumption;
use App\Services\ProductConsumption\ProductConsumptionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class ProductConsumptionController extends Controller
{
    public function __construct(
        private ProductConsumptionService $productConsumptionService
    ) {}

    private function authorizeInventoryManagement(): void
    {
        if (config('permission.teams')) {
            app(\App\Services\Access\InventoryAccessService::class)->authorize('consumption');
            return;
        }
        abort_unless(
            Auth::user()?->hasAnyRole(['owner', 'admin', 'super_admin', 'sales_manager', 'manager']),
            403,
            'You are not allowed to manage product movements.'
        );
    }


    public function index(Request $request, string $locale)
    {
        $search = $request->get('search');

        //$consumptions = ProductConsumption::query()
        //    ->with([
        //        'product.translations' => function ($query) use ($locale) {
        //            $query->where('locale', $locale);
        //        },
        //    ])
        //    ->when($search, function ($query) use ($search, $locale) {
        //        $query->where(function ($q) use ($search, $locale) {
        //            $q->where('description', 'like', "%{$search}%")
        //                ->orWhereHas('product.translations', function ($translationQuery) use ($search, $locale) {
        //                    $translationQuery
        //                        ->where('locale', $locale)
        //                        ->where('name', 'like', "%{$search}%");
        //                });
        //        });
        //    })
        //    ->latest()
        //    ->paginate(10)
        //    ->withQueryString();
        $conditions = config('permission.teams')
            ? app(\App\Services\Access\InventoryAccessService::class)->catalogConditions('consumption')
            : ['gym_id' => MyHelper::find_auth_user_client()];
        $consumptions = ProductConsumption::query()
            ->with([
                'product.translations' => function ($query) use ($locale) {
                    $query->where('locale', $locale);
                },
            ])

            ->whereHas('product', function ($query) use ($conditions) {
                $query->where($conditions);
            })

            ->when($search, function ($query) use ($search, $locale) {
                $query->where(function ($q) use ($search, $locale) {
                    $q->where('description', 'like', "%{$search}%")
                        ->orWhereHas('product.translations', function ($translationQuery) use ($search, $locale) {
                            $translationQuery
                                ->where('locale', $locale)
                                ->where('name', 'like', "%{$search}%");
                        });
                });
            })
            ->latest()
            ->paginate(ListPagination::size())
            ->withQueryString();

        return ListPagination::render('ProductConsumption/Index', [
            'consumptions' => $consumptions,
            'paginationLinks' => $consumptions->links(),
            'filters' => [
                'search' => $search,
            ],
        ], 'consumptions');
    }
    public function create(Request $request)
    {
        $this->authorizeInventoryManagement();

        $validated = $request->validate(['product_ids' => ['sometimes', 'array'], 'product_ids.*' => ['integer', 'distinct']]);
        $productIds = $validated['product_ids'] ?? [];
        $products = $this->productConsumptionService->getProductsForConsumption($productIds);
        return Inertia::render('ProductConsumption/Create', [
            'products' => $products,
        ]);
    }

    public function store(ProductConsumptionStoreRequest $request)
    {
        $this->authorizeInventoryManagement();

        $this->productConsumptionService->store($request->input('products'));

        return redirect()
            ->route(config('permission.teams') && ! app(\App\Services\Access\InventoryAccessService::class)->capabilities(auth()->user())['products']
                ? 'product-consumptions.index' : 'products.index', ['locale' => app()->getLocale()])
            ->with('success', 'Product consumption saved successfully.');
    }

    public function lookup(Request $request)
    {
        $this->authorizeInventoryManagement();
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100']]);

        return response()->json($this->productConsumptionService->lookup($data['search'] ?? ''));
    }
}
