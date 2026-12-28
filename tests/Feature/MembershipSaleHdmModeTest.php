<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\PaymentMethod;
use App\Services\Hdm\HdmAuthService;
use App\Models\HdmCashier;
use App\Models\HdmConfig;
use App\Models\HdmOperation;
use App\Models\Gym;
use App\Models\GymSetting;
use App\Models\SaleContract;
use App\Models\MembershipPlanPayment;
use App\Models\SalespersonCommission;
use App\Models\User;
use App\Repositories\Reports\SalespersonCommissionsReportRepository;
use App\Services\Hdm\HdmOperationService;
use App\Services\Hdm\HdmPrepaymentTerminationService;
use App\Services\Hdm\HdmPrintService;
use App\Services\Hdm\HdmReturnService;
use App\Services\MembershipSales\MembershipSaleService;
use App\Services\SaleContracts\SaleContractService;
use App\Services\Reports\SalespersonCommissionsReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MembershipSaleHdmModeTest extends TestCase
{
    use RefreshDatabase;

    private array $ids;

    private MembershipSaleService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->ids = $this->insertSaleDependencies();
        $user = User::findOrFail($this->ids['userId']);
        $user->assignRole(Role::create(['name' => 'owner', 'guard_name' => 'web', 'g_name' => 'owner']));
        $user->assignRole(Role::create(['name' => 'sales_manager', 'guard_name' => 'web', 'g_name' => 'sales_manager']));
        $this->actingAs($user);
        $this->service = app(MembershipSaleService::class);
    }

    private function payload(bool $hdm = true, float $amount = 40): array
    {
        return [
            'person_id' => $this->ids['personId'],
            'sales_manager_id' => $this->ids['userId'],
            'membership_plan_id' => $this->ids['planId'],
            'start_date' => now()->toDateString(),
            'apply_discount' => true,
            'discount_type' => 'percent',
            'discount_value' => 20,
            'is_hdm' => $hdm,
            'is_partial_payment' => true,
            'is_full_payment' => false,
            'amount' => $amount,
            'payment_method_id' => $this->ids['paymentMethodId'],
            'reminder_scheduled_at' => now()->addDay()->toDateTimeString(),
            'reminder_recipient_ids' => [$this->ids['userId']],
        ];
    }

    public function test_create_page_requires_hdm_for_owner_and_sales_manager(): void
    {
        $url = route('membership_sale.create', ['locale' => 'hy', 'person' => $this->ids['personId']]);
        $this->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('MembershipSales/Create')
            ->where('defaultIsHdm', true));

        $user = User::findOrFail($this->ids['userId']);
        $user->removeRole('owner');
        DB::table('gym_person')->insert([
            'gym_id' => $this->ids['gymId'],
            'person_id' => $this->ids['personId'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($user->fresh());
        $this->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('MembershipSales/Create')
            ->where('defaultIsHdm', true));
    }

    public function test_new_sale_rejects_unchecked_or_missing_hdm_mode(): void
    {
        $user = User::findOrFail($this->ids['userId']);
        $user->removeRole('owner');
        DB::table('gym_person')->insert([
            'gym_id' => $this->ids['gymId'],
            'person_id' => $this->ids['personId'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($user->fresh());

        $url = route('membership_sale.store', ['locale' => 'hy', 'person' => $this->ids['personId']]);
        $before = DB::table('membership_sales')->count();

        $this->postJson($url, $this->payload(false))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_hdm');

        $payload = $this->payload();
        unset($payload['is_hdm']);
        $this->postJson($url, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_hdm');

        $this->assertSame($before, DB::table('membership_sales')->count());

        $response = $this->postJson($url, $this->payload(true))->assertCreated();
        $this->assertTrue($response->json('membership_sale.is_hdm'));
        $this->assertSame($before + 1, DB::table('membership_sales')->count());
    }

    public function test_sale_copies_freeze_days_allowance_to_person_membership(): void
    {
        DB::table('membership_plans')
            ->where('id', $this->ids['planId'])
            ->update(['freeze_limit' => 2, 'freeze_days_limit' => 20]);

        $sale = $this->service->store($this->payload(true));
        $membership = $sale->personMemberships()->firstOrFail();

        $this->assertSame(2, (int) $membership->freeze_left);
        $this->assertSame(0, (int) $membership->freeze_days_used);
        $this->assertSame(20, (int) $membership->freeze_days_left);
    }

    public function test_first_entry_setting_leaves_new_sale_dates_pending(): void
    {
        GymSetting::query()->create([
            'gym_id' => $this->ids['gymId'],
            'membership_selection_mode' => GymSetting::AUTO_UP_TO_TWO,
            'membership_start_mode' => GymSetting::FIRST_ENTRY,
        ]);

        $sale = $this->service->store($this->payload(true));
        $membership = $sale->personMemberships()->firstOrFail();
        $this->assertSame(GymSetting::FIRST_ENTRY, $membership->activation_start_mode);
        $this->assertNull($membership->start_date);
        $this->assertNull($membership->valid_at);
        $this->assertNull($membership->end_date);
    }

    public function test_existing_gym_keeps_sale_date_validity_by_default(): void
    {
        $sale = $this->service->store($this->payload(true));
        $membership = $sale->personMemberships()->firstOrFail();

        $this->assertSame(GymSetting::SALE_DATE, $membership->activation_start_mode);
        $this->assertNotNull($membership->start_date);
        $this->assertNotNull($membership->end_date);
        $this->assertSame($membership->end_date->toDateString(), $membership->valid_at->toDateString());
    }

    public function test_sale_preserves_legacy_plan_without_freeze_days_allowance(): void
    {
        $sale = $this->service->store($this->payload(true));
        $membership = $sale->personMemberships()->firstOrFail();

        $this->assertNull($membership->freeze_days_used);
        $this->assertNull($membership->freeze_days_left);
    }

    public function test_sale_redirects_to_its_contract_when_automatic_contracts_are_enabled(): void
    {
        app(SaleContractService::class)->settingsForGym(Gym::findOrFail($this->ids['gymId']))
            ->update(['enabled' => true]);

        $response = $this->postJson(route('membership_sale.store', [
            'locale' => 'hy', 'person' => $this->ids['personId'],
        ]), [...$this->payload(true),
            'is_partial_payment' => false,
            'is_full_payment' => true,
            'reminder_scheduled_at' => null,
            'reminder_recipient_ids' => null,
        ])->assertCreated();

        $saleId = $response->json('membership_sale.id');
        $this->assertDatabaseHas('sale_contracts', ['membership_sale_id' => $saleId]);
        $response->assertJsonPath('redirect', route('sale_contract.show', [
            'locale' => 'hy', 'sale' => $saleId,
        ]));
    }

    public function test_sale_keeps_list_redirect_when_automatic_contracts_are_disabled(): void
    {
        $response = $this->postJson(route('membership_sale.store', [
            'locale' => 'hy', 'person' => $this->ids['personId'],
        ]), [...$this->payload(true),
            'is_partial_payment' => false,
            'is_full_payment' => true,
            'reminder_scheduled_at' => null,
            'reminder_recipient_ids' => null,
        ])->assertCreated();

        $this->assertDatabaseMissing('sale_contracts', [
            'membership_sale_id' => $response->json('membership_sale.id'),
        ]);
        $response->assertJsonPath('redirect', route('membership_sale.list', ['locale' => 'hy']));
    }

    public function test_enabled_gym_issues_a_numbered_white_contract_with_final_price(): void
    {
        $settings = app(SaleContractService::class)->settingsForGym(Gym::findOrFail($this->ids['gymId']));
        $settings->update(['enabled' => true, 'next_number' => 741,
            'legal_name' => 'Example Gym',
            'legal_form' => 'ԱՁ',
            'director_name' => 'Example Director',
            'contract_title' => 'Անհատական անդամակցության պայմանագիր']);

        $sale = $this->service->store($this->payload(true));
        $contract = SaleContract::query()->where('membership_sale_id', $sale->id)->firstOrFail();

        $this->assertSame(741, $contract->number);
        $this->assertSame('80.00', $contract->price);
        $this->assertSame('80.00', $contract->snapshot['price']);
        $this->assertSame('40.00', $contract->paid_amount);
        $this->assertSame('40.00', $contract->debt_amount);
        $this->assertSame('40.00', $contract->snapshot['paid_amount']);
        $this->assertSame('40.00', $contract->snapshot['debt_amount']);
        $this->assertSame('Անհատական անդամակցության պայմանագիր', $contract->contract_title);
        $this->assertSame('Անհատական անդամակցության պայմանագիր', $contract->snapshot['contract_title']);
        $this->assertStringContainsString('Անհատական անդամակցության պայմանագիր',
            view('contracts.sale', ['contract' => $contract, 'snapshot' => $contract->snapshot])->render());
        $renderedContract = view('contracts.sale', ['contract' => $contract, 'snapshot' => $contract->snapshot])->render();
        $this->assertSame('Seller User', $contract->snapshot['seller_name']);
        $this->assertSame('ԱՁ', $contract->snapshot['gym']['legal_form']);
        $this->assertStringContainsString('«Example Gym» ԱՁ (այսուհետ՝ «Ակումբ», տնօրեն՝ Example Director)', $renderedContract);
        $this->assertSame(2, substr_count($renderedContract, '«Example Gym» ԱՁ'));
        $this->assertStringContainsString('ի դեմս լիազորված վաճառքի մենեջեր Seller User', $renderedContract);
        $this->assertStringContainsString('Վաճառքի մենեջեր՝ Seller User', $renderedContract);
        $this->assertSame(1, substr_count($renderedContract, 'Example Director'));
        $legacySnapshot = $contract->snapshot;
        unset($legacySnapshot['gym']['legal_form']);
        $legacyHtml = view('contracts.sale', ['contract' => $contract, 'snapshot' => $legacySnapshot])->render();
        $this->assertStringContainsString('Example Gym (այսուհետ՝ «Ակումբ», տնօրեն՝ Example Director)', $legacyHtml);
        $this->assertStringNotContainsString('«Example Gym» ԱՁ', $legacyHtml);
        $this->assertStringContainsString('Վճարված է', $renderedContract);
        $this->assertStringContainsString('Մնացել է պարտք', $renderedContract);
        $this->assertNull($contract->pdf_path);
        $this->assertSame(742, $settings->fresh()->next_number);
    }

    public function test_contract_financials_cover_full_payment(): void
    {
        app(SaleContractService::class)->settingsForGym(Gym::findOrFail($this->ids['gymId']))
            ->update(['enabled' => true]);

        $sale = $this->service->store([
            ...$this->payload(false),
            'is_partial_payment' => false,
            'is_full_payment' => true,
            'reminder_scheduled_at' => null,
            'reminder_recipient_ids' => null,
        ]);
        $contract = SaleContract::query()->where('membership_sale_id', $sale->id)->sole();
        $this->assertSame('80.00', $contract->snapshot['paid_amount']);
        $this->assertSame('0.00', $contract->snapshot['debt_amount']);

    }

    public function test_additional_payment_creates_a_white_revision_with_original_terms(): void
    {
        $settings = app(SaleContractService::class)->settingsForGym(Gym::findOrFail($this->ids['gymId']));
        $settings->update(['enabled' => true, 'contract_title' => 'Սկզբնական պայմանագիր']);
        $sale = $this->service->store($this->payload(true));
        $settings->update(['contract_title' => 'Փոփոխված ձևանմուշ']);
        DB::table('users')->where('id', $sale->user_id)->update(['name' => 'Renamed']);

        $this->postJson(route('membership_sale.payments.store', ['locale' => 'hy', 'id' => $sale->id]), [
            'is_partial_payment' => true,
            'is_full_payment' => false,
            'amount' => 20,
            'payment_method_id' => $this->ids['paymentMethodId'],
        ])->assertCreated()->assertJsonPath('redirect', route('sale_contract.show', [
            'locale' => 'hy', 'sale' => $sale->id,
        ]));

        $contracts = SaleContract::query()->where('membership_sale_id', $sale->id)->orderBy('revision')->get();
        $this->assertCount(2, $contracts);
        $this->assertSame($contracts[0]->number, $contracts[1]->number);
        $this->assertSame(['40.00', '60.00'], $contracts->pluck('paid_amount')->all());
        $this->assertSame(['40.00', '20.00'], $contracts->pluck('debt_amount')->all());
        $this->assertSame($contracts[0]->snapshot['contract_title'], $contracts[1]->snapshot['contract_title']);
        $this->assertSame(['Seller User', 'Seller User'], $contracts->pluck('snapshot.seller_name')->all());
    }

    public function test_contract_financials_cover_unpaid_sale(): void
    {
        app(SaleContractService::class)->settingsForGym(Gym::findOrFail($this->ids['gymId']))
            ->update(['enabled' => true]);

        $unpaidSale = $this->service->store([
            ...$this->payload(false),
            'stay_debt' => true,
            'amount' => 0,
            'payment_method_id' => null,
        ]);
        $unpaidContract = SaleContract::query()->where('membership_sale_id', $unpaidSale->id)->sole();
        $this->assertSame('0.00', $unpaidContract->snapshot['paid_amount']);
        $this->assertSame('80.00', $unpaidContract->snapshot['debt_amount']);
    }

    public function test_white_pdf_is_generated_locally_from_final_price(): void
    {
        Storage::fake('local');
        $settings = app(SaleContractService::class)->settingsForGym(Gym::findOrFail($this->ids['gymId']));
        $settings->update(['enabled' => true, 'next_number' => 30]);

        $sale = $this->service->store($this->payload(true));
        $contract = SaleContract::query()->where('membership_sale_id', $sale->id)->firstOrFail();
        app(SaleContractService::class)->render($contract);

        $contract->refresh();
        $this->assertSame('80.00', $contract->price);
        $this->assertSame('local', $contract->pdf_disk);
        $this->assertStringStartsWith('%PDF-', Storage::disk('local')->get($contract->pdf_path));
        $response = $this->get(route('sale_contract.download', [
            'locale' => 'hy', 'sale' => $sale->id, 'contract' => $contract->id, 'inline' => 1,
        ]))->assertOk();
        $this->assertStringStartsWith('inline;', $response->headers->get('Content-Disposition'));
    }

    public function test_delayed_white_pdf_uses_financial_amounts_frozen_on_contract_row(): void
    {
        Storage::fake('local');
        app(SaleContractService::class)->settingsForGym(Gym::findOrFail($this->ids['gymId']))
            ->update(['enabled' => true]);

        $sale = $this->service->store($this->payload(true));
        $contract = SaleContract::query()->where('membership_sale_id', $sale->id)->sole();
        $contract->update(['snapshot' => null]); // Mirrored contracts wait for the white PDF worker.
        DB::table('membership_plan_payments')->where('membership_sale_id', $sale->id)
            ->update(['amount' => 60]);

        app(SaleContractService::class)->render($contract->fresh());
        $snapshot = $contract->fresh()->snapshot;
        $this->assertSame('Seller User', $snapshot['seller_name']);
        $this->assertSame('80.00', $snapshot['price']);
        $this->assertSame('40.00', $snapshot['paid_amount']);
        $this->assertSame('40.00', $snapshot['debt_amount']);
    }

    public function test_sales_manager_can_reissue_white_contract_without_owner_role(): void
    {
        $settings = app(SaleContractService::class)->settingsForGym(Gym::findOrFail($this->ids['gymId']));
        $settings->update(['enabled' => true]);
        $sale = $this->service->store($this->payload(true));
        SaleContract::query()->where('membership_sale_id', $sale->id)->update(['status' => 'ready']);

        auth()->user()->removeRole('owner');
        $this->assertFalse(auth()->user()->hasRole('owner'));
        $this->assertTrue(auth()->user()->hasRole('sales_manager'));

        $this->post(route('sale_contract.reissue', ['locale' => 'hy', 'sale' => $sale->id]))
            ->assertRedirect();

        $this->assertSame([2, 1], SaleContract::query()
            ->where('membership_sale_id', $sale->id)
            ->orderByDesc('revision')
            ->pluck('revision')
            ->all());
    }

    public function test_create_preserves_mode_and_discounted_price_with_a_prepayment(): void
    {
        $sale = $this->service->store($this->payload());
        $this->assertTrue($sale->is_hdm);
        $this->assertSame(80.0, (float) $sale->final_price);
        $this->assertSame(40.0, (float) $sale->payments->first()->amount);
        $this->assertTrue($sale->payments->first()->is_hdm);
        $this->assertSame('partial', $sale->payment_status);
    }

    public function test_manual_discount_percentage_preserves_eight_decimal_places(): void
    {
        $sale = $this->service->store([
            ...$this->payload(),
            'discount_value' => '26.66666667',
        ]);

        $this->assertSame('26.66666667', $sale->refresh()->discount_value);
        $this->assertEqualsWithDelta(
            26.66666667,
            (float) DB::table('membership_sales')->where('id', $sale->id)->value('discount_value'),
            0.000000001,
        );
    }

    public function test_salesperson_commission_report_excludes_zero_amount_records(): void
    {
        $sale = $this->service->store($this->payload());
        $zeroCommission = SalespersonCommission::query()
            ->where('membership_sale_id', $sale->id)
            ->firstOrFail();
        $this->assertSame(0.0, (float) $zeroCommission->salary_amount);

        $positiveCommission = SalespersonCommission::query()->create([
            'salesperson_id' => $zeroCommission->salesperson_id,
            'membership_sale_id' => $zeroCommission->membership_sale_id,
            'person_membership_id' => $zeroCommission->person_membership_id,
            'membership_plan_id' => $zeroCommission->membership_plan_id,
            'salary_type' => 'percent',
            'salary_value' => 5,
            'salary_amount' => 4,
            'sale_amount' => 80,
            'status' => 'pending',
        ]);

        $repository = app(SalespersonCommissionsReportRepository::class);
        $filters = [
            'start_date' => now()->toDateString(),
            'end_date' => now()->toDateString(),
        ];

        $this->assertSame(
            [$positiveCommission->id],
            $repository->commissionsForSummary(auth()->user(), $filters)->pluck('id')->all(),
        );
        $this->assertSame(
            1,
            app(SalespersonCommissionsReportService::class)->report(auth()->user(), $filters)['summary']['commissions_count'],
        );
        $this->assertSame(1, $repository->paginatedCommissions(auth()->user(), $filters)->total());
        $this->assertSame(1, $repository->commissionsForExport(auth()->user(), $filters)->count());
    }

    public function test_final_hdm_payment_closes_debt_and_prints_the_remainder(): void
    {
        $device = $this->createHdmDevice(3);
        $sale = $this->service->store($this->payload());
        $this->markPrintedPrepaymentSuccessful($sale->payments->first(), 'PREPAYMENT', 10);
        $device->update(['dep' => 7]);

        $finalPayment = $this->service->storePayment($sale->id, [
            'is_full_payment' => true,
            'is_partial_payment' => false,
            'payment_method_id' => $this->ids['paymentMethodId'],
        ]);

        $this->assertSame(40.0, (float) $finalPayment->amount);
        $this->assertSame('paid', $sale->fresh()->payment_status);
        $this->assertSame(0.0, $this->service->paymentPageData($sale->id)['debtAmount']);

        $this->assertDatabaseHas('financial_transactions', [
            'source_type' => 'membership_plan_payment',
            'source_id' => $finalPayment->id,
            'amount' => 40,
        ]);

        $printResult = app(HdmPrintService::class)->preparePrintData($finalPayment);
        $this->assertTrue($printResult['success'], $printResult['message'] ?? '');
        $this->assertSame(2, $printResult['data']['receipt']['mode']);
        $this->assertSame(7, $printResult['data']['receipt']['items'][0]['dep']);
        $this->assertSame(40.0, (float) $printResult['data']['receipt']['paidAmount']);
        $this->assertSame(40.0, (float) $printResult['data']['receipt']['prePaymentAmount']);
    }

    public function test_full_final_hdm_refund_returns_the_public_amount(): void
    {
        $device = $this->createHdmDevice(3);
        $sale = $this->service->store($this->payload());
        $this->markPrintedPrepaymentSuccessful($sale->payments->first(), 'PREPAYMENT', 10);
        $finalPayment = $this->service->storePayment($sale->id, [
            'is_full_payment' => true,
            'is_partial_payment' => false,
            'payment_method_id' => $this->ids['paymentMethodId'],
        ]);
        $finalPrint = app(HdmPrintService::class)->preparePrintData($finalPayment);
        $this->markPreparedStepSuccessful($finalPrint, 'FINAL', 11);
        $device->update(['dep' => 9]);

        $refund = $this->service->storeRefund($sale->id, [
            'parent_payment_id' => $finalPayment->id,
            'is_full_refund' => true,
            'is_partial_refund' => false,
        ]);

        $this->assertSame(80.0, (float) $refund->amount);
        $returnPrint = app(HdmReturnService::class)->prepareReturnData($refund);
        $this->assertTrue($returnPrint['success'], $returnPrint['message'] ?? '');
        $this->assertSame(['crn' => 'FINAL', 'returnTicketId' => 11], $returnPrint['data']['receipt']);
        $this->assertSame(3, data_get(HdmOperation::findOrFail($finalPrint['data']['operation_id'])->request, 'items.0.dep'));
        $this->assertSame(80.0, (float) $returnPrint['data']['entity']['total']);
        $this->markPreparedStepSuccessful($returnPrint, 'FINAL', 12);

        $this->assertDatabaseHas('financial_transactions', [
            'source_type' => 'membership_plan_payment',
            'source_id' => $refund->id,
            'direction' => 'expense',
            'amount' => 80,
        ]);
    }

    public function test_payments_page_keeps_hdm_mode_and_returns_remaining_debt(): void
    {
        $this->withoutVite();
        $sale = $this->service->store($this->payload());
        $this->get(route('membership_sale.payments', ['locale' => 'hy', 'id' => $sale->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('MembershipSales/Payments')
                ->where('membershipSale.is_hdm', true)
                ->where('debtAmount', 40));
    }

    public function test_partial_hdm_payment_prepares_a_prepayment_receipt(): void
    {
        $device = HdmConfig::create([
            'gym_id' => $this->ids['gymId'], 'name' => 'Reception',
            'ip' => '127.0.0.1', 'port' => 8080, 'password' => 'test', 'status' => true,
        ]);
        HdmCashier::create([
            'gym_id' => $this->ids['gymId'], 'user_id' => $this->ids['userId'],
            'hdm_config_id' => $device->id, 'name' => 'Test',
            'login' => '1', 'pin' => '1234', 'status' => true,
        ]);
        $sale = $this->service->store($this->payload());
        $result = app(HdmPrintService::class)->preparePrintData($sale->payments->first());
        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertTrue($result['need_print']);
        $this->assertSame(3, $result['data']['receipt']['mode']);
        $this->assertSame(40.0, (float) $sale->payments->first()->amount);
    }

    public function test_external_hdm_records_are_supported_while_integrated_remains_the_default(): void
    {
        $this->assertSame('integrated', config('hdm.processing_mode'));
        config()->set('hdm.processing_mode', 'external');

        $sale = $this->service->store($this->payload());
        $payment = $sale->payments->firstOrFail();
        $saleResult = app(HdmPrintService::class)->preparePrintData($payment);

        $this->assertTrue($saleResult['success']);
        $this->assertFalse($saleResult['need_print']);
        $this->assertTrue($saleResult['external']);
        $this->assertDatabaseHas('hdm_operations', [
            'id' => $saleResult['operation_id'],
            'operationable_id' => $payment->id,
            'transaction_type' => 'sale',
            'status' => 'external',
            'hdm_config_id' => null,
            'hdm_cashier_id' => null,
        ]);

        $pagePayment = $this->service->paymentPageData($sale->id)['membershipSale']->payments->first();
        $this->assertTrue($pagePayment->has_successful_hdm_operation);
        $this->assertFalse($pagePayment->can_retry_hdm_receipt);

        $refund = $this->service->storeRefund($sale->id, [
            'parent_payment_id' => $payment->id,
            'amount' => 10,
            'is_full_refund' => false,
        ]);
        $this->assertSame('pending', $refund->status);

        $refundResult = app(HdmReturnService::class)->prepareReturnData($refund);
        $this->assertTrue($refundResult['success'], $refundResult['message'] ?? '');
        $this->assertFalse($refundResult['need_print']);
        $this->assertTrue($refundResult['external']);
        $this->assertSame('paid', $refund->fresh()->status);
        $this->assertDatabaseHas('financial_transactions', [
            'source_type' => 'membership_plan_payment',
            'source_id' => $refund->id,
            'direction' => 'expense',
        ]);
    }

    public function test_external_full_payment_uses_regular_refund_flow(): void
    {
        config()->set('hdm.processing_mode', 'external');

        $sale = $this->service->store([
            ...$this->payload(amount: 80),
            'is_partial_payment' => false,
            'is_full_payment' => true,
        ]);
        $payment = $sale->payments->firstOrFail();
        $printResult = app(HdmPrintService::class)->preparePrintData($payment);
        $this->assertTrue($printResult['success']);
        $this->assertTrue($printResult['external']);

        $termination = app(HdmPrepaymentTerminationService::class)->pageData($sale->fresh());
        $this->assertFalse($termination['requires_workflow']);

        $refund = $this->service->storeRefund($sale->id, [
            'parent_payment_id' => $payment->id,
            'is_full_refund' => true,
            'is_partial_refund' => false,
        ]);
        $returnResult = app(HdmReturnService::class)->prepareReturnData($refund);

        $this->assertTrue($returnResult['success'], $returnResult['message'] ?? '');
        $this->assertTrue($returnResult['external']);
        $this->assertSame('paid', $refund->fresh()->status);
        $this->assertSame('refunded', $sale->fresh()->payment_status);
    }

    public function test_external_prepayment_can_be_terminated_without_device_printing(): void
    {
        config()->set('hdm.processing_mode', 'external');

        $sale = $this->service->store($this->payload());
        $payment = $sale->payments->firstOrFail();
        $printResult = app(HdmPrintService::class)->preparePrintData($payment);
        $this->assertTrue($printResult['external']);

        $terminationService = app(HdmPrepaymentTerminationService::class);
        $pageData = $terminationService->pageData($sale->fresh());
        $this->assertTrue($pageData['can_start']);
        $this->assertTrue($pageData['requires_workflow']);
        $this->assertNull($pageData['reason']);
        $this->assertSame(40.0, (float) $pageData['available_prepayment']);

        $result = $terminationService->start($sale->fresh(), [
            'refund_amount' => 25,
            'notes' => 'External refund',
        ]);

        $this->assertTrue($result['success']);
        $this->assertTrue($result['external']);
        $this->assertFalse($result['need_print']);
        $this->assertSame([], $result['print_steps']);
        $this->assertSame('success', $result['workflow']['status']);

        $refund = MembershipPlanPayment::query()->where('type', 'refund')->latest('id')->firstOrFail();
        $this->assertSame('paid', $refund->status);
        $this->assertDatabaseHas('hdm_operations', [
            'operationable_id' => $refund->id,
            'transaction_type' => 'refund',
            'status' => 'external',
        ]);
        $this->assertDatabaseHas('financial_transactions', [
            'source_type' => 'membership_plan_payment',
            'source_id' => $refund->id,
            'direction' => 'expense',
            'amount' => 25,
        ]);
    }

    public function test_cashier_can_prepare_missing_hdm_receipt_after_device_is_enabled(): void
    {
        $sale = $this->service->store($this->payload());
        $payment = $sale->payments->first();
        $missingDeviceResult = app(HdmPrintService::class)->preparePrintData($payment);
        $this->assertFalse($missingDeviceResult['success']);
        $this->assertDatabaseCount('hdm_operations', 0);

        $this->createHdmDevice();
        $pagePayment = $this->service->paymentPageData($sale->id)['membershipSale']->payments->first();
        $this->assertTrue($pagePayment->can_retry_hdm_receipt);
        $this->assertNull($pagePayment->hdm_print_status);

        $response = $this->postJson(route('membership_sale.payments.hdm.retry', [
            'locale' => 'hy',
            'id' => $sale->id,
            'payment' => $payment->id,
        ]));

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('need_print', true)
            ->assertJsonPath('print_data.receipt.mode', 3);
        $this->assertDatabaseCount('hdm_operations', 1);

        $this->postJson(route('membership_sale.payments.hdm.retry', [
            'locale' => 'hy',
            'id' => $sale->id,
            'payment' => $payment->id,
        ]))->assertUnprocessable();
        $this->assertDatabaseCount('hdm_operations', 1);
    }

    public function test_failed_hdm_receipt_retry_reuses_the_same_operation(): void
    {
        $this->createHdmDevice();
        $sale = $this->service->store($this->payload());
        $payment = $sale->payments->first();
        $prepared = app(HdmPrintService::class)->preparePrintData($payment);
        $operationId = $prepared['data']['operation_id'];
        app(HdmOperationService::class)->updateStatus([
            'operation_id' => $operationId,
            'status' => 'failed',
            'response' => ['error' => 'DEVICE_OFFLINE'],
        ]);

        $pagePayment = $this->service->paymentPageData($sale->id)['membershipSale']->payments->first();
        $this->assertTrue($pagePayment->can_retry_hdm_receipt);
        $this->assertSame('failed', $pagePayment->hdm_print_status);

        $response = $this->postJson(route('membership_sale.payments.hdm.retry', [
            'locale' => 'hy',
            'id' => $sale->id,
            'payment' => $payment->id,
        ]));

        $response->assertOk()
            ->assertJsonPath('print_data.operation_id', $operationId)
            ->assertJsonPath('print_data.receipt.mode', 3);
        $this->assertDatabaseCount('hdm_operations', 1);
    }

    public function test_invalid_hdm_prepayments_are_rejected_before_any_sale_or_payment_is_saved(): void
    {
        foreach ([0, 80, 90, 100, 200, 79.999] as $amount) {
            try {
                $this->service->store($this->payload(true, $amount));
                $this->fail('Expected amount validation error for '.$amount);
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('amount', $error->errors());
            }
        }
        $this->assertDatabaseCount('membership_sales', 1); // The fixture sale only.
        $this->assertDatabaseCount('membership_plan_payments', 0);
        $this->assertDatabaseCount('person_memberships', 0);
    }

    public function test_non_hdm_sale_and_later_payment_stay_non_hdm(): void
    {
        $sale = $this->service->store($this->payload(false));
        $this->assertFalse($sale->is_hdm);
        $payment = $this->service->storePayment($sale->id, [
            'is_full_payment' => true,
            'payment_method_id' => $this->ids['paymentMethodId'],
        ]);
        $this->assertFalse($payment->is_hdm);
        $this->assertSame(40.0, (float) $payment->amount);
    }

    public function test_additional_hdm_payment_inherits_mode_when_checkbox_is_omitted(): void
    {
        $sale = $this->service->store($this->payload());
        $payment = $this->service->storePayment($sale->id, [
            'is_full_payment' => true,
            'payment_method_id' => $this->ids['paymentMethodId'],
        ]);
        $this->assertTrue($payment->is_hdm);
        $this->assertSame('paid', $sale->fresh()->payment_status);
    }

    public function test_additional_partial_hdm_payment_cannot_equal_the_remaining_debt(): void
    {
        $sale = $this->service->store($this->payload());

        $this->postJson(route('membership_sale.payments.store', [
            'locale' => 'hy',
            'id' => $sale->id,
        ]), [
            'is_partial_payment' => true,
            'is_full_payment' => false,
            'amount' => 40,
            'payment_method_id' => $this->ids['paymentMethodId'],
            'is_hdm' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('amount');

        $this->assertCount(1, $sale->fresh()->payments);
        $this->assertSame(40.0, $this->service->paymentPageData($sale->id)['debtAmount']);
    }

    public function test_additional_partial_hdm_payment_below_the_remaining_debt_is_saved(): void
    {
        $sale = $this->service->store($this->payload());
        $payment = $this->service->storePayment($sale->id, [
            'is_partial_payment' => true,
            'is_full_payment' => false,
            'amount' => 39.99,
            'payment_method_id' => $this->ids['paymentMethodId'],
            'is_hdm' => true,
        ]);

        $this->assertSame(39.99, (float) $payment->amount);
        $this->assertTrue($payment->is_hdm);
        $this->assertSame('partial', $sale->fresh()->payment_status);
        $this->assertEqualsWithDelta(0.01, $this->service->paymentPageData($sale->id)['debtAmount'], 0.001);
    }

    public function test_payment_cannot_switch_mode_in_either_direction(): void
    {
        foreach ([true, false] as $mode) {
            DB::table('membership_sales')->where('id', $this->ids['saleId'])->update(['is_hdm' => $mode]);
            try {
                $this->service->storePayment($this->ids['saleId'], [
                    'is_hdm' => ! $mode,
                    'is_full_payment' => true,
                    'payment_method_id' => $this->ids['paymentMethodId'],
                ]);
                $this->fail('Expected immutable mode validation');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('is_hdm', $error->errors());
            }
        }
        $this->assertDatabaseCount('membership_plan_payments', 0);
    }

    public function test_sale_mode_cannot_be_changed_by_model_update(): void
    {
        $sale = $this->service->store($this->payload());
        try {
            $sale->update(['is_hdm' => false]);
            $this->fail('Expected immutable mode validation');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('is_hdm', $error->errors());
        }
        $this->assertTrue($sale->fresh()->is_hdm);
    }

    public function test_discount_edit_preserves_hdm_mode(): void
    {
        $sale = $this->service->store($this->payload());
        $this->service->update($sale->id, []);
        $this->assertTrue($sale->fresh()->is_hdm);
    }

    public function test_debt_sale_keeps_selected_mode_without_creating_a_payment(): void
    {
        $sale = $this->service->store([...$this->payload(), 'stay_debt' => true, 'payment_method_id' => null]);
        $this->assertTrue($sale->is_hdm);
        $this->assertCount(0, $sale->payments);
    }

    public function test_legacy_sale_with_unknown_mode_cannot_accept_a_new_payment(): void
    {
        $this->expectException(ValidationException::class);
        $this->service->storePayment($this->ids['saleId'], [
            'is_full_payment' => true,
            'payment_method_id' => $this->ids['paymentMethodId'],
        ]);
    }

    public function test_create_endpoint_rejects_equal_discounted_amount(): void
    {
        $this->postJson(route('membership_sale.store', ['locale' => 'hy', 'person' => $this->ids['personId']]), [...$this->payload(true, 80), 'reminder_recipient_ids' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->assertDatabaseCount('membership_plan_payments', 0);
    }

    public function test_full_hdm_payment_is_allowed_and_uses_public_price(): void
    {
        $sale = $this->service->store([
            ...$this->payload(), 'is_partial_payment' => false, 'is_full_payment' => true,
        ]);
        $this->assertTrue($sale->is_hdm);
        $this->assertSame(80.0, (float) $sale->payments->first()->amount);
        $this->assertSame('paid', $sale->payment_status);
        $this->assertDatabaseHas('financial_transactions', [
            'source_type' => 'membership_plan_payment',
            'source_id' => $sale->payments->first()->id,
            'amount' => 80,
        ]);
    }

    public function test_refunds_inherit_the_original_sale_mode(): void
    {
        foreach ([true, false] as $mode) {
            $sale = $this->service->store($this->payload($mode));
            $refund = $this->service->storeRefund($sale->id, [
                'parent_payment_id' => $sale->payments->first()->id,
                'amount' => 10,
                'is_full_refund' => false,
            ]);
            $this->assertSame($mode, $refund->is_hdm);
            $this->assertSame($mode ? 'pending' : 'paid', $refund->status);
            DB::table('person_memberships')->where('membership_sale_id', $sale->id)->delete();
        }
    }

    public function test_non_hdm_partial_payment_uses_the_same_public_price_limit(): void
    {
        $this->expectException(ValidationException::class);
        $this->service->store($this->payload(false, 80));
    }

    public function test_non_hdm_partial_payment_must_be_below_discounted_price(): void
    {
        foreach ([0, 80, 90, 100, 79.999] as $amount) {
            try {
                $this->service->store($this->payload(false, $amount));
                $this->fail('Expected validation error for '.$amount);
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('amount', $error->errors());
            }
        }
        $sale = $this->service->store($this->payload(false, 79.99));
        $this->assertSame(79.99, (float) $sale->payments->first()->amount);
        $this->assertSame('partial', $sale->payment_status);
    }

    public function test_fixed_manual_discount_is_rejected_by_service_and_http(): void
    {
        $payload = [...$this->payload(), 'discount_type' => 'fixed', 'reminder_recipient_ids' => null];
        $this->postJson(route('membership_sale.store', ['locale' => 'hy', 'person' => $this->ids['personId']]), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('discount_type');
        $this->expectException(ValidationException::class);
        $this->service->store($payload);
    }

    public function test_full_non_hdm_payment_uses_discounted_price(): void
    {
        $sale = $this->service->store([
            ...$this->payload(false), 'is_partial_payment' => false, 'is_full_payment' => true,
        ]);
        $this->assertSame(80.0, (float) $sale->payments->first()->amount);
        $this->assertSame('paid', $sale->payment_status);
        $this->assertFalse($sale->is_hdm);
    }

    public function test_unprinted_hdm_payment_blocks_plain_cancellation_and_refund_paths(): void
    {
        $sale = $this->service->store($this->payload(true, 40));

        $pageData = app(HdmPrepaymentTerminationService::class)->pageData($sale);

        $this->assertTrue($pageData['requires_workflow']);
        $this->assertFalse($pageData['can_start']);
        $this->assertNotNull($pageData['reason']);
        $this->assertSame(0.0, $pageData['available_prepayment']);

        try {
            $this->service->cancelMembership($sale->id);
            $this->fail('Expected ordinary cancellation to be blocked.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('membership_sale_id', $error->errors());
        }

        $this->assertNotSame('cancelled', $sale->fresh()->personMemberships->first()->status);
    }

    public function test_returned_final_receipt_cannot_be_terminated_again_through_old_prepayments(): void
    {
        $this->createHdmDevice();
        $sale = $this->service->store($this->payload(true, 40));
        $prepayment = $sale->payments->first();
        $this->markPrintedPrepaymentSuccessful($prepayment, 'prepayment-crn', 401);
        $finalPayment = $this->service->storePayment($sale->id, [
            'is_full_payment' => true,
            'payment_method_id' => $this->ids['paymentMethodId'],
            'is_hdm' => true,
        ]);
        $finalResult = app(HdmPrintService::class)->preparePrintData($finalPayment);
        $this->assertTrue($finalResult['success'], $finalResult['message'] ?? '');
        $this->assertSame(2, $finalResult['data']['receipt']['mode']);
        $this->markPreparedStepSuccessful(['data' => $finalResult['data']], 'final-crn', 402);
        $finalOperation = HdmOperation::query()->findOrFail($finalResult['data']['operation_id']);

        $refund = $sale->payments()->create([
            'amount' => 80,
            'payment_method_id' => $finalPayment->payment_method_id,
            'status' => 'paid',
            'type' => 'refund',
            'is_hdm' => true,
            'parent_payment_id' => $finalPayment->id,
        ]);
        HdmOperation::query()->create([
            'hdm_config_id' => $finalOperation->hdm_config_id,
            'hdm_cashier_id' => $finalOperation->hdm_cashier_id,
            'user_id' => $sale->user_id,
            'operationable_type' => MembershipPlanPayment::class,
            'operationable_id' => $refund->id,
            'transaction_type' => 'refund',
            'status' => 'success',
            'parent_operation_id' => $finalOperation->id,
            'crn' => 'final-crn',
            'rseq' => '403',
        ]);

        $pageData = app(HdmPrepaymentTerminationService::class)->pageData($sale->fresh());

        $this->assertFalse($pageData['requires_workflow']);
        $this->assertFalse($pageData['can_start']);
        $this->assertSame(
            __('backend_messages.final_cash_register_receipt_has_already_been_refunded_duplicate_refund_not_allowed'),
            $pageData['reason'],
        );
    }

    public function test_cashier_can_terminate_hdm_prepayment_with_a_manual_refund_amount(): void
    {
        $this->createHdmDevice();
        $sale = $this->service->store($this->payload(true, 40));
        $this->markPrintedPrepaymentSuccessful($sale->payments->first(), 'cash-crn', 101);

        $result = app(HdmPrepaymentTerminationService::class)->start($sale, [
            'refund_amount' => 25,
            'notes' => 'Manual cashier decision',
        ]);

        $this->assertTrue($result['success']);
        $this->assertCount(2, $result['print_steps']);
        $this->assertSame('service', $result['print_steps'][0]['kind']);
        $this->assertSame(2, $result['print_steps'][0]['data']['receipt']['mode']);
        $this->assertSame(15.0, (float) $result['print_steps'][0]['data']['receipt']['prePaymentAmount']);
        $this->assertSame(15.0, (float) $result['print_steps'][0]['data']['receipt']['items'][0]['price']);
        $this->assertSame('refund', $result['print_steps'][1]['kind']);
        $this->assertSame('cash-crn', $result['print_steps'][1]['data']['receipt']['crn']);
        $this->assertSame(101, $result['print_steps'][1]['data']['receipt']['returnTicketId']);
        $this->assertSame(25.0, (float) $result['print_steps'][1]['data']['receipt']['cashAmountForReturn']);
        $this->assertSame(0.0, (float) $result['print_steps'][1]['data']['receipt']['cardAmountForReturn']);
        $this->assertSame(0.0, (float) $result['print_steps'][1]['data']['receipt']['prePaymentAmountForReturn']);
        $this->assertSame('cancelled', $sale->fresh()->personMemberships->first()->status);

        $this->markPreparedStepSuccessful($result['print_steps'][0], 'service-crn', 102);
        $this->markPreparedStepSuccessful($result['print_steps'][1], 'return-crn', 103);

        $refund = MembershipPlanPayment::query()->where('type', 'refund')->firstOrFail();
        $workflow = HdmOperation::query()
            ->where('transaction_type', HdmPrepaymentTerminationService::WORKFLOW_TRANSACTION_TYPE)
            ->firstOrFail();
        $this->assertSame('paid', $refund->fresh()->status);
        $this->assertSame('success', $workflow->fresh()->status);
        $this->assertSame(0.0, $this->service->availableRefundAmount($sale->fresh()));
    }

    public function test_termination_returns_each_prepayment_through_its_original_payment_method(): void
    {
        $this->createHdmDevice();
        $sale = $this->service->store($this->payload(true, 30));
        $cashPayment = $sale->payments->first();
        $this->markPrintedPrepaymentSuccessful($cashPayment, 'cash-crn', 201);

        $cardMethodId = DB::table('payment_methods')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'version' => 1,
            'slug' => 'card',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $cardPayment = $this->service->storePayment($sale->id, [
            'is_partial_payment' => true,
            'is_full_payment' => false,
            'amount' => 20,
            'payment_method_id' => $cardMethodId,
            'is_hdm' => true,
        ]);
        $this->markPrintedPrepaymentSuccessful($cardPayment, 'card-crn', 202);

        $result = app(HdmPrepaymentTerminationService::class)->start($sale->fresh(), [
            'refund_amount' => 40,
        ]);

        $this->assertCount(3, $result['print_steps']);
        $this->assertSame(10.0, (float) $result['print_steps'][0]['data']['receipt']['prePaymentAmount']);

        $cashReturn = $result['print_steps'][1]['data']['receipt'];
        $cardReturn = $result['print_steps'][2]['data']['receipt'];
        $this->assertSame('cash-crn', $cashReturn['crn']);
        $this->assertSame(20.0, (float) $cashReturn['cashAmountForReturn']);
        $this->assertSame(0.0, (float) $cashReturn['cardAmountForReturn']);
        $this->assertSame('card-crn', $cardReturn['crn']);
        $this->assertArrayNotHasKey('cashAmountForReturn', $cardReturn);
        $this->assertArrayNotHasKey('cardAmountForReturn', $cardReturn);

        $refunds = MembershipPlanPayment::query()->where('type', 'refund')->orderBy('id')->get();
        $this->assertCount(2, $refunds);
        $this->assertSame($this->ids['paymentMethodId'], $refunds[0]->payment_method_id);
        $this->assertSame($cardMethodId, $refunds[1]->payment_method_id);
        $this->assertSame(20.0, (float) $refunds[0]->amount);
        $this->assertSame(20.0, (float) $refunds[1]->amount);
    }

    public function test_failed_termination_step_can_be_resumed_without_recreating_the_service_receipt(): void
    {
        $this->createHdmDevice();
        $sale = $this->service->store($this->payload(true, 40));
        $this->markPrintedPrepaymentSuccessful($sale->payments->first(), 'cash-crn', 301);
        $service = app(HdmPrepaymentTerminationService::class);
        $result = $service->start($sale, ['refund_amount' => 25]);

        $this->markPreparedStepSuccessful($result['print_steps'][0], 'service-crn', 302);
        $refundOperationId = $result['print_steps'][1]['data']['operation_id'];
        app(HdmOperationService::class)->updateStatus([
            'operation_id' => $refundOperationId,
            'status' => 'failed',
            'response' => ['error' => 'PRINTER_ERROR'],
        ]);

        $refund = MembershipPlanPayment::query()->where('type', 'refund')->firstOrFail();
        $this->assertSame('pending', $refund->fresh()->status);

        $resumed = $service->resume($sale->fresh());
        $this->assertCount(1, $resumed['print_steps']);
        $this->assertSame('refund', $resumed['print_steps'][0]['kind']);
        $this->assertSame($refundOperationId, $resumed['print_steps'][0]['data']['operation_id']);
        $this->assertSame(1, HdmOperation::query()
            ->where('transaction_type', 'sale')
            ->where('operationable_id', $refund->id)
            ->count());
    }

    #[TestWith([1])]
    #[TestWith([4])]
    public function test_final_receipt_retry_preserves_the_saved_department_after_device_settings_change(int $department): void
    {
        $device = $this->createHdmDevice($department);
        $sale = $this->service->store([
            ...$this->payload(), 'is_full_payment' => true, 'is_partial_payment' => false, 'amount' => 80,
        ]);
        $payment = $sale->payments->first();
        $prepared = app(HdmPrintService::class)->preparePrintData($payment);
        $this->assertTrue($prepared['success'], $prepared['message'] ?? '');
        $this->assertSame($department, $prepared['data']['receipt']['items'][0]['dep']);
        $operationId = $prepared['data']['operation_id'];
        app(HdmOperationService::class)->updateStatus([
            'operation_id' => $operationId, 'status' => 'failed', 'response' => ['error' => 'DEVICE_OFFLINE'],
        ]);
        $device->update(['dep' => 9]);

        $retried = app(HdmPrintService::class)->prepareRetryData($payment->fresh());

        $this->assertTrue($retried['success'], $retried['message'] ?? '');
        $this->assertSame($operationId, $retried['data']['operation_id']);
        $this->assertEquals($prepared['data']['receipt'], $retried['data']['receipt']);
        $this->assertSame($department, $retried['data']['receipt']['items'][0]['dep']);
        $this->assertSame($department, data_get(HdmOperation::findOrFail($operationId)->request, 'items.0.dep'));
        $this->assertSame(1, $payment->hdmOperations()->count());
    }

    public function test_termination_uses_the_original_device_department_and_resume_preserves_its_request(): void
    {
        $device = $this->createHdmDevice(3);
        $sale = $this->service->store($this->payload());
        $this->markPrintedPrepaymentSuccessful($sale->payments->first(), 'ORIGINAL', 401);
        $device->update(['name' => 'Original reception', 'dep' => 7]);
        $this->createHdmDevice(9);

        $service = app(HdmPrepaymentTerminationService::class);
        $result = $service->start($sale->fresh(), ['refund_amount' => 25]);
        $this->assertTrue($result['success']);
        $step = $result['print_steps'][0];
        $this->assertSame($device->id, $step['data']['device']['id']);
        $this->assertSame(7, $step['data']['receipt']['items'][0]['dep']);
        $this->assertSame('ORIGINAL', $result['print_steps'][1]['data']['receipt']['crn']);
        $this->assertArrayNotHasKey('dep', $result['print_steps'][1]['data']['receipt']);
        app(HdmOperationService::class)->updateStatus([
            'operation_id' => $step['data']['operation_id'], 'status' => 'failed', 'response' => ['error' => 'DEVICE_OFFLINE'],
        ]);
        $device->update(['dep' => 11]);

        $resumed = $service->resume($sale->fresh());

        $this->assertSame($step['data']['operation_id'], $resumed['print_steps'][0]['data']['operation_id']);
        $this->assertEquals($step['data']['receipt'], $resumed['print_steps'][0]['data']['receipt']);
        $this->assertSame(7, $resumed['print_steps'][0]['data']['receipt']['items'][0]['dep']);
        $this->assertSame(4, HdmOperation::query()->count()); // Prepayment, service, return and workflow.
    }

    public function test_sales_list_keeps_receipt_statuses_separate_from_payment_status_and_omits_gateway_payloads(): void
    {
        $this->withoutVite();
        $device = $this->createHdmDevice();
        $sale = $this->service->store($this->payload());
        $payment = $sale->payments->first();
        $operationIds = [];

        foreach (['failed', 'success', 'external', 'pending'] as $status) {
            $operation = HdmOperation::create([
                'hdm_config_id' => $device->id,
                'operationable_type' => $payment->getMorphClass(),
                'operationable_id' => $payment->id,
                'transaction_type' => $status === 'pending' ? 'refund' : 'sale',
                'status' => $status,
                'request' => ['private' => 'request'],
                'response' => ['private' => 'response'],
                'error_message' => 'private gateway details',
            ]);
            $operationIds[$status] = $operation->id;
        }

        HdmOperation::create([
            'hdm_config_id' => $device->id,
            'operationable_type' => $payment->getMorphClass(),
            'operationable_id' => $payment->id,
            'transaction_type' => 'prepayment_termination',
            'status' => 'pending',
        ]);

        $this->get(route('membership_sale.list', ['locale' => 'hy']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('MembershipSales/List')
                ->where('membershipSales.data.0.id', $sale->id)
                ->where('membershipSales.data.0.payment_status', 'partial')
                ->where('membershipSales.data.0.payments.0.status', 'paid')
                ->where('membershipSales.data.0.payments.0.card_payment_manually_confirmed', false)
                ->has('membershipSales.data.0.payments.0.hdm_operations', 4)
                ->where('membershipSales.data.0.payments.0.hdm_operations', function ($operations) use ($operationIds) {
                    $operations = collect($operations)->keyBy('status');

                    foreach ($operationIds as $status => $id) {
                        $this->assertSame($id, $operations[$status]['id']);
                        $this->assertArrayNotHasKey('request', $operations[$status]);
                        $this->assertArrayNotHasKey('response', $operations[$status]);
                        $this->assertArrayNotHasKey('error_message', $operations[$status]);
                    }
                    $this->assertSame('refund', $operations['pending']['transaction_type']);

                    return true;
                }));
    }

    private function shiftCashier(HdmConfig $device, string $login = '2'): array
    {
        $user = User::create([
            'name' => 'Shift', 'surname' => $login, 'email' => "shift-{$login}@example.test",
            'password' => 'test', 'gym_id' => $this->ids['gymId'],
        ]);
        $user->assignRole(Role::findByName('sales_manager', 'web'));
        $cashier = HdmCashier::create([
            'gym_id' => $this->ids['gymId'], 'user_id' => $user->id, 'hdm_config_id' => $device->id,
            'name' => "Shift {$login}", 'login' => $login, 'pin' => "{$login}000",
            'session_key' => "test-session-{$login}", 'status' => true,
        ]);

        return [$user, $cashier];
    }

    public function test_next_shift_cashier_takes_additional_payment_without_changing_original_payment_author(): void
    {
        $device = $this->createHdmDevice();
        $sale = $this->service->store($this->payload());
        $this->markPrintedPrepaymentSuccessful($sale->payments->first(), 'ORIGINAL', 1);
        $original = $sale->payments->first()->hdmOperations()->sole();
        [$user, $cashier] = $this->shiftCashier($device);
        $this->actingAs($user);

        $payment = $this->service->storePayment($sale->id, [
            'is_partial_payment' => true, 'amount' => 20, 'payment_method_id' => $this->ids['paymentMethodId'],
        ]);
        $print = app(HdmPrintService::class)->preparePrintData($payment);

        $this->assertTrue($print['success'], $print['message'] ?? '');
        $this->assertSame($cashier->id, $print['data']['cashier']['id']);
        $this->assertSame($cashier->login, $print['data']['cashier']['login']);
        $this->assertSame($cashier->pin, $print['data']['cashier']['pin']);
        $this->assertSame($cashier->session_key, $print['data']['cashier']['session_key']);
        $this->assertSame($user->id, HdmOperation::findOrFail($print['data']['operation_id'])->user_id);
        $this->assertSame($this->ids['userId'], $original->fresh()->user_id);
        $this->assertSame($this->ids['userId'], $sale->fresh()->user_id);
    }

    public function test_next_shift_cashier_refunds_original_receipt_using_original_device(): void
    {
        $device = $this->createHdmDevice(3);
        $sale = $this->service->store([...$this->payload(), 'is_full_payment' => true, 'is_partial_payment' => false]);
        $payment = $sale->payments->first();
        $print = app(HdmPrintService::class)->preparePrintData($payment);
        $this->markPreparedStepSuccessful($print, 'ORIGINAL', 10);
        $original = HdmOperation::findOrFail($print['data']['operation_id']);
        $savedRequest = $original->request;
        $device->update(['name' => 'Original device']);
        $this->createHdmDevice(9);
        [$user, $cashier] = $this->shiftCashier($device);
        $this->actingAs($user);

        $refund = $this->service->storeRefund($sale->id, ['parent_payment_id' => $payment->id, 'is_full_refund' => true]);
        $result = app(HdmReturnService::class)->prepareReturnData($refund);
        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame($device->id, $result['data']['device']['id']);
        $this->assertSame($cashier->id, $result['data']['cashier']['id']);
        $this->assertSame(['crn' => 'ORIGINAL', 'returnTicketId' => 10], $result['data']['receipt']);
        $operation = HdmOperation::findOrFail($result['data']['operation_id']);
        $this->assertSame($user->id, $operation->user_id);
        $this->assertSame($original->id, $operation->parent_operation_id);
        $this->markPreparedStepSuccessful($result, 'ORIGINAL', 11);
        $this->assertDatabaseHas('financial_transactions', [
            'source_type' => 'membership_plan_payment', 'source_id' => $refund->id, 'created_by' => $user->id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'hdm.operation_succeeded', 'loggable_id' => $operation->id, 'user_id' => $user->id,
        ]);
        $this->assertSame($this->ids['userId'], $original->fresh()->user_id);
        $this->assertSame($savedRequest, $original->fresh()->request);
    }

    public function test_receipt_retry_switches_cashier_but_preserves_saved_request_and_device(): void
    {
        $device = $this->createHdmDevice(3);
        $sale = $this->service->store($this->payload());
        $payment = $sale->payments->first();
        $print = app(HdmPrintService::class)->preparePrintData($payment);
        $operation = HdmOperation::findOrFail($print['data']['operation_id']);
        $operation->update(['status' => 'failed']);
        $device->update(['name' => 'Original device', 'dep' => 8]);
        $this->createHdmDevice(9);
        [$user, $cashier] = $this->shiftCashier($device);
        $this->actingAs($user);

        $retry = app(HdmPrintService::class)->prepareRetryData($payment->fresh());
        $this->assertTrue($retry['success'], $retry['message'] ?? '');
        $this->assertSame($operation->id, $retry['data']['operation_id']);
        $this->assertSame($device->id, $retry['data']['device']['id']);
        $this->assertSame($cashier->id, $retry['data']['cashier']['id']);
        $this->assertEquals($print['data']['receipt'], $retry['data']['receipt']);
        $this->assertSame($user->id, $operation->fresh()->user_id);
        $this->assertSame($cashier->id, $operation->fresh()->hdm_cashier_id);
        $this->assertSame(1, $payment->hdmOperations()->count());
    }

    public function test_callback_saves_current_cashier_key_without_rewriting_original_actor(): void
    {
        [, $payment, $operation] = $this->pendingCardOperation();
        $device = $operation->config;
        $originalCashier = HdmCashier::findOrFail($operation->hdm_cashier_id);
        $originalCashier->update(['session_key' => 'original-session']);
        [$user, $cashier] = $this->shiftCashier($device);
        $this->actingAs($user);
        $this->postJson(route('hdm.update_operation_status', ['locale' => 'hy']), [
            'operation_id' => $operation->id, 'status' => 'success',
            'crn' => 'FOUND', 'rseq' => '10', 'cashier_id' => $cashier->id, 'new_session_key' => 'refreshed-current-session',
            'response' => ['crn' => 'FOUND', 'rseq' => 10, 'total' => 40,
                'pos_response' => ['approved' => 'true', 'amount' => '40']],
        ])->assertOk();
        $this->assertSame('refreshed-current-session', $cashier->fresh()->session_key);
        $this->assertSame('original-session', $originalCashier->fresh()->session_key);
        $this->assertSame($originalCashier->id, $operation->fresh()->hdm_cashier_id);
        $this->assertSame($this->ids['userId'], $operation->fresh()->user_id);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'hdm.operation_succeeded', 'loggable_id' => $operation->id, 'user_id' => $user->id,
        ]);
    }

    public function test_termination_started_by_second_shift_resumes_under_third_shift_on_original_devices(): void
    {
        $device = $this->createHdmDevice(3);
        $sale = $this->service->store($this->payload());
        $this->markPrintedPrepaymentSuccessful($sale->payments->first(), 'ORIGINAL', 10);
        $original = $sale->payments->first()->hdmOperations()->sole();
        [$secondUser, $secondCashier] = $this->shiftCashier($device, '2');
        [$thirdUser, $thirdCashier] = $this->shiftCashier($device, '3');
        $this->actingAs($secondUser);
        $service = app(HdmPrepaymentTerminationService::class);
        $started = $service->start($sale->fresh(), ['refund_amount' => 25]);
        $saved = [];
        foreach ($started['print_steps'] as $step) {
            $saved[$step['data']['operation_id']] = $step['data']['receipt'];
            $this->assertSame($secondCashier->id, $step['data']['cashier']['id']);
            $this->assertSame($secondUser->id, HdmOperation::findOrFail($step['data']['operation_id'])->user_id);
        }
        $device->update(['dep' => 9]);
        $this->actingAs($thirdUser);
        $resumed = $service->resume($sale->fresh());
        foreach ($resumed['print_steps'] as $index => $step) {
            $this->assertSame($device->id, $step['data']['device']['id']);
            $this->assertSame($thirdCashier->id, $step['data']['cashier']['id']);
            $this->assertEquals($saved[$step['data']['operation_id']], $step['data']['receipt']);
            $this->assertSame($thirdUser->id, HdmOperation::findOrFail($step['data']['operation_id'])->user_id);
            $this->markPreparedStepSuccessful($step, 'ORIGINAL', 11 + $index);
        }
        $this->assertSame($this->ids['userId'], $original->fresh()->user_id);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'membership_sale.termination_completed', 'loggable_id' => $sale->id, 'user_id' => $thirdUser->id,
        ]);
    }

    #[TestWith(['missing'])]
    #[TestWith(['inactive'])]
    #[TestWith(['other_device'])]
    public function test_current_cashier_without_active_assignment_cannot_use_another_cashiers_credentials(string $case): void
    {
        $device = $this->createHdmDevice();
        $sale = $this->service->store($this->payload());
        [$user, $cashier] = $this->shiftCashier($device);
        match ($case) {
            'missing' => $cashier->delete(),
            'inactive' => $cashier->update(['status' => false]),
            'other_device' => $cashier->update(['hdm_config_id' => $this->createHdmDevice(9)->id]),
        };
        $this->actingAs($user);
        $this->assertNull(app(HdmAuthService::class)->getCashier($device->id, $user->id));
        $this->assertNull(app(HdmAuthService::class)->getCashier($device->id));
        $result = app(HdmPrintService::class)->preparePrintData($sale->payments->first());
        $this->assertFalse($result['success']);
        $this->assertSame(__('backend.membership_sales.current_hdm_cashier_missing'), $result['message']);
        $this->assertDatabaseCount('hdm_operations', 0);
    }

    private function cardPayload(array $overrides = []): array
    {
        $method = PaymentMethod::create(['slug' => 'card']);

        return array_replace($this->payload(), ['payment_method_id' => $method->id], $overrides);
    }

    private function pendingCardOperation(): array
    {
        $this->createHdmDevice();
        $sale = $this->service->store($this->cardPayload());
        $payment = $sale->payments->first();
        $print = app(HdmPrintService::class)->preparePrintData($payment);
        $this->assertTrue($print['success'], $print['message'] ?? '');

        return [$sale, $payment, HdmOperation::findOrFail($print['data']['operation_id'])];
    }

    public function test_integrated_card_payment_waits_without_income_or_debt_reduction(): void
    {
        $this->createHdmDevice();
        $this->withoutVite();
        $response = $this->postJson(route('membership_sale.store', [
            'locale' => 'hy', 'person' => $this->ids['personId'],
        ]), $this->cardPayload([
            'is_full_payment' => true, 'is_partial_payment' => false,
            'reminder_scheduled_at' => null, 'reminder_recipient_ids' => null,
        ]));
        $response->assertCreated()->assertJsonPath('need_print', true)
            ->assertJsonPath('membership_sale.payment_status', 'unpaid')
            ->assertJsonPath('print_data.receipt.useExtPOS', false);
        $payment = MembershipPlanPayment::where('is_hdm', true)->sole();
        $this->assertSame('pending', $payment->status);
        $this->assertSame(80.0, $this->service->paymentPageData($payment->membership_sale_id)['debtAmount']);
        $this->assertDatabaseMissing('financial_transactions', ['source_type' => 'membership_plan_payment', 'source_id' => $payment->id]);
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function test_cards_already_processed_outside_integrated_pos_remain_paid(bool $hdm, bool $externalMode): void
    {
        if ($hdm && $externalMode) {
            config()->set('hdm.processing_mode', 'external');
        }
        $sale = $this->service->store($this->cardPayload([
            'is_hdm' => $hdm, 'hdm_processed_externally' => $hdm && ! $externalMode,
        ]));
        $payment = $sale->payments->first();
        $this->assertSame('paid', $payment->status);
        $this->assertDatabaseHas('financial_transactions', ['source_type' => 'membership_plan_payment', 'source_id' => $payment->id]);
    }

    #[TestWith(['success'])]
    #[TestWith(['failed'])]
    public function test_pos_approval_confirms_money_independently_of_fiscal_status_and_only_once(string $fiscalStatus): void
    {
        [$sale, $payment, $operation] = $this->pendingCardOperation();
        $data = [
            'operation_id' => $operation->id, 'status' => $fiscalStatus,
            'response' => ['pos_response' => ['approved' => 'true', 'amount' => '40.00', 'currencyCode' => '051']],
        ];
        $result = app(HdmOperationService::class)->updateStatus($data);
        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame($fiscalStatus, $operation->fresh()->status);
        $this->assertSame('partial', $sale->fresh()->payment_status);
        $this->assertSame(40.0, $this->service->paymentPageData($sale->id)['debtAmount']);
        app(HdmOperationService::class)->updateStatus($data);
        app(HdmOperationService::class)->updateStatus([
            'operation_id' => $operation->id, 'status' => 'failed', 'response' => ['error' => 'LATE_ERROR'],
        ]);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(1, DB::table('financial_transactions')->where('source_type', 'membership_plan_payment')->where('source_id', $payment->id)->count());
    }

    #[TestWith([['error' => 'DECRYPT_FAILED']])]
    #[TestWith([['error' => 'GATEWAY_CONNECTION_FAILED']])]
    #[TestWith([['pos_response' => ['approved' => 'true', 'amount' => '400.00']]])]
    #[TestWith([['pos_response' => ['approved' => 'unknown', 'amount' => '40.00']]])]
    #[TestWith([['pos_response' => ['approved' => 'false']]])]
    public function test_ambiguous_card_results_do_not_change_payment_or_create_income(array $response): void
    {
        [$sale, $payment, $operation] = $this->pendingCardOperation();
        $result = app(HdmOperationService::class)->updateStatus([
            'operation_id' => $operation->id, 'status' => 'failed', 'response' => $response,
        ]);
        $this->assertTrue($result['success']);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('unpaid', $sale->fresh()->payment_status);
        $this->assertDatabaseMissing('financial_transactions', ['source_type' => 'membership_plan_payment', 'source_id' => $payment->id]);
        $retry = app(HdmPrintService::class)->prepareRetryData($payment->fresh());
        $this->assertFalse($retry['success']);
        $this->assertSame(1, $payment->hdmOperations()->count());
    }

    public function test_explicit_bank_decline_cancels_only_the_pending_payment(): void
    {
        [$sale, $payment, $operation] = $this->pendingCardOperation();
        $result = app(HdmOperationService::class)->updateStatus([
            'operation_id' => $operation->id, 'status' => 'failed',
            'response' => ['pos_response' => ['approved' => 'false', 'amount' => '40.00']],
        ]);
        $this->assertTrue($result['success']);
        $this->assertSame('cancelled', $payment->fresh()->status);
        $this->assertSame('unpaid', $sale->fresh()->payment_status);
        $this->assertDatabaseMissing('financial_transactions', ['source_type' => 'membership_plan_payment', 'source_id' => $payment->id]);
    }

    public function test_card_callback_endpoint_accepts_unknown_result_then_bank_confirmation(): void
    {
        [$sale, $payment, $operation] = $this->pendingCardOperation();
        $url = route('hdm.update_operation_status', ['locale' => 'hy']);
        $this->postJson($url, [
            'operation_id' => $operation->id, 'status' => 'pending',
            'response' => ['error' => 'GATEWAY_CONNECTION_FAILED'],
        ])->assertOk()->assertJsonPath('payment_status', 'pending');
        $this->postJson($url, [
            'operation_id' => $operation->id, 'status' => 'success', 'crn' => 'FOUND', 'rseq' => '10',
            'response' => ['crn' => 'FOUND', 'rseq' => 10, 'total' => 40,
                'pos_response' => ['approved' => 'true', 'amount' => '40.00']],
        ])->assertOk()->assertJsonPath('payment_status', 'paid');
        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_card_callback_cannot_confirm_a_payment_from_another_gym(): void
    {
        [, $payment, $operation] = $this->pendingCardOperation();
        $otherGym = Gym::create(['name' => 'Other gym']);
        $actor = User::create([
            'name' => 'Other', 'surname' => 'Cashier', 'email' => 'other-cashier@example.test',
            'password' => 'test', 'gym_id' => $otherGym->id,
        ]);
        $this->actingAs($actor)->postJson(route('hdm.update_operation_status', ['locale' => 'hy']), [
            'operation_id' => $operation->id, 'status' => 'success',
            'response' => ['pos_response' => ['approved' => true, 'amount' => '40']],
        ])->assertForbidden();
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_full_card_confirmation_pays_the_entire_membership_balance(): void
    {
        $this->createHdmDevice();
        $sale = $this->service->store($this->cardPayload(['is_full_payment' => true, 'is_partial_payment' => false]));
        $payment = $sale->payments->first();
        $print = app(HdmPrintService::class)->preparePrintData($payment);
        $this->assertTrue($print['success']);
        $result = app(HdmOperationService::class)->updateStatus([
            'operation_id' => $print['data']['operation_id'], 'status' => 'success',
            'response' => ['pos_response' => ['approved' => true, 'amount' => '80.0']],
        ]);
        $this->assertTrue($result['success']);
        $this->assertSame('paid', $sale->fresh()->payment_status);
        $this->assertSame(0.0, $this->service->paymentPageData($sale->id)['debtAmount']);
        $this->assertDatabaseHas('financial_transactions', ['source_type' => 'membership_plan_payment', 'source_id' => $payment->id, 'amount' => 80]);
    }

    public function test_pending_card_blocks_another_payment_and_duplicate_print_preparation(): void
    {
        [$sale, $payment] = $this->pendingCardOperation();
        $duplicate = app(HdmPrintService::class)->preparePrintData($payment);
        $this->assertFalse($duplicate['success']);
        $this->assertSame(1, $payment->hdmOperations()->count());
        $this->expectException(ValidationException::class);
        $this->service->storePayment($sale->id, [
            'is_full_payment' => true, 'payment_method_id' => $this->ids['paymentMethodId'],
        ]);
    }

    public function test_receipt_lookup_and_its_callback_are_deferred_without_gateway_calls(): void
    {
        [$sale, $payment, $operation] = $this->pendingCardOperation();
        $this->postJson(route('membership_sale.payments.hdm.check', [
            'locale' => 'hy', 'id' => $sale->id, 'payment' => $payment->id,
        ]), ['crn' => 'FOUND', 'rseq' => '10'])->assertUnprocessable();
        $this->postJson(route('hdm.update_operation_status', ['locale' => 'hy']), [
            'operation_id' => $operation->id, 'status' => 'success',
            'receipt_check' => true, 'check_crn' => 'FOUND', 'check_rseq' => '10',
            'crn' => 'FOUND', 'rseq' => '10',
            'response' => ['crn' => 'FOUND', 'rseq' => 10, 'total' => 40,
                'pos_response' => ['approved' => true, 'amount' => '40']],
        ])->assertUnprocessable();
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $operation->fresh()->status);
    }

    private function resolveCardUrl($sale, $payment): string
    {
        return route('membership_sale.payments.card.resolve', [
            'locale' => 'hy', 'id' => $sale->id, 'payment' => $payment->id,
        ]);
    }

    private function cardResolutionData(string $outcome = 'charged'): array
    {
        return [
            'outcome' => $outcome, 'evidence_source' => 'acquirer', 'confirmed' => true,
            'reason' => 'Verified transaction at 12:30, amount 40 AMD, RRN TEST-REFERENCE.',
        ];
    }

    public function test_cashier_can_confirm_a_charge_with_evidence_without_changing_the_fiscal_receipt(): void
    {
        [$sale, $payment, $operation] = $this->pendingCardOperation();
        [$cashierUser, $cashier] = $this->shiftCashier($operation->config);
        $operation->update(['status' => 'failed', 'response' => ['error' => 'DECRYPT_FAILED', 'raw_hex' => '000702021000a400000000']]);
        $original = $operation->fresh()->getAttributes();
        $originalNotes = $payment->notes;
        $this->actingAs($cashierUser);
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData())
            ->assertOk()->assertJsonPath('payment_status', 'paid');
        $this->assertSame('partial', $sale->fresh()->payment_status);
        $this->assertSame(40.0, $this->service->paymentPageData($sale->id)['debtAmount']);
        $this->assertSame($original, $operation->fresh()->getAttributes());
        $this->assertSame($originalNotes, $payment->fresh()->notes);
        $event = $payment->hdmOperations()->where('transaction_type', 'card_resolution')->sole();
        $this->assertSame($cashierUser->id, $event->user_id);
        $this->assertNull($event->hdm_cashier_id);
        $this->assertNull($event->crn);
        $this->assertNull($event->rseq);
        $this->assertSame($operation->id, $event->parent_operation_id);
        $this->assertSame('charged', $event->response['outcome']);
        $this->assertSame($cashierUser->uuid, $event->response['actor_uuid']);
        $this->assertNotEmpty($event->response['resolved_at']);
        $this->assertSame($this->cardResolutionData()['reason'], $event->response['reason']);
        $this->assertDatabaseHas('financial_transactions', [
            'source_type' => 'membership_plan_payment', 'source_id' => $payment->id,
            'amount' => $payment->amount, 'created_by' => $cashierUser->id,
        ]);
        $log = ActivityLog::where('action', 'membership_sale.card_payment_manually_resolved')->sole();
        $this->assertSame($cashierUser->id, $log->user_id);
        $this->assertSame('acquirer', $log->meta['evidence_source']);
        $this->assertFalse(app(HdmPrintService::class)->prepareRetryData($payment->fresh())['success']);
        $page = $this->service->paymentPageData($sale->id)['membershipSale']->payments->find($payment->id);
        $this->assertFalse($page->awaiting_card_confirmation);
        $this->assertFalse($page->has_successful_hdm_operation);
        $this->assertTrue($page->card_payment_retry_blocked);
        $this->assertSame('charged', $page->card_resolution['outcome']);
        $listed = $this->service->getAllPaginated()->items()[0]->payments->find($payment->id);
        $this->assertTrue($listed->card_payment_manually_confirmed);
        $this->assertCount(1, $listed->hdmOperations);
        $this->assertSame('failed', $listed->hdmOperations->first()->status);
        $this->assertArrayNotHasKey('response', $listed->hdmOperations->first()->toArray());
    }

    public function test_confirmed_no_charge_cancels_attempt_and_allows_a_new_payment_without_income(): void
    {
        [$sale, $payment, $operation] = $this->pendingCardOperation();
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData('not_charged'))
            ->assertOk()->assertJsonPath('payment_status', 'cancelled');
        $this->assertSame('unpaid', $sale->fresh()->payment_status);
        $this->assertSame(80.0, $this->service->paymentPageData($sale->id)['debtAmount']);
        $this->assertDatabaseMissing('financial_transactions', ['source_type' => 'membership_plan_payment', 'source_id' => $payment->id]);
        $this->assertSame('pending', $operation->fresh()->status);
        $page = $this->service->paymentPageData($sale->id)['membershipSale']->payments->find($payment->id);
        $this->assertFalse($page->can_resolve_card_payment);
        $this->assertFalse($page->card_payment_retry_blocked);
        $this->assertSame(0, $page->refundable_amount);
        $this->assertFalse(app(HdmPrintService::class)->prepareRetryData($payment->fresh())['success']);
        $next = $this->service->storePayment($sale->id, [
            'is_full_payment' => true, 'payment_method_id' => $payment->payment_method_id,
        ]);
        $this->assertSame('pending', $next->status);
        $print = app(HdmPrintService::class)->preparePrintData($next);
        $this->assertTrue($print['success'], $print['message'] ?? '');
        $this->assertNotSame($operation->id, $print['data']['operation_id']);
    }

    #[TestWith(['charged'])]
    #[TestWith(['not_charged'])]
    public function test_manual_decision_cannot_be_repeated_or_overwritten_by_late_callbacks(string $outcome): void
    {
        [$sale, $payment, $operation] = $this->pendingCardOperation();
        $url = $this->resolveCardUrl($sale, $payment);
        $this->postJson($url, $this->cardResolutionData($outcome))->assertOk();
        $event = $payment->hdmOperations()->where('transaction_type', 'card_resolution')->sole();
        $saved = $event->response;
        $this->postJson($url, $this->cardResolutionData($outcome))->assertUnprocessable();
        $this->postJson($url, $this->cardResolutionData($outcome === 'charged' ? 'not_charged' : 'charged'))->assertUnprocessable();
        $this->postJson(route('hdm.update_operation_status', ['locale' => 'hy']), [
            'operation_id' => $operation->id, 'status' => 'failed',
            'response' => ['pos_response' => ['approved' => $outcome !== 'charged', 'amount' => '40']],
        ])->assertOk();
        $this->assertSame($outcome === 'charged' ? 'paid' : 'cancelled', $payment->fresh()->status);
        $this->assertSame($saved, $event->fresh()->response);
        $this->assertSame(1, $payment->hdmOperations()->where('transaction_type', 'card_resolution')->count());
        $this->assertSame($outcome === 'charged' ? 1 : 0, DB::table('financial_transactions')
            ->where('source_type', 'membership_plan_payment')->where('source_id', $payment->id)->count());
        $this->postJson(route('hdm.update_operation_status', ['locale' => 'hy']), [
            'operation_id' => $event->id, 'status' => 'success', 'response' => ['outcome' => 'forged'],
        ])->assertUnprocessable();
        $this->assertSame($saved, $event->fresh()->response);
    }

    #[TestWith(['reason', ['invalid']])]
    #[TestWith(['confirmed', false])]
    #[TestWith(['evidence_source', 'unverified'])]
    #[TestWith(['outcome', 'unknown'])]
    public function test_manual_resolution_validates_optional_fields_and_requires_explicit_confirmation(string $field, mixed $value): void
    {
        [$sale, $payment] = $this->pendingCardOperation();
        $data = array_replace($this->cardResolutionData(), [$field => $value]);
        $this->postJson($this->resolveCardUrl($sale, $payment), $data)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(1, $payment->hdmOperations()->count());
    }

    #[TestWith(['charged', 'paid'])]
    #[TestWith(['not_charged', 'cancelled'])]
    public function test_manual_resolution_accepts_no_comment_or_evidence_source(string $outcome, string $status): void
    {
        [$sale, $payment] = $this->pendingCardOperation();
        $this->postJson($this->resolveCardUrl($sale, $payment), [
            'outcome' => $outcome, 'confirmed' => true,
        ])->assertOk()->assertJsonPath('payment_status', $status);
        $event = $payment->hdmOperations()->where('transaction_type', 'card_resolution')->sole();
        $this->assertNull($event->response['reason']);
        $this->assertNull($event->response['evidence_source']);
        $this->assertSame($outcome, $event->response['outcome']);
        $listed = $this->service->getAllPaginated()->items()[0]->payments->find($payment->id);
        $this->assertSame($outcome === 'charged', $listed->card_payment_manually_confirmed);
    }

    public function test_manual_resolution_cannot_access_other_gyms_or_other_sales_payments(): void
    {
        [$sale, $payment, $operation] = $this->pendingCardOperation();
        [$user] = $this->shiftCashier($operation->config);
        $otherSale = $sale->replicate();
        $otherSale->uuid = (string) Str::uuid();
        $otherSale->save();
        $otherPayment = $payment->replicate();
        $otherPayment->uuid = (string) Str::uuid();
        $otherPayment->membership_sale_id = $otherSale->id;
        $otherPayment->save();
        $this->actingAs($user);
        $this->postJson($this->resolveCardUrl($sale, $otherPayment), $this->cardResolutionData())->assertNotFound();
        DB::table('users')->where('id', $user->id)->update(['gym_id' => Gym::create(['name' => 'Other gym'])->id]);
        $this->actingAs($user->fresh());
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData())->assertForbidden();
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_user_without_a_sales_role_cannot_manually_resolve_card_payments(): void
    {
        [$sale, $payment, $operation] = $this->pendingCardOperation();
        [$user] = $this->shiftCashier($operation->config);
        $user->syncRoles([]);
        $this->actingAs($user)->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData())->assertForbidden();
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_successful_fiscal_receipt_cannot_be_manually_declared_uncharged(): void
    {
        [$sale, $payment, $operation] = $this->pendingCardOperation();
        $operation->update(['status' => 'success', 'crn' => 'EXISTS', 'rseq' => '10']);
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData('not_charged'))->assertUnprocessable();
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_cash_payments_cannot_be_changed_by_manual_card_resolution(): void
    {
        [$sale, $payment, $operation] = $this->pendingCardOperation();
        $payment->update(['status' => 'pending', 'payment_method_id' => $this->ids['paymentMethodId']]);
        $operation->update(['request' => ['paidAmount' => 40, 'paidAmountCard' => 0]]);
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData())->assertUnprocessable();
        $this->assertSame('pending', $payment->fresh()->status);
    }

    private function legacyCardOperation(bool $withIncome = true): array
    {
        [$sale, $payment, $operation] = $this->pendingCardOperation();
        $payment->update(['status' => 'paid']);
        $sale->refresh()->update(['payment_status' => 'partial']);
        $operation->update(['status' => 'failed', 'response' => ['error' => 'DECRYPT_FAILED']]);
        if ($withIncome) {
            app(\App\Services\Finance\FinancialLedgerService::class)->recordMembershipPayment($payment, $sale->user_id);
        }

        return [$sale->fresh(), $payment->fresh(), $operation->fresh()];
    }

    public function test_legacy_paid_card_can_be_confirmed_without_recording_income_twice(): void
    {
        [$sale, $payment, $operation] = $this->legacyCardOperation();
        $income = DB::table('financial_transactions')->where('source_id', $payment->id)->sole();
        $original = $operation->getAttributes();
        $page = $this->service->paymentPageData($sale->id)['membershipSale']->payments->find($payment->id);
        $this->assertTrue($page->can_resolve_card_payment);
        $this->assertSame(['charged', 'not_charged', 'refunded_externally'], $page->card_resolution_outcomes);
        $this->postJson($this->resolveCardUrl($sale, $payment), ['outcome' => 'charged', 'confirmed' => true])->assertOk();
        $this->assertSame((array) $income, (array) DB::table('financial_transactions')->where('id', $income->id)->sole());
        $this->assertDatabaseCount('financial_transactions', 1);
        $this->assertSame($original, $operation->fresh()->getAttributes());
        $this->assertSame(['refunded_externally'], \App\Services\Hdm\HdmCardPaymentService::resolutionOutcomes($payment->fresh()));
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData('not_charged'))->assertUnprocessable();
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData())->assertUnprocessable();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_legacy_no_charge_cancels_payment_and_corrects_existing_income_once(bool $legacyKey): void
    {
        [$sale, $payment, $operation] = $this->legacyCardOperation();
        if ($legacyKey) {
            DB::table('financial_transactions')->update(['idempotency_key' => "membership-plan-payment:{$payment->id}"]);
        }
        $oldVersion = $sale->fresh()->version;
        [$actor] = $this->shiftCashier($operation->config);
        $this->actingAs($actor);
        $this->postJson($this->resolveCardUrl($sale, $payment), ['outcome' => 'not_charged', 'confirmed' => true])
            ->assertOk()->assertJsonPath('payment_status', 'cancelled');
        $this->assertSame('unpaid', $sale->fresh()->payment_status);
        $this->assertGreaterThan($oldVersion, $sale->fresh()->version);
        $this->assertSame(80.0, $this->service->paymentPageData($sale->id)['debtAmount']);
        $income = DB::table('financial_transactions')->where('source_type', 'membership_plan_payment')->sole();
        $correction = DB::table('financial_transactions')->where('source_type', 'membership_payment_correction')->sole();
        $this->assertSame('reversed', $income->status);
        $this->assertSame('expense', $correction->direction);
        $this->assertEquals(40, $correction->amount);
        $this->assertEquals($income->id, $correction->reversal_of_id);
        $this->assertEquals($actor->id, $correction->created_by);
        $this->assertSame("membership-plan-payment-correction:{$payment->uuid}", $correction->idempotency_key);
        $this->assertSame(0, $sale->payments()->where('type', 'refund')->count());
        $this->assertSame('failed', $operation->fresh()->status);
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData('not_charged'))->assertUnprocessable();
        $event = $payment->hdmOperations()->where('transaction_type', 'card_resolution')->sole();
        app(\App\Services\Finance\FinancialLedgerService::class)->reverseUnchargedMembershipPayment($payment->fresh(), $event);
        $this->assertDatabaseCount('financial_transactions', 2);
        $this->postJson(route('hdm.update_operation_status', ['locale' => 'hy']), [
            'operation_id' => $operation->id, 'status' => 'success', 'crn' => 'LATE', 'rseq' => '50',
            'response' => ['pos_response' => ['approved' => true, 'amount' => '40']],
        ])->assertOk();
        $this->assertSame('cancelled', $payment->fresh()->status);
        $this->assertDatabaseCount('financial_transactions', 2);
        $listed = $this->service->getAllPaginated()->items()[0]->payments->find($payment->id);
        $this->assertTrue($listed->card_payment_manually_cancelled);
        $this->assertFalse($listed->card_payment_manually_confirmed);
        $this->service->cancelMembership($sale->id);
        $this->assertSame('cancelled', $sale->personMemberships()->firstOrFail()->status);
    }

    public function test_legacy_no_charge_without_an_existing_income_does_not_create_an_expense(): void
    {
        [$sale, $payment] = $this->legacyCardOperation(false);
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData('not_charged'))->assertOk();
        $this->assertDatabaseCount('financial_transactions', 0);
        $this->assertSame('cancelled', $payment->fresh()->status);
        $next = $this->service->storePayment($sale->id, ['is_full_payment' => true, 'payment_method_id' => $payment->payment_method_id]);
        $this->assertSame('pending', $next->status);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_legacy_external_refund_records_a_real_refund_once_and_allows_membership_cancellation(bool $confirmFirst): void
    {
        [$sale, $payment, $operation] = $this->legacyCardOperation();
        $original = $operation->getAttributes();
        if ($confirmFirst) {
            $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData())->assertOk();
        }
        $this->postJson($this->resolveCardUrl($sale, $payment), ['outcome' => 'refunded_externally', 'confirmed' => true])
            ->assertOk()->assertJsonPath('payment_status', 'paid');
        $refund = $payment->refunds()->sole();
        $this->assertSame('paid', $refund->status);
        $this->assertEquals(40, $refund->amount);
        $this->assertTrue($refund->is_hdm);
        $this->assertSame('refunded', $sale->fresh()->payment_status);
        $this->assertSame($original, $operation->fresh()->getAttributes());
        $this->assertSame(0, $refund->hdmOperations()->count());
        $this->assertDatabaseCount('financial_transactions', 2);
        $this->assertDatabaseHas('financial_transactions', ['source_type' => 'membership_plan_payment', 'source_id' => $refund->id, 'direction' => 'expense', 'amount' => 40]);
        $event = $payment->hdmOperations()->where('transaction_type', 'card_resolution')->latest('id')->firstOrFail();
        $this->assertSame($refund->uuid, $event->response['refund_payment_uuid']);
        $this->assertNull($event->crn);
        $this->assertNull($event->rseq);
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData('refunded_externally'))->assertUnprocessable();
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData('not_charged'))->assertUnprocessable();
        $page = $this->service->paymentPageData($sale->id)['membershipSale']->payments;
        $this->assertTrue($page->find($refund->id)->card_refund_processed_externally);
        $this->assertFalse($page->find($payment->id)->can_resolve_card_payment);
        $this->assertCount($confirmFirst ? 2 : 1, $page->find($payment->id)->card_resolution_history);
        $listed = $this->service->getAllPaginated()->items()[0]->payments->find($payment->id);
        $this->assertTrue($listed->card_payment_refunded_externally);
        $this->service->cancelMembership($sale->id);
        $this->assertSame('cancelled', $sale->personMemberships()->firstOrFail()->status);
        $this->assertSame(0.0, $this->service->paymentPageData($sale->id)['debtAmount']);
        $this->assertDatabaseCount('financial_transactions', 2);
    }

    #[TestWith(['charged'])]
    #[TestWith(['not_charged'])]
    #[TestWith(['refunded_externally'])]
    public function test_legacy_card_without_an_hdm_operation_can_be_reviewed(string $outcome): void
    {
        [$sale, $payment, $operation] = $this->legacyCardOperation();
        $operation->payments()->delete();
        $operation->delete();
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData($outcome))->assertOk();
        $event = $payment->hdmOperations()->where('transaction_type', 'card_resolution')->sole();
        $this->assertNull($event->parent_operation_id);
        $this->assertNull($event->hdm_config_id);
        $this->assertNull($event->response['original_operation_uuid']);
        $this->assertSame($outcome === 'not_charged' ? 'cancelled' : 'paid', $payment->fresh()->status);
    }

    #[TestWith(['success'])]
    #[TestWith(['external'])]
    #[TestWith(['failed_with_receipt'])]
    #[TestWith(['failed_with_partial_receipt'])]
    #[TestWith(['other_pos'])]
    public function test_legacy_card_with_receipt_or_an_external_pos_cannot_use_the_exception_flow(string $case): void
    {
        [$sale, $payment, $operation] = $this->legacyCardOperation();
        $operation->update(match ($case) {
            'failed_with_receipt' => ['crn' => 'EXISTS', 'rseq' => '1'],
            'failed_with_partial_receipt' => ['crn' => null, 'rseq' => '1'],
            'other_pos' => ['request' => ['useExtPOS' => true, 'paidAmountCard' => 40]],
            default => ['status' => $case],
        });
        foreach (['charged', 'not_charged', 'refunded_externally'] as $outcome) {
            $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData($outcome))->assertUnprocessable();
        }
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertDatabaseCount('financial_transactions', 1);
    }

    #[TestWith(['pending'])]
    #[TestWith(['paid'])]
    public function test_legacy_payment_with_an_existing_refund_cannot_be_corrected_or_refunded_twice(string $status): void
    {
        [$sale, $payment] = $this->legacyCardOperation();
        $payment->refunds()->create([
            'membership_sale_id' => $sale->id, 'amount' => 10, 'status' => $status, 'type' => 'refund',
            'payment_method_id' => $payment->payment_method_id, 'is_hdm' => true,
        ]);
        foreach (['not_charged', 'refunded_externally'] as $outcome) {
            $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData($outcome))->assertUnprocessable();
        }
        $this->assertSame(1, $payment->refunds()->count());
    }

    public function test_pending_card_payment_cannot_be_marked_refunded_externally(): void
    {
        [$sale, $payment] = $this->pendingCardOperation();
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData('refunded_externally'))->assertUnprocessable();
        $this->assertDatabaseCount('financial_transactions', 0);
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_legacy_advance_in_a_later_final_receipt_cannot_be_corrected_separately(): void
    {
        [$sale, $payment, $operation] = $this->legacyCardOperation();
        $next = $sale->payments()->create([
            'amount' => 40, 'payment_method_id' => $payment->payment_method_id,
            'status' => 'paid', 'type' => 'payment', 'is_hdm' => true,
        ]);
        $next->hdmOperations()->create([
            'hdm_config_id' => $operation->hdm_config_id, 'user_id' => $sale->user_id,
            'transaction_type' => 'sale', 'status' => 'success', 'crn' => 'FINAL', 'rseq' => '2',
            'request' => ['mode' => 2, 'prePaymentAmount' => 40],
        ]);
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData('not_charged'))->assertUnprocessable();
        $this->postJson($this->resolveCardUrl($sale, $payment), $this->cardResolutionData('refunded_externally'))->assertUnprocessable();
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertDatabaseCount('financial_transactions', 1);
    }

    public function test_hdm_164_header_is_recognized_without_treating_it_as_proof_of_no_charge(): void
    {
        [$sale, $payment, $operation] = $this->pendingCardOperation();
        $this->postJson(route('hdm.update_operation_status', ['locale' => 'hy']), [
            'operation_id' => $operation->id, 'status' => 'failed',
            'response' => ['error' => 'DECRYPT_FAILED', 'raw_hex' => '000702021000a400000000'],
        ])->assertOk()->assertJsonPath('payment_status', 'pending')->assertJsonPath('hdm_response_code', 164);
        $this->assertSame('DECRYPT_FAILED', $operation->fresh()->response['error']);
        $this->assertSame(164, $operation->fresh()->response['hdm_response_code']);
        $this->assertDatabaseMissing('financial_transactions', ['source_type' => 'membership_plan_payment', 'source_id' => $payment->id]);
        $page = $this->service->paymentPageData($sale->id)['membershipSale']->payments->find($payment->id);
        $this->assertTrue($page->can_resolve_card_payment);
        $this->assertFalse($page->can_check_hdm_receipt);
        $this->assertSame(164, $page->hdm_response_code);
        $this->assertTrue($page->card_payment_retry_blocked);
    }

    private function createHdmDevice(int $department = 1): HdmConfig
    {
        $device = HdmConfig::create([
            'gym_id' => $this->ids['gymId'],
            'name' => 'Reception',
            'ip' => '127.0.0.1',
            'port' => 8080,
            'dep' => $department,
            'password' => 'test',
            'status' => true,
        ]);
        HdmCashier::create([
            'gym_id' => $this->ids['gymId'],
            'user_id' => $this->ids['userId'],
            'hdm_config_id' => $device->id,
            'name' => 'Test',
            'login' => '1',
            'pin' => '1234',
            'status' => true,
        ]);

        return $device;
    }

    private function markPrintedPrepaymentSuccessful(
        MembershipPlanPayment $payment,
        string $crn,
        int $rseq,
    ): void {
        $result = app(HdmPrintService::class)->preparePrintData($payment);
        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame(3, $result['data']['receipt']['mode']);
        $this->assertNull($result['data']['receipt']['items']);
        $this->markPreparedStepSuccessful(['data' => $result['data']], $crn, $rseq);
    }

    /** @param array{data: array<string, mixed>} $step */
    private function markPreparedStepSuccessful(array $step, string $crn, int $rseq): void
    {
        $operation = HdmOperation::findOrFail($step['data']['operation_id']);
        $response = ['success' => true];
        if (\App\Services\Hdm\HdmCardPaymentService::isIntegratedRequest($operation->request)) {
            $response['pos_response'] = ['approved' => 'true', 'amount' => (string) $operation->request['paidAmountCard']];
        }
        $result = app(HdmOperationService::class)->updateStatus([
            'operation_id' => $step['data']['operation_id'],
            'status' => 'success',
            'response' => $response,
            'crn' => $crn,
            'rseq' => $rseq,
        ]);
        $this->assertTrue($result['success']);
    }

    /** @return array{gym_id: int, user_id: int, sale_id: int, payment_method_id: int} */
    private function insertSaleDependencies(): array
    {
        $now = now();
        $gymId = DB::table('gyms')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'version' => 1,
            'name' => 'Gym',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = DB::table('users')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'version' => 1,
            'gym_id' => $gymId,
            'name' => 'Seller',
            'surname' => 'User',
            'email' => Str::uuid().'@example.com',
            'password' => 'secret',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $personId = DB::table('people')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'version' => 1,
            'name' => 'Client',
            'email' => Str::uuid().'@example.com',
            'password' => 'secret',
            'phone' => '+37400000000',
            'type' => 'visitor',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $categoryId = DB::table('membership_categories')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'version' => 1,
            'gym_id' => $gymId,
            'active' => true,
            'slug' => (string) Str::uuid(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $planId = DB::table('membership_plans')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'version' => 1,
            'membership_category_id' => $categoryId,
            'gym_id' => $gymId,
            'price' => 100,
            'duration_type' => 'month',
            'duration_value' => 1,
            'visits_limit' => null,
            'guest_limit' => 0,
            'freeze_limit' => 0,
            'price_type' => 'fixed',
            'price_value' => 0,
            'active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $paymentMethodId = DB::table('payment_methods')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'version' => 1,
            'slug' => 'cash',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $saleId = DB::table('membership_sales')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'version' => 1,
            'user_id' => $userId,
            'person_id' => $personId,
            'gym_id' => $gymId,
            'membership_plan_id' => $planId,
            'total_price' => 100,
            'discount_amount' => 0,
            'final_price' => 100,
            'payment_status' => 'paid',
            'discount_membership_amount' => 0,
            'sold_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return compact('gymId', 'userId', 'saleId', 'paymentMethodId', 'personId', 'planId') + [
            'gym_id' => $gymId,
            'user_id' => $userId,
            'sale_id' => $saleId,
            'payment_method_id' => $paymentMethodId,
        ];
    }
}
