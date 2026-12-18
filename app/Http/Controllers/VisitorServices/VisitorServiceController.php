<?php

namespace App\Http\Controllers\VisitorServices;

use App\Support\ListPagination;
use App\Http\Controllers\Controller;
use App\Models\AttendanceSheet;
use App\Models\GymPerson;
use App\Models\Person;
use App\Models\PaymentMethod;
use App\Services\Hdm\HdmPrintService;
use App\Services\VisitorServices\VisitorServiceAccess;
use Carbon\Carbon;
use App\Models\VisitorService;
use App\Models\VisitorServiceCategory;
use App\Models\VisitorServiceSale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class VisitorServiceController extends Controller
{
    private function gymId(Request $request): int
    {
        $access = app(\App\Services\Access\VisitorServiceAccessService::class);
        if (config('permission.teams')) $access->authorize($request->user(), $access->action($request->route()?->getActionMethod() ?? ''));
        return $access->gymId($request->user());
    }

    private function assertPersonInGym(Person $person, int $gymId): void
    {
        abort_unless($person->gyms()->where('gyms.id', $gymId)
            ->wherePivot('type', '!=', 'guest')->exists(), 404);
    }

    public function categoriesIndex(Request $request)
    {
        $gymId = $this->gymId($request);
        return ListPagination::render('VisitorServices/Categories/Index', [
            'categories' => VisitorServiceCategory::query()
                ->where('gym_id', $gymId)
                ->withCount(['services' => fn ($q) => $q->where('gym_id', $gymId)])->orderBy('name')->orderBy('id')->paginate(ListPagination::size()),
        ], 'categories');
    }

    public function categoriesCreate(Request $request)
    {
        $this->gymId($request);

        return Inertia::render('VisitorServices/Categories/Create');
    }

    public function categoriesEdit(Request $request, string $locale, VisitorServiceCategory $category)
    {
        abort_unless($category->gym_id === $this->gymId($request), 404);

        return Inertia::render('VisitorServices/Categories/Edit', ['category' => $category]);
    }

    public function storeCategory(Request $request)
    {
        $gymId = $this->gymId($request);
        VisitorServiceCategory::query()->create([
            'gym_id' => $gymId,
            ...$this->validateCategory($request, $gymId),
        ]);

        return redirect()->route('visitor-services.categories.index', ['locale' => app()->getLocale()]);
    }

    public function updateCategory(Request $request, string $locale, VisitorServiceCategory $category)
    {
        $gymId = $this->gymId($request);
        abort_unless($category->gym_id === $gymId, 404);
        $category->update($this->validateCategory($request, $gymId, $category));

        return redirect()->route('visitor-services.categories.index', ['locale' => app()->getLocale()]);
    }

    private function validateCategory(Request $request, int $gymId, ?VisitorServiceCategory $category = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255',
                Rule::unique('visitor_service_categories', 'name')
                    ->where('gym_id', $gymId)->ignore($category?->id)],
            'active' => ['required', 'boolean'],
        ]);
    }

    public function index(Request $request)
    {
        $gymId = $this->gymId($request);
        return ListPagination::render('VisitorServices/Services/Index', [
            'services' => VisitorService::query()
                ->where('gym_id', $gymId)
                ->with(['category' => fn ($q) => $q->where('gym_id', $gymId)->select(['id', 'name'])])->orderBy('name')->orderBy('id')->paginate(ListPagination::size()),
        ], 'services');
    }

    public function createService(Request $request)
    {
        return Inertia::render('VisitorServices/Services/Create', [
            'categories' => VisitorServiceCategory::query()
                ->where('gym_id', $this->gymId($request))->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function editService(Request $request, string $locale, VisitorService $service)
    {
        $gymId = $this->gymId($request);
        abort_unless($service->gym_id === $gymId, 404);

        return Inertia::render('VisitorServices/Services/Edit', [
            'service' => $service,
            'categories' => VisitorServiceCategory::query()
                ->where('gym_id', $gymId)
                ->where(fn ($query) => $query->where('active', true)
                    ->orWhere('id', $service->visitor_service_category_id))
                ->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function storeService(Request $request)
    {
        $gymId = $this->gymId($request);
        VisitorService::query()->create(['gym_id' => $gymId, ...$this->validateService($request, $gymId)]);

        return redirect()->route('visitor-services.index', ['locale' => app()->getLocale()]);
    }

    public function updateService(Request $request, string $locale, VisitorService $service)
    {
        $gymId = $this->gymId($request);
        abort_unless($service->gym_id === $gymId, 404);
        $service->update($this->validateService($request, $gymId));

        return redirect()->route('visitor-services.index', ['locale' => app()->getLocale()]);
    }

    private function validateService(Request $request, int $gymId): array
    {
        $data = $request->validate([
            'visitor_service_category_id' => ['required',
                Rule::exists('visitor_service_categories', 'id')->where('gym_id', $gymId)],
            'name' => ['required', 'string', 'max:255'],
            'price' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'pricing_type' => ['required', Rule::in(['minute', 'visit'])],
            'active' => ['required', 'boolean'],
            'adg_code' => ['nullable', 'string', 'max:64'],
        ]);

        return [
            'visitor_service_category_id' => $data['visitor_service_category_id'],
            'name' => $data['name'],
            'price' => $data['price'],
            'pricing_type' => $data['pricing_type'],
            'duration_minutes' => null,
            'visits_limit' => null,
            'active' => $data['active'],
            'adg_code' => $data['adg_code'] ?? null,
        ];
    }

    public function salesIndex(Request $request)
    {
        $canCancel = ! config('permission.teams') || app(\App\Services\Access\VisitorServiceAccessService::class)->capabilities($request->user())['cancel'];
        return ListPagination::render('VisitorServices/Sales/Index', [
            'sales' => VisitorServiceSale::query()
                ->where('gym_id', $this->gymId($request))
                ->with('person:id,name,surname')
                ->latest('id')->paginate(ListPagination::size()),
            'gateway' => $canCancel ? [
                'url' => config('hdm.gateway.url'),
                'token' => config('hdm.gateway.token'),
            ] : [],
        ], 'sales');
    }

    public function createSale(Request $request, string $locale, Person $person)
    {
        $gymId = $this->gymId($request);
        $this->assertPersonInGym($person, $gymId);

        return Inertia::render('VisitorServices/Sales/Create', [
            'person' => $person->only(['id', 'name', 'surname', 'phone']),
            'services' => VisitorService::query()
                ->where('gym_id', $gymId)->where('active', true)
                ->whereHas('category', fn ($query) => $query->where('gym_id', $gymId)->where('active', true))
                ->with('category:id,name')->orderBy('name')->get(),
            'gateway' => [
                'url' => config('hdm.gateway.url'),
                'token' => config('hdm.gateway.token'),
            ],
        ]);
    }

    public function storeForPerson(Request $request, string $locale, Person $person)
    {
        $this->assertPersonInGym($person, $this->gymId($request));
        $request->merge(['person_id' => $person->id]);

        return $this->storeSale($request);
    }

    public function searchPeople(Request $request)
    {
        $gymId = $this->gymId($request);
        $query = trim((string) $request->query('q', ''));

        return response()->json(Person::query()
            ->whereHas('gyms', fn ($gyms) => $gyms->where('gyms.id', $gymId)
                ->where('gym_person.type', '!=', 'guest'))
            ->when($query !== '', fn ($people) => $people->where(function ($people) use ($query) {
                $people->where('name', 'like', "%{$query}%")
                    ->orWhere('surname', 'like', "%{$query}%")
                    ->orWhere('phone', 'like', "%{$query}%");
            }))
            ->orderBy('name')->orderBy('surname')
            ->limit(20)->get(['id', 'name', 'surname', 'phone']));
    }

    public function storeSale(Request $request)
    {
        $gymId = $this->gymId($request);
        $data = $request->validate([
            'visitor_service_id' => ['required', Rule::exists('visitor_services', 'id')->where('gym_id', $gymId)->where('active', true)],
            'person_id' => [
                'required', 'integer',
                Rule::exists('gym_person', 'person_id')->where('gym_id', $gymId)
                    ->whereNot('type', 'guest')->withoutTrashed(),
                Rule::exists('people', 'id')->withoutTrashed(),
            ],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'payment_method' => ['required', Rule::in(['cash', 'card', 'transfer'])],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'is_hdm' => ['sometimes', 'boolean'],
            'hdm_processed_externally' => ['nullable', 'boolean'],
        ]);

        $result = DB::transaction(function () use ($data, $gymId, $request) {
            $service = VisitorService::query()->where('gym_id', $gymId)->where('active', true)
                ->whereHas('category', fn ($query) => $query->where('gym_id', $gymId)->where('active', true))
                ->lockForUpdate()->findOrFail($data['visitor_service_id']);
            $pricingType = $service->pricing_type;
            if ($pricingType !== null && ! isset($data['quantity'])) {
                throw ValidationException::withMessages(['quantity' => 'The quantity is required.']);
            }
            $quantity = $pricingType === null ? 1 : (int) $data['quantity'];
            if ($pricingType === 'minute' && $quantity > 1440) {
                throw ValidationException::withMessages(['quantity' => 'Minutes cannot exceed 1440.']);
            }
            $totalCents = (int) round((float) $service->price * 100) * $quantity;
            if ($totalCents > 999999999999) {
                throw ValidationException::withMessages(['quantity' => 'The total price is too large.']);
            }
            $totalPrice = number_format($totalCents / 100, 2, '.', '');
            if (($data['is_hdm'] ?? false) && (blank($service->adg_code) || $totalCents <= 0)) {
                throw ValidationException::withMessages(['is_hdm' => 'An HDM sale requires a positive price and service ADG code.']);
            }
            $paymentMethod = PaymentMethod::query()->where('slug', $data['payment_method'])->first();
            if (($data['is_hdm'] ?? false) && ! $paymentMethod) {
                throw ValidationException::withMessages(['payment_method' => 'Payment method is unavailable.']);
            }
            $sale = VisitorServiceSale::query()->create([
                'visitor_service_id' => $service->id,
                'gym_id' => $gymId,
                'person_id' => $data['person_id'],
                'sold_by' => $request->user()->id,
                'name' => $service->name,
                'price' => $totalPrice,
                'unit_price' => $pricingType === null ? null : $service->price,
                'pricing_type' => $pricingType,
                'duration_minutes' => $pricingType === 'minute' ? $quantity : $service->duration_minutes,
                'visits_limit' => $pricingType === 'minute' ? 1 : ($pricingType === 'visit' ? $quantity : $service->visits_limit),
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'],
                'payment_method' => $data['payment_method'],
                'payment_method_id' => $paymentMethod?->id,
                'is_hdm' => (bool) ($data['is_hdm'] ?? false),
                'adg_code' => $service->adg_code,
            ]);
            $print = $sale->is_hdm
                ? app(HdmPrintService::class)->prepareVisitorServicePrintData(
                    $sale, (bool) ($data['hdm_processed_externally'] ?? false),
                )
                : ['success' => true, 'need_print' => false];

            return ['sale' => $sale, 'print' => $print];
        });

        if ($request->expectsJson()) {
            return response()->json([
                'sale_id' => $result['sale']->id,
                'need_print' => $result['print']['need_print'] ?? false,
                'print_data' => $result['print']['data'] ?? null,
                'print_error' => ($result['print']['success'] ?? false) ? null : ($result['print']['message'] ?? 'HDM receipt could not be prepared.'),
            ]);
        }

        return redirect()->route('visitor-services.sales.index', ['locale' => app()->getLocale()]);
    }

    public function recordEntry(Request $request, string $locale, VisitorServiceSale $sale, VisitorServiceAccess $access)
    {
        $gymId = $this->gymId($request);
        abort_unless($sale->gym_id === $gymId, 404);
        $data = $request->validate([
            'action' => ['required', Rule::in(['entry'])],
            'detected_at' => ['nullable', 'date'],
            'entry_code' => ['nullable', 'string'],
            'scan_type' => ['nullable', 'string'],
            'online' => ['nullable'],
            'local_ip' => ['nullable', 'string'],
            'mac' => ['nullable', 'string'],
        ]);
        $at = isset($data['detected_at'])
            ? Carbon::parse($data['detected_at'], 'Asia/Yerevan')
            : now('Asia/Yerevan');

        return DB::transaction(function () use ($sale, $gymId, $data, $at, $access) {
            $person = Person::query()->lockForUpdate()->findOrFail($sale->person_id)->forGym($gymId);
            $link = GymPerson::query()->where('person_id', $person->id)->where('gym_id', $gymId)
                ->lockForUpdate()->first();
            if (! $link || $link->is_blocked || $link->type === 'guest') {
                throw ValidationException::withMessages(['service' => 'This visitor cannot enter.']);
            }
            if (! $access->availableSale($person, $gymId, $at)) {
                throw ValidationException::withMessages(['service' => 'Service is no longer available.']);
            }
            $attendance = AttendanceSheet::query()->create([
                'relation_id' => $person->id,
                'relation_type' => Person::class,
                'gym_id' => $gymId,
                'entry_code' => $data['entry_code'] ?? null,
                'date' => $at,
                'type' => $data['scan_type'] ?? null,
                'direction' => 'entry',
                'online' => $data['online'] ?? null,
                'local_ip' => $data['local_ip'] ?? null,
                'mac' => $data['mac'] ?? null,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            $use = $access->useForEntry($person, $gymId, $at, $attendance, $sale->id);
            if (! $use) {
                throw ValidationException::withMessages(['service' => 'Service is no longer available.']);
            }

            return response()->json(['attendance_id' => $attendance->id, 'service_sale_id' => $sale->id]);
        });
    }

    public function cancelSale(Request $request, string $locale, VisitorServiceSale $sale)
    {
        abort_unless($sale->gym_id === $this->gymId($request), 404);
        $print = DB::transaction(function () use ($sale, $request) {
            $sale = VisitorServiceSale::query()->lockForUpdate()->findOrFail($sale->id);
            if ($sale->status !== 'active') {
                throw ValidationException::withMessages(['cancel' => 'Only an active sale can be cancelled.']);
            }
            $print = app(HdmPrintService::class)->prepareVisitorServiceReturnData($sale);
            if (! $print['success']) {
                throw ValidationException::withMessages(['cancel' => $print['message']]);
            }
            if (($print['need_print'] ?? false) && ! $request->expectsJson()) {
                throw ValidationException::withMessages(['cancel' => 'The fiscal return must be completed from the sales page.']);
            }
            $sale->update(['status' => ($print['need_print'] ?? false) ? 'cancellation_pending' : 'cancelled']);

            return $print;
        });

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'print_data' => ($print['need_print'] ?? false) ? $print['data'] : null,
            ]);
        }

        return back();
    }
}
