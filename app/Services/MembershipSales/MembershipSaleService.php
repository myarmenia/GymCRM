<?php

namespace App\Services\MembershipSales;

use App\DTO\MembershipPlanPayments\MembershipPlanPaymentDTO;
use App\DTO\MembershipSaleDiscounts\MembershipSaleDiscountDTO;
use App\DTO\MembershipSales\MembershipSaleDTO;
use App\DTO\PersonMemberships\PersonMembershipDTO;
use App\DTO\SalespersonCommissions\SalespersonCommissionDTO;
use App\DTO\TrainerCommissions\TrainerCommissionDTO;
use App\Interfaces\MembershipPlanPayments\MembershipPlanPaymentInterface;
use App\Interfaces\MembershipSaleDiscounts\MembershipSaleDiscountInterface;
use App\Interfaces\MembershipSales\MembershipSaleInterface;
use App\Interfaces\PersonMemberships\PersonMembershipInterface;
use App\Interfaces\SalespersonCommissions\SalespersonCommissionInterface;
use App\Interfaces\TrainerCommissions\TrainerCommissionInterface;
use App\Models\Discount;
use App\Models\Guest;
use App\Models\Gym;
use App\Models\GymSetting;
use App\Models\MembershipPlan;
use App\Models\MembershipPlanPayment;
use App\Models\MembershipSale;
use App\Models\PaymentMethod;
use App\Models\Person;
use App\Models\PersonMembership;
use App\Models\SalaryPayableAssignment;
use App\Models\TrainerCommission;
use App\Models\TrainerFreeze;
use App\Models\TrainerMonthlySalary;
use App\Models\User;
use App\Services\Audit\MembershipSaleAuditService;
use App\Services\Audit\PersonAuditService;
use App\Services\Finance\FinancialLedgerService;
use App\Services\Hdm\HdmPrepaymentTerminationService;
use App\Services\Hdm\HdmCardPaymentService;
use App\Services\Memberships\MembershipSalaryCalculator;
use App\Services\MobileNotifications\MobilePushNotificationService;
use App\Services\Reminders\ReminderService;
use App\Services\SaleContracts\SaleContractService;
use App\Services\TrainerMonthlySalaries\TrainerMonthlySalaryService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class MembershipSaleService
{
    public function __construct(
        protected MembershipSaleInterface $membershipSaleRepository,
        protected PersonMembershipInterface $personMembershipRepository,
        protected MembershipSaleDiscountInterface $membershipSaleDiscountRepository,
        protected MembershipPlanPaymentInterface $membershipPlanPaymentRepository,
        protected TrainerCommissionInterface $trainerCommissionRepository,
        protected SalespersonCommissionInterface $salespersonCommissionRepository,
        protected MobilePushNotificationService $mobileNotifications,
        protected TrainerMonthlySalaryService $trainerMonthlySalaryService,
        protected FinancialLedgerService $financialLedgerService,
        protected ReminderService $reminderService,
        protected MembershipSaleAuditService $membershipSaleAuditService,
        protected PersonAuditService $personAuditService,
        protected MembershipSalaryCalculator $salaryCalculator,
        protected HdmPrepaymentTerminationService $hdmPrepaymentTerminationService,
        protected ContactNoteOwnerResolver $contactNoteOwnerResolver,
        protected ContactNoteOwnershipService $contactNoteOwnership,
        protected SaleContractService $saleContractService,
        protected FreezeCoverageService $freezeCoverage,
        protected MembershipFreezeStatusService $freezeStatuses,
    ) {}

    public function getAllPaginated(int $perPage = 10, array $filters = [])
    {
        app(MembershipAccessService::class)->authorize('view');

        $user = Auth::user();

        return $this->membershipSaleRepository
            ->query()
            ->with([
                'person' => fn ($q) => $q->when(config('permission.teams'), fn ($q) => $q->select(['id', 'name', 'surname', 'phone', 'email', 'type'])),
                'gym',
                'gym.setting',
                'partner',
                'membershipPlan.translations',
                'membershipPlan.trainers',
                'personMemberships.trainer',
                'discounts.discount.translations',
                'payments.paymentMethod.translations',
                'payments.cardType',
                'payments' => fn ($query) => $query->withExists([
                    'hdmOperations as card_payment_manually_confirmed' => fn ($query) => $query
                        ->where('transaction_type', HdmCardPaymentService::RESOLUTION_TYPE)
                        ->where('status', 'success')
                        ->where('response->outcome', 'charged'),
                    'hdmOperations as card_payment_manually_cancelled' => fn ($query) => $query
                        ->where('transaction_type', HdmCardPaymentService::RESOLUTION_TYPE)
                        ->where('status', 'success')->where('response->outcome', 'not_charged'),
                    'hdmOperations as card_payment_refunded_externally' => fn ($query) => $query
                        ->where('transaction_type', HdmCardPaymentService::RESOLUTION_TYPE)
                        ->where('status', 'success')->where('response->outcome', 'refunded_externally'),
                ]),
                'payments.hdmOperations' => fn ($query) => $query
                    ->select(['id', 'operationable_type', 'operationable_id', 'transaction_type', 'status'])
                    ->whereIn('transaction_type', ['sale', 'refund'])
                    ->orderByDesc('id'),
                'salespersonCommissions.salesperson',
            ])
            ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                $query->where('gym_id', $user->gym_id);
            })
            ->filter($this->normalizeFilters($filters))
            ->orderBy('sold_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function filterOptions(): array
    {
        $user = Auth::user();

        $membershipPlans = MembershipPlan::query()
            ->with('translations')
            ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                $query->where('gym_id', $user->gym_id);
            })
            ->orderBy('id', 'desc')
            ->get();

        $people = Person::query()
            ->when(config('permission.teams'), fn ($q) => $q->select(['id', 'name', 'surname', 'phone']))
            ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                $query->whereHas('gyms', function ($q) use ($user) {
                    $q->where('gyms.id', $user->gym_id);
                });
            })
            ->orderBy('name')
            ->orderBy('surname')
            ->get();

        $trainers = User::query()
            ->with('roles')
            ->withTrainerRole()
            ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                $query->where('gym_id', $user->gym_id);
            })
            ->orderBy('name')
            ->get();

        $discounts = Discount::query()
            ->with('translations')
            ->whereHas('membershipPlans', function ($query) use ($user) {
                if (! $user->hasRole('owner')) {
                    $query->where('membership_plans.gym_id', $user->gym_id);
                }
            })
            ->orderBy('id', 'desc')
            ->get();

        return compact('membershipPlans', 'people', 'trainers', 'discounts');
    }

    public function getById(int $id): MembershipSale
    {
        $user = Auth::user();

        return $this->membershipSaleRepository
            ->query()
            ->with([
                'person',
                'gym',
                'partner',
                'membershipPlan.translations',
                'membershipPlan.discounts' => fn ($query) => $this->activeDiscountQuery($query)->with('translations'),
                'membershipPlan.trainers',
                'personMemberships.trainer',
                'discounts.discount.translations',
                'payments.paymentMethod.translations',
                'payments.paymentMethod.cardTypes',
                'payments.cardType',
                'trainerCommissions.trainer',
                'trainerCommissions.monthlySalaries',
                'salespersonCommissions.salesperson',
            ])
            ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                $query->where('gym_id', $user->gym_id);
            })
            ->findOrFail($id);
    }

    public function paymentPageData(int $id): array
    {
        $membershipSale = $this->getById($id);
        $membershipSale->loadMissing('payments.hdmOperations');
        $hdmOperations = $membershipSale->payments->flatMap->hdmOperations;
        $returnedOperationIds = $hdmOperations
            ->where('transaction_type', 'refund')
            ->whereIn('status', ['success', 'external'])
            ->pluck('parent_operation_id')
            ->filter()
            ->map(fn ($id) => (int) $id);
        $lastReturnedFinalPaymentId = $hdmOperations
            ->where('transaction_type', 'sale')
            ->whereIn('status', ['success', 'external'])
            ->filter(fn ($operation) => (int) data_get($operation->request, 'mode') === 2
                && $returnedOperationIds->contains((int) $operation->id))
            ->max('operationable_id');
        $finalHdmOperation = $hdmOperations
            ->where('transaction_type', 'sale')
            ->whereIn('status', ['success', 'external'])
            ->filter(fn ($operation) => (int) data_get($operation->request, 'mode') === 2
                && ! $returnedOperationIds->contains((int) $operation->id))
            ->sortByDesc('id')
            ->first();

        $membershipSale->payments->each(function (MembershipPlanPayment $payment) use ($lastReturnedFinalPaymentId, $membershipSale): void {
            $refundedAmount = $payment->type === 'payment'
                ? (float) $payment->refunds()->where('status', 'paid')->sum('amount')
                : 0;
            $isClosedByReturnedReceipt = $payment->type === 'payment'
                && $lastReturnedFinalPaymentId
                && (int) $payment->id <= (int) $lastReturnedFinalPaymentId;
            $saleOperations = $payment->hdmOperations
                ->where('transaction_type', 'sale')
                ->sortByDesc('id');
            $latestSaleOperation = $saleOperations->first();
            $successfulSaleOperation = $saleOperations->first(fn ($operation) => in_array($operation->status, ['success', 'external'], true)
                && $operation->crn
                && $operation->rseq);

            $payment->setAttribute('refunded_amount', $refundedAmount);
            $payment->setAttribute('refundable_amount', $payment->type === 'payment' && $payment->status === 'paid' && ! $isClosedByReturnedReceipt
                ? max((float) $payment->amount - $refundedAmount, 0)
                : 0);
            $payment->setAttribute('hdm_payment_closed_by_return', (bool) $isClosedByReturnedReceipt);
            $payment->setAttribute('has_successful_hdm_operation', $payment->type === 'payment'
                && ($successfulSaleOperation !== null || $latestSaleOperation?->status === 'external'));
            $payment->setAttribute('hdm_print_status', $latestSaleOperation?->status);
            $integratedCard = $saleOperations->contains(
                fn ($operation) => HdmCardPaymentService::isIntegratedRequest($operation->request),
            );
            $pendingCard = $payment->type === 'payment' && $payment->status === 'pending'
                && $payment->is_hdm && ($integratedCard || $payment->paymentMethod?->slug === 'card');
            $payment->setAttribute('awaiting_card_confirmation', $pendingCard);
            $payment->setAttribute('can_check_hdm_receipt', false);
            $resolution = $payment->hdmOperations->where('transaction_type', HdmCardPaymentService::RESOLUTION_TYPE)->sortByDesc('id')->first();
            $payment->setAttribute('card_resolution', $resolution?->response);
            $outcomes = HdmCardPaymentService::canResolve(auth()->user())
                ? HdmCardPaymentService::resolutionOutcomes($payment, $membershipSale) : [];
            if (config('permission.teams') && ! app(MembershipAccessService::class)->capabilities(auth()->user())['refund']) {
                $outcomes = array_values(array_diff($outcomes, ['refunded_externally']));
            }
            $payment->setAttribute('card_resolution_outcomes', $outcomes);
            $payment->setAttribute('can_resolve_card_payment', $outcomes !== []);
            $payment->setAttribute('card_resolution_history', $payment->hdmOperations
                ->where('transaction_type', HdmCardPaymentService::RESOLUTION_TYPE)->sortByDesc('id')
                ->pluck('response')->values()->all());
            $payment->setAttribute('card_refund_processed_externally', $payment->type === 'refund'
                && $membershipSale->payments->flatMap->hdmOperations->contains(fn ($event) =>
                    $event->transaction_type === HdmCardPaymentService::RESOLUTION_TYPE
                    && data_get($event->response, 'refund_payment_uuid') === $payment->uuid));
            $payment->setAttribute('hdm_response_code', HdmCardPaymentService::normalizeResponse($latestSaleOperation?->response ?? [])['hdm_response_code'] ?? null);
            $payment->setAttribute('card_decline_reason', $payment->status === 'cancelled' && $resolution === null
                ? data_get($latestSaleOperation?->response, 'pos_response.acqResponseMessage') : null);
            $payment->setAttribute('card_payment_retry_blocked', $payment->status !== 'cancelled' && ($integratedCard || ($payment->status === 'paid'
                && $payment->is_hdm && $payment->paymentMethod?->slug === 'card'))
                && $successfulSaleOperation === null && $latestSaleOperation?->status !== 'external');
            $payment->setAttribute('can_retry_hdm_receipt', $payment->type === 'payment'
                && ($payment->status === 'paid' || $pendingCard)
                && $payment->is_hdm
                && ! $payment->card_payment_retry_blocked
                && $successfulSaleOperation === null
                && ($latestSaleOperation === null || $latestSaleOperation->status === 'failed'));
        });
        $membershipSale->payments->each(function (MembershipPlanPayment $payment) use ($finalHdmOperation): void {
            $isFinalHdmPayment = $finalHdmOperation
                && $payment->type === 'payment'
                && (int) $payment->id === (int) $finalHdmOperation->operationable_id;
            $isConsumedPrepayment = $finalHdmOperation
                && $payment->type === 'payment'
                && $payment->is_hdm
                && (int) $payment->id !== (int) $finalHdmOperation->operationable_id
                && $payment->hdmOperations->contains(fn ($operation) => $operation->transaction_type === 'sale'
                    && in_array($operation->status, ['success', 'external'], true)
                    && (int) data_get($operation->request, 'mode') === 3);

            $payment->setAttribute('is_final_hdm_payment', (bool) $isFinalHdmPayment);
            $payment->setAttribute('hdm_prepayment_consumed', (bool) $isConsumedPrepayment);
        });
        $paymentMethods = PaymentMethod::query()
            ->with(['translations', 'cardTypes'])
            ->orderBy('id')
            ->get();

        return [
            'membershipSale' => $membershipSale,
            'paymentMethods' => $paymentMethods,
            'paidAmount' => $this->paidAmount($membershipSale),
            'refundedAmount' => $this->refundedAmount($membershipSale),
            'netPaidAmount' => $this->netPaidAmount($membershipSale),
            'debtAmount' => $this->debtAmount($membershipSale),
            'availableRefundAmount' => $this->refundablePaidAmount($membershipSale),
        ];
    }

    public function trainerChangePageData(int $id): array
    {
        $membershipSale = $this->getById($id);
        $personMembership = $membershipSale->personMemberships->first();

        if (! $personMembership) {
            throw ValidationException::withMessages([
                'membership_sale_id' => __('backend.membership_sales.membership_sale_not_found'),
            ]);
        }

        if (! $personMembership->trainer_id) {
            throw ValidationException::withMessages([
                'trainer_id' => __('backend.membership_sales.active_trainer_missing'),
            ]);
        }

        $trainers = $membershipSale->membershipPlan?->trainers ?? collect();
        $trainers->each(function (User $trainer): void {
            $trainer->setAttribute('frozen_until', TrainerFreeze::query()
                ->where('trainer_id', $trainer->id)
                ->effectiveOn(today())
                ->max('end_date'));
        });

        return [
            'membershipSale' => $membershipSale,
            'personMembership' => $personMembership,
            'currentTrainer' => $personMembership->trainer,
            'trainers' => $trainers,
        ];
    }

    public function changeTrainer(int $id, array $data): MembershipSale
    {
        DB::beginTransaction();

        try {
            $user = Auth::user();
            $membershipSale = $this->membershipSaleRepository
                ->query()
                ->with([
                    'membershipPlan.trainers',
                    'personMemberships.trainer',
                    'payments.paymentMethod',
                ])
                ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                    $query->where('gym_id', $user->gym_id);
                })
                ->lockForUpdate()
                ->findOrFail($id);
            $oldSnapshot = $this->membershipSaleAuditService->snapshot($membershipSale);

            $personMembership = $membershipSale
                ->personMemberships()
                ->with(['trainer', 'membershipPlan.trainers'])
                ->lockForUpdate()
                ->first();

            if (! $personMembership) {
                throw ValidationException::withMessages([
                    'membership_sale_id' => __('backend.membership_sales.membership_sale_not_found'),
                ]);
            }

            if (! $personMembership->trainer_id) {
                throw ValidationException::withMessages([
                    'trainer_id' => __('backend.membership_sales.active_trainer_missing'),
                ]);
            }

            $newTrainerId = (int) $data['trainer_id'];

            if ((int) $personMembership->trainer_id === $newTrainerId) {
                throw ValidationException::withMessages([
                    'trainer_id' => __('backend.membership_sales.same_trainer'),
                ]);
            }

            $newTrainer = $this->getTrainer(
                $newTrainerId,
                $user,
                (int) $membershipSale->gym_id,
                $membershipSale->membershipPlan
            );

            $returnDays = 0;
            $restoreShiftDays = 0;
            $personMembership->trainerMembershipFreezes()
                ->whereHas('trainerFreeze', fn ($query) => $query->where('trainer_id', $personMembership->trainer_id))
                ->where(fn ($query) => $query->whereNull('cancel_effective_date')
                    ->orWhereDate('cancel_effective_date', '>', today()))
                ->lockForUpdate()->get()
                ->each(function ($freeze) use ($personMembership, &$returnDays, &$restoreShiftDays): void {
                    $start = Carbon::parse($freeze->start_date)->startOfDay()->max(today());
                    $end = Carbon::parse($freeze->end_date)->startOfDay();
                    if ($start->lte($end)) {
                        $days = $this->freezeCoverage->uncoveredDays(
                            $personMembership, $start, $end, null, $freeze->id,
                        );
                        $returnDays += $days;
                        $restoreShiftDays += min((int) $freeze->next_shift_days, $days);
                    }
                    $freeze->update(['cancel_effective_date' => today()->toDateString()]);
                });

            $oldTrainerCommission = TrainerCommission::query()
                ->where('membership_sale_id', $membershipSale->id)
                ->where('person_membership_id', $personMembership->id)
                ->where('trainer_id', $personMembership->trainer_id)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (! $oldTrainerCommission) {
                throw ValidationException::withMessages([
                    'trainer_id' => __('backend.membership_sales.trainer_commission_not_found'),
                ]);
            }

            $oldRemainingAmount = (float) $oldTrainerCommission->salary_amount;
            $outstandingGeneratedAmount = (float) SalaryPayableAssignment::query()
                ->where('trainer_commission_id', $oldTrainerCommission->id)
                ->sum('available_amount');
            $remainingAmount = max($oldRemainingAmount - $outstandingGeneratedAmount, 0);
            $membershipInstallmentCount = $this->trainerMonthlySalaryService
                ->installmentCountForMembership($personMembership);
            $lastProcessedInstallment = (int) TrainerMonthlySalary::query()
                ->where('person_membership_id', $personMembership->id)
                ->max('installment_number');
            $nextInstallment = max($lastProcessedInstallment + 1, 1);
            $remainingInstallments = max($membershipInstallmentCount - $nextInstallment + 1, 0);

            $oldTrainerCommission->update([
                'salary_amount' => $outstandingGeneratedAmount,
                'status' => $outstandingGeneratedAmount > 0 ? 'pending' : 'paid',
                'paid_at' => $outstandingGeneratedAmount > 0
                    ? null
                    : $oldTrainerCommission->paid_at,
            ]);

            $commissionData = $this->calculateTrainerCommission($newTrainer, (float) $membershipSale->final_price, []);

            $this->trainerCommissionRepository->create(
                $this->trainerCommissionDtoData([
                    'trainer_id' => $newTrainer->id,
                    'membership_sale_id' => $membershipSale->id,
                    'person_membership_id' => $personMembership->id,
                    'salary_type' => $commissionData['type'],
                    'salary_value' => $commissionData['value'],
                    'salary_amount' => $remainingAmount,
                    'initial_salary_amount' => $remainingAmount,
                    'calculation_mode' => $oldTrainerCommission->calculation_mode
                        ?? Gym::TRAINER_SALARY_MODE_PREPAID,
                    'salary_start_installment' => $nextInstallment,
                    'salary_installment_count' => $remainingInstallments,
                    'status' => 'pending',
                    'paid_at' => null,
                    'is_kept' => $this->shouldKeepTrainerCommissionForSale($membershipSale),
                ])
            );

            $personMembership->update([
                'trainer_id' => $newTrainer->id,
                'valid_at' => $personMembership->valid_at?->copy()->subDays($returnDays)->toDateString(),
                'status' => in_array($personMembership->status, ['waiting', 'active', 'frozen', 'trainer_frozen'], true)
                    ? $this->freezeStatuses->statusFor($personMembership, today())
                    : $personMembership->status,
            ]);

            if ($restoreShiftDays > 0 && $personMembership->next_membership_id) {
                $next = PersonMembership::query()->whereKey($personMembership->next_membership_id)
                    ->lockForUpdate()->first();
                if ($next) {
                    $next->update([
                        'start_date' => $next->start_date?->copy()->subDays($restoreShiftDays)->toDateString(),
                        'end_date' => $next->end_date?->copy()->subDays($restoreShiftDays)->toDateString(),
                        'valid_at' => $next->valid_at?->copy()->subDays($restoreShiftDays)->toDateString(),
                    ]);
                }
            }

            $this->membershipSaleAuditService->afterChanged(
                $membershipSale,
                $oldSnapshot,
                'membership_sale.trainer_changed',
                "Membership sale #{$membershipSale->id} trainer changed",
            );

            DB::commit();

            try {
                $this->trainerMonthlySalaryService->refreshForMembership($personMembership->fresh());
            } catch (\Throwable $exception) {
                Log::error('Trainer salary periods could not be refreshed after trainer change.', [
                    'person_membership_id' => $personMembership->id,
                    'exception' => $exception->getMessage(),
                ]);
            }

            return $this->getById($membershipSale->id);
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function storePayment(int $id, array $data): MembershipPlanPayment
    {
        app(MembershipAccessService::class)->authorize('pay', $this->getById($id));

        DB::beginTransaction();

        try {
            MembershipSale::query()->lockForUpdate()->findOrFail($id);
            $membershipSale = $this->getById($id);
            HdmCardPaymentService::assertNoPendingPayment($membershipSale);
            $data['is_hdm'] = $this->paymentHdmMode($membershipSale, $data);
            $oldSnapshot = $this->membershipSaleAuditService->snapshot($membershipSale);
            $debtAmount = $this->debtAmount($membershipSale);
            $paymentAmount = $this->resolveAdditionalPaymentAmount($data, $debtAmount);

            if ($paymentAmount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => __('backend.membership_sales.payment_amount_positive'),
                ]);
            }

            $paymentMethod = $this->resolvePaymentMethod($data['payment_method_id'] ?? null, $paymentAmount);
            $cardTypeId = $this->resolveCardTypeId($paymentMethod, $data['card_type_id'] ?? null);

            $payment = $this->membershipPlanPaymentRepository->create(
                $this->paymentDtoData([
                    'membership_sale_id' => $membershipSale->id,
                    'amount' => $paymentAmount,
                    'payment_method_id' => $paymentMethod->id,
                    'card_type_id' => $cardTypeId,
                    'status' => $this->paymentRecordStatus($data, $paymentAmount),
                    'type' => 'payment',
                    'is_hdm' => $data['is_hdm'] ?? false,
                    'notes' => $data['payment_notes'] ?? null,
                ])
            );
            if ($payment->status === 'paid') {
                $this->financialLedgerService->recordMembershipPayment($payment, Auth::id());
            }

            $membershipSale->update([
                'payment_status' => $this->recalculatedPaymentStatus($membershipSale->fresh()),
            ]);

            if ($membershipSale->fresh()->payment_status === 'paid') {
                $this->reminderService->cancelForMembershipSale($membershipSale->id);
            }

            $this->membershipSaleAuditService->afterChanged(
                $membershipSale,
                $oldSnapshot,
                'membership_sale.payment_added',
                "Payment added to membership sale #{$membershipSale->id}",
            );

            $this->saleContractService->issueAfterPayment($membershipSale);

            DB::commit();

            return $payment->load([
                'membershipSale.membershipPlan.translations',
                'membershipSale.discounts',
                'membershipSale.payments.refunds',
                'membershipSale.payments.hdmOperations',
                'paymentMethod',
                'cardType',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function createPaymentReminder(int $id, array $data)
    {
        $membershipSale = $this->getById($id);
        $debtAmount = $this->debtAmount($membershipSale);

        if ($debtAmount <= 0) {
            throw ValidationException::withMessages([
                'reminder_scheduled_at' => __('backend.membership_sales.no_payment_debt'),
            ]);
        }

        return $this->reminderService->createForMembershipDebt(
            Auth::user(),
            $membershipSale->loadMissing('person'),
            [
                'scheduled_at' => $data['reminder_scheduled_at'],
                'recipient_ids' => $data['reminder_recipient_ids'],
                'title' => $data['reminder_title'] ?? null,
                'description' => $data['reminder_description'] ?? null,
            ],
            $debtAmount,
        );
    }

    public function storeRefund(int $id, array $data): MembershipPlanPayment
    {
        app(MembershipAccessService::class)->authorize('refund', $this->getById($id));

        DB::beginTransaction();

        try {
            MembershipSale::query()->lockForUpdate()->findOrFail($id);
            $membershipSale = $this->getById($id);
            HdmCardPaymentService::assertNoPendingPayment($membershipSale);
            $this->paymentHdmMode($membershipSale, $data);
            $membershipSale->loadMissing('payments.hdmOperations');
            $oldSnapshot = $this->membershipSaleAuditService->snapshot($membershipSale);

            if ($this->paidAmount($membershipSale) <= 0) {
                throw ValidationException::withMessages([
                    'amount' => __('backend.membership_sales.payment_not_found'),
                ]);
            }

            $selectedPayment = $this->resolveOriginalPaymentForRefund(
                $membershipSale,
                (int) $data['parent_payment_id'],
                0,
            );
            $hdmOperations = $membershipSale->payments->flatMap->hdmOperations;
            $returnedOperationIds = $hdmOperations
                ->where('transaction_type', 'refund')
                ->whereIn('status', ['success', 'external'])
                ->pluck('parent_operation_id')
                ->filter()
                ->map(fn ($id) => (int) $id);
            $lastReturnedFinalPaymentId = $hdmOperations
                ->where('transaction_type', 'sale')
                ->whereIn('status', ['success', 'external'])
                ->filter(fn ($operation) => (int) data_get($operation->request, 'mode') === 2
                    && $returnedOperationIds->contains((int) $operation->id))
                ->max('operationable_id');
            $finalOperation = $hdmOperations
                ->where('transaction_type', 'sale')
                ->whereIn('status', ['success', 'external'])
                ->filter(fn ($operation) => (int) data_get($operation->request, 'mode') === 2
                    && ! $returnedOperationIds->contains((int) $operation->id))
                ->sortByDesc('id')
                ->first();

            if ($lastReturnedFinalPaymentId
                && (int) $selectedPayment->id <= (int) $lastReturnedFinalPaymentId) {
                throw ValidationException::withMessages([
                    'parent_payment_id' => __('backend.membership_sales.payment_already_fully_refunded'),
                ]);
            }

            $isFinalHdmReceipt = $selectedPayment->is_hdm && $finalOperation;

            if ($isFinalHdmReceipt
                && (int) $selectedPayment->id !== (int) $finalOperation->operationable_id) {
                throw ValidationException::withMessages([
                    'parent_payment_id' => __('backend.membership_sales.advance_in_final_receipt'),
                ]);
            }

            if ($isFinalHdmReceipt && empty($data['is_full_refund'])) {
                throw ValidationException::withMessages([
                    'is_full_refund' => __('backend.membership_sales.single_item_full_refund_only'),
                ]);
            }

            $originalPayment = $isFinalHdmReceipt
                ? MembershipPlanPayment::query()->findOrFail($finalOperation->operationable_id)
                : $selectedPayment;

            if ($isFinalHdmReceipt) {
                $availableRefundAmount = $this->refundablePaidAmount($membershipSale);
            } else {
                $alreadyRefunded = (float) $originalPayment->refunds()
                    ->where('status', 'paid')
                    ->sum('amount');
                $paymentRefundableAmount = max((float) $originalPayment->amount - $alreadyRefunded, 0);
                $availableRefundAmount = min($this->refundablePaidAmount($membershipSale), $paymentRefundableAmount);
            }

            $refundAmount = $this->resolveRefundAmount($data, $availableRefundAmount);

            $paymentMethod = $this->resolvePaymentMethod($originalPayment->payment_method_id, $refundAmount);
            $cardTypeId = $this->resolveCardTypeId($paymentMethod, $originalPayment->card_type_id);

            $payment = $this->membershipPlanPaymentRepository->create(
                $this->paymentDtoData([
                    'membership_sale_id' => $membershipSale->id,
                    'amount' => $refundAmount,
                    'payment_method_id' => $paymentMethod->id,
                    'card_type_id' => $cardTypeId,
                    'status' => $originalPayment->is_hdm ? 'pending' : 'paid',
                    'type' => 'refund',
                    'is_hdm' => $originalPayment->is_hdm,
                    'notes' => $data['refund_notes'] ?? null,
                    'parent_payment_id' => $originalPayment->id,
                ])
            );
            if (! $payment->is_hdm) {
                $this->financialLedgerService->recordMembershipPayment($payment, Auth::id());
            }

            $membershipSale->update([
                'payment_status' => $this->recalculatedPaymentStatus($membershipSale->fresh()),
            ]);

            $this->membershipSaleAuditService->afterChanged(
                $membershipSale,
                $oldSnapshot,
                'membership_sale.refund_added',
                "Refund added to membership sale #{$membershipSale->id}",
            );

            DB::commit();

            return $payment->load([
                'membershipSale.membershipPlan.translations',
                'originalPayment',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function cancelMembership(int $id): MembershipSale
    {
        app(MembershipAccessService::class)->authorize('cancel', $this->getById($id));

        DB::beginTransaction();

        try {
            MembershipSale::query()->lockForUpdate()->findOrFail($id);
            $membershipSale = $this->getById($id);
            HdmCardPaymentService::assertNoPendingPayment($membershipSale);
            $termination = $this->hdmPrepaymentTerminationService->pageData($membershipSale);
            if ($termination['requires_workflow']) {
                throw ValidationException::withMessages([
                    'membership_sale_id' => $termination['reason']
                        ?? __('backend.membership_sales.terminate_from_advance_refund'),
                ]);
            }
            $oldSnapshot = $this->membershipSaleAuditService->snapshot($membershipSale);
            $personMembership = $membershipSale->personMemberships->first();

            if (! $personMembership) {
                throw ValidationException::withMessages([
                    'membership_sale_id' => __('backend.membership_sales.membership_sale_not_found'),
                ]);
            }

            $personMembership->update([
                'status' => 'cancelled',
            ]);

            $this->trainerMonthlySalaryService->stopFutureGenerationForMembership(
                $personMembership,
                'membership_cancelled',
            );

            $this->reminderService->cancelForMembershipSale($membershipSale->id);

            $this->membershipSaleAuditService->afterChanged(
                $membershipSale,
                $oldSnapshot,
                'membership_sale.cancelled',
                "Membership sale #{$membershipSale->id} cancelled",
            );

            DB::commit();

            return $this->getById($membershipSale->id);
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function formOptions(?int $personId = null): array
    {
        $user = Auth::user();
        $selectedPerson = $personId ? $this->getFormPerson($personId, $user) : null;

        $membershipPlans = MembershipPlan::query()
            ->where('active', true)
            ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                $query->where('gym_id', $user->gym_id);
            })
            ->orderBy('id', 'desc')
            ->get()
            ->filter(fn (MembershipPlan $plan): bool => $plan->canBeSoldBy($user))
            ->values()
            ->load([
                'translations',
                'discounts' => fn ($query) => $this->activeDiscountQuery($query)->with('translations'),
                'trainers' => fn ($query) => $query->where('users.active', true),
                'gym:id,name,trainer_salary_mode',
            ]);

        $gymIds = $membershipPlans->pluck('gym_id')->filter()->unique()->values();
        $contactNoteManagerIdsByGym = [];
        $contactTransferGymIds = [];
        if ($selectedPerson) {
            foreach ($gymIds as $gymId) {
                $contact = $this->contactNoteOwnerResolver->forPerson($selectedPerson, (int) $gymId);
                $contactNoteManagerIdsByGym[$gymId] = $contact['owner']?->id;
                if ($contact['formerOwnerDeleted']) {
                    $contactTransferGymIds[] = (int) $gymId;
                }
            }
        }

        $salesManagers = $this->commissionRecipients(
            $gymIds->all(),
            [...array_keys(array_filter($contactNoteManagerIdsByGym)), ...$contactTransferGymIds],
        )
            ->orderBy('name')
            ->orderBy('surname')
            ->get(['id', 'name', 'surname', 'gym_id']);
        $currentSalesManagerId = $user->hasRole('sales_manager') ? $salesManagers->firstWhere('id', $user->id)?->id : null;
        $salesManagerOptional = $user->hasRole('manager') && ! $user->hasRole('sales_manager');

        $people = Person::query()
            ->with('gyms')
            ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                $query->whereHas('gyms', function ($q) use ($user) {
                    $q->where('gyms.id', $user->gym_id);
                });
            })
            ->orderBy('name')
            ->get();

        $trainers = User::query()
            ->with('roles')
            ->where('active', true)
            ->withTrainerRole()
            ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                $query->where('gym_id', $user->gym_id);
            })
            ->orderBy('name')
            ->get();

        $paymentMethods = PaymentMethod::query()
            ->with(['translations', 'cardTypes'])
            ->orderBy('id')
            ->get();

        $partners = \App\Models\Partner::query()->where('status', true)
            ->when(! $user->hasRole('owner'), fn ($query) => $query->where('gym_id', $user->gym_id))
            ->orderBy('name')->get(['id', 'name', 'gym_id']);

        $discountTypes = $this->discountTypes();

        $customerMemberships = $personId
            ? $this->customerCurrentMemberships($personId, $user)
            : collect();

        $reminderUsers = $this->reminderService->usersForSelect($user);
        $defaultReminderRecipientIds = $this->reminderService->defaultMembershipRecipients($user);

        return compact(
            'partners',
            'membershipPlans',
            'people',
            'trainers',
            'paymentMethods',
            'discountTypes',
            'selectedPerson',
            'salesManagers',
            'currentSalesManagerId',
            'salesManagerOptional',
            'contactNoteManagerIdsByGym',
            'contactTransferGymIds',
            'customerMemberships',
            'reminderUsers',
            'defaultReminderRecipientIds',
        );
    }

    private function commissionRecipients(array $gymIds, array $contactGymIds): Builder
    {
        return User::query()->withMembershipSellerRole()
            ->where('active', true)
            ->whereIn('gym_id', $gymIds)
            ->where(fn (Builder $query) => $query
                ->withStoredRoleNames(['sales_manager'])
                ->orWhereIn('gym_id', $contactGymIds));
    }

    public function store(array $data)
    {
        app(MembershipAccessService::class)->authorize('sell');
        if (! empty($data['apply_discount']) || ! empty($data['membership_discount_ids'])) {
            app(MembershipAccessService::class)->authorize('discount');
        }

        if (! empty($data['apply_discount']) && ($data['discount_type'] ?? null) !== 'percent') {
            throw ValidationException::withMessages([
                'discount_type' => __('backend.membership_sales.percentage_discount_only'),
            ]);
        }

        DB::beginTransaction();

        try {
            Person::query()->lockForUpdate()->findOrFail((int) $data['person_id']);
            $user = Auth::user();
            $membershipPlan = $this->getMembershipPlan((int) $data['membership_plan_id'], $user);
            $person = $this->getPerson((int) $data['person_id'], $user, $membershipPlan)->forGym((int) $membershipPlan->gym_id);
            $promoteLinkedGuest = $person->type === 'guest'
                && Guest::query()->where('guest_id', $person->id)->exists();
            $singleVisitForNewcomer = $person->type === 'newcomer'
                && $membershipPlan->isSingleVisit();
            $promoteNewcomer = $person->type === 'newcomer' && ! $singleVisitForNewcomer;
            $gymId = $this->resolveGymId($user, $person, $membershipPlan);
            $contact = $this->contactNoteOwnerResolver->forPerson($person, $gymId);
            $contactNoteManager = $contact['owner'];
            $transferContact = $contact['formerOwnerDeleted'];
            $contactRequiresRecipient = $contactNoteManager !== null || $transferContact;
            $salesManagerOptional = $user->hasRole('manager') && ! $user->hasRole('sales_manager');
            $salesManagerId = (int) ($data['sales_manager_id']
                ?? ($user->hasRole('sales_manager') ? ($contactNoteManager?->id ?? $user->id) : 0));
            $salesManager = $salesManagerId
                ? $this->commissionRecipients([$gymId], $contactRequiresRecipient ? [$gymId] : [])->find($salesManagerId)
                : null;
            if (! $salesManager && ($contactRequiresRecipient || ! $salesManagerOptional || $salesManagerId)) {
                throw ValidationException::withMessages([
                    'sales_manager_id' => $contactRequiresRecipient
                        ? __('backend.contact_notes.invalid_contact_owner')
                        : __('backend.membership_sales.invalid_sales_manager'),
                ]);
            }

            $trainer = ! empty($data['trainer_id'])
                ? $this->getTrainer((int) $data['trainer_id'], $user, $gymId, $membershipPlan, allowFrozen: true)
                : null;

            $startDate = Carbon::parse($data['start_date'])->startOfDay();
            $activationStartMode = GymSetting::query()->where('gym_id', $gymId)
                ->value('membership_start_mode') === GymSetting::FIRST_ENTRY
                && in_array($membershipPlan->duration_type, ['day', 'month', 'year', 'visit'], true)
                && (int) $membershipPlan->duration_value > 0
                    ? GymSetting::FIRST_ENTRY : GymSetting::SALE_DATE;
            $previousMatchingMembership = $singleVisitForNewcomer
                ? null
                : $this->previousMatchingMembershipForSale($person, $membershipPlan);
            if ($activationStartMode === GymSetting::SALE_DATE) {
                $this->ensureMembershipStartDateIsAllowed($previousMatchingMembership, $startDate);
            }
            $endDate = $activationStartMode === GymSetting::FIRST_ENTRY
                ? null : $this->resolveEndDate($membershipPlan, $startDate, null);

            $discounts = $this->getMembershipAttachedDiscounts($membershipPlan, $data['membership_discount_ids'] ?? []);
            $totalPrice = (float) $membershipPlan->price;
            $discountData = $this->calculateDiscount($discounts, $totalPrice, $data);
            $finalPrice = max($totalPrice - $discountData['amount'], 0);
            $partnerId = app(PartnerSaleRules::class)->validate($data, $gymId, $finalPrice);
            $paymentAmount = $this->resolvePaymentAmount($data, $finalPrice);
            $paymentRecordStatus = $this->paymentRecordStatus($data, $paymentAmount);
            if ($paymentAmount > 0) {
                app(MembershipAccessService::class)->authorize('pay', gymId: $gymId);
            }
            $confirmedPaymentAmount = $paymentRecordStatus === 'paid' ? $paymentAmount : 0;
            $guestLeft = (int) ($membershipPlan->guest_limit ?? 0);
            $freezeLeft = (int) ($membershipPlan->freeze_limit ?? 0);
            $freezeDaysLeft = $membershipPlan->freeze_days_limit === null
                ? null
                : (int) $membershipPlan->freeze_days_limit;
            $visitsLeft = isset($membershipPlan->visits_limit)
                ? (int) $membershipPlan->visits_limit
                : null;

            $membershipSale = $this->membershipSaleRepository->create(
                $this->saleDtoData([
                    'user_id' => $user->id,
                    'person_id' => $person->id,
                    'gym_id' => $gymId,
                    'membership_plan_id' => $membershipPlan->id,
                    'partner_id' => $partnerId,
                    'total_price' => $totalPrice,
                    'discount_type' => $discountData['sale_type'],
                    'discount_value' => $discountData['sale_value'],
                    'discount_amount' => $discountData['manual_amount'],
                    'final_price' => $finalPrice,
                    'payment_status' => $this->paymentStatus($confirmedPaymentAmount, $finalPrice),
                    'notes' => $data['notes'] ?? null,
                    'discount_membership_amount' => $discountData['membership_amount'],
                    'sold_at' => now()->toDateTimeString(),
                    'is_hdm' => (bool) ($data['is_hdm'] ?? false),
                ])
            );

            $personMembership = $this->personMembershipRepository->create(
                $this->personMembershipDtoData([
                    'membership_sale_id' => $membershipSale->id,
                    'user_id' => $user->id,
                    'person_id' => $person->id,
                    'gym_id' => $gymId,
                    'membership_plan_id' => $membershipPlan->id,
                    'trainer_id' => $data['trainer_id'] ?? null,
                    'status' => 'waiting',
                    'start_date' => $activationStartMode === GymSetting::FIRST_ENTRY ? null : $startDate->toDateString(),
                    'end_date' => $endDate?->toDateString(),
                    'valid_at' => $endDate?->toDateString(),
                    'visits_used' => 0,
                    'visits_left' => $visitsLeft,
                    'freeze_left' => $freezeLeft,
                    'freeze_days_used' => $freezeDaysLeft === null ? null : 0,
                    'freeze_days_left' => $freezeDaysLeft,
                    'guest_left' => $guestLeft,
                    'next_membership_id' => null,
                    'activated_at' => null,
                    'activation_start_mode' => $activationStartMode,
                    'expired_at' => null,
                ])
            );

            if ($previousMatchingMembership) {
                $previousMatchingMembership->update([
                    'next_membership_id' => $personMembership->id,
                ]);
            }

            foreach ($discountData['membership_discounts'] as $membershipDiscountData) {
                $this->membershipSaleDiscountRepository->create(
                    $this->saleDiscountDtoData([
                        'membership_sale_id' => $membershipSale->id,
                        'discount_id' => $membershipDiscountData['discount_id'],
                        'discount_type' => $membershipDiscountData['type'],
                        'discount_value' => $membershipDiscountData['value'],
                        'discount_amount' => $membershipDiscountData['amount'],
                    ])
                );
            }

            $paymentMethod = $this->resolvePaymentMethod($data['payment_method_id'] ?? null, $paymentAmount);
            $paymentMethodId = $paymentMethod?->id;
            $cardTypeId = $this->resolveCardTypeId($paymentMethod, $data['card_type_id'] ?? null);

            if ($paymentMethodId) {
                $payment = $this->membershipPlanPaymentRepository->create(
                    $this->paymentDtoData([
                        'membership_sale_id' => $membershipSale->id,
                        'amount' => $paymentAmount,
                        'payment_method_id' => $paymentMethodId,
                        'card_type_id' => $cardTypeId,
                        'status' => $paymentRecordStatus,
                        'type' => 'payment',
                        'is_hdm' => $data['is_hdm'] ?? false,
                        'notes' => $data['payment_notes'] ?? $data['notes'] ?? null,
                    ])
                );

                if ($paymentAmount > 0 && $payment->status === 'paid') {
                    $this->financialLedgerService->recordMembershipPayment($payment, $user->id);
                }
            }

            if ($trainer) {
                $this->applyTrainerFreezesToNewSale($personMembership, $trainer);
                $commissionData = $this->calculateTrainerCommission($trainer, $finalPrice, $data);
                $salaryInstallmentCount = $this->trainerMonthlySalaryService
                    ->installmentCountForMembership($personMembership);
                $salaryMode = Gym::query()
                    ->whereKey($gymId)
                    ->value('trainer_salary_mode') ?? Gym::TRAINER_SALARY_MODE_PREPAID;

                $trainerCommission = $this->trainerCommissionRepository->create(
                    $this->trainerCommissionDtoData([
                        'trainer_id' => $trainer->id,
                        'membership_sale_id' => $membershipSale->id,
                        'person_membership_id' => $personMembership->id,
                        'salary_type' => $commissionData['type'],
                        'salary_value' => $commissionData['value'],
                        'salary_amount' => $commissionData['amount'],
                        'initial_salary_amount' => $commissionData['amount'],
                        'calculation_mode' => $salaryMode,
                        'salary_start_installment' => 1,
                        'salary_installment_count' => $salaryInstallmentCount,
                        'status' => 'pending',
                        'paid_at' => null,
                        'is_kept' => $this->shouldKeepTrainerCommission($confirmedPaymentAmount, $finalPrice, $paymentMethodId),
                    ])
                );

                $this->trainerMonthlySalaryService->generateForCommission(
                    $trainerCommission,
                    $trainerCommission->created_at
                );
            }

            if ($salesManager) {
                $salespersonCommissionData = $this->calculateSalespersonCommission($membershipPlan, $finalPrice);
                $salespersonCommission = $this->salespersonCommissionRepository->create(
                    $this->salespersonCommissionDtoData([
                        'salesperson_id' => $salesManager->id,
                        'membership_sale_id' => $membershipSale->id,
                        'person_membership_id' => $personMembership->id,
                        'membership_plan_id' => $membershipPlan->id,
                        'salary_type' => $salespersonCommissionData['type'],
                        'salary_value' => $salespersonCommissionData['value'],
                        'salary_amount' => $salespersonCommissionData['amount'],
                        'sale_amount' => $finalPrice,
                        'status' => 'pending',
                        'paid_at' => null,
                    ])
                );

                SalaryPayableAssignment::query()->create([
                    'gym_id' => $gymId,
                    'payee_id' => $salespersonCommission->salesperson_id,
                    'source_type' => 'salesperson_commission',
                    'trainer_monthly_salary_id' => null,
                    'salesperson_commission_id' => $salespersonCommission->id,
                    'trainer_commission_id' => null,
                    'parent_assignment_id' => null,
                    'root_key' => "salesperson:{$salespersonCommission->id}",
                    'amount' => $salespersonCommission->salary_amount,
                    'available_amount' => $salespersonCommission->salary_amount,
                ]);
            }

            $debtAmount = max($finalPrice - $paymentAmount, 0);

            if ($debtAmount > 0) {
                $reminderErrors = [];

                if (empty($data['reminder_scheduled_at'])) {
                    $reminderErrors['reminder_scheduled_at'] = __('backend.membership_sales.reminder_time_required');
                }

                if (empty($data['reminder_recipient_ids'])) {
                    $reminderErrors['reminder_recipient_ids'] = __('backend.membership_sales.reminder_recipients_required');
                }

                if (! empty($reminderErrors)) {
                    throw ValidationException::withMessages($reminderErrors);
                }

                $this->reminderService->createForMembershipDebt(
                    $user,
                    $membershipSale->loadMissing('person'),
                    [
                        'scheduled_at' => $data['reminder_scheduled_at'] ?? null,
                        'recipient_ids' => $data['reminder_recipient_ids'] ?? [],
                        'title' => $data['reminder_title'] ?? null,
                        'description' => $data['reminder_description'] ?? null,
                    ],
                    $debtAmount,
                );
            }

            if ($promoteLinkedGuest || $promoteNewcomer) {
                $oldPersonSnapshot = $this->personAuditService->snapshot($person);
                $person->promoteForGym((int) $gymId);
                $this->personAuditService->afterChanged($person, $oldPersonSnapshot);
            }

            $this->membershipSaleAuditService->afterCreated($membershipSale);

            if ($contactNoteManager === null
                && $salesManager
                && ($transferContact || ($user->hasAnyRole(User::MEMBERSHIP_SELLER_ROLES) && (int) $user->gym_id === $gymId))
                && filled($person->phone)) {
                $this->contactNoteOwnership->create($salesManager, (string) $person->phone, 'Նոր վաճառք', [
                    'name' => $person->name,
                    'surname' => $person->surname,
                    'email' => $person->email,
                    'birth_date' => $person->birth_date,
                    'gender' => $person->gender,
                ], transferHistory: $transferContact);
            }

            $this->saleContractService->issueForSale($membershipSale);

            DB::commit();

            $this->mobileNotifications->sendMembershipPurchased($personMembership->loadMissing('person'));

            return $membershipSale->load([
                'personMemberships',
                'discounts',
                'payments',
                'trainerCommissions',
                'salespersonCommissions',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function update(int $id, array $data)
    {
        app(MembershipAccessService::class)->authorize('update', $this->getById($id));

        DB::beginTransaction();

        try {
            MembershipSale::query()->lockForUpdate()->findOrFail($id);
            $membershipSale = $this->getById($id);
            if (array_key_exists('partner_id', $data)) {
                throw ValidationException::withMessages(['partner_id' => __('partner_sales.partner_locked')]);
            }
            HdmCardPaymentService::assertNoPendingPayment($membershipSale);
            $oldSnapshot = $this->membershipSaleAuditService->snapshot($membershipSale);
            $membershipPlan = $membershipSale->membershipPlan;
            $existingDiscountRecords = $membershipSale->discounts()->orderBy('id')->get();
            $existingDiscountIds = $existingDiscountRecords->pluck('discount_id')->map(fn ($id) => (int) $id)->all();
            $newDiscountIds = array_values(array_diff(
                array_map('intval', $data['membership_discount_ids'] ?? []),
                $existingDiscountIds
            ));
            $hasExistingManualDiscount = (float) ($membershipSale->discount_amount ?? 0) > 0;
            if ($newDiscountIds !== [] || (! $hasExistingManualDiscount && ! empty($data['apply_discount']))) {
                app(MembershipAccessService::class)->authorize('discount', $membershipSale);
            }

            if ($this->discountsLocked($membershipSale)
                && (! empty($newDiscountIds)
                    || (! $hasExistingManualDiscount && ! empty($data['apply_discount'])))) {
                throw ValidationException::withMessages([
                    'membership_discount_ids' => __('backend.membership_sales.discounts_locked_after_payment'),
                ]);
            }

            $newDiscounts = $this->getMembershipAttachedDiscounts($membershipPlan, $newDiscountIds);
            $discounts = $existingDiscountRecords
                ->map(fn ($discountRecord) => (object) [
                    'id' => $discountRecord->discount_id,
                    'type' => $discountRecord->discount_type,
                    'value' => $discountRecord->discount_value,
                    'persisted' => true,
                ])
                ->concat($newDiscounts);
            $totalPrice = (float) $membershipSale->total_price;
            $discountData = $this->calculateDiscount(
                $discounts,
                $totalPrice,
                $hasExistingManualDiscount ? [] : $data
            );
            $manualDiscountType = $hasExistingManualDiscount
                ? $membershipSale->discount_type
                : $discountData['sale_type'];
            $manualDiscountValue = $hasExistingManualDiscount
                ? $membershipSale->discount_value
                : $discountData['sale_value'];
            $manualDiscountAmount = $hasExistingManualDiscount
                ? (float) $membershipSale->discount_amount
                : $discountData['manual_amount'];
            $totalDiscountAmount = min($discountData['membership_amount'] + $manualDiscountAmount, $totalPrice);
            $finalPrice = max($totalPrice - $totalDiscountAmount, 0);
            $paymentAmount = $this->netPaidAmount($membershipSale);

            $membershipSale->update($this->saleDtoData([
                'user_id' => $membershipSale->user_id,
                'person_id' => $membershipSale->person_id,
                'gym_id' => $membershipSale->gym_id,
                'membership_plan_id' => $membershipPlan->id,
                'partner_id' => $membershipSale->partner_id,
                'total_price' => $totalPrice,
                'discount_type' => $manualDiscountType,
                'discount_value' => $manualDiscountValue,
                'discount_amount' => $manualDiscountAmount,
                'final_price' => $finalPrice,
                'payment_status' => $this->paymentStatus($paymentAmount, $finalPrice),
                'notes' => $membershipSale->notes,
                'discount_membership_amount' => $discountData['membership_amount'],
                'sold_at' => $membershipSale->sold_at?->toDateTimeString() ?? now()->toDateTimeString(),
                'is_hdm' => $membershipSale->is_hdm,
            ]));

            foreach ($discountData['membership_discounts'] as $membershipDiscountData) {
                if (in_array((int) $membershipDiscountData['discount_id'], $existingDiscountIds, true)) {
                    continue;
                }

                $this->membershipSaleDiscountRepository->create($this->saleDiscountDtoData([
                    'membership_sale_id' => $membershipSale->id,
                    'discount_id' => $membershipDiscountData['discount_id'],
                    'discount_type' => $membershipDiscountData['type'],
                    'discount_value' => $membershipDiscountData['value'],
                    'discount_amount' => $membershipDiscountData['amount'],
                ]));
            }

            $this->membershipSaleAuditService->afterChanged(
                $membershipSale,
                $oldSnapshot,
                'membership_sale.updated',
                "Membership sale #{$membershipSale->id} updated",
            );

            $this->saleContractService->issueForSale($membershipSale);

            DB::commit();

            return $this->getById($membershipSale->id);
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function delete(int $id): bool
    {
        app(MembershipAccessService::class)->authorize('delete', $this->getById($id));

        return DB::transaction(function () use ($id): bool {
            MembershipSale::query()->lockForUpdate()->findOrFail($id);
            $sale = $this->getById($id);
            HdmCardPaymentService::assertNoPendingPayment($sale);

            return $sale->delete();
        });
    }

    public function discountsLocked(MembershipSale $membershipSale): bool
    {
        $membershipSale->loadMissing('payments.hdmOperations');
        $paidAmount = (float) $membershipSale->payments
            ->where('type', 'payment')
            ->where('status', 'paid')
            ->sum('amount');
        $refundedAmount = (float) $membershipSale->payments
            ->where('type', 'refund')
            ->where('status', 'paid')
            ->sum('amount');
        $netPaidAmount = max($paidAmount - $refundedAmount, 0);
        $hdmOperations = $membershipSale->payments->flatMap->hdmOperations;
        $returnedOperationIds = $hdmOperations
            ->where('transaction_type', 'refund')
            ->whereIn('status', ['success', 'external'])
            ->pluck('parent_operation_id')
            ->filter()
            ->map(fn ($id) => (int) $id);
        $hasActiveFinalHdmReceipt = $hdmOperations
            ->where('transaction_type', 'sale')
            ->whereIn('status', ['success', 'external'])
            ->contains(fn ($operation) => (int) data_get($operation->request, 'mode') === 2
                && ! $returnedOperationIds->contains((int) $operation->id));

        return $hasActiveFinalHdmReceipt
            || ((float) $membershipSale->final_price > 0
                && round($netPaidAmount, 2) >= round((float) $membershipSale->final_price, 2));
    }

    protected function getMembershipPlan(int $id, User $user): MembershipPlan
    {
        $query = MembershipPlan::with('discounts')->where('active', true);

        if (! $user->hasRole('owner')) {
            $query->where('gym_id', $user->gym_id);
        }

        $plan = $query->lockForUpdate()->findOrFail($id);
        if (! $plan->canBeSoldBy($user)) {
            throw ValidationException::withMessages([
                'membership_plan_id' => __('membership.sale_not_allowed'),
            ]);
        }

        return $plan;
    }

    protected function normalizeFilters(array $filters): array
    {
        unset($filters['page'], $filters['per_page']);

        $dateFieldMap = [
            'membership_start_date' => 'membership_start_date',
            'membership_end_date' => 'membership_end_date',
        ];

        $dateField = $filters['date_field'] ?? null;

        if ($dateField && isset($dateFieldMap[$dateField])) {
            if (! empty($filters['date_from'])) {
                $filters[$dateFieldMap[$dateField].'_from'] = $filters['date_from'];
            }

            if (! empty($filters['date_to'])) {
                $filters[$dateFieldMap[$dateField].'_to'] = $filters['date_to'];
            }
        }

        unset($filters['date_field'], $filters['date_from'], $filters['date_to']);

        return array_intersect_key($filters, array_flip([
            'trainer_id',
            'person_id',
            'membership_plan_id',
            'membership_discount_ids',
            'manual_discount',
            'payment_status',
            'membership_start_date_from',
            'membership_start_date_to',
            'membership_end_date_from',
            'membership_end_date_to',
        ]));
    }

    protected function getPerson(int $id, User $user, MembershipPlan $membershipPlan): Person
    {
        $person = Person::with('gyms')->findOrFail($id);

        if (! $user->hasRole('owner')) {
            $hasGym = $person->gyms->contains('id', $user->gym_id);

            if (! $hasGym || (int) $membershipPlan->gym_id !== (int) $user->gym_id) {
                throw ValidationException::withMessages([
                    'person_id' => __('backend.membership_sales.person_wrong_gym'),
                ]);
            }
        }

        return $person;
    }

    protected function getFormPerson(int $id, User $user): Person
    {
        $query = Person::query()->with('gyms');

        if (! $user->hasRole('owner')) {
            $query->whereHas('gyms', function ($q) use ($user) {
                $q->where('gyms.id', $user->gym_id);
            });
        }

        return $query->findOrFail($id);
    }

    protected function resolveGymId(User $user, Person $person, MembershipPlan $membershipPlan): int
    {
        $gymId = $user->hasRole('owner')
            ? ($membershipPlan->gym_id ?? $person->gyms->first()?->id ?? $user->gym_id)
            : $user->gym_id;

        if (! $gymId) {
            throw ValidationException::withMessages([
                'gym_id' => __('backend.membership_sales.gym_required'),
            ]);
        }

        return (int) $gymId;
    }

    protected function resolveEndDate(MembershipPlan $plan, Carbon $startDate, ?string $requestEndDate): ?Carbon
    {
        if ($requestEndDate) {
            return Carbon::parse($requestEndDate)->startOfDay();
        }

        return app(MembershipDateService::class)->endDate($plan, $startDate);
    }

    protected function getMembershipAttachedDiscounts(MembershipPlan $membershipPlan, array $discountIds)
    {
        $discountIds = array_values(array_unique(array_filter($discountIds)));

        if (empty($discountIds)) {
            return collect();
        }

        $discounts = $this->activeDiscountQuery($membershipPlan->discounts())
            ->whereIn('discounts.id', $discountIds)
            ->get();

        if ($discounts->count() !== count($discountIds)) {
            throw ValidationException::withMessages([
                'membership_discount_ids' => __('backend.membership_sales.discount_unavailable'),
            ]);
        }

        return $discounts;
    }

    protected function activeDiscountQuery($query)
    {
        return $query
            ->where('status', true)
            ->where(function ($query) {
                $query->whereNull('start_date')->orWhereDate('start_date', '<=', today());
            })
            ->where(function ($query) {
                $query->whereNull('end_date')->orWhereDate('end_date', '>=', today());
            })
            ->orderBy('discounts.id');
    }

    protected function calculateDiscount($discounts, float $totalPrice, array $data = []): array
    {
        $membershipDiscounts = [];
        $membershipAmount = 0;
        $priceAfterMembershipDiscount = $totalPrice;

        foreach ($discounts as $discount) {
            $amount = $this->calculateDiscountAmount($discount->type, (float) $discount->value, $priceAfterMembershipDiscount);
            $membershipAmount += $amount;
            $priceAfterMembershipDiscount = max($priceAfterMembershipDiscount - $amount, 0);
            $membershipDiscounts[] = [
                'discount_id' => $discount->id,
                'type' => $discount->type,
                'value' => (float) $discount->value,
                'amount' => $amount,
            ];
        }

        $manualType = null;
        $manualValue = null;
        $manualAmount = 0;

        if (! empty($data['apply_discount']) && ! empty($data['discount_type'])) {
            $manualType = $data['discount_type'];
            $manualValue = (float) ($data['discount_value'] ?? 0);
            $manualAmount = $this->calculateDiscountAmount($manualType, $manualValue, $priceAfterMembershipDiscount);
        }

        $amount = min($membershipAmount + $manualAmount, $totalPrice);

        return [
            'sale_type' => $manualType,
            'sale_value' => $manualValue,
            'amount' => $amount,
            'membership_amount' => $membershipAmount,
            'membership_discounts' => $membershipDiscounts,
            'manual_type' => $manualType,
            'manual_value' => $manualValue,
            'manual_amount' => $manualAmount,
        ];
    }

    protected function calculateDiscountAmount(?string $type, float $value, float $basePrice): float
    {
        if (! $type || $basePrice <= 0 || $value <= 0) {
            return 0;
        }

        $amount = $type === 'percent'
            ? $basePrice * $value / 100
            : $value;

        return min($amount, $basePrice);
    }

    protected function paymentStatus(float $paymentAmount, float $finalPrice): string
    {
        if ($paymentAmount >= $finalPrice && $finalPrice > 0) {
            return 'paid';
        }

        if ($paymentAmount > 0) {
            return 'partial';
        }

        return 'unpaid';
    }

    protected function paidAmount(MembershipSale $membershipSale): float
    {
        return (float) $membershipSale
            ->payments()
            ->where('type', 'payment')
            ->where('status', 'paid')
            ->sum('amount');
    }

    protected function refundedAmount(MembershipSale $membershipSale): float
    {
        return (float) $membershipSale
            ->payments()
            ->where('type', 'refund')
            ->where('status', 'paid')
            ->sum('amount');
    }

    protected function netPaidAmount(MembershipSale $membershipSale): float
    {
        return max($this->paidAmount($membershipSale) - $this->refundedAmount($membershipSale), 0);
    }

    protected function refundablePaidAmount(MembershipSale $membershipSale): float
    {
        return $this->netPaidAmount($membershipSale);
    }

    protected function debtAmount(MembershipSale $membershipSale): float
    {
        if ($this->isMembershipCancelled($membershipSale)
            || $membershipSale->payment_status === 'cancelled') {
            return 0;
        }

        return max((float) $membershipSale->final_price - $this->netPaidAmount($membershipSale), 0);
    }

    public function availableRefundAmount(MembershipSale $membershipSale): float
    {
        $paidAmount = $this->paidAmount($membershipSale);
        $refundedAmount = $this->refundedAmount($membershipSale);

        if ($paidAmount <= 0) {
            return 0;
        }

        if ($this->isMembershipCancelled($membershipSale)) {
            return max(
                $paidAmount
                    - $refundedAmount
                    - $this->hdmPrepaymentTerminationService->settledServiceAmount($membershipSale),
                0,
            );
        }

        $overpaidAmount = max($paidAmount - (float) $membershipSale->final_price, 0);

        return max($overpaidAmount - $refundedAmount, 0);
    }

    protected function resolveOriginalPaymentForRefund(
        MembershipSale $membershipSale,
        int $paymentId,
        float $refundAmount,
    ): MembershipPlanPayment {
        $payment = MembershipPlanPayment::query()
            ->where('membership_sale_id', $membershipSale->id)
            ->whereKey($paymentId)
            ->where('type', 'payment')
            ->where('status', 'paid')
            ->withSum([
                'refunds as refunded_amount' => fn ($query) => $query->where('status', 'paid'),
            ], 'amount')
            ->first();

        if (! $payment || (float) $payment->amount - (float) ($payment->refunded_amount ?? 0) < $refundAmount) {
            throw ValidationException::withMessages([
                'parent_payment_id' => __('backend.membership_sales.insufficient_refundable_balance'),
            ]);
        }

        return $payment;
    }

    protected function isMembershipCancelled(MembershipSale $membershipSale): bool
    {
        $membership = $membershipSale->relationLoaded('personMemberships')
            ? $membershipSale->personMemberships->first()
            : $membershipSale->personMemberships()->first();

        return $membership?->status === 'cancelled';
    }

    protected function customerCurrentMemberships(int $personId, User $user)
    {
        return PersonMembership::query()
            ->with([
                'membershipPlan.translations',
                'trainer',
            ])
            ->where('person_id', $personId)
            ->whereIn('status', ['active', 'waiting', 'frozen', 'trainer_frozen'])
            ->when(! $user->hasRole('owner'), function ($query) use ($user) {
                $query->where('gym_id', $user->gym_id);
            })
            ->orderByDesc('id')
            ->get();
    }

    protected function previousMatchingMembershipForSale(Person $person, MembershipPlan $membershipPlan): ?PersonMembership
    {
        return PersonMembership::query()
            ->with('membershipPlan.translations')
            ->where('person_id', $person->id)
            ->where('membership_plan_id', $membershipPlan->id)
            ->whereIn('status', ['active', 'waiting', 'frozen', 'trainer_frozen'])
            ->whereNotNull('valid_at')
            ->orderByDesc('valid_at')
            ->first();
    }

    protected function ensureMembershipStartDateIsAllowed(?PersonMembership $previousMatchingMembership, Carbon $startDate): void
    {
        if (! $previousMatchingMembership || ! $previousMatchingMembership->valid_at) {
            return;
        }

        if (Carbon::parse($previousMatchingMembership->valid_at)->startOfDay()->lte($startDate)) {
            return;
        }

        throw ValidationException::withMessages([
            'start_date' => __('backend.membership_sales.renewal_after_current_end'),
        ]);
    }

    protected function recalculatedPaymentStatus(MembershipSale $membershipSale): string
    {
        $paidAmount = $this->paidAmount($membershipSale);
        $refundedAmount = $this->refundedAmount($membershipSale);
        $netPaidAmount = max($paidAmount - $refundedAmount, 0);

        if ($paidAmount > 0 && $refundedAmount >= $paidAmount) {
            return 'refunded';
        }

        return $this->paymentStatus($netPaidAmount, (float) $membershipSale->final_price);
    }

    protected function resolvePaymentAmount(array $data, float $finalPrice): float
    {
        if (! empty($data['stay_debt'])) {
            return 0;
        }

        if (! empty($data['is_partial_payment'])) {
            $amount = round((float) ($data['payment_amount'] ?? $data['amount'] ?? 0), 2);
            if (! empty($data['is_full_payment']) || $amount <= 0 || $amount >= round($finalPrice, 2)) {
                throw ValidationException::withMessages([
                    'amount' => __('backend.membership_sales.partial_payment_range'),
                ]);
            }

            return $amount;
        }

        if (! empty($data['is_full_payment'])) {
            return $finalPrice;
        }

        if (empty($data['is_partial_payment']) && empty($data['amount']) && empty($data['payment_amount'])) {
            return 0;
        }

        return min((float) ($data['payment_amount'] ?? $data['amount'] ?? 0), $finalPrice);
    }

    private function paymentHdmMode(MembershipSale $sale, array $data): bool
    {
        if ($sale->is_hdm === null) {
            throw ValidationException::withMessages([
                'is_hdm' => __('backend.membership_sales.legacy_cash_register_unknown'),
            ]);
        }

        if ((array_key_exists('is_hdm', $data) && (bool) $data['is_hdm'] !== $sale->is_hdm)
            || $sale->payments()->withTrashed()->where('is_hdm', '!=', $sale->is_hdm)->exists()) {
            throw ValidationException::withMessages([
                'is_hdm' => __('backend.membership_sales.cash_register_mismatch'),
            ]);
        }

        return $sale->is_hdm;
    }

    protected function resolveAdditionalPaymentAmount(array $data, float $debtAmount): float
    {
        if ($debtAmount <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('backend.membership_sales.no_remaining_debt'),
            ]);
        }

        if (! empty($data['is_full_payment'])) {
            return $debtAmount;
        }

        $paymentAmount = (float) ($data['payment_amount'] ?? $data['amount'] ?? 0);

        if (! empty($data['is_partial_payment'])) {
            $paymentAmount = round($paymentAmount, 2);

            if ($paymentAmount <= 0 || $paymentAmount >= round($debtAmount, 2)) {
                throw ValidationException::withMessages([
                    'amount' => __('backend.membership_sales.partial_payment_below_debt'),
                ]);
            }

            return $paymentAmount;
        }

        if ($paymentAmount > $debtAmount) {
            throw ValidationException::withMessages([
                'amount' => __('backend.membership_sales.payment_exceeds_debt'),
            ]);
        }

        return $paymentAmount;
    }

    protected function resolveRefundAmount(array $data, float $availableRefundAmount): float
    {
        if ($availableRefundAmount <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('backend.membership_sales.nothing_to_refund'),
            ]);
        }

        $refundAmount = ! empty($data['is_full_refund'])
            ? $availableRefundAmount
            : (float) ($data['amount'] ?? 0);

        if ($refundAmount <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('backend.membership_sales.refund_amount_positive'),
            ]);
        }

        if ($refundAmount > $availableRefundAmount) {
            throw ValidationException::withMessages([
                'amount' => __('backend.membership_sales.refund_exceeds_available'),
            ]);
        }

        return $refundAmount;
    }

    protected function paymentRecordStatus(array $data, float $paymentAmount): string
    {
        if ($paymentAmount <= 0) {
            return 'unpaid';
        }

        $method = isset($data['payment_method_id']) ? PaymentMethod::find($data['payment_method_id']) : null;

        return HdmCardPaymentService::requiresConfirmation(
            (bool) ($data['is_hdm'] ?? false), $method, (bool) ($data['hdm_processed_externally'] ?? false),
        ) ? 'pending' : 'paid';
    }

    protected function resolvePaymentMethod(?int $paymentMethodId, float $paymentAmount): ?PaymentMethod
    {
        if (! $paymentMethodId) {
            if ($paymentAmount > 0) {
                throw ValidationException::withMessages([
                    'payment_method_id' => __('backend.membership_sales.payment_method_required'),
                ]);
            }

            return null;
        }

        $paymentMethod = PaymentMethod::query()
            ->with('cardTypes')
            ->find($paymentMethodId);

        if (! $paymentMethod) {
            throw ValidationException::withMessages([
                'payment_method_id' => __('backend.membership_sales.invalid_payment_method'),
            ]);
        }

        return $paymentMethod;
    }

    protected function resolveCardTypeId(?PaymentMethod $paymentMethod, mixed $cardTypeId): ?int
    {
        if (! $paymentMethod) {
            return null;
        }

        if (! $paymentMethod->cardTypes->count()) {
            return null;
        }

        if (! $cardTypeId) {
            throw ValidationException::withMessages([
                'card_type_id' => __('backend.membership_sales.card_type_required'),
            ]);
        }

        if (! $paymentMethod->cardTypes->contains('id', (int) $cardTypeId)) {
            throw ValidationException::withMessages([
                'card_type_id' => __('backend.membership_sales.card_type_mismatch'),
            ]);
        }

        return (int) $cardTypeId;
    }

    protected function getTrainer(int $trainerId, User $user, int $gymId, MembershipPlan $membershipPlan, bool $allowFrozen = false): User
    {
        $query = $membershipPlan
            ->trainers()
            ->where('users.id', $trainerId)
            ->where('users.active', true)
            ->withTrainerRole();

        if (! $allowFrozen) {
            $query->where('users.trainer_status', 'active')
                ->whereDoesntHave('trainerFreezes', fn ($query) => $query
                    ->whereDate('start_date', '<=', today())
                    ->whereDate('end_date', '>=', today())
                    ->where(fn ($query) => $query->whereNull('cancel_effective_date')
                        ->orWhereDate('cancel_effective_date', '>', today())));
        }

        if ($membershipPlan->gym_id) {
            $query->where('users.gym_id', $membershipPlan->gym_id);
        }

        if (! $user->hasRole('owner')) {
            $query->where('users.gym_id', $gymId);
        }

        return $query->lockForUpdate()->firstOrFail();
    }

    protected function applyTrainerFreezesToNewSale(PersonMembership $membership, User $trainer): void
    {
        $freezes = $trainer->trainerFreezes()
            ->whereDate('end_date', '>=', today())
            ->whereNull('cancel_effective_date')
            ->orderBy('start_date')
            ->lockForUpdate()
            ->get();

        foreach ($freezes as $freeze) {
            if ($membership->valid_at && $membership->valid_at->lt($freeze->start_date)) {
                continue;
            }

            $start = $freeze->start_date->copy()->startOfDay()->max(today()->startOfDay());
            if ($membership->start_date) {
                $start = $start->max($membership->start_date->copy()->startOfDay());
            }
            $end = $freeze->end_date->copy()->startOfDay();
            if ($start->gt($end)) {
                continue;
            }

            $days = $this->freezeCoverage->uncoveredDays($membership, $start, $end);
            $membership->trainerMembershipFreezes()->create([
                'trainer_freeze_id' => $freeze->id,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
            ]);
            $membership->update([
                'valid_at' => $membership->valid_at?->copy()->addDays($days)->toDateString(),
                'status' => $start->isToday()
                    ? $this->freezeStatuses->statusFor($membership, today())
                    : $membership->status,
            ]);
        }
    }

    protected function calculateTrainerCommission(User $trainer, float $finalPrice, array $data): array
    {
        $value = $this->salaryCalculator->normalizePercentage(
            $trainer->pivot?->price_value ?? 0,
        );

        return [
            'type' => 'percent',
            'value' => $value,
            'amount' => $this->salaryCalculator->amount($finalPrice, $value),
        ];
    }

    protected function calculateSalespersonCommission(MembershipPlan $membershipPlan, float $finalPrice): array
    {
        $value = $this->salaryCalculator->normalizePercentage(
            $membershipPlan->price_value ?? 0,
        );

        return [
            'type' => 'percent',
            'value' => $value,
            'amount' => $this->salaryCalculator->amount($finalPrice, $value),
        ];
    }

    protected function shouldKeepTrainerCommission(float $paymentAmount, float $finalPrice, ?int $paymentMethodId): bool
    {
        if (! $paymentMethodId || $finalPrice <= 0 || $paymentAmount < $finalPrice) {
            return false;
        }

        $paymentMethod = PaymentMethod::query()->find($paymentMethodId);

        return $paymentMethod?->slug !== 'cash';
    }

    protected function shouldKeepTrainerCommissionForSale(MembershipSale $membershipSale): bool
    {
        if ((float) $membershipSale->final_price <= 0 || $this->netPaidAmount($membershipSale) < (float) $membershipSale->final_price) {
            return false;
        }

        $payment = $membershipSale
            ->payments()
            ->where('type', 'payment')
            ->where('status', 'paid')
            ->with('paymentMethod')
            ->latest('id')
            ->first();

        return $payment?->paymentMethod?->slug !== 'cash';
    }

    protected function saleDtoData(array $data): array
    {
        return MembershipSaleDTO::fromArray($data)->toArray();
    }

    protected function personMembershipDtoData(array $data): array
    {
        unset($data['freeze_used'], $data['guest_used']);

        return PersonMembershipDTO::fromArray($data)->toArray();
    }

    protected function saleDiscountDtoData(array $data): array
    {
        return MembershipSaleDiscountDTO::fromArray($data)->toArray();
    }

    protected function paymentDtoData(array $data): array
    {
        return MembershipPlanPaymentDTO::fromArray($data)->toArray();
    }

    protected function trainerCommissionDtoData(array $data): array
    {
        return TrainerCommissionDTO::fromArray($data)->toArray();
    }

    protected function salespersonCommissionDtoData(array $data): array
    {
        return SalespersonCommissionDTO::fromArray($data)->toArray();
    }

    protected function discountTypes(): array
    {
        $migration = file_get_contents(
            base_path('database/migrations/2026_06_08_000004_create_membership_sales_table.php')
        );

        if (! preg_match("/enum\\('discount_type',\\s*\\[(.*?)\\]\\)/s", $migration, $matches)) {
            return [];
        }

        preg_match_all("/'([^']+)'/", $matches[1], $values);

        return $values[1] ?? [];
    }
}
