<?php

namespace App\Http\Controllers\Membership;

use App\Support\ListPagination;
use App\Http\Controllers\Controller;
use App\Http\Requests\MembershipSales\ChangeMembershipSaleTrainerRequest;
use App\Http\Requests\MembershipSales\ResolveCardPaymentRequest;
use App\Http\Requests\MembershipSales\StoreMembershipSaleFreezeRequest;
use App\Http\Requests\MembershipSales\StoreMembershipSaleGuestRequest;
use App\Http\Requests\MembershipSales\StoreMembershipSalePaymentRequest;
use App\Http\Requests\MembershipSales\StoreMembershipSaleRefundRequest;
use App\Http\Requests\MembershipSales\StoreMembershipSaleReminderRequest;
use App\Http\Requests\MembershipSales\StoreMembershipSaleRequest;
use App\Http\Requests\MembershipSales\StoreMembershipSaleTerminationRequest;
use App\Http\Requests\MembershipSales\UpdateMembershipSaleRequest;
use App\Models\SaleContract;
use App\Models\MembershipPlan;
use App\Models\GymSetting;
use App\Models\Person;
use App\Models\SaleContractSetting;
use App\Services\Hdm\HdmPrepaymentTerminationService;
use App\Services\Hdm\HdmCardPaymentService;
use App\Services\Hdm\HdmPrintService;
use App\Services\Hdm\HdmReturnService;
use App\Services\MembershipSales\MembershipSaleFreezeService;
use App\Services\MembershipSales\MembershipSaleGuestService;
use App\Services\MembershipSales\MembershipSaleService;
use App\Services\Turnstile\EntryExitSystemService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class MembershipSaleController extends Controller
{
    public function __construct(
        protected MembershipSaleService $membershipSaleService,
        protected MembershipSaleGuestService $membershipSaleGuestService,
        protected MembershipSaleFreezeService $membershipSaleFreezeService,
        protected EntryExitSystemService $entryExitSystemService,
        protected HdmPrintService $hdmPrintService,
        protected HdmReturnService $hdmReturnService,
        protected HdmPrepaymentTerminationService $hdmPrepaymentTerminationService,
    ) {}

    public function list(Request $request)
    {
        return ListPagination::render('MembershipSales/List', [
            'membershipSales' => $this->membershipSaleService->getAllPaginated(perPage: ListPagination::size(), filters: $request->query()),
            ...$this->membershipSaleService->filterOptions(),
        ], 'membershipSales');
    }

    public function create($locale, $person)
    {
        $singleVisitOnly = request()->boolean('single_visit');
        $options = $this->membershipSaleService->formOptions((int) $person);
        if ($singleVisitOnly) {
            abort_unless($options['selectedPerson']?->type === 'newcomer', 404);
        }
        if ($singleVisitOnly || request()->user()->hasOnlyRole('manager')) {
            $options['membershipPlans'] = $options['membershipPlans']
                ->filter(fn (MembershipPlan $plan) => $plan->duration_type === 'visit'
                    && (int) $plan->visits_limit === 1)
                ->values();
        }

        return Inertia::render('MembershipSales/Create', [
            ...$options,
            'membershipStartModes' => GymSetting::query()
                ->whereIn('gym_id', $options['membershipPlans']->pluck('gym_id')->unique())
                ->pluck('membership_start_mode', 'gym_id'),
            'singleVisitOnly' => $singleVisitOnly,
            'defaultIsHdm' => true,
            'gateway' => $this->hdmGateway(),
        ]);
    }

    public function storeSingleVisit(StoreMembershipSaleRequest $request, $locale, $person)
    {
        abort_unless(Person::query()->findOrFail((int) $person)->type === 'newcomer', 404);
        $plan = MembershipPlan::query()->findOrFail((int) $request->validated('membership_plan_id'));
        if ($plan->duration_type !== 'visit' || (int) $plan->visits_limit !== 1) {
            throw ValidationException::withMessages([
                'membership_plan_id' => __('validation.in', ['attribute' => __('backend.attributes.membership_plan')]),
            ]);
        }

        return $this->store($request, $locale, $person);
    }

    public function store(StoreMembershipSaleRequest $request, $locale, $person)
    {
        $data = $request->validated();
        $membershipSale = $this->membershipSaleService->store($data);
        $redirect = SaleContract::query()->where('membership_sale_id', $membershipSale->id)->exists()
            ? $this->accessibleRedirect('profile', route('sale_contract.show', ['locale' => app()->getLocale(), 'sale' => $membershipSale->id]))
            : $this->accessibleRedirect('view', route('membership_sale.list', ['locale' => app()->getLocale()]));

        if ($request->expectsJson()) {
            $payment = $membershipSale->payments
                ->where('type', 'payment')
                ->whereIn('status', ['paid', 'pending'])
                ->filter(fn ($payment) => (float) $payment->amount > 0)
                ->sortByDesc('id')
                ->first();
            $printResult = $payment?->is_hdm
                ? $this->hdmPrintService->preparePrintData(
                    $payment,
                    (bool) ($data['hdm_processed_externally'] ?? false),
                )
                : ['success' => true, 'need_print' => false];

            return response()->json([
                'success' => true,
                'message' => ($printResult['success'] ?? false)
                    ? 'Membership sale created successfully.'
                    : 'Membership sale created, but HDM receipt preparation failed: '.($printResult['message'] ?? ''),
                'membership_sale' => $membershipSale,
                'need_print' => ($printResult['success'] ?? false) && ($printResult['need_print'] ?? false),
                'print_data' => $printResult['data'] ?? null,
                'print_error' => ($printResult['success'] ?? false) ? null : $printResult,
                'redirect' => $redirect,
            ], 201);
        }

        return redirect()
            ->to($redirect)
            ->with('success', 'Membership sale created successfully.');
    }

    public function edit($locale, $id)
    {
        $membershipSale = $this->membershipSaleService->getById((int) $id);

        return Inertia::render('MembershipSales/Edit', [
            'membershipSale' => $membershipSale,
            'discountsLocked' => $this->membershipSaleService->discountsLocked($membershipSale),
            ...$this->membershipSaleService->formOptions((int) $membershipSale->person_id),
        ]);
    }

    public function payments($locale, $id)
    {
        $pageData = $this->membershipSaleService->paymentPageData((int) $id);

        return ListPagination::render('MembershipSales/Payments', [
            ...$pageData,
            'paymentHistory' => ListPagination::collection($pageData['membershipSale']->payments->map->only(['id'])),
            'prepaymentTermination' => $this->hdmPrepaymentTerminationService
                ->pageData($pageData['membershipSale']),
            'gateway' => $this->hdmGateway(),
        ], 'paymentHistory');
    }

    public function guests($locale, $id)
    {
        $data = $this->membershipSaleGuestService->guestPageData((int) $id);
        $data['personMembership']->unsetRelation('guests');
        $data['guests'] = ListPagination::collection($data['guests']);

        return ListPagination::render('MembershipSales/Guests', $data, 'guests');
    }

    public function freezes($locale, $id)
    {
        try {
            $data = $this->membershipSaleFreezeService->freezePageData((int) $id);
            $data['personMembership']->unsetRelation('freezes');
            $data['freezePeriods'] = $data['freezes']->map(fn (array $freeze): array => array_intersect_key(
                $freeze,
                array_flip(['start_date', 'end_date', 'cancel_effective_date']),
            ));
            $data['freezes'] = ListPagination::collection($data['freezes']);

            return ListPagination::render('MembershipSales/Freezes', $data, 'freezes');
        } catch (ValidationException $e) {
            return redirect()
                ->to($this->accessibleRedirect('view', route('membership_sale.list', ['locale' => app()->getLocale()])))
                ->withErrors($e->errors());
        }
    }

    public function changeTrainer($locale, $id)
    {
        try {
            return Inertia::render('MembershipSales/ChangeTrainer', $this->membershipSaleService->trainerChangePageData((int) $id));
        } catch (ValidationException $e) {
            return redirect()
                ->to($this->accessibleRedirect('view', route('membership_sale.list', ['locale' => app()->getLocale()])))
                ->withErrors($e->errors());
        }
    }

    public function updateTrainer(ChangeMembershipSaleTrainerRequest $request, $locale, $id)
    {
        $this->membershipSaleService->changeTrainer((int) $id, $request->validated());

        return redirect()
            ->to($this->accessibleRedirect('view', route('membership_sale.list', ['locale' => app()->getLocale()])))
            ->with('success', 'Trainer changed successfully.');
    }

    public function storeFreeze(StoreMembershipSaleFreezeRequest $request, $locale, $id)
    {
        $this->membershipSaleFreezeService->storeFreeze((int) $id, $request->validated());

        return redirect()
            ->route('membership_sale.freezes', ['locale' => app()->getLocale(), 'id' => $id])
            ->with('success', 'Membership frozen successfully.');
    }

    public function cancelFreeze($locale, $id, $freeze)
    {
        $this->membershipSaleFreezeService->cancelFreeze((int) $id, (int) $freeze);

        return redirect()
            ->route('membership_sale.freezes', ['locale' => app()->getLocale(), 'id' => $id])
            ->with('success', __('backend.membership_sales.freeze_cancelled_successfully'));
    }

    public function storeGuest(StoreMembershipSaleGuestRequest $request, $locale, $id)
    {
        $this->membershipSaleGuestService->storeGuest((int) $id, $request->validated());

        return redirect()
            ->route('membership_sale.guests', ['locale' => app()->getLocale(), 'id' => $id])
            ->with('success', 'Guest added successfully.');
    }

    public function lookupGuest(Request $request, $locale, $id)
    {
        $request->validate([
            'phone' => ['required', 'string'],
        ]);

        return response()->json(
            $this->membershipSaleGuestService->lookupGuestPerson((int) $id, $request->query('phone'))
        );
    }

    public function storePayment(StoreMembershipSalePaymentRequest $request, $locale, $id)
    {
        $payment = $this->membershipSaleService->storePayment((int) $id, $request->validated());
        $showContract = SaleContractSetting::query()->where('gym_id', $payment->membershipSale->gym_id)->where('enabled', true)->exists()
            && SaleContract::query()->where('membership_sale_id', $id)->exists();
        $redirect = $showContract
            ? $this->accessibleRedirect('profile', route('sale_contract.show', ['locale' => app()->getLocale(), 'sale' => $id]))
            : route('membership_sale.payments', ['locale' => app()->getLocale(), 'id' => $id]);

        if ($request->expectsJson()) {
            $printResult = $payment->is_hdm
                ? $this->hdmPrintService->preparePrintData($payment)
                : ['success' => true, 'need_print' => false];

            return response()->json([
                'success' => true,
                'message' => ($printResult['success'] ?? false)
                    ? 'Payment saved successfully.'
                    : 'Payment saved, but HDM receipt preparation failed: '.($printResult['message'] ?? ''),
                'need_print' => ($printResult['success'] ?? false) && ($printResult['need_print'] ?? false),
                'print_data' => $printResult['data'] ?? null,
                'print_error' => ($printResult['success'] ?? false) ? null : $printResult,
                'redirect' => $redirect,
            ], 201);
        }

        return redirect()
            ->to($redirect)
            ->with('success', 'Payment saved successfully.');
    }

    public function checkPaymentHdmReceipt(Request $request, $locale, $id, $payment)
    {
        // Re-enable after the gateway command and receipt response adapter are verified.
        return response()->json([
            'success' => false,
            'message' => __('backend.membership_sales.card_receipt_check_deferred'),
        ], 422);
    }

    public function resolveCardPayment(ResolveCardPaymentRequest $request, $locale, $id, $payment)
    {
        $resolved = app(HdmCardPaymentService::class)->resolveManually((int) $id, (int) $payment, $request->validated());

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'payment_status' => $resolved->status]);
        }

        return to_route('membership_sale.payments', ['locale' => app()->getLocale(), 'id' => $id]);
    }

    public function retryPaymentHdmReceipt($locale, $id, $payment)
    {
        $sale = $this->membershipSaleService->getById((int) $id);
        $membershipPayment = $sale->payments()
            ->whereKey((int) $payment)
            ->where('type', 'payment')
            ->firstOrFail();
        $result = $this->hdmPrintService->prepareRetryData($membershipPayment);

        return response()->json([
            ...$result,
            'print_data' => $result['data'] ?? null,
            'redirect' => route('membership_sale.payments', [
                'locale' => app()->getLocale(),
                'id' => $id,
            ]),
        ], ($result['success'] ?? false) ? 200 : 422);
    }

    public function storeReminder(StoreMembershipSaleReminderRequest $request, $locale, $id)
    {
        $this->membershipSaleService->createPaymentReminder((int) $id, $request->validated());

        return back()->with('success', __('backend_messages.reminder_scheduled'));
    }

    public function storeRefund(StoreMembershipSaleRefundRequest $request, $locale, $id)
    {
        $refund = $this->membershipSaleService->storeRefund((int) $id, $request->validated());

        if ($request->expectsJson()) {
            $printResult = $refund->is_hdm
                ? $this->hdmReturnService->prepareReturnData($refund)
                : ['success' => true, 'need_print' => false];

            return response()->json([
                'success' => true,
                'message' => ($printResult['success'] ?? false)
                    ? 'Refund saved successfully.'
                    : 'Refund saved, but HDM return preparation failed: '.($printResult['message'] ?? ''),
                'refund' => $refund,
                'need_print' => ($printResult['success'] ?? false) && ($printResult['need_print'] ?? false),
                'print_data' => $printResult['data'] ?? null,
                'print_error' => ($printResult['success'] ?? false) ? null : $printResult,
                'redirect' => route('membership_sale.payments', [
                    'locale' => app()->getLocale(),
                    'id' => $id,
                ]),
            ], 201);
        }

        return redirect()
            ->route('membership_sale.payments', ['locale' => app()->getLocale(), 'id' => $id])
            ->with('success', 'Refund saved successfully.');
    }

    public function terminateWithPrepaymentRefund(
        StoreMembershipSaleTerminationRequest $request,
        $locale,
        $id,
    ) {
        $sale = $this->membershipSaleService->getById((int) $id);
        $result = $this->hdmPrepaymentTerminationService->start($sale, $request->validated());

        return response()->json([
            ...$result,
            'redirect' => route('membership_sale.payments', [
                'locale' => app()->getLocale(),
                'id' => $id,
            ]),
        ], 201);
    }

    public function resumePrepaymentTermination($locale, $id)
    {
        $sale = $this->membershipSaleService->getById((int) $id);
        $result = $this->hdmPrepaymentTerminationService->resume($sale);

        return response()->json([
            ...$result,
            'redirect' => route('membership_sale.payments', [
                'locale' => app()->getLocale(),
                'id' => $id,
            ]),
        ]);
    }

    public function cancel($locale, $id)
    {
        $this->membershipSaleService->cancelMembership((int) $id);

        return redirect()
            ->route('membership_sale.payments', ['locale' => app()->getLocale(), 'id' => $id])
            ->with('success', 'Membership cancelled successfully.');
    }

    public function update(UpdateMembershipSaleRequest $request, $locale, $id)
    {
        $this->membershipSaleService->update((int) $id, $request->validated());

        return redirect()
            ->to($this->accessibleRedirect('view', route('membership_sale.list', ['locale' => app()->getLocale()])))
            ->with('success', 'Membership sale updated successfully.');
    }

    public function destroy($locale, $id)
    {
        $this->membershipSaleService->delete((int) $id);

        return redirect()
            ->to($this->accessibleRedirect('view', route('membership_sale.list', ['locale' => app()->getLocale()])))
            ->with('success', 'Membership sale deleted successfully.');
    }

    public function activateWaitingMembership(Request $request, $locale, $id)
    {
        $context = $request->validate([
            'action' => ['required', 'string'],
            'detected_at' => ['nullable', 'date'],
            'entry_code' => ['nullable', 'string'],
            'scan_type' => ['nullable', 'string'],
            'online' => ['nullable'],
            'local_ip' => ['nullable', 'string'],
            'mac' => ['nullable', 'string'],
            'guest_id' => ['nullable', 'integer', 'min:1'],
            'membership_ids' => ['nullable', 'array', 'min:1'],
            'membership_ids.*' => ['integer', 'distinct'],
        ]);

        $membershipIds = $context['membership_ids'] ?? [(int) $id];
        unset($context['membership_ids']);

        return response()->json(
            $this->entryExitSystemService->finalizeTurnstileMembershipSelection($membershipIds, auth()->user(), $context)
        );
    }

    private function accessibleRedirect(string $action, string $target): string
    {
        if (! config('permission.teams')) return $target;
        $flags = app(\App\Services\MembershipSales\MembershipAccessService::class)->capabilities(auth()->user());
        return ($flags[$action] ?? false) ? $target : route('dashboard', ['locale' => app()->getLocale()]);
    }

    private function hdmGateway(): array
    {
        return [
            'url' => config('hdm.gateway.url'),
            'token' => config('hdm.gateway.token'),
        ];
    }
}
