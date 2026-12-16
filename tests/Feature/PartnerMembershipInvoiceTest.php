<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymInvoiceProfile;
use App\Models\MembershipCategory;
use App\Models\MembershipPlan;
use App\Models\MembershipSale;
use App\Models\Partner;
use App\Models\PartnerInvoiceProfile;
use App\Models\PaymentMethod;
use App\Models\Person;
use App\Models\Role;
use App\Models\SaleContractSetting;
use App\Models\User;
use App\Services\Reports\PartnerMembershipInvoiceService;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PartnerMembershipInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Gym $gym;

    private Partner $partner;

    private MembershipPlan $plan;

    private Person $person;

    private PaymentMethod $transfer;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(12, 0));
        app()->setLocale('hy');
        $this->gym = Gym::create(['name' => 'Test gym', 'address' => 'Gym address']);
        $this->actor = User::factory()->create(['gym_id' => $this->gym->id, 'active' => true]);
        foreach (['manager', 'admin'] as $role) {
            $this->actor->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web', 'g_name' => $role]));
        }
        $this->actingAs($this->actor);
        $this->partner = Partner::create(['gym_id' => $this->gym->id, 'name' => 'Partner company',
            'address' => 'Partner address', 'phone' => '+37400000000', 'contact_full_name' => 'Partner contact',
            'account_number' => '123456789', 'contract_number' => 'C-123']);
        $this->person = Person::create(['name' => 'Private customer', 'phone' => '+37499123456',
            'email' => 'invoice@example.test', 'password' => 'password', 'type' => 'visitor']);
        $category = MembershipCategory::create(['gym_id' => $this->gym->id, 'slug' => 'invoice']);
        $this->plan = MembershipPlan::create(['gym_id' => $this->gym->id, 'membership_category_id' => $category->id,
            'price' => 25000, 'price_value' => 10, 'duration_type' => 'month', 'duration_value' => 1, 'active' => true]);
        $this->plan->translations()->create(['locale' => 'hy', 'name' => 'Ամսական աբոնեմենտ']);
        $this->transfer = PaymentMethod::create(['slug' => 'transfer']);
    }

    private function filters(array $changes = []): array
    {
        return array_replace(['partner_id' => $this->partner->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31'], $changes);
    }

    private function sale(float $amount = 19000, array $changes = []): MembershipSale
    {
        $sale = MembershipSale::create(array_replace(['user_id' => $this->actor->id, 'gym_id' => $this->gym->id,
            'person_id' => $this->person->id, 'partner_id' => $this->partner->id, 'membership_plan_id' => $this->plan->id,
            'total_price' => 25000, 'final_price' => 25000, 'payment_status' => 'paid', 'sold_at' => now()], $changes));
        $sale->payments()->create(['payment_method_id' => $this->transfer->id, 'amount' => $amount, 'type' => 'payment', 'status' => 'paid']);

        return $sale;
    }

    public function test_same_plan_and_transfer_amount_are_grouped_using_only_confirmed_transfers(): void
    {
        $sale = $this->sale(12000);
        $sale->payments()->create(['payment_method_id' => $this->transfer->id, 'amount' => 7000, 'type' => 'payment', 'status' => 'paid']);
        $sale->payments()->create(['payment_method_id' => $this->transfer->id, 'amount' => 999, 'type' => 'payment', 'status' => 'pending']);
        $sale->payments()->create(['payment_method_id' => $this->transfer->id, 'amount' => 1000, 'type' => 'refund', 'status' => 'paid']);
        $cash = PaymentMethod::create(['slug' => 'cash']);
        $sale->payments()->create(['payment_method_id' => $cash->id, 'amount' => 6000, 'type' => 'payment', 'status' => 'paid']);
        $this->sale();
        $data = app(PartnerMembershipInvoiceService::class)->data($this->actor, $this->filters());
        $this->assertSame([['name' => 'Ամսական աբոնեմենտ', 'quantity' => 2, 'unit_price_cents' => 1900000, 'discount_percent' => 0.0, 'amount_cents' => 3800000]], $data['lines']);
        $this->assertSame(3800000, $data['total_cents']);
    }

    public function test_different_prices_and_plans_are_separate_and_cents_are_preserved(): void
    {
        $this->sale(19000);
        $this->sale(15000.25);
        $otherPlan = $this->plan->replicate(['uuid']);
        $otherPlan->save();
        $this->sale(19000, ['membership_plan_id' => $otherPlan->id]);
        $data = app(PartnerMembershipInvoiceService::class)->data($this->actor, $this->filters());
        $this->assertCount(3, $data['lines']);
        $this->assertSame(5300025, $data['total_cents']);
    }

    public function test_full_period_is_exported_independently_of_report_filters_and_pagination(): void
    {
        for ($i = 0; $i < 21; $i++) {
            $this->sale(100);
        }
        $this->sale(999, ['sold_at' => '2026-11-30 23:59:59']);
        $this->sale(999, ['sold_at' => '2027-01-01 00:00:00']);
        $this->sale(999, ['partner_id' => null]);
        $data = app(PartnerMembershipInvoiceService::class)->data($this->actor,
            $this->filters(['search' => 'Does not match', 'payment_status' => 'unpaid', 'page' => 2]));
        $this->assertSame(21, $data['lines'][0]['quantity']);
        $this->assertSame(210000, $data['total_cents']);
    }

    public function test_deleted_partner_can_be_exported_with_saved_party_details(): void
    {
        $this->sale();
        SaleContractSetting::create(['gym_id' => $this->gym->id, 'legal_name' => 'Supplier LLC', 'tax_number' => '12345678',
            'legal_address' => 'Legal address', 'bank_details' => 'Supplier bank', 'clauses' => [], 'rules' => []]);
        $this->partner->delete();
        $data = app(PartnerMembershipInvoiceService::class)->data($this->actor, $this->filters());
        $this->assertSame('Supplier LLC', $data['supplier']['name']);
        $this->assertSame('12345678', $data['supplier']['tax_number']);
        $this->assertSame('Partner company', $data['recipient']['name']);
        $this->assertSame('123456789', $data['recipient']['bank_details']);
        $this->assertSame('C-123', $data['contract_number']);
    }

    public function test_download_returns_a_pdf_attachment_without_customer_details(): void
    {
        $this->sale();
        $data = app(PartnerMembershipInvoiceService::class)->data($this->actor, $this->filters());
        $html = view('reports.partner-membership-invoice', ['invoice' => $data, 'fontMetrics' => (new Dompdf)->getFontMetrics()])->render();
        $this->assertStringContainsString('Հաշիվ վավերագիր', $html);
        $this->assertStringNotContainsString('Private customer', $html);
        $this->post($this->url())->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="'.$data['filename'].'"');
        $this->assertStringStartsWith('%PDF-', app(PartnerMembershipInvoiceService::class)->download($data)->getContent());
    }

    private function url(array $changes = []): string
    {
        return route('reports.partner-membership-sales.invoice', ['locale' => 'hy', ...$this->filters($changes)]);
    }

    public function test_invalid_or_missing_recipient_and_reversed_dates_are_rejected(): void
    {
        foreach ([null, 'all', 'none', 0] as $id) {
            $this->postJson($this->url(['partner_id' => $id]))->assertUnprocessable()->assertJsonValidationErrors('partner_id');
        }
        $this->postJson($this->url(['end_date' => '2026-11-30']))->assertUnprocessable()->assertJsonValidationErrors('end_date');
    }

    public function test_empty_period_returns_an_actionable_error(): void
    {
        $this->postJson($this->url())->assertUnprocessable()->assertJsonValidationErrors('partner_id');
        $sale = $this->sale();
        $sale->payments()->update(['status' => 'pending']);
        $this->postJson($this->url())->assertUnprocessable()->assertJsonValidationErrors('partner_id');
    }

    public function test_partner_from_another_gym_is_inaccessible_even_with_a_forged_gym_filter(): void
    {
        $otherGym = Gym::create(['name' => 'Other gym']);
        $otherPartner = Partner::create(['gym_id' => $otherGym->id, 'name' => 'Other partner',
            'address' => 'Other address', 'phone' => '+37411111111', 'contact_full_name' => 'Other contact']);
        $this->postJson($this->url(['partner_id' => $otherPartner->id, 'gym_id' => $otherGym->id]))->assertNotFound();
    }

    public function test_report_only_roles_cannot_download_the_invoice(): void
    {
        $this->sale();
        $this->actor->syncRoles(['manager']);
        $this->postJson($this->url())->assertForbidden();
    }

    public function test_owner_uses_the_selected_partners_gym_and_optional_recipient_tax_number(): void
    {
        $this->sale();
        $owner = User::factory()->create(['gym_id' => Gym::create(['name' => 'Owner gym'])->id, 'active' => true]);
        $owner->assignRole(Role::firstOrCreate(['name' => 'owner', 'guard_name' => 'web', 'g_name' => 'owner']));
        $this->actingAs($owner);
        $data = app(PartnerMembershipInvoiceService::class)->data($owner, $this->filters(['recipient_tax_number' => '87654321']));
        $this->assertSame('Test gym', $data['supplier']['name']);
        $this->assertSame('87654321', $data['recipient']['tax_number']);
        $this->assertSame(1900000, $data['total_cents']);
    }

    public function test_form_prefills_saved_details_without_copying_signature_times_or_reference_values(): void
    {
        $form = app(PartnerMembershipInvoiceService::class)->form($this->actor, $this->filters());
        $this->assertCount(1, $form['partners']);
        $defaults = $form['partners'][0]['defaults'];
        $this->assertSame('Partner company', $defaults['recipient_name']);
        $this->assertSame('C-123', $defaults['contract_number']);
        $this->assertSame('', $defaults['series']);
        $this->assertSame('', $defaults['number']);
        $this->assertSame('', $defaults['transaction_type']);
        $this->assertSame('', $defaults['supplier_signature_at']);
        $this->assertSame('', $defaults['recipient_signature_at']);
        $this->assertSame('2026-12-31', $defaults['service_date']);
        $this->assertCount(3, $form['groups']);
    }

    public function test_document_and_party_overrides_are_used_only_for_this_export(): void
    {
        $this->sale();
        $filters = $this->filters([
            'series' => 'TEST', 'number' => '123', 'issued_on' => '2026-12-08', 'service_date' => '2026-12-06',
            'contract_number' => null, 'recipient_name' => 'Invoice recipient', 'recipient_tax_number' => '87654321',
            'recipient_account_number' => '999999', 'supplier_bank_name' => 'Example bank',
            'transaction_type' => 'User selected taxation', 'power_number' => 'POA-1',
            'discount_percent' => '10.5',
            'supplier_signature_at' => '2026-12-08T10:30',
        ]);
        $data = app(PartnerMembershipInvoiceService::class)->data($this->actor, $filters);
        $this->assertSame('TEST', $data['fields']['series']);
        $this->assertSame('2026-12-08', $data['issued_on']);
        $this->assertSame('Invoice recipient', $data['recipient']['name']);
        $this->assertSame('999999', $data['recipient']['bank_details']);
        $this->assertNull($data['contract_number']);
        $this->assertSame(1900000, $data['total_cents']);
        $this->assertArrayNotHasKey('discount_percent', $data['fields']);
        $this->assertSame(0.0, $data['lines'][0]['discount_percent']);
        $this->assertSame('Partner company', $this->partner->fresh()->name);
        $this->assertSame('123456789', $this->partner->fresh()->account_number);
        $this->post(route('reports.partner-membership-sales.invoice', ['locale' => 'hy']), $filters)
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_invalid_saved_tax_number_does_not_block_exporting_the_prefilled_form(): void
    {
        $this->sale();
        $settings = SaleContractSetting::create(['gym_id' => $this->gym->id, 'legal_name' => 'Supplier LLC',
            'tax_number' => '1234567890', 'clauses' => [], 'rules' => []]);
        $service = app(PartnerMembershipInvoiceService::class);
        $form = $service->form($this->actor, $this->filters());
        $partner = $form['partners'][0];
        $this->assertSame('', $partner['defaults']['supplier_tax_number']);
        $this->assertCount(1, $partner['warnings']);
        $this->post(route('reports.partner-membership-sales.invoice', ['locale' => 'hy']),
            [...$partner['defaults'], ...$this->filters()])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('1234567890', $settings->fresh()->tax_number);
    }

    public function test_invalid_form_values_are_rejected_and_download_does_not_accept_get(): void
    {
        $this->postJson($this->url(), [
            'supplier_tax_number' => '123456789', 'recipient_tax_number' => 'abcdefgh',
            'recipient_vat_number' => str_repeat('1', 11), 'issued_on' => '2026-02-30',
            'service_date' => 'not-a-date', 'supplier_signature_at' => 'not-a-date', 'number' => str_repeat('x', 51),
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'supplier_tax_number', 'recipient_tax_number', 'recipient_vat_number', 'issued_on', 'service_date', 'supplier_signature_at', 'number',
        ]);
        $this->get($this->url())->assertStatus(405);
    }

    private function settingsUrl(): string
    {
        return route('reports.partner-membership-sales.invoice-settings', ['locale' => 'hy']);
    }

    public function test_saved_details_are_available_on_a_fresh_form_and_in_the_next_invoice(): void
    {
        $this->sale();
        $this->putJson($this->settingsUrl(), [
            'partner_id' => $this->partner->id, 'supplier_name' => 'Saved supplier', 'supplier_tax_number' => '01234567',
            'recipient_name' => 'Saved recipient', 'recipient_tax_number' => '87654321', 'recipient_bank_name' => 'Recipient bank',
            'series' => 'S', 'transaction_type' => 'Special taxation', 'service_description' => 'Saved service',
            'contract_number' => 'SAVED-1', 'number' => 'DO-NOT-STORE', 'issued_on' => '2026-01-01',
            'supplier_signature_at' => '2026-01-01T12:00', 'recipient_signature_at' => '2026-01-01T12:00',
        ])->assertOk()->assertJsonPath('partners.0.defaults.recipient_name', 'Saved recipient');
        $service = app(PartnerMembershipInvoiceService::class);
        $defaults = $service->form($this->actor, ['end_date' => '2027-01-31'])['partners'][0]['defaults'];
        $this->assertSame('Saved supplier', $defaults['supplier_name']);
        $this->assertSame('01234567', $defaults['supplier_tax_number']);
        $this->assertSame('Saved recipient', $defaults['recipient_name']);
        $this->assertSame('SAVED-1', $defaults['contract_number']);
        $this->assertArrayNotHasKey('service_description', $defaults);
        $this->assertArrayNotHasKey('unit', $defaults);
        $this->assertSame('S', $defaults['series']);
        $this->assertSame('', $defaults['number']);
        $this->assertSame('2026-12-07', $defaults['issued_on']);
        $this->assertSame('2027-01-31', $defaults['service_date']);
        $this->assertSame('', $defaults['supplier_signature_at']);
        $this->assertSame('', $defaults['recipient_signature_at']);
        $data = $service->data($this->actor, $this->filters());
        $this->assertSame('Saved recipient', $data['recipient']['name']);
        $this->assertSame('Special taxation', $data['fields']['transaction_type']);
        $this->assertSame('Partner company', $this->partner->fresh()->name);
        $this->assertDatabaseCount('gym_invoice_profiles', 1);
        $this->assertDatabaseCount('partner_invoice_profiles', 1);
    }

    public function test_supplier_is_shared_by_gym_while_each_recipient_keeps_its_own_details(): void
    {
        $other = Partner::create(['gym_id' => $this->gym->id, 'name' => 'Second company',
            'address' => 'Second address', 'phone' => '+37411111111', 'contact_full_name' => 'Second contact']);
        $this->putJson($this->settingsUrl(), ['partner_id' => $this->partner->id, 'supplier_bank_name' => 'Gym bank',
            'recipient_bank_name' => 'First bank'])->assertOk();
        $this->putJson($this->settingsUrl(), ['partner_id' => $other->id, 'recipient_bank_name' => 'Second bank'])->assertOk();
        $partners = collect(app(PartnerMembershipInvoiceService::class)->form($this->actor, $this->filters())['partners'])->keyBy('id');
        $this->assertSame('Gym bank', $partners[$other->id]['defaults']['supplier_bank_name']);
        $this->assertSame('First bank', $partners[$this->partner->id]['defaults']['recipient_bank_name']);
        $this->assertSame('Second bank', $partners[$other->id]['defaults']['recipient_bank_name']);
    }

    public function test_clearing_a_saved_value_is_remembered_and_partial_saves_preserve_other_fields(): void
    {
        $this->putJson($this->settingsUrl(), ['partner_id' => $this->partner->id,
            'supplier_bank_name' => 'Keep bank', 'recipient_name' => 'Saved name', 'recipient_account_number' => '111'])->assertOk();
        $this->putJson($this->settingsUrl(), ['partner_id' => $this->partner->id, 'recipient_name' => null])->assertOk();
        $defaults = app(PartnerMembershipInvoiceService::class)->form($this->actor, $this->filters())['partners'][0]['defaults'];
        $this->assertSame('', $defaults['recipient_name']);
        $this->assertSame('111', $defaults['recipient_account_number']);
        $this->assertSame('Keep bank', $defaults['supplier_bank_name']);
    }

    public function test_invalid_profile_is_rejected_without_saving_either_party(): void
    {
        $this->putJson($this->settingsUrl(), ['partner_id' => $this->partner->id,
            'supplier_name' => 'Must not save', 'recipient_tax_number' => 'invalid'])->assertUnprocessable();
        $this->assertDatabaseCount('gym_invoice_profiles', 0);
        $this->assertDatabaseCount('partner_invoice_profiles', 0);
    }

    public function test_profiles_cannot_be_saved_for_another_gym_or_by_report_only_roles(): void
    {
        $otherGym = Gym::create(['name' => 'Separate gym']);
        $other = Partner::create(['gym_id' => $otherGym->id, 'name' => 'Other company',
            'address' => 'Other address', 'phone' => '+37411111111', 'contact_full_name' => 'Other contact']);
        $this->putJson($this->settingsUrl(), ['partner_id' => $other->id, 'gym_id' => $this->gym->id,
            'supplier_name' => 'Forbidden'])->assertNotFound();
        $this->actor->syncRoles(['manager']);
        $this->putJson($this->settingsUrl(), ['partner_id' => $this->partner->id, 'supplier_name' => 'Forbidden'])->assertForbidden();
        $this->assertDatabaseCount('gym_invoice_profiles', 0);
        $this->assertDatabaseCount('partner_invoice_profiles', 0);
    }

    public function test_owner_saves_supplier_for_selected_partners_gym_and_invoice_overrides_remain_temporary(): void
    {
        $this->sale();
        $ownerGym = Gym::create(['name' => 'Owner gym']);
        $owner = User::factory()->create(['gym_id' => $ownerGym->id, 'active' => true]);
        $owner->assignRole(Role::firstOrCreate(['name' => 'owner', 'guard_name' => 'web', 'g_name' => 'owner']));
        $this->actingAs($owner);
        $this->putJson($this->settingsUrl(), ['partner_id' => $this->partner->id, 'supplier_name' => 'Saved supplier',
            'recipient_name' => 'Saved recipient'])->assertOk();
        $this->assertNotNull(GymInvoiceProfile::find($this->gym->id));
        $this->assertNull(GymInvoiceProfile::find($ownerGym->id));
        $service = app(PartnerMembershipInvoiceService::class);
        $data = $service->data($owner, $this->filters(['recipient_name' => 'One PDF only']));
        $this->assertSame('One PDF only', $data['recipient']['name']);
        $this->assertSame('Saved recipient', PartnerInvoiceProfile::find($this->partner->id)->details['recipient_name']);
    }

    public function test_pdf_uses_the_selected_partners_memberships_instead_of_manual_or_saved_service_names(): void
    {
        $this->sale();
        $this->sale();
        $otherPlan = $this->plan->replicate(['uuid']);
        $otherPlan->save();
        $otherPlan->translations()->create(['locale' => 'hy', 'name' => 'Տարեկան աբոնեմենտ']);
        $this->sale(50000, ['membership_plan_id' => $otherPlan->id]);
        $this->sale(99999, ['partner_id' => null]);
        $this->sale(99999, ['sold_at' => '2026-11-30 23:59:59']);
        GymInvoiceProfile::create(['gym_id' => $this->gym->id, 'details' => [
            'service_description' => 'OLD-SAVED-SERVICE', 'unit' => 'OLD-SAVED-UNIT',
        ]]);
        $service = app(PartnerMembershipInvoiceService::class);
        $data = $service->data($this->actor, $this->filters(['service_description' => 'MANUAL-SERVICE', 'unit' => 'MANUAL-UNIT']));
        $this->assertSame(['Ամսական աբոնեմենտ', 'Տարեկան աբոնեմենտ'], array_column($data['lines'], 'name'));
        $this->assertSame([2, 1], array_column($data['lines'], 'quantity'));
        $this->assertSame(8800000, $data['total_cents']);
        $html = view('reports.partner-membership-invoice', ['invoice' => $data, 'fontMetrics' => (new Dompdf)->getFontMetrics()])->render();
        $this->assertStringContainsString('Ամսական աբոնեմենտ', $html);
        $this->assertStringContainsString('Տարեկան աբոնեմենտ', $html);
        foreach (['OLD-SAVED-SERVICE', 'OLD-SAVED-UNIT', 'MANUAL-SERVICE', 'MANUAL-UNIT'] as $manualValue) {
            $this->assertStringNotContainsString($manualValue, $html);
        }
        $form = $service->form($this->actor, $this->filters());
        $fields = collect($form['groups'])->flatMap(fn ($group) => $group['fields'])->pluck('key')->all();
        $this->assertNotContains('service_description', $fields);
        $this->assertNotContains('unit', $fields);
        $this->assertNotContains('service_description', $form['persistentFields']);
        $this->assertNotContains('unit', $form['persistentFields']);
    }

    public function test_discounted_and_full_price_sales_have_separate_lines_even_with_the_same_transfer(): void
    {
        $discounted = ['total_price' => 20000, 'final_price' => 18000,
            'discount_type' => 'percent', 'discount_value' => 10, 'discount_amount' => 2000];
        $this->sale(18000, $discounted);
        $this->sale(18000, $discounted);
        $this->sale(20000, ['total_price' => 20000, 'final_price' => 20000]);
        $this->sale(18000, ['total_price' => 18000, 'final_price' => 18000]);
        $this->sale(18000, ['total_price' => 22500, 'final_price' => 18000,
            'discount_type' => 'percent', 'discount_value' => 20, 'discount_amount' => 4500]);
        $data = app(PartnerMembershipInvoiceService::class)->data($this->actor, $this->filters(['discount_percent' => 99]));
        $this->assertCount(4, $data['lines']);
        $this->assertSame([2, 1, 1, 1], array_column($data['lines'], 'quantity'));
        $this->assertSame([10.0, 0.0, 0.0, 20.0], array_column($data['lines'], 'discount_percent'));
        $this->assertSame([2000000, 2000000, 1800000, 2250000], array_column($data['lines'], 'unit_price_cents'));
        $this->assertSame(9200000, $data['total_cents']);
        $this->assertSame([3600000, 2000000, 1800000, 1800000], array_column($data['lines'], 'amount_cents'));
        $form = app(PartnerMembershipInvoiceService::class)->form($this->actor, $this->filters());
        $keys = collect($form['groups'])->flatMap(fn ($group) => $group['fields'])->pluck('key')->all();
        $this->assertNotContains('discount_percent', $keys);
        $this->assertNotContains('discount_percent', $form['persistentFields']);
        $html = view('reports.partner-membership-invoice', ['invoice' => $data, 'fontMetrics' => (new Dompdf)->getFontMetrics()])->render();
        $this->assertStringNotContainsString('>99<', $html);
    }

    public function test_effective_discount_includes_fixed_and_membership_discounts_from_the_saved_sale(): void
    {
        $this->sale(18000, ['total_price' => 20000, 'final_price' => 18000,
            'discount_type' => 'fixed', 'discount_value' => 2000, 'discount_amount' => 2000]);
        $this->sale(16720, ['total_price' => 20000, 'final_price' => 16720,
            'discount_type' => 'percent', 'discount_value' => 5, 'discount_amount' => 880, 'discount_membership_amount' => 2400]);
        $this->plan->update(['price' => 99999]);
        $data = app(PartnerMembershipInvoiceService::class)->data($this->actor, $this->filters());
        $this->assertSame([10.0, 16.4], array_column($data['lines'], 'discount_percent'));
        $this->assertSame([2000000, 2000000], array_column($data['lines'], 'unit_price_cents'));
        $this->assertSame(3472000, $data['total_cents']);
    }

    public function test_internal_sales_use_the_matching_internal_prices_for_their_discount(): void
    {
        if (! Schema::hasColumn('membership_sales', 'main_total_price')) {
            $this->markTestSkipped('Internal prices are available only in SEV.');
        }
        $this->sale(16000, ['is_hdm' => false, 'total_price' => 10000, 'final_price' => 9000,
            'main_total_price' => 20000, 'main_final_price' => 16000]);
        $this->sale(9000, ['is_hdm' => true, 'total_price' => 10000, 'final_price' => 9000,
            'main_total_price' => 20000, 'main_final_price' => 16000]);
        $data = app(PartnerMembershipInvoiceService::class)->data($this->actor, $this->filters());
        $this->assertSame([20.0, 10.0], array_column($data['lines'], 'discount_percent'));
        $this->assertSame([2000000, 1000000], array_column($data['lines'], 'unit_price_cents'));
    }
}
