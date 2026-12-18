<?php

namespace App\Http\Controllers\Products;

use App\Support\ListPagination;
use App\Http\Controllers\Controller;
use App\Http\Requests\Products\ProductEditRequest;
use App\Http\Requests\Products\ProductStoreRequest;
use App\Http\Requests\Products\ReceiveProductBatchRequest;
use App\Models\InventoryProduct;
use App\Services\Category\CategoryService;
use App\Services\MeasurementUnit\MeasurementUnitService;
use App\Services\Products\ProductsService;
use App\Services\Products\ProductBatchService;
use App\Services\Warehouses\WarehouseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class ProductsController extends Controller
{
    public function __construct(
        private ProductsService $productsService,
        private ProductBatchService $productBatchService,
        private CategoryService $categoryService,
        private MeasurementUnitService $measurementUnitService,
        private WarehouseService $warehouseService
    ) {}

    private function authorizeInventoryManagement(): void
    {
        if (config('permission.teams')) {
            app(\App\Services\Access\InventoryAccessService::class)->authorize('products');
            return;
        }
        abort_unless(
            Auth::user()?->hasAnyRole(['owner', 'admin', 'super_admin', 'sales_manager', 'manager']),
            403,
            'You are not allowed to manage products.'
        );
    }

    public function index(Request $request, string $locale)
    {
        $filters = [
            'gym_id' => auth()->user()->gym_id,
            'category_id' => $request->filled('category_id') ? $request->category_id : null,
            'sub_category_id' => $request->filled('sub_category_id') ? $request->sub_category_id : null,
            'name' => $request->filled('name') ? $request->name : null,
            'warehouse_id' => $request->get('warehouse_id'),

        ];

        $categories = $this->categoryService->forProductSelection($locale, 100, pageName: 'category_options_page');

        $products = $this->productsService->getProducts(
            $filters,
            $locale,
            ListPagination::size()
        );

        $warehouses = $this->warehouseService->forProductSelection(pageName: 'warehouse_options_page');

        return ListPagination::render('Products/Index', [
            'products' => $products,
            'categories' => $categories,
            'filters' => $filters,
            'warehouses' => $warehouses
        ], 'products');
    }

    public function create(string $locale, int $perPage = 100)
    {
        $this->authorizeInventoryManagement();

        $categories = $this->categoryService->forProductSelection($locale, 100, pageName: 'category_options_page');
        $warehouses = $this->warehouseService->forProductSelection(pageName: 'warehouse_options_page');
        return Inertia::render('Products/Create', [

            'categories' => $categories,
            'warehouses' => $warehouses,
            'measurementUnits' => $this->measurementUnitService->getAll($locale, $perPage),
        ]);
    }

    public function store(ProductStoreRequest $request, string $locale)
    {
        $this->authorizeInventoryManagement();

        $this->productsService->createProduct($request->validated());

        return redirect()
            ->route('products.index', ['locale' => $locale])
            ->with('success', 'Product created successfully');
    }

    public function edit(string $locale, int $id)
    {
        $this->authorizeInventoryManagement();

        $product = $this->productsService->getProductForEdit($id);

        return Inertia::render('Products/Edit', [
            'product' => $product,
        ]);
    }

    public function update(ProductEditRequest $request, string $locale, int $id)
    {
        $this->authorizeInventoryManagement();

        $data = $request->validated();

        $this->productsService->updateProduct($id, $data);

        return redirect()
            ->route('products.index', ['locale' => $locale])
            ->with('success', 'Product updated successfully');
    }

    public function destroy(string $locale, int $id)
    {
        $this->authorizeInventoryManagement();
        $this->productsService->delete($id);

        return redirect()->route('products.index', ['locale' => $locale]);
    }

    public function receiveBatch(string $locale, int $id)
    {
        $this->authorizeInventoryManagement();
        $product = InventoryProduct::query()
            ->with(['translations', 'warehouseStocks' => fn ($query) => $query->orderBy('created_at')->orderBy('id'), 'warehouseStocks.warehouse'])
            ->where('gym_id', Auth::user()->gym_id)
            ->findOrFail($id);

        return Inertia::render('Products/ReceiveBatch', ['product' => $product]);
    }

    public function storeBatch(ReceiveProductBatchRequest $request, string $locale, int $id)
    {
        $this->authorizeInventoryManagement();
        $data = $request->validated();
        $this->productBatchService->receive(
            $id,
            (int) Auth::user()->gym_id,
            (int) $data['warehouse_id'],
            (int) $data['quantity'],
            $data['qr_codes'] ?? [],
            Auth::user()->uuid,
        );

        return redirect()
            ->route('products.index', ['locale' => $locale])
            ->with('success', __('backend_messages.product_batch_received_successfully'));
    }
}
