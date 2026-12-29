<?php

namespace Tests\Feature;

use App\Models\FinancialCategory;
use App\Models\FinancialTransaction;
use App\Models\MembershipCategory;
use App\Models\MembershipPlan;
use App\Models\MembershipSale;
use App\Models\Gym;
use App\Models\PaymentMethod;
use App\Models\Person;
use App\Models\Purchase;
use App\Models\User;
use App\Services\Finance\FinancialLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FinancialLedgerServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_automatic_source_is_idempotent_and_updates_summary(): void
    {
        $gym = Gym::query()->create(['name' => 'Main gym']);
        $cash = PaymentMethod::query()->create(['slug' => 'cash']);
        $purchase = Purchase::query()->create([
            'gym_id' => $gym->id,
            'token' => (string) Str::uuid(),
            'subtotal' => 12500,
            'tax' => 0,
            'discount' => 0,
            'total' => 12500,
            'status' => 'completed',
            'payment_method_id' => $cash->id,
        ]);

        $service = app(FinancialLedgerService::class);
        $service->recordProductSale($purchase);
        $service->recordProductSale($purchase);

        $this->assertDatabaseCount('financial_transactions', 1);

        $actor = $this->owner($gym);
        $summary = $service->pageData($actor, ['gym_id' => $gym->id])['summary'];

        $this->assertSame(12500.0, $summary['balance']);
        $this->assertSame(12500.0, $summary['cash_balance']);
        $this->assertSame(12500.0, $summary['income']);
        $this->assertSame(0.0, $summary['expense']);
        $this->assertSame(12500.0, $summary['period_net']);
    }

    public function test_manual_transaction_can_be_reversed_without_losing_history(): void
    {
        $gym = Gym::query()->create(['name' => 'Main gym']);
        $cash = PaymentMethod::query()->create(['slug' => 'cash']);
        $actor = $this->owner($gym);
        $service = app(FinancialLedgerService::class);

        $transaction = $service->createManual($actor, [
            'gym_id' => $gym->id,
            'direction' => 'income',
            'category_id' => FinancialCategory::query()->where('code', 'manual_income')->value('id'),
            'amount' => 5000,
            'payment_method_id' => $cash->id,
            'description' => 'Opening adjustment',
        ]);

        $reversal = $service->reverse($actor, $transaction, 'Incorrect entry');

        $this->assertDatabaseCount('financial_transactions', 2);
        $this->assertSame('expense', $reversal->direction);
        $this->assertSame($transaction->id, $reversal->reversal_of_id);
        $this->assertSame('reversed', $transaction->fresh()->status);
        $this->assertSame(0.0, $service->pageData($actor, ['gym_id' => $gym->id])['summary']['balance']);
    }

    public function test_manual_income_and_expense_can_be_saved_without_a_description(): void
    {
        $gym = Gym::query()->create(['name' => 'Main gym']);
        $cash = PaymentMethod::query()->create(['slug' => 'cash']);
        $actor = $this->owner($gym);

        $this->actingAs($actor);

        foreach (['income' => [], 'expense' => ['description' => '']] as $direction => $optionalFields) {
            $categoryId = FinancialCategory::query()->where('code', 'manual_'.$direction)->value('id');

            $this->from('/hy/finance')->post('/hy/finance/transactions', [
                'gym_id' => $gym->id,
                'direction' => $direction,
                'category_id' => $categoryId,
                'amount' => 5000,
                'payment_method_id' => $cash->id,
                ...$optionalFields,
            ])->assertRedirect('/hy/finance')->assertSessionHasNoErrors();

            $this->assertDatabaseHas('financial_transactions', [
                'gym_id' => $gym->id,
                'direction' => $direction,
                'source_type' => 'manual',
                'description' => null,
            ]);
        }
    }

    public function test_authenticated_owner_can_open_the_finance_page(): void
    {
        $gym = Gym::query()->create(['name' => 'Main gym']);
        PaymentMethod::query()->create(['slug' => 'cash']);
        $actor = $this->owner($gym);

        $this->actingAs($actor)
            ->get('/hy/finance')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Finance/Index')
                ->has('transactions')
                ->has('summary')
                ->has('paymentMethods')
                ->has('creators'));
    }

    public function test_guest_is_redirected_to_the_localized_login_page(): void
    {
        $this->get('/hy/finance')->assertRedirect('/hy/login');
    }

    public function test_authenticated_owner_can_print_and_export_the_filtered_finance_report(): void
    {
        $gym = Gym::query()->create(['name' => 'Main gym']);
        PaymentMethod::query()->create(['slug' => 'cash']);
        $actor = $this->owner($gym);

        $this->actingAs($actor)
            ->get("/hy/finance/print?gym_id={$gym->id}&direction=income")
            ->assertOk()
            ->assertSee('Դրամարկղ')
            ->assertSee('Մուտք');

        $this->actingAs($actor)
            ->get("/hy/finance/export?gym_id={$gym->id}&direction=income")
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.ms-excel; charset=UTF-8');
    }


    public function test_membership_movements_include_the_complete_scoped_sale_history(): void
    {
        $gym = Gym::query()->create(['name' => 'Main gym']);
        $actor = $this->owner($gym);
        $cash = PaymentMethod::query()->create(['slug' => 'cash']);
        $customer = Person::query()->create(['name' => 'Ani', 'surname' => 'Member', 'type' => 'visitor']);
        $customer->gyms()->attach($gym->id);
        $category = MembershipCategory::query()->create(['gym_id' => $gym->id, 'slug' => 'monthly']);
        $plan = MembershipPlan::query()->create([
            'gym_id' => $gym->id, 'membership_category_id' => $category->id,
            'price' => 35000, 'duration_type' => 'month', 'duration_value' => 1, 'active' => true,
        ]);
        $plan->translations()->create(['locale' => 'en', 'name' => 'Monthly membership']);
        $sale = MembershipSale::query()->create([
            'gym_id' => $gym->id, 'user_id' => $actor->id, 'person_id' => $customer->id, 'membership_plan_id' => $plan->id,
            'sold_at' => '2026-10-28 12:00:00', 'total_price' => 35000, 'discount_amount' => 5000, 'final_price' => 30000,
            'payment_status' => 'partial', 'is_hdm' => true,
        ]);
        $sale->personMemberships()->create([
            'gym_id' => $gym->id, 'user_id' => $actor->id, 'trainer_id' => $actor->id,
            'person_id' => $customer->id, 'membership_plan_id' => $plan->id, 'status' => 'active',
            'start_date' => '2026-10-28', 'end_date' => '2026-11-28',
        ]);

        $ledger = app(FinancialLedgerService::class);
        $payment = $sale->payments()->create([
            'payment_method_id' => $cash->id, 'type' => 'payment', 'status' => 'paid',
            'amount' => 12000, 'created_at' => '2026-10-28 12:00:00', 'is_hdm' => true,
        ]);
        $income = $ledger->recordMembershipPayment($payment, $actor->id);
        $receipt = $payment->hdmOperations()->create([
            'user_id' => $actor->id, 'transaction_type' => 'sale', 'status' => 'success',
            'crn' => '123456', 'rseq' => '789',
            'request' => ['authentication' => 'receipt-data-not-for-the-ledger'],
        ]);
        $refund = $sale->payments()->create([
            'payment_method_id' => $cash->id, 'type' => 'refund', 'status' => 'paid',
            'parent_payment_id' => $payment->id, 'amount' => 2000,
            'created_at' => '2026-11-26 10:00:00',
        ]);
        $refundEntry = $ledger->recordMembershipPayment($refund, $actor->id);

        $uncertainPayment = $sale->payments()->create([
            'payment_method_id' => $cash->id, 'type' => 'payment', 'status' => 'paid',
            'amount' => 1000, 'created_at' => '2026-11-25 10:00:00',
        ]);
        $wrongEntry = $ledger->recordMembershipPayment($uncertainPayment, $actor->id);
        $resolution = $uncertainPayment->hdmOperations()->create([
            'user_id' => $actor->id, 'transaction_type' => 'card_resolution', 'status' => 'success',
            'response' => [
                'outcome' => 'not_charged', 'previous_payment_status' => 'paid', 'resolved_at' => '2026-11-27 10:00:00',
            ],
        ]);
        $correction = $ledger->reverseUnchargedMembershipPayment($uncertainPayment, $resolution);
        $uncertainPayment->update(['status' => 'cancelled']);

        $otherGym = Gym::query()->create(['name' => 'Other gym']);
        $forged = FinancialTransaction::query()->create([
            'gym_id' => $otherGym->id, 'source_type' => 'membership_plan_payment', 'source_id' => $payment->id,
            'financial_category_id' => $income->financial_category_id, 'payment_method_id' => $cash->id,
            'direction' => 'income', 'amount' => 99, 'status' => 'posted', 'occurred_at' => '2026-11-28 10:00:00',
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $url = '/en/finance?direction=expense&start_date=2026-11-26';
        $this->actingAs($actor)->get($url)->assertOk()->assertInertia(function (AssertableInertia $page) use (
            $sale, $income, $payment, $receipt, $refund, $refundEntry, $correction, $wrongEntry
        ): void {
            $path = 'transactions.data.0.membership_sale_details';

            $page->component('Finance/Index')
                ->has('transactions.data', 2)
                ->where('transactions.data.0.id', $correction->id)
                ->where('transactions.data.1.id', $refundEntry->id)
                ->where('transactions.data.1.membership_sale_details.id', $sale->id)
                ->has('transactions.data.1.membership_sale_details.history', 4)
                ->where($path.'.id', $sale->id)
                ->where($path.'.plan', 'Monthly membership')
                ->where($path.'.customer', 'Ani Member')
                ->where($path.'.customer_id', $sale->person_id)
                ->missing($path.'.customer_phone')
                ->missing($path.'.customer_email')
                ->missing($path.'.gym')
                ->missing($path.'.sold_at')
                ->missing($path.'.memberships.0.start_date')
                ->where($path.'.memberships.0.trainer', 'Owner User')
                ->where($path.'.pricing.paid', 12000)
                ->where($path.'.pricing.refunded', 2000)
                ->where($path.'.pricing.remaining', 20000)
                ->has($path.'.history', 4)
                ->where($path.'.history.0.transaction_id', $correction->id)
                ->where($path.'.history.0.reversal_of_id', $wrongEntry->id)
                ->where($path.'.history.1.payment_id', $refund->id)
                ->where($path.'.history.1.parent_payment_id', $payment->id)
                ->where($path.'.history.1.transaction_id', $refundEntry->id)
                ->where($path.'.history.3.transaction_id', $income->id)
                ->where($path.'.history.3.recorded_by', 'Owner User')
                ->where($path.'.history.3.receipts.0.id', $receipt->id)
                ->missing($path.'.history.3.receipts.0.request')
                ->etc();
        });

        $categoryId = $income->financial_category_id;
        $filter = ['category_id' => $categoryId, 'person_id' => $customer->id];
        $this->get('/en/finance?'.http_build_query($filter))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->has('transactions.data', 3)
                ->where('selectedCustomer.id', $customer->id)
                ->where('selectedCustomer.name', 'Ani Member')
                ->where('transactions.data.0.id', $correction->id)
                ->etc());
        $report = $ledger->reportData($actor, $filter);
        $this->assertCount(3, $report['rows']);
        $this->assertContains('Ani Member', $report['filters']);

        $byName = ['category_id' => $categoryId, 'customer_search' => 'Mem Ani'];
        $this->get('/en/finance?'.http_build_query($byName))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->has('transactions.data', 3)
                ->where('filters.customer_search', 'Mem Ani')
                ->where('transactions.data.0.id', $correction->id)
                ->etc());
        $report = $ledger->reportData($actor, $byName);
        $this->assertCount(3, $report['rows']);
        $this->assertContains('Mem Ani', $report['filters']);

        $refundSearch = [
            'category_id' => $refundEntry->financial_category_id,
            'customer_search' => 'Member',
            'start_date' => '2026-11-26',
        ];
        $this->get('/en/finance?'.http_build_query($refundSearch))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->has('transactions.data', 1)
                ->where('transactions.data.0.id', $refundEntry->id)
                ->where('summary.expense', (int) $refundEntry->amount)
                ->etc());

        $this->get('/en/finance?'.http_build_query(array_replace($byName, ['customer_search' => 'Unknown'])))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('transactions.data', 0)->etc());

        $lookup = '/en/finance/customers?category_id='.$categoryId;
        $this->getJson($lookup.'&q=Ani%20Member')->assertOk()
            ->assertExactJson([['id' => $customer->id, 'name' => 'Ani Member']]);
        $this->getJson($lookup.'&gym_id='.$otherGym->id.'&q=Ani')->assertOk()->assertExactJson([]);

        $otherCategory = FinancialCategory::query()->where('code', 'manual_expense')->value('id');
        $this->getJson('/en/finance/customers?category_id='.$otherCategory)->assertOk()->assertExactJson([]);
        $this->get('/en/finance?'.http_build_query([
            'category_id' => $otherCategory,
            'person_id' => $customer->id,
            'customer_search' => 'Ani',
        ]))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->missing('filters.person_id')
                ->missing('filters.customer_search')
                ->where('selectedCustomer', null)
                ->etc());

        $this->get('/en/finance?gym_id='.$otherGym->id)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('transactions.data', 1)
            ->where('transactions.data.0.id', $forged->id)
            ->missing('transactions.data.0.membership_sale_details')
            ->etc());
    }

    protected function owner(Gym $gym): User
    {
        $role = Role::query()->firstOrCreate(
            ['name' => 'owner', 'guard_name' => 'web'],
            ['g_name' => 'owner'],
        );
        $user = User::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Owner',
            'surname' => 'User',
            'email' => Str::uuid().'@example.com',
            'password' => Hash::make('password'),
        ]);
        $user->assignRole($role);

        return $user;
    }
}
