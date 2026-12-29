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

class ReportAccessTest extends TestCase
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
            foreach (['staff', 'salaries', 'members', 'memberships', 'sales_reports', 'salary_reports'] as $module) GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => $module, 'enabled' => true]);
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


    public function test_editor_has_one_translated_permission_per_report_module_without_writes_or_grants(): void
    {
        $before = $this->state();
        foreach (['en', 'hy', 'ru'] as $locale) {
            $this->actingAs($this->super)->get('/'.$locale.'/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
                ->has('permissions', 70)->where('permissions', function ($rows) {
                    foreach (['sales_reports' => 'reports.sales.view', 'salary_reports' => 'reports.salaries.view'] as $module => $key) {
                        $items = collect($rows)->where('module', $module);
                        if ($items->count() !== 1 || $items->first()['key'] !== $key || $items->first()['label'] === $key) return false;
                    }
                    return true;
                })->where('sectionCapabilities.sales_reports', false)->where('sectionCapabilities.salary_reports', false)->etc());
        }
        $this->assertSame($before, $this->state());
        $this->assertSame(['staff'], config('access_role_template.modules'));
    }

    public function test_legacy_role_without_report_grants_cannot_open_pages_exports_or_redirects(): void
    {
        $this->fixture();
        $before = $this->state();
        foreach (self::PATHS as $path) {
            $this->get('/en/reports/'.$path)->assertForbidden();
            $this->get('/en/reports/'.$path.'/export')->assertForbidden();
        }
        $this->assertSame($before, $this->state());
    }

    public function test_sales_view_permission_scopes_rows_totals_exports_and_ignores_foreign_gym_input(): void
    {
        $own = $this->fixture(); $foreign = $this->fixture($this->other);
        $this->grant(['reports.sales.view']);
        $before = $this->state();
        $this->get('/en/reports/membership-sales?gym_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('sales.data', 1)->where('sales.data.0.id', $own['sale']->id)
            ->where('summary.sold_memberships_count', 1)->where('summary.total_amount', 10000)
            ->where('sectionCapabilities.sales_reports', true)->where('sectionCapabilities.salary_reports', false)->etc());
        $content = $this->get('/en/reports/membership-sales/export?gym_id='.$this->other->id)->assertOk()->streamedContent();
        $this->assertStringContainsString($own['person']->name, $content);
        $this->assertStringNotContainsString($foreign['person']->name, $content);
        $this->get('/en/reports/trainer-commissions')->assertForbidden();
        $this->assertSame($before, $this->state());
    }

    public function test_all_sales_totals_match_visible_refunds_for_payments_on_older_sales(): void
    {
        $own = $this->fixture();
        $foreign = $this->fixture($this->other);
        $this->grant(['reports.sales.view']);
        $previousMonth = now()->subMonthNoOverflow();

        foreach ([$own, $foreign] as $record) {
            $record['sale']->update(['sold_at' => $previousMonth]);
            foreach ([['payment', 10000, $previousMonth], ['payment', 2000, now()], ['refund', 500, now()]] as [$type, $amount, $date]) {
                $record['sale']->payments()->create([
                    'payment_method_id' => $this->cash->id,
                    'type' => $type,
                    'status' => 'paid',
                    'amount' => $amount,
                    'created_at' => $date,
                ]);
            }
        }

        $url = '/en/reports/membership-sales?per_page=all';
        $this->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('sales.selected_size', 'all')->has('sales.data', 1)->where('sales.data.0.id', $own['sale']->id)
            ->where('summary.sold_memberships_count', 0)->where('summary.gross_paid_amount', 2000)
            ->where('summary.refunded_amount', 500)->where('summary.paid_amount', 1500)
            ->where('totals.refund_due_amount', 1500)->where('summary.refund_due_amount', 1500)->etc());

        $own['membership']->update(['status' => 'cancelled']);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('totals.refund_due_amount', 11500)->where('summary.refund_due_amount', 11500)->etc());
    }

    public function test_salary_report_permission_scopes_all_three_reports_options_totals_and_exports(): void
    {
        $own = $this->fixture(); $foreign = $this->fixture($this->other);
        $this->grant(['reports.salaries.view']);
        $before = $this->state();
        foreach (['trainer-commissions' => ['commissions', 'commission', 'trainers'],
            'trainer-monthly-salaries' => ['salaries', 'assignment', 'trainers'],
            'salesperson-commissions' => ['commissions', 'salespersonCommission', 'salespeople']] as $path => [$rows, $record, $options]) {
            $this->get('/en/reports/'.$path.'?gym_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p) => $p
                ->has($rows.'.data', 1)->where($rows.'.data.0.id', $own[$record]->id)
                ->has('filterOptions.'.$options, 1)->where('sectionCapabilities.salary_reports', true)->etc());
            $content = $this->get('/en/reports/'.$path.'/export?gym_id='.$this->other->id)->assertOk()->streamedContent();
            $this->assertStringContainsString($own['person']->name, $content);
            $this->assertStringNotContainsString($foreign['person']->name, $content);
        }
        $trainer = app(\App\Services\Reports\TrainerCommissionsReportService::class)->report($this->actor);
        $this->assertSame(1000.0, $trainer['summary']['total_commission_amount']);
        $monthly = app(\App\Services\Reports\TrainerMonthlySalariesReportService::class)->report($this->actor);
        $this->assertSame(1000.0, $monthly['summary']['total_price']);
        $salesperson = app(\App\Services\Reports\SalespersonCommissionsReportService::class)->report($this->actor);
        $this->assertSame(500.0, $salesperson['summary']['total_commission_amount']);
        $this->assertSame([$own['plan']->id], $trainer['filterOptions']['membershipPlans']->pluck('value')->all());
        $this->get('/en/reports/membership-sales')->assertForbidden();
        $this->get('/en/salary-payouts')->assertForbidden();
        $this->assertSame($before, $this->state());
    }

    public function test_foreign_filter_ids_only_narrow_results_and_never_open_foreign_rows(): void
    {
        $this->fixture(); $foreign = $this->fixture($this->other);
        $this->grant(['reports.salaries.view']);
        foreach (['trainer-commissions' => ['commissions', 'trainer_id', 'payee'],
            'trainer-monthly-salaries' => ['salaries', 'trainer_id', 'payee'],
            'salesperson-commissions' => ['commissions', 'salesperson_id', 'salesperson']] as $path => [$rows, $filter, $who]) {
            $query = '?'.$filter.'='.$foreign[$who]->id.'&gym_id='.$this->other->id;
            $this->get('/en/reports/'.$path.$query)->assertOk()->assertInertia(fn (Assert $p) => $p->has($rows.'.data', 0)->etc());
            $content = $this->get('/en/reports/'.$path.'/export'.$query)->assertOk()->streamedContent();
            $this->assertStringNotContainsString($foreign['person']->name, $content);
        }
    }

    public function test_hidden_export_keys_alone_do_not_open_any_report(): void
    {
        $this->grant(['reports.sales.export', 'reports.salaries.export']);
        foreach (self::PATHS as $path) {
            $this->get('/en/reports/'.$path)->assertForbidden();
            $this->get('/en/reports/'.$path.'/export')->assertForbidden();
        }
    }

    public function test_own_salary_permission_does_not_open_gym_reports(): void
    {
        $this->grant(['salaries.view_own']);
        $this->get('/en/salary-payouts')->assertOk();
        foreach (['commissions', 'trainer-commissions', 'trainer-monthly-salaries', 'salesperson-commissions'] as $path) {
            $this->get('/en/reports/'.$path)->assertForbidden();
            $this->get('/en/reports/'.$path.'/export')->assertForbidden();
        }
    }

    public function test_disabling_module_or_dependency_revokes_access_and_blocks_direct_role_edits(): void
    {
        $this->grant(['reports.sales.view', 'reports.salaries.view']);
        foreach (['sales_reports', 'memberships', 'members', 'salary_reports', 'salaries', 'staff'] as $module) {
            $sales = in_array($module, ['sales_reports', 'memberships', 'members'], true);
            $path = $sales ? 'membership-sales' : 'trainer-commissions';
            $key = $sales ? 'reports.sales.view' : 'reports.salaries.view';
            $flag = GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', $module)->sole();
            $flag->update(['enabled' => false]);
            $before = $this->state();
            $this->actingAs($this->actor)->get('/en/reports/'.$path)->assertForbidden();
            $this->get('/en/reports/'.$path.'/export')->assertForbidden();
            $draft = $this->draft();
            $this->actingAs($this->super)->patchJson('/en/gym/'.$this->gym->id.'/roles', [
                'version' => $draft['version'], 'draft_uuid' => $draft['uuid'],
                'roles' => ['admin' => array_values(array_diff($draft['roles']['admin']['permissions'], [$key]))],
            ])->assertUnprocessable()->assertJsonValidationErrors('roles.admin');
            $this->assertSame($before, $this->state());
            $flag->update(['enabled' => true]);
            $this->actingAs($this->actor)->get('/en/reports/'.$path)->assertOk();
        }
    }

    public function test_revoked_grants_and_inactive_identity_apply_on_the_next_request(): void
    {
        $this->grant(['reports.sales.view', 'reports.salaries.view']);
        $this->actor->load('roles', 'permissions');
        $this->get('/en/reports/membership-sales')->assertOk();
        $this->grant([]);
        foreach (self::PATHS as $path) $this->get('/en/reports/'.$path)->assertForbidden();
        $this->grant(['reports.sales.view']);
        DB::table('users')->where('id', $this->actor->id)->update(['active' => false]);
        $this->get('/en/reports/membership-sales')->assertForbidden();
    }

    public function test_direct_services_use_persisted_gym_and_reject_forged_or_moved_identity(): void
    {
        $own = $this->fixture(); $foreign = $this->fixture($this->other);
        $this->grant(['reports.sales.view', 'reports.salaries.view']);
        $this->actor->gym_id = $this->other->id;
        $sales = app(\App\Services\Reports\MembershipSalesReportService::class)->report($this->actor, []);
        $this->assertSame([$own['sale']->id], $sales['sales']->getCollection()->pluck('id')->all());
        $monthly = app(\App\Services\Reports\TrainerMonthlySalariesReportService::class)->exportData($this->actor);
        $this->assertSame([$own['assignment']->id], $monthly['rows']->pluck('id')->all());
        DB::table('users')->where('id', $this->actor->id)->update(['gym_id' => $this->other->id]);
        try {
            app(\App\Services\Reports\MembershipSalesReportService::class)->report($this->actor, []);
            $this->fail('Assignments from the old gym must not authorize the persisted new gym.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
    }

    public function test_legacy_commission_urls_keep_redirects_but_require_salary_report_access(): void
    {
        $this->grant(['reports.salaries.view']);
        $this->get('/en/reports/commissions?tab=salesperson&status=pending')
            ->assertRedirect(route('reports.salesperson-commissions', ['locale' => 'en', 'status' => 'pending']));
        $this->get('/en/reports/commissions/export?tab=trainer')
            ->assertRedirect(route('reports.trainer-commissions.export', ['locale' => 'en']));
        $this->grant([]);
        $this->get('/en/reports/commissions?tab=salesperson')->assertForbidden();
    }

    public function test_global_owner_reads_all_gyms_and_cached_owner_removal_takes_effect(): void
    {
        $this->fixture(); $this->fixture($this->other);
        GymModule::query()->update(['enabled' => false]);
        $this->actingAs($this->owner);
        foreach (['membership-sales' => 'sales', 'trainer-commissions' => 'commissions',
            'trainer-monthly-salaries' => 'salaries', 'salesperson-commissions' => 'commissions'] as $path => $rows) {
            $this->get('/en/reports/'.$path)->assertOk()->assertInertia(fn (Assert $p) => $p->has($rows.'.data', 2)->etc());
            $this->get('/en/reports/'.$path.'/export')->assertOk();
        }
        $this->owner->load('roles');
        DB::table('model_has_roles')->where('model_id', $this->owner->id)->where('model_type', $this->owner->getMorphClass())->delete();
        $this->get('/en/reports/membership-sales')->assertForbidden();
    }

    public function test_monthly_assignment_cannot_expose_a_foreign_source_through_local_gym_id(): void
    {
        $foreign = $this->fixture($this->other);
        $foreign['assignment']->update(['gym_id' => $this->gym->id]);
        $this->grant(['reports.salaries.view']);
        $this->get('/en/reports/trainer-monthly-salaries')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('salaries.data', 0)->has('filterOptions.trainers', 0)->etc());
        $content = $this->get('/en/reports/trainer-monthly-salaries/export')->assertOk()->streamedContent();
        $this->assertStringNotContainsString($foreign['person']->name, $content);
    }

    private const PATHS = ['membership-sales', 'commissions', 'trainer-commissions', 'trainer-monthly-salaries', 'salesperson-commissions'];

    private function grant(array $permissions): void
    {
        $draft = $this->draft();
        $other = array_values(array_diff($draft['roles']['admin']['permissions'], [
            'reports.sales.view', 'reports.sales.export', 'reports.salaries.view', 'reports.salaries.export', 'salaries.view_own',
        ]));
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'],
            ['admin' => [...$other, ...$permissions]], $draft['uuid']);
        $this->actingAs($this->actor);
    }
    private function fixture(?Gym $gym = null, ?User $payee = null): array
    {
        $gym ??= $this->gym;
        $payee ??= $this->employee('trainer', $gym);
        $category = MembershipCategory::query()->create(['gym_id' => $gym->id, 'slug' => 'salary-'.Str::uuid(), 'active' => true]);
        $plan = MembershipPlan::query()->create(['gym_id' => $gym->id, 'membership_category_id' => $category->id,
            'price' => 10000, 'duration_type' => 'month', 'duration_value' => 1, 'active' => true]);
        $person = Person::query()->create(['name' => 'Client-'.$gym->id, 'surname' => 'Test', 'email' => Str::uuid().'@example.test',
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
        $salesperson = $this->employee('sales_manager', $gym);
        $salespersonCommission = \App\Models\SalespersonCommission::query()->create(['salesperson_id' => $salesperson->id,
            'membership_sale_id' => $sale->id, 'person_membership_id' => $membership->id, 'membership_plan_id' => $plan->id,
            'salary_type' => 'fixed', 'salary_value' => 500, 'salary_amount' => 500, 'sale_amount' => 10000, 'status' => 'pending']);
        SalaryPayableAssignment::query()->create(['gym_id' => $gym->id, 'payee_id' => $salesperson->id,
            'source_type' => 'salesperson_commission', 'salesperson_commission_id' => $salespersonCommission->id,
            'root_key' => 'salesperson:'.$salespersonCommission->id, 'amount' => 500, 'available_amount' => 500]);
        return compact('salary', 'assignment', 'membership', 'payee', 'commission', 'sale', 'plan', 'person', 'salesperson', 'salespersonCommission');
    }

    private function draft(): array
    {
        return app(GymRoleDraftSnapshot::class)->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole());
    }
    private function state(): string
    {
        return json_encode(array_map(fn ($table) => DB::table($table)->get(), ['salary_payouts', 'salary_payout_items',
            'salary_payout_refunds', 'salary_payout_refund_items', 'salary_payable_assignments', 'salary_payable_transfers', 'membership_sales', 'salesperson_commissions',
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
