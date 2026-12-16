<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\MembershipCategory;
use App\Models\MembershipPlan;
use App\Models\MembershipPlanPayment;
use App\Models\MembershipSale;
use App\Models\Partner;
use App\Models\PaymentMethod;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use App\Services\Reports\PartnerMembershipSalesReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PartnerMembershipSaleTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Gym $gym;
    private Person $person;
    private MembershipPlan $plan;
    private Partner $partner;
    private PaymentMethod $transfer;
    private PaymentMethod $cash;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->travelTo(now()->setDate(2026, 12, 4)->setTime(12, 0));
        $this->gym = Gym::create(['name' => 'Partner gym']);
        $this->actor = User::factory()->create(['gym_id' => $this->gym->id, 'active' => true]);
        foreach (['manager', 'admin'] as $name) {
            $this->actor->assignRole(Role::firstOrCreate(['name' => $name, 'guard_name' => 'web', 'g_name' => $name]));
        }
        $this->person = Person::create(['name' => 'Partner client', 'phone' => '+37499123456',
            'email' => 'partner-client@example.test', 'password' => 'password', 'type' => 'visitor']);
        $this->person->gyms()->attach($this->gym->id);
        $category = MembershipCategory::create(['gym_id' => $this->gym->id, 'slug' => 'partner-month']);
        $attributes = ['membership_category_id' => $category->id, 'gym_id' => $this->gym->id,
            'price' => 100, 'price_value' => 10, 'duration_type' => 'month', 'duration_value' => 1, 'active' => true];
        if (Schema::hasColumn('membership_plans', 'main_price')) {
            $attributes['main_price'] = 100;
        }
        $this->plan = MembershipPlan::create($attributes);
        $this->partner = Partner::create(['gym_id' => $this->gym->id, 'name' => 'Example company',
            'address' => 'Test address', 'phone' => '+37400000000', 'contact_full_name' => 'Contact']);
        $this->transfer = PaymentMethod::create(['slug' => 'transfer']);
        $this->cash = PaymentMethod::create(['slug' => 'cash']);
        $this->actingAs($this->actor);
    }

    private function payload(array $changes = []): array
    {
        return array_replace(['membership_plan_id' => $this->plan->id, 'start_date' => now()->toDateString(),
            'partner_id' => $this->partner->id, 'payment_method_id' => $this->transfer->id,
            'is_full_payment' => true, 'is_partial_payment' => false, 'amount' => 100,
            'is_hdm' => ! Schema::hasColumn('membership_plans', 'main_price'),
            'reminder_scheduled_at' => now()->addDay()->toDateTimeString(),
            'reminder_recipient_ids' => [$this->actor->id]], $changes);
    }

    private function storeUrl(): string
    {
        return route('membership_sale.store', ['locale' => 'en', 'person' => $this->person->id]);
    }

    public function test_full_transfer_persists_the_partner_and_has_no_debt(): void
    {
        $this->postJson($this->storeUrl(), $this->payload())->assertCreated();
        $sale = MembershipSale::sole();
        $this->assertSame($this->partner->id, (int) $sale->partner_id);
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame(100.0, (float) $sale->payments()->sole()->amount);
        $this->assertSame($this->partner->name, $sale->partner->name);
    }

    public function test_partner_transfer_rejects_partial_debt_and_forged_amounts(): void
    {
        foreach ([
            ['is_partial_payment' => true, 'is_full_payment' => false, 'amount' => 40],
            ['stay_debt' => true, 'amount' => 0],
            ['is_full_payment' => false],
            ['amount' => 40],
            ['payment_amount' => 40],
            ['payment_method_id' => $this->cash->id],
        ] as $changes) {
            $this->postJson($this->storeUrl(), $this->payload($changes))->assertUnprocessable();
        }
        $this->assertDatabaseCount('membership_sales', 0);
    }

    public function test_full_partner_transfer_uses_the_discounted_total(): void
    {
        $this->postJson($this->storeUrl(), $this->payload([
            'apply_discount' => true, 'discount_type' => 'percent', 'discount_value' => 10, 'amount' => 90,
        ]))->assertCreated();
        $sale = MembershipSale::sole();
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame(90.0, (float) $sale->payments()->sole()->amount);
    }

    public function test_transfer_without_partner_can_still_be_partial(): void
    {
        $this->postJson($this->storeUrl(), $this->payload([
            'partner_id' => null, 'is_full_payment' => false, 'is_partial_payment' => true, 'amount' => 40,
        ]))->assertCreated();
        $sale = MembershipSale::sole();
        $this->assertNull($sale->partner_id);
        $this->assertSame('partial', $sale->payment_status);
    }

    public function test_partner_must_be_active_undeleted_and_in_the_sale_gym(): void
    {
        $this->partner->update(['status' => false]);
        $this->postJson($this->storeUrl(), $this->payload())->assertUnprocessable()->assertJsonValidationErrors('partner_id');
        $otherGym = Gym::create(['name' => 'Other gym']);
        $this->partner->update(['status' => true, 'gym_id' => $otherGym->id]);
        $this->postJson($this->storeUrl(), $this->payload())->assertUnprocessable()->assertJsonValidationErrors('partner_id');
        $this->partner->update(['gym_id' => $this->gym->id]);
        $this->partner->delete();
        $this->postJson($this->storeUrl(), $this->payload())->assertUnprocessable()->assertJsonValidationErrors('partner_id');
        $this->assertDatabaseCount('membership_sales', 0);
    }

    public function test_saved_partner_cannot_be_changed_removed_or_added(): void
    {
        $this->postJson($this->storeUrl(), $this->payload())->assertCreated();
        $sale = MembershipSale::sole();
        $this->patchJson(route('membership_sale.update', ['locale' => 'en', 'id' => $sale->id]),
            ['partner_id' => null])->assertUnprocessable()->assertJsonValidationErrors('partner_id');
        try {
            $sale->update(['partner_id' => null]);
            $this->fail('Removing the saved partner must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('partner_id', $exception->errors());
        }
        $this->assertSame($this->partner->id, (int) $sale->fresh()->partner_id);
        $this->patchJson(route('membership_sale.update', ['locale' => 'en', 'id' => $sale->id]), [])->assertRedirect();
        $this->assertSame($this->partner->id, (int) $sale->fresh()->partner_id);
        $sale->refresh()->update(['notes' => 'Allowed update']);
        $this->assertSame($this->partner->id, (int) $sale->fresh()->partner_id);
        // The model guard also prevents attaching a partner to an old unassigned sale.
        $unassigned = $sale->replicate(['uuid']);
        $unassigned->partner_id = null;
        $unassigned->save();
        $this->expectException(ValidationException::class);
        $unassigned->update(['partner_id' => $this->partner->id]);
    }

    public function test_report_keeps_deleted_partners_and_counts_refunds_once(): void
    {
        $this->postJson($this->storeUrl(), $this->payload())->assertCreated();
        $sale = MembershipSale::sole();
        $payment = $sale->payments()->sole();
        MembershipPlanPayment::create(['membership_sale_id' => $sale->id, 'payment_method_id' => $this->transfer->id,
            'parent_payment_id' => $payment->id, 'amount' => 20, 'type' => 'refund', 'status' => 'paid', 'is_hdm' => $sale->is_hdm]);
        MembershipPlanPayment::create(['membership_sale_id' => $sale->id, 'payment_method_id' => $this->transfer->id,
            'amount' => 99, 'type' => 'payment', 'status' => 'pending', 'is_hdm' => $sale->is_hdm]);
        $this->partner->delete();
        $service = app(PartnerMembershipSalesReportService::class);
        $report = $service->report($this->actor, []);
        $this->assertSame(1, $report['summary']['count']);
        $this->assertSame(100.0, $report['summary']['transferred']);
        $this->assertSame(20.0, $report['summary']['refunded']);
        $this->assertSame(80.0, $report['summary']['net_paid']);
        $this->assertSame(0.0, $report['summary']['balance']);
        $this->assertSame('Example company', $report['sales']->items()[0]['partner']);
        $this->assertSame(1, $service->exportData($this->actor, [])['rows']->count());
        $other = User::factory()->create(['gym_id' => Gym::create(['name' => 'Separate'])->id]);
        $this->assertSame(0, $service->report($other, [])['summary']['count']);
        $this->assertSame(0, $service->report($this->actor, ['start_date' => '2027-01-01', 'end_date' => '2027-01-31'])['summary']['count']);
        $this->assertSame(0, $service->report($this->actor, ['partner_id' => 'none'])['summary']['count']);
        $this->get(route('reports.partner-membership-sales', ['locale' => 'en']))->assertOk();
        $this->get(route('reports.partner-membership-sales.export', ['locale' => 'en']))->assertOk();
    }

    public function test_internal_sale_requires_full_internal_price(): void
    {
        if (! Schema::hasColumn('membership_plans', 'main_price')) {
            $this->markTestSkipped('Internal prices exist only in SEV.');
        }
        $this->plan->update(['main_price' => 150]);
        $this->postJson($this->storeUrl(), $this->payload())->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson($this->storeUrl(), $this->payload(['amount' => 150]))->assertCreated();
        $this->assertSame(150.0, (float) MembershipSale::sole()->payments()->sole()->amount);
    }
}

