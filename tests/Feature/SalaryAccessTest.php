<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymModule;
use App\Models\MembershipCategory;
use App\Models\MembershipPlan;
use App\Models\MembershipSale;
use App\Models\PaymentMethod;
use App\Models\Person;
use App\Models\PersonMembership;
use App\Models\SalaryPayableAssignment;
use App\Models\TrainerCommission;
use App\Models\TrainerMonthlySalary;
use App\Models\User;
use App\Services\Access\SalaryAccessService;
use App\Services\Access\GymRoleDraftService;
use App\Services\Access\GymRolePublicationService;
use App\Services\SalaryPayouts\SalaryPayoutService;
use App\Services\Trainer\TrainerService;
use App\Support\Access\GymRoleDraftSnapshot;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SalaryAccessTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;
    private Gym $other;
    private User $owner;
    private User $super;
    private User $actor;
    private PaymentMethod $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Bus::fake();
        config()->set(['sync.enabled' => false, 'permission.teams' => false]);
        $this->seed(RoleSeeder::class);
        $this->gym = Gym::query()->create(['name' => 'Salary gym']);
        $this->other = Gym::query()->create(['name' => 'Other salary gym']);
        $this->owner = User::factory()->create(['gym_id' => null, 'active' => true]);
        $this->owner->assignRole('owner');
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            foreach (['staff', 'salaries', 'trainers'] as $module) GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => $module, 'enabled' => true]);
        }
        $this->maintenance(true);
        config()->set('permission.teams', true);
        app(PermissionRegistrar::class)->teams = true;
        foreach ([$this->gym, $this->other] as $gym) {
            $publisher = app(GymRolePublicationService::class);
            $publisher->publish($gym->uuid, $publisher->plan($gym->uuid)['fingerprint']);
        }
        $this->super = $this->employee('super_admin');
        $this->actor = $this->employee('admin');
        $this->cash = PaymentMethod::query()->create(['slug' => 'cash']);
        $this->maintenance(false);
        $this->actingAs($this->actor);
    }

    protected function tearDown(): void
    {
        config()->set('permission.teams', false);
        app(PermissionRegistrar::class)->teams = false;
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        parent::tearDown();
    }

    public function test_editor_exposes_six_translated_salary_permissions_without_new_grants(): void
    {
        $before = $this->state();
        foreach (['en', 'ru', 'hy'] as $locale) {
            $this->actingAs($this->super)->get('/'.$locale.'/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
                ->has('permissions', 61)->where('permissions', function ($rows) {
                    $rows = collect($rows)->where('module', 'salaries');
                    return $rows->pluck('key')->values()->all() === array_values(SalaryAccessService::PERMISSIONS)
                        && $rows->every(fn ($row) => $row['label'] !== $row['key']);
                })->where('salaryCapabilities', $this->caps())->etc());
        }
        $this->assertSame($before, $this->state());
        $this->assertSame(['staff'], config('access_role_template.modules'));
    }

    public function test_role_without_salary_permissions_cannot_read_or_mutate_any_salary_endpoint(): void
    {
        [$salary, $assignment, , $trainer] = $this->fixture();
        $payout = $this->payAsOwner($assignment, 100);
        $before = $this->state();
        foreach (['salary-payouts', 'salary-payouts/export', 'trainer/my-salaries', 'trainer/'.$trainer->id.'/salary'] as $path) $this->get('/en/'.$path)->assertForbidden();
        $this->postJson('/en/salary-payouts', $this->payment($assignment))->assertForbidden();
        $this->patchJson('/en/salary-payouts/'.$payout->id.'/void', ['reason' => 'Blocked'])->assertForbidden();
        $this->postJson('/en/salary-payouts/'.$payout->id.'/refund', $this->refund($payout))->assertForbidden();
        $this->postJson('/en/salary-payouts/assignments/'.$assignment->id.'/transfer', ['amount' => 100])->assertForbidden();
        $this->patchJson('/en/trainer/'.$trainer->id.'/salary/status', ['salary_ids' => [$salary->id], 'action' => 'cancel'])->assertForbidden();
        $this->patchJson('/en/trainer/'.$trainer->id.'/salary/transfer', ['salary_id' => $salary->id])->assertForbidden();
        $this->assertSame($before, $this->state());
    }

    public function test_view_only_scopes_summaries_history_exports_and_dropdowns_to_the_persisted_gym(): void
    {
        [, $own] = $this->fixture();
        [, $foreign, , $foreignPayee] = $this->fixture($this->other);
        $this->payAsOwner($own, 100, 'Own salary payment');
        $this->payAsOwner($foreign, 100, 'Foreign salary payment');
        $this->grant(['salaries.view']);
        $this->get('/en/salary-payouts?gym_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('payables.data', 1)->where('payables.data.0.id', $own->id)->has('payouts.data', 1)
            ->where('summary.payable_amount', 900)->where('historySummary.paid_amount', 100)
            ->where('filterOptions.payees', fn ($rows) => ! collect($rows)->contains('value', $foreignPayee->id))
            ->where('salaryCapabilities', $this->caps(['view']))->etc());
        $export = $this->get('/en/salary-payouts/export?gym_id='.$this->other->id)->assertOk()->streamedContent();
        $this->assertStringContainsString('Own salary payment', $export);
        $this->assertStringNotContainsString('Foreign salary payment', $export);
        $this->postJson('/en/salary-payouts', $this->payment($own))->assertForbidden();
    }

    public function test_own_salary_permission_cannot_select_other_payees_gyms_or_money_actions(): void
    {
        [, $own] = $this->fixture(payee: $this->actor);
        [, $other] = $this->fixture();
        [, $foreign] = $this->fixture($this->other, $this->actor);
        $this->payAsOwner($own, 100, 'Own private payout');
        $this->payAsOwner($other, 100, 'Another private payout');
        $this->payAsOwner($foreign, 100, 'Foreign private payout');
        $this->grant(['salaries.view_own']);
        $this->get('/en/salary-payouts?gym_id='.$this->other->id.'&payee_id='.$other->payee_id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('payables.data', 1)->where('payables.data.0.id', $own->id)->has('payouts.data', 1)
            ->where('filters.payee_id', $this->actor->id)->where('filters.gym_id', $this->gym->id)
            ->where('summary.payable_amount', 900)->has('filterOptions.payees', 1)
            ->where('filterOptions.payees.0.value', $this->actor->id)->where('salaryCapabilities', $this->caps(['own']))->etc());
        $content = $this->get('/en/salary-payouts/export?payee_id='.$other->payee_id)->assertOk()->streamedContent();
        $this->assertStringContainsString('Own private payout', $content);
        $this->assertStringNotContainsString('Another private payout', $content);
        $this->assertStringNotContainsString('Foreign private payout', $content);
        $this->postJson('/en/salary-payouts', $this->payment($own))->assertForbidden();
    }

    public function test_payment_requires_general_view_and_preserves_partial_balance_and_duplicate_protection(): void
    {
        [, $assignment] = $this->fixture();
        $this->grant(['salaries.pay', 'salaries.view_own']);
        $this->postJson('/en/salary-payouts', $this->payment($assignment, 400))->assertForbidden();
        $this->grant(['salaries.view', 'salaries.pay']);
        $this->post('/en/salary-payouts', $this->payment($assignment, 400))->assertRedirect();
        $this->assertEquals(600, $assignment->fresh()->available_amount);
        $payout = \App\Models\SalaryPayout::query()->sole();
        $this->assertEquals(400, $payout->amount);
        $this->assertSame($this->actor->id, $payout->paid_by);
        $before = $this->state();
        $this->postJson('/en/salary-payouts', $this->payment($assignment, 700))->assertUnprocessable();
        $this->patchJson('/en/salary-payouts/'.$payout->id.'/void', ['reason' => 'Blocked'])->assertForbidden();
        $this->postJson('/en/salary-payouts/'.$payout->id.'/refund', $this->refund($payout))->assertForbidden();
        $this->assertSame($before, $this->state());
        $this->post('/en/salary-payouts', $this->payment($assignment, 600))->assertRedirect();
        $this->assertEquals(0, $assignment->fresh()->available_amount);
        $before = $this->state();
        $this->postJson('/en/salary-payouts', $this->payment($assignment, 100))->assertUnprocessable();
        $this->assertSame($before, $this->state());
    }

    public function test_refund_permission_is_independent_of_void_and_preserves_refundable_balance(): void
    {
        [, $assignment] = $this->fixture();
        $payout = $this->payAsOwner($assignment, 600);
        $this->grant(['salaries.view', 'salaries.refund']);
        $this->post('/en/salary-payouts/'.$payout->id.'/refund', $this->refund($payout, 200))->assertRedirect();
        $this->assertEquals(600, $assignment->fresh()->available_amount);
        $this->assertDatabaseHas('salary_payout_refunds', ['salary_payout_id' => $payout->id, 'amount' => 200]);
        $before = $this->state();
        $this->postJson('/en/salary-payouts/'.$payout->id.'/refund', $this->refund($payout, 500))->assertUnprocessable();
        $this->patchJson('/en/salary-payouts/'.$payout->id.'/void', ['reason' => 'Blocked'])->assertForbidden();
        $this->assertSame($before, $this->state());
    }

    public function test_void_permission_does_not_require_refund_permission_and_keeps_payout_history(): void
    {
        [, $assignment] = $this->fixture();
        $payout = $this->payAsOwner($assignment, 600);
        $this->grant(['salaries.view', 'salaries.void']);
        $this->postJson('/en/salary-payouts/'.$payout->id.'/refund', $this->refund($payout))->assertForbidden();
        $this->patch('/en/salary-payouts/'.$payout->id.'/void', ['reason' => 'Correction'])->assertRedirect();
        $this->assertSame('voided', $payout->fresh()->status);
        $this->assertEquals(1000, $assignment->fresh()->available_amount);
        $this->assertDatabaseCount('salary_payouts', 1);
        $this->assertDatabaseHas('salary_payout_refunds', ['salary_payout_id' => $payout->id, 'amount' => 600]);
        $before = $this->state();
        $this->patchJson('/en/salary-payouts/'.$payout->id.'/void', ['reason' => 'Again'])->assertUnprocessable();
        $this->assertSame($before, $this->state());
    }

    public function test_foreign_records_and_mixed_payments_are_rejected_before_any_money_changes(): void
    {
        [, $own] = $this->fixture();
        [, $foreign] = $this->fixture($this->other);
        $payout = $this->payAsOwner($foreign, 100);
        $this->grant(array_values(SalaryAccessService::PERMISSIONS));
        $before = $this->state();
        $this->postJson('/en/salary-payouts', $this->payment($foreign))->assertForbidden();
        $this->postJson('/en/salary-payouts', [...$this->payment($own), 'items' => [['id' => $own->id, 'amount' => 100], ['id' => $foreign->id, 'amount' => 100]]])->assertUnprocessable();
        $this->postJson('/en/salary-payouts/'.$payout->id.'/refund', $this->refund($payout))->assertForbidden();
        $this->patchJson('/en/salary-payouts/'.$payout->id.'/void', ['reason' => 'Foreign'])->assertForbidden();
        $this->postJson('/en/salary-payouts/assignments/'.$foreign->id.'/transfer', ['amount' => 100])->assertForbidden();
        $this->assertSame($before, $this->state());
        // Submitted/stale model attributes cannot replace the locked payout's real gym.
        $payout->gym_id = $this->gym->id;
        try {
            app(SalaryPayoutService::class)->void($this->actor, $payout, 'Stale');
            $this->fail('Expected real gym authorization.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame($before, $this->state());
        // A malformed local assignment must not authorize payment against a foreign source.
        DB::table('salary_payable_assignments')->where('id', $foreign->id)->update(['gym_id' => $this->gym->id]);
        $before = $this->state();
        $this->postJson('/en/salary-payouts', $this->payment($foreign))->assertForbidden();
        $this->assertSame($before, $this->state());
    }

    public function test_transfer_permission_moves_only_unpaid_amount_to_a_trainer_in_the_same_gym(): void
    {
        [, $assignment, $membership] = $this->fixture();
        $target = $this->employee('trainer');
        $membership->update(['trainer_id' => $target->id]);
        TrainerCommission::query()->create(['trainer_id' => $target->id, 'membership_sale_id' => $membership->membership_sale_id,
            'person_membership_id' => $membership->id, 'salary_type' => 'fixed', 'salary_value' => 0, 'salary_amount' => 0, 'status' => 'paid']);
        $this->grant(['salaries.view', 'salaries.transfer']);
        $this->post('/en/salary-payouts/assignments/'.$assignment->id.'/transfer', ['amount' => 200, 'reason' => 'Trainer changed'])->assertRedirect();
        $this->assertEquals(800, $assignment->fresh()->available_amount);
        $this->assertDatabaseHas('salary_payable_assignments', ['parent_assignment_id' => $assignment->id, 'payee_id' => $target->id, 'available_amount' => 200]);
        $foreign = $this->employee('trainer', $this->other);
        $membership->update(['trainer_id' => $foreign->id]);
        $before = $this->state();
        $this->postJson('/en/salary-payouts/assignments/'.$assignment->id.'/transfer', ['amount' => 100])->assertForbidden();
        $this->assertSame($before, $this->state());
    }

    public function test_trainer_can_read_only_own_salary_without_trainer_management_access(): void
    {
        $trainer = $this->employee('trainer');
        [$own] = $this->fixture(payee: $trainer);
        [, , , $otherTrainer] = $this->fixture();
        [$foreign] = $this->fixture($this->other, $trainer);
        $this->grant(['salaries.view_own'], 'trainer');
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'trainers')->update(['enabled' => false]);
        $this->actingAs($trainer)->get('/en/trainer/my-salaries')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('salaries.data', 1)->where('salaries.data.0.id', $own->id)->etc());
        $this->get('/en/trainer/'.$trainer->id.'/salary')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('trainer.trainer_commissions', 1)->etc());
        $this->get('/en/trainer/'.$otherTrainer->id.'/salary')->assertForbidden();
        $this->get('/en/trainer')->assertForbidden();
        $this->patchJson('/en/trainer/'.$trainer->id.'/salary/status', ['salary_ids' => [$own->id], 'action' => 'cancel'])->assertForbidden();
    }

    public function test_trainer_profile_does_not_return_financial_relations_without_salary_permission(): void
    {
        [, , , $trainer] = $this->fixture();
        $this->grant(['trainers.access']);
        $this->get('/en/trainer/'.$trainer->id.'/profile')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->missing('trainer.trainer_commissions')->missing('trainer.trainer_monthly_salaries')
            ->where('canViewTrainerSalary', false)->etc());
    }

    public function test_cancelling_trainer_accruals_is_atomic_and_cancelled_sources_cannot_be_paid(): void
    {
        [$salary, $assignment, , $trainer] = $this->fixture();
        [$foreign] = $this->fixture($this->other, $trainer);
        $this->grant(['salaries.view', 'salaries.void', 'salaries.pay']);
        $before = $this->state();
        $this->patchJson('/en/trainer/'.$trainer->id.'/salary/status', ['salary_ids' => [$salary->id, $foreign->id], 'action' => 'cancel'])->assertForbidden();
        $this->assertSame($before, $this->state());
        $this->patch('/en/trainer/'.$trainer->id.'/salary/status', ['salary_ids' => [$salary->id], 'action' => 'cancel'])->assertRedirect();
        $this->assertSame('cancel', $salary->fresh()->status);
        $before = $this->state();
        $this->postJson('/en/salary-payouts', $this->payment($assignment))->assertUnprocessable();
        $this->assertSame($before, $this->state());
    }

    public function test_disabled_module_dependencies_and_revoked_identity_reject_reads_and_writes(): void
    {
        [, $assignment] = $this->fixture();
        $this->grant(array_values(SalaryAccessService::PERMISSIONS));
        $this->get('/en/salary-payouts')->assertOk();
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'staff')->update(['enabled' => false]);
        $before = $this->state();
        $this->get('/en/salary-payouts')->assertForbidden();
        $this->postJson('/en/salary-payouts', $this->payment($assignment))->assertForbidden();
        $draft = $this->draft();
        $this->actingAs($this->super)->patchJson('/en/gym/'.$this->gym->id.'/roles', ['draft_uuid' => $draft['uuid'], 'version' => $draft['version'],
            'roles' => ['admin' => array_values(array_diff($draft['roles']['admin']['permissions'], ['salaries.pay']))]])->assertUnprocessable();
        $this->assertSame($before, $this->state());
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'staff')->update(['enabled' => true]);
        $this->grant([]);
        $this->actingAs($this->actor)->get('/en/salary-payouts')->assertForbidden();
        $this->grant(['salaries.view']);
        $this->actor->gym_id = $this->other->id;
        $this->assertSame($this->gym->id, app(SalaryPayoutService::class)->pageData($this->actor)['filters']['gym_id']);
        User::query()->whereKey($this->actor->id)->update(['active' => false]);
        $this->assertSame($this->caps(), app(SalaryAccessService::class)->capabilities($this->actor));
    }

    public function test_owner_reads_all_gyms_and_stale_owner_roles_cannot_keep_access(): void
    {
        $this->fixture();
        $this->fixture($this->other);
        $this->actingAs($this->owner)->get('/en/salary-payouts')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('payables.data', 2)->etc());
        $this->owner->load('roles');
        DB::table('model_has_roles')->where('model_id', $this->owner->id)->where('model_type', $this->owner->getMorphClass())->delete();
        $this->get('/en/salary-payouts')->assertForbidden();
    }

    private function fixture(?Gym $gym = null, ?User $payee = null): array
    {
        $gym ??= $this->gym;
        $payee ??= $this->employee('trainer', $gym);
        $category = MembershipCategory::query()->create(['gym_id' => $gym->id, 'slug' => 'salary-'.Str::uuid(), 'active' => true]);
        $plan = MembershipPlan::query()->create(['gym_id' => $gym->id, 'membership_category_id' => $category->id,
            'price' => 10000, 'duration_type' => 'month', 'duration_value' => 1, 'active' => true]);
        $person = Person::query()->create(['name' => 'Salary client', 'surname' => 'Test', 'email' => Str::uuid().'@example.test',
            'phone' => (string) Str::uuid(), 'password' => 'password']);
        $sale = MembershipSale::query()->create(['gym_id' => $gym->id, 'is_hdm' => true, 'user_id' => $payee->id,
            'person_id' => $person->id, 'membership_plan_id' => $plan->id, 'total_price' => 10000, 'final_price' => 10000,
            'payment_status' => 'paid', 'sold_at' => now()->subDay()]);
        $membership = PersonMembership::query()->create(['gym_id' => $gym->id, 'membership_sale_id' => $sale->id,
            'user_id' => $payee->id, 'person_id' => $person->id, 'membership_plan_id' => $plan->id, 'trainer_id' => $payee->id,
            'status' => 'active', 'start_date' => now()->subDay(), 'end_date' => now()->addMonth()]);
        $commission = TrainerCommission::query()->create(['trainer_id' => $payee->id, 'membership_sale_id' => $sale->id,
            'person_membership_id' => $membership->id, 'salary_type' => 'fixed', 'salary_value' => 1000, 'salary_amount' => 1000, 'status' => 'pending']);
        $salary = TrainerMonthlySalary::query()->create(['trainer_id' => $payee->id, 'person_membership_id' => $membership->id,
            'trainer_commission_id' => $commission->id, 'salary_month' => now()->startOfMonth(), 'price' => 1000, 'status' => 'pending']);
        $assignment = SalaryPayableAssignment::query()->create(['gym_id' => $gym->id, 'payee_id' => $payee->id,
            'source_type' => 'trainer_monthly_salary', 'trainer_monthly_salary_id' => $salary->id,
            'trainer_commission_id' => $commission->id, 'root_key' => 'trainer:'.$salary->id, 'amount' => 1000, 'available_amount' => 1000]);
        return [$salary, $assignment, $membership, $payee, $commission];
    }

    private function payAsOwner(SalaryPayableAssignment $assignment, float $amount, string $notes = 'Owner fixture'): \App\Models\SalaryPayout
    {
        return app(SalaryPayoutService::class)->pay($this->owner, [...$this->payment($assignment, $amount), 'notes' => $notes]);
    }
    private function payment(SalaryPayableAssignment $assignment, float $amount = 100): array
    {
        return ['items' => [['id' => $assignment->id, 'amount' => $amount]], 'payment_method_id' => $this->cash->id];
    }
    private function refund(\App\Models\SalaryPayout $payout, float $amount = 100): array
    {
        return ['payout_item_id' => $payout->items()->sole()->id, 'amount' => $amount,
            'payment_method_id' => $this->cash->id, 'reason' => 'Correction'];
    }
    private function caps(array $allowed = []): array
    {
        $caps = array_fill_keys(array_keys(SalaryAccessService::PERMISSIONS), false);
        foreach ($allowed as $key) $caps[$key] = true;
        return [...$caps, 'read' => $caps['view'] || $caps['own']];
    }
    private function grant(array $permissions, string $role = 'admin'): void
    {
        $draft = $this->draft();
        $other = array_values(array_diff($draft['roles'][$role]['permissions'], array_values(SalaryAccessService::PERMISSIONS)));
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'],
            [$role => [...$other, ...$permissions]], $draft['uuid']);
    }
    private function draft(): array
    {
        return app(GymRoleDraftSnapshot::class)->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole());
    }
    private function state(): string
    {
        return json_encode(array_map(fn ($table) => DB::table($table)->get(), ['salary_payouts', 'salary_payout_items',
            'salary_payout_refunds', 'salary_payout_refund_items', 'salary_payable_assignments', 'salary_payable_transfers',
            'trainer_monthly_salaries', 'trainer_commissions', 'financial_transactions', 'gym_modules', 'gym_role_drafts',
            'gym_role_publications', 'roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'activity_logs']), JSON_THROW_ON_ERROR);
    }
    private function employee(string $role, ?Gym $gym = null): User
    {
        $gym ??= $this->gym;
        $user = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $roleId = DB::table('roles')->where('team_id', $gym->id)->where('name', $role)->value('id');
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $gym->id]);
        return $user;
    }
    private function maintenance(bool $active): void
    {
        $mode = Mockery::mock(MaintenanceMode::class);
        $mode->shouldReceive('active')->andReturn($active);
        $this->app->instance(MaintenanceMode::class, $mode);
    }
}
