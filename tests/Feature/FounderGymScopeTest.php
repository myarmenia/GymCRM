<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\AttendanceSheet;
use App\Models\Gym;
use App\Models\HdmCashier;
use App\Models\HdmConfig;
use App\Models\MembershipCategory;
use App\Models\MembershipPlan;
use App\Models\MembershipSale;
use App\Models\PaymentMethod;
use App\Models\Person;
use App\Models\Role;
use App\Models\SalaryPayableAssignment;
use App\Models\SalaryPayout;
use App\Models\SalespersonCommission;
use App\Models\User;
use App\Services\EntryReports\EntryReportService;
use App\Services\Reports\EntryExitReportService;
use App\Services\SalaryPayouts\SalaryPayoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FounderGymScopeTest extends TestCase
{
    use RefreshDatabase;

    public static function roleScopes(): array
    {
        return [
            'gym founder' => [['founder'], false],
            'founder and admin' => [['founder', 'admin'], false],
            'platform owner and founder' => [['founder', 'owner'], true],
        ];
    }

    #[DataProvider('roleScopes')]
    public function test_entry_reports_scope_rows_summaries_filters_details_and_exports(array $roles, bool $platform): void
    {
        [$gym, $otherGym, $local, $foreign] = $this->attendanceFixture();
        $actor = $this->actor($gym, $roles);
        $this->actingAs($actor);
        $expectedIds = $platform ? [$local->id, $foreign->id] : [$local->id];
        $service = app(EntryReportService::class);
        $page = $service->indexData([]);

        $this->assertEqualsCanonicalizing($expectedIds, collect($page['reports']->items())->pluck('id')->all());
        $this->assertSame(count($expectedIds), $page['summary']['total_count']);
        $this->assertSame($platform, $page['canSelectClient']);
        $this->assertEqualsCanonicalizing($platform ? [$gym->id, $otherGym->id] : [], collect($page['options']['clients'])->pluck('id')->all());
        $filteredIds = $platform ? [$foreign->id] : [$local->id];
        $this->assertSame($filteredIds, $service->exportRows(['client_id' => $otherGym->id])->pluck('id')->all());

        $this->get('/hy/entry-reports?client_id='.$otherGym->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('EntryReports/Index')
                ->where('canSelectClient', $platform)
                ->has('reports.data', 1)
                ->where('reports.data.0.id', $filteredIds[0])
                ->where('summary.total_count', 1));
        $this->get('/hy/entry-reports/'.$local->id)->assertOk()->assertJsonPath('id', $local->id);
        $this->get('/hy/entry-reports/'.$foreign->id)->assertStatus($platform ? 200 : 403);
        $export = $this->get('/hy/entry-reports/export?client_id='.$otherGym->id)->assertOk()->streamedContent();
        $this->assertStringContainsString($platform ? 'FOREIGN-ENTRY' : 'LOCAL-ENTRY', $export);
        $this->assertStringNotContainsString($platform ? 'LOCAL-ENTRY' : 'FOREIGN-ENTRY', $export);
    }

    #[DataProvider('roleScopes')]
    public function test_entry_exit_reports_scope_visits_current_inside_summaries_and_exports(array $roles, bool $platform): void
    {
        [$gym, $otherGym, $local, $foreign] = $this->attendanceFixture();
        $actor = $this->actor($gym, $roles);
        $this->actingAs($actor);
        $service = app(EntryExitReportService::class);
        $expectedIds = $platform ? [$local->id, $foreign->id] : [$local->id];
        $page = $service->report($actor);

        $this->assertEqualsCanonicalizing($expectedIds, collect($page['visits']->items())->pluck('id')->all());
        $this->assertSame($platform, $page['filterOptions']['canSelectClient']);
        $this->assertEqualsCanonicalizing($platform ? [$gym->id, $otherGym->id] : [], collect($page['filterOptions']['clients'])->pluck('id')->all());
        $this->assertSame(count($expectedIds), $page['summary']['total_visits_count']);
        $this->assertSame(count($expectedIds), $page['summary']['currently_inside_count']);
        $filtered = $service->exportData($actor, ['client_id' => $otherGym->id]);
        $this->assertSame($platform ? [$foreign->id] : [$local->id], $filtered['rows']->pluck('id')->all());

        $this->get('/hy/reports/entry-exit?client_id='.$otherGym->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/EntryExit')
                ->where('filterOptions.canSelectClient', $platform)
                ->has('visits.data', 1)
                ->where('visits.data.0.id', $platform ? $foreign->id : $local->id)
                ->where('summary.total_visits_count', 1)
                ->where('summary.currently_inside_count', 1));
        $export = $this->get('/hy/reports/entry-exit/export?client_id='.$otherGym->id)->assertOk()->streamedContent();
        $this->assertStringContainsString($platform ? 'FOREIGN-ENTRY' : 'LOCAL-ENTRY', $export);
        $this->assertStringNotContainsString($platform ? 'LOCAL-ENTRY' : 'FOREIGN-ENTRY', $export);
    }

    #[DataProvider('roleScopes')]
    public function test_activity_log_list_and_details_share_the_same_scope(array $roles, bool $platform): void
    {
        $gym = Gym::query()->create(['name' => 'Local gym']);
        $otherGym = Gym::query()->create(['name' => 'Foreign gym']);
        $actor = $this->actor($gym, $roles);
        $foreignActor = $this->actor($otherGym, ['admin']);
        $owner = $this->actor($gym, ['owner']);
        $local = $this->log($gym, $actor, 'local.action');
        $foreign = $this->log($otherGym, $foreignActor, 'foreign.action');
        $private = $this->log($gym, $owner, 'owner.private', ['actor_is_owner' => true]);
        $historicPrivate = $this->log($gym, null, 'owner.historic', ['actor_is_owner' => true]);
        $global = $this->log(null, null, 'platform.action');
        $this->actingAs($actor)->get('/hy/logs')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Logs/Index')
                ->where('logs.total', $platform ? 5 : 1)
                ->where('logs.data', fn ($rows) => $platform || collect($rows)->pluck('id')->all() === [$local->id]));
        $this->get('/hy/logs/'.$local->id)->assertOk();
        foreach ([$foreign, $private, $historicPrivate, $global] as $hidden) {
            $this->get('/hy/logs/'.$hidden->id)->assertStatus($platform ? 200 : 404);
        }

    }

    #[DataProvider('roleScopes')]
    public function test_salary_pending_history_summaries_options_and_exports_are_gym_scoped(array $roles, bool $platform): void
    {
        $gym = Gym::query()->create(['name' => 'Local gym']);
        $otherGym = Gym::query()->create(['name' => 'Foreign gym']);
        $actor = $this->actor($gym, $roles);
        [$localAssignment, $localPayout, $localPayee] = $this->salaryFixture($gym, 'LOCAL', 100);
        [$foreignAssignment, $foreignPayout, $foreignPayee] = $this->salaryFixture($otherGym, 'FOREIGN', 900);
        $service = app(SalaryPayoutService::class);
        $this->actingAs($actor);
        $page = $service->pageData($actor);

        $this->assertEqualsCanonicalizing($platform ? [$localAssignment->id, $foreignAssignment->id] : [$localAssignment->id], collect($page['payables']->items())->pluck('id')->all());
        $this->assertEqualsCanonicalizing($platform ? [$localPayout->id, $foreignPayout->id] : [$localPayout->id], collect($page['payouts']->items())->pluck('id')->all());
        $this->assertSame($platform ? 1000.0 : 100.0, $page['summary']['payable_amount']);
        $this->assertSame($platform ? 1000.0 : 100.0, $page['historySummary']['paid_amount']);
        $this->assertEqualsCanonicalizing($platform ? [$localPayee->id, $foreignPayee->id] : [$localPayee->id], $page['filterOptions']['payees']->pluck('value')->all());
        $this->assertEqualsCanonicalizing($platform ? [$gym->id, $otherGym->id] : [$gym->id], $page['filterOptions']['gyms']->pluck('value')->all());
        $this->assertSame(in_array('owner', $roles, true) || in_array('admin', $roles, true), $page['canVoid']);
        $filtered = $service->pageData($actor, ['gym_id' => $otherGym->id, 'payee_id' => $foreignPayee->id]);
        $this->assertCount($platform ? 1 : 0, $filtered['payables']->items());
        $this->assertCount($platform ? 1 : 0, $filtered['payouts']->items());
        $this->assertEqualsCanonicalizing($platform ? [$localPayout->id, $foreignPayout->id] : [$localPayout->id], $service->historyExportData($actor)['rows']->pluck('id')->all());
        $this->assertCount($platform ? 1 : 0, $service->historyExportData($actor, ['gym_id' => $otherGym->id])['rows']);

        $this->get('/hy/salary-payouts?gym_id='.$otherGym->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('SalaryPayouts/Index')
                ->has('payables.data', $platform ? 1 : 0)
                ->has('payouts.data', $platform ? 1 : 0));
        $export = $this->get('/hy/salary-payouts/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('LOCAL-PAYOUT', $export);
        if ($platform) {
            $this->assertStringContainsString('FOREIGN-PAYOUT', $export);
        } else {
            $this->assertStringNotContainsString('FOREIGN-PAYOUT', $export);
        }
    }

    public static function unassignedEndpoints(): array
    {
        return array_map(fn ($path) => [$path], [
            '/hy/entry-reports',
            '/hy/entry-reports/export',
            '/hy/reports/entry-exit',
            '/hy/reports/entry-exit/export',
            '/hy/salary-payouts',
            '/hy/salary-payouts/export',
        ]);
    }

    #[DataProvider('unassignedEndpoints')]
    public function test_founder_without_a_gym_cannot_read_or_export_reports(string $path): void
    {
        $this->actingAs($this->actor(null, ['founder']))->get($path)->assertForbidden();
    }

    public function test_founder_without_a_gym_sees_no_activity_logs_or_filter_values(): void
    {
        $gym = Gym::query()->create(['name' => 'Unrelated gym']);
        $foreignActor = $this->actor($gym, ['admin']);
        $log = $this->log($gym, $foreignActor, 'foreign.action');
        $this->log(null, null, 'platform.action');
        $this->actingAs($this->actor(null, ['founder']))->get('/hy/logs')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('logs.data', 0));
        $this->get('/hy/logs/'.$log->id)->assertNotFound();
    }

    public function test_founder_read_access_does_not_grant_salary_mutations(): void
    {
        $gym = Gym::query()->create(['name' => 'Local gym']);
        [$assignment, $payout] = $this->salaryFixture($gym, 'LOCAL', 100);
        $founder = $this->actor($gym, ['founder']);
        $this->actingAs($founder);
        $service = app(SalaryPayoutService::class);
        $operations = [
            fn () => $service->pay($founder, []),
            fn () => $service->void($founder, $payout, 'Forbidden'),
            fn () => $service->refund($founder, $payout, []),
            fn () => $service->transfer($founder, $assignment, []),
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('Founder read access must not authorize a salary mutation.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertSame('100.00', $assignment->refresh()->available_amount);
        $this->assertSame('paid', $payout->refresh()->status);
        $this->assertDatabaseCount('salary_payouts', 1);
        $this->assertDatabaseCount('salary_payout_refunds', 0);
        $this->assertDatabaseCount('salary_payable_transfers', 0);
    }

    #[DataProvider('roleScopes')]
    public function test_gym_list_does_not_expose_other_gyms_and_platform_forms_are_owner_only(array $roles, bool $platform): void
    {
        $gym = Gym::query()->create(['name' => 'Local gym']);
        $otherGym = Gym::query()->create(['name' => 'Foreign gym']);
        $actor = $this->actor($gym, $roles);
        $this->actingAs($actor)->get('/hy/gym/list')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Gyms/List')
                ->where('canManageSettings', $platform)
                ->where('gyms.data', fn ($gyms) => collect($gyms)->pluck('id')->sort()->values()->all()
                    === ($platform ? [$gym->id, $otherGym->id] : [$gym->id])));
        $this->get('/hy/gym/create')->assertStatus($platform ? 200 : 403);
        // Controller authorization must remain safe even outside the legacy route middleware.
        if (! $platform) {
            $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
            app(\App\Http\Controllers\Gyms\GymController::class)->edit('hy', $otherGym->id);
        }
    }

    #[DataProvider('roleScopes')]
    public function test_hdm_configuration_lists_and_details_are_reserved_for_platform_owner(array $roles, bool $platform): void
    {
        $gym = Gym::query()->create(['name' => 'Local gym']);
        $otherGym = Gym::query()->create(['name' => 'Foreign gym']);
        $local = $this->hdmConfig($gym, 'Local register');
        $foreign = $this->hdmConfig($otherGym, 'Foreign register');
        $actor = $this->actor($gym, $roles);
        if (! $platform) {
            $this->actingAs($actor)->get('/hy/hdm-configurations')->assertForbidden();
            $this->get('/hy/hdm-configurations/'.$local->id.'/edit')->assertForbidden();
            $this->get('/hy/hdm-configurations/'.$foreign->id.'/edit')->assertForbidden();
            $this->get('/hy/hdm-configurations/create')->assertForbidden();
            return;
        }
        $this->actingAs($actor)->get('/hy/hdm-configurations')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HdmConfigurations/Index')
                ->where('canManage', $platform)
                ->where('configs.total', $platform ? 2 : 1));
        $this->get('/hy/hdm-configurations/'.$local->id.'/edit')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HdmConfigurations/Edit')
                ->where('config.id', $local->id)
                ->where('canManage', $platform)
                ->missing('config.password'));
        $this->get('/hy/hdm-configurations/'.$foreign->id.'/edit')->assertStatus($platform ? 200 : 403);
        $this->get('/hy/hdm-configurations/create')->assertStatus($platform ? 200 : 403);
    }

    public function test_founder_cannot_mutate_local_or_foreign_hdm_records_by_direct_requests(): void
    {
        $gym = Gym::query()->create(['name' => 'Local gym']);
        $otherGym = Gym::query()->create(['name' => 'Foreign gym']);
        $local = $this->hdmConfig($gym, 'Local register');
        $foreign = $this->hdmConfig($otherGym, 'Foreign register');
        $cashier = HdmCashier::query()->create([
            'gym_id' => $otherGym->id, 'hdm_config_id' => $foreign->id,
            'name' => 'Foreign cashier', 'login' => 'cashier', 'pin' => '1234', 'status' => true,
        ]);
        $this->actingAs($this->actor($gym, ['founder']));
        foreach ([$local, $foreign] as $config) {
            $path = '/hy/hdm-configurations/'.$config->id;
            $this->patch($path.'/status')->assertForbidden();
            $this->delete($path)->assertForbidden();
            $this->put($path, [])->assertForbidden();
            $this->post($path.'/cashiers', [])->assertForbidden();
        }
        $this->post('/hy/hdm-configurations', [])->assertForbidden();
        $this->put('/hy/hdm-configurations/'.$foreign->id.'/cashiers/'.$cashier->id, [])->assertForbidden();
        $this->delete('/hy/hdm-configurations/'.$foreign->id.'/cashiers/'.$cashier->id)->assertForbidden();
        $this->assertNull($local->refresh()->deleted_at);
        $this->assertNull($foreign->refresh()->deleted_at);
        $this->assertTrue($local->status);
        $this->assertTrue($foreign->status);
        $this->assertNull($cashier->refresh()->deleted_at);
    }

    public static function unassignedConfigurationEndpoints(): array
    {
        return [['/hy/gym/list'], ['/hy/hdm-configurations']];
    }

    #[DataProvider('unassignedConfigurationEndpoints')]
    public function test_founder_without_a_gym_cannot_view_gym_or_hdm_lists(string $path): void
    {
        $this->actingAs($this->actor(null, ['founder']))->get($path)->assertForbidden();
    }

    private function hdmConfig(Gym $gym, string $name): HdmConfig
    {
        return HdmConfig::query()->create([
            'gym_id' => $gym->id, 'name' => $name, 'ip' => '192.168.1.10',
            'port' => 6000, 'password' => 'test-secret', 'status' => true,
        ]);
    }

    private function actor(?Gym $gym, array $roles): User
    {
        $user = User::factory()->create(['gym_id' => $gym?->id, 'active' => true]);
        foreach ($roles as $role) {
            $user->assignRole(Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web'], ['g_name' => $role]));
        }

        return $user;
    }

    private function attendanceFixture(): array
    {
        $this->travelTo(now()->startOfMonth()->addDays(2)->setTime(12, 0));
        $gym = Gym::query()->create(['name' => 'Local gym']);
        $otherGym = Gym::query()->create(['name' => 'Foreign gym']);
        // The same person belongs to both gyms; attendance ownership decides visibility.
        $person = Person::query()->create([
            'name' => 'Shared customer', 'email' => 'shared@example.test',
            'password' => 'password', 'phone' => '+37499123456', 'type' => 'visitor',
        ]);
        $person->gyms()->attach([$gym->id, $otherGym->id]);
        $rows = [];
        foreach ([[$gym, 'LOCAL-ENTRY'], [$otherGym, 'FOREIGN-ENTRY']] as [$location, $code]) {
            $rows[] = AttendanceSheet::query()->create([
                'gym_id' => $location->id, 'relation_type' => Person::class,
                'relation_id' => $person->id, 'entry_code' => $code,
                'date' => now()->subHour(), 'direction' => 'entry', 'type' => 'manual',
            ]);
        }

        return [$gym, $otherGym, ...$rows];
    }

    private function log(?Gym $gym, ?User $actor, string $action, array $meta = []): ActivityLog
    {
        return ActivityLog::query()->create([
            'gym_id' => $gym?->id, 'user_id' => $actor?->id,
            'action' => $action, 'loggable_type' => User::class,
            'loggable_id' => $actor?->id ?? 0, 'message' => $action, 'meta' => $meta,
        ]);
    }

    private function salaryFixture(Gym $gym, string $marker, int $amount): array
    {
        $payee = User::factory()->create(['gym_id' => $gym->id]);
        $person = Person::query()->create([
            'name' => $marker, 'email' => strtolower($marker).'@example.test',
            'password' => 'password', 'phone' => '+37499'.str_pad((string) $gym->id, 6, '0', STR_PAD_LEFT),
        ]);
        $category = MembershipCategory::query()->create(['gym_id' => $gym->id, 'slug' => strtolower($marker), 'active' => true]);
        $plan = MembershipPlan::query()->create([
            'gym_id' => $gym->id, 'membership_category_id' => $category->id,
            'price' => 10000, 'duration_type' => 'month', 'duration_value' => 1, 'active' => true,
        ]);
        $sale = MembershipSale::query()->create([
            'gym_id' => $gym->id, 'user_id' => $payee->id, 'person_id' => $person->id,
            'membership_plan_id' => $plan->id, 'is_hdm' => true,
            'total_price' => 10000, 'final_price' => 10000, 'payment_status' => 'paid', 'sold_at' => now(),
        ]);
        $commission = SalespersonCommission::query()->create([
            'salesperson_id' => $payee->id, 'membership_sale_id' => $sale->id,
            'membership_plan_id' => $plan->id, 'salary_type' => 'fixed',
            'salary_value' => $amount, 'salary_amount' => $amount, 'sale_amount' => 10000, 'status' => 'pending',
        ]);
        $assignment = SalaryPayableAssignment::query()->create([
            'gym_id' => $gym->id, 'payee_id' => $payee->id,
            'source_type' => 'salesperson_commission', 'salesperson_commission_id' => $commission->id,
            'amount' => $amount, 'available_amount' => $amount,
        ]);
        $method = PaymentMethod::query()->firstOrCreate(['slug' => 'cash']);
        $payout = SalaryPayout::query()->create([
            'gym_id' => $gym->id, 'payee_id' => $payee->id, 'paid_by' => $payee->id,
            'payment_method_id' => $method->id, 'amount' => $amount,
            'paid_at' => now(), 'reference' => $marker.'-PAYOUT', 'status' => 'paid',
        ]);

        return [$assignment, $payout, $payee];
    }
}
