<?php

namespace Tests\Feature;

use App\Models\{Gym, GymModule, GymInvoiceProfile, MembershipCategory, MembershipPlan, MembershipSale, Partner, PartnerInvoiceProfile, PaymentMethod, Person, User};
use App\Repositories\Reports\PartnerMembershipSalesReportRepository;
use App\Services\Access\{GymRoleDraftService, GymRolePublicationService};
use App\Services\Reports\{PartnerMembershipInvoiceService, PartnerMembershipSalesReportService};
use App\Support\Access\GymRoleDraftSnapshot;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, DB};
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PartnerReportAccessTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;
    private Gym $other;
    private User $owner;
    private User $super;
    private User $actor;
    private array $own;
    private array $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Bus::fake();
        config()->set(['sync.enabled' => false, 'permission.teams' => false]);
        $this->seed(RoleSeeder::class);
        $this->gym = Gym::create(['name' => 'Own report gym']);
        $this->other = Gym::create(['name' => 'Foreign report gym']);
        $this->owner = User::factory()->create(['gym_id' => null, 'active' => true]);
        $this->owner->assignRole('owner');
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            foreach (['members', 'memberships', 'partners', 'partner_reports'] as $module) {
                GymModule::create(['gym_id' => $gym->id, 'module_key' => $module, 'enabled' => true]);
            }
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
        $transfer = PaymentMethod::create(['slug' => 'transfer']);
        $this->own = $this->sale($this->gym, 'Own', $transfer);
        $this->foreign = $this->sale($this->other, 'Foreign', $transfer);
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

    public function test_editor_exposes_two_translated_rows_without_read_writes_or_automatic_grants(): void
    {
        $before = $this->state();
        foreach (['en', 'hy', 'ru'] as $locale) {
            $this->actingAs($this->super)->get('/'.$locale.'/gym/'.$this->gym->id.'/roles')->assertOk()
                ->assertInertia(fn (Assert $p) => $p->has('permissions', 70)->where('permissions', function ($rows) {
                    $items = collect($rows)->where('module', 'partner_reports');
                    return $items->pluck('key')->all() === ['reports.partners.view', 'reports.partners.settings.update']
                        && $items->every(fn ($row) => $row['key'] !== $row['label']);
                })->etc());
        }
        $this->assertSame($before, $this->state());
        $this->assertSame(['staff'], config('access_role_template.modules'));
        foreach ($this->draft()['roles'] as $role) {
            $this->assertSame([], array_values(array_intersect(config('access.modules.partner_reports.permissions'), $role['permissions'])));
        }
    }

    public function test_legacy_role_and_settings_permission_alone_do_not_grant_report_or_invoice_access(): void
    {
        foreach ([[], ['reports.partners.settings.update']] as $permissions) {
            $this->grant($permissions);
            $this->assertFalse(app(\App\Services\Access\SectionAccessService::class)->allows('partner_invoice_settings', $this->actor, $this->gym->id));
            $before = $this->state();
            $this->get('/en/reports/partner-membership-sales')->assertForbidden();
            $this->get('/en/reports/partner-membership-sales/export')->assertForbidden();
            $this->postJson('/en/reports/partner-membership-sales/invoice', $this->filters())->assertForbidden();
            $this->putJson('/en/reports/partner-membership-sales/invoice-settings', $this->settings())->assertForbidden();
            $this->assertSame($before, $this->state());
        }
        foreach ([
            fn () => app(PartnerMembershipSalesReportService::class)->report($this->actor, []),
            fn () => app(PartnerMembershipSalesReportService::class)->exportData($this->actor, []),
            fn () => app(PartnerMembershipSalesReportRepository::class)->query($this->actor, $this->filters()),
            fn () => app(PartnerMembershipInvoiceService::class)->form($this->actor, $this->filters()),
            fn () => app(PartnerMembershipInvoiceService::class)->data($this->actor, $this->filters()),
            fn () => app(PartnerMembershipInvoiceService::class)->saveProfile($this->actor, $this->settings()),
        ] as $operation) $this->forbidden($operation);
    }

    public function test_view_scopes_rows_totals_options_export_and_invoice_to_the_persisted_gym(): void
    {
        $this->grant(['reports.partners.view']);
        $before = $this->state();
        $this->get('/en/reports/partner-membership-sales?gym_id='.$this->other->id)->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('sales.data', 1)->where('sales.data.0.id', $this->own['sale']->id)
                ->where('summary.count', 1)->where('summary.transferred', 1000)->has('partners', 1)->has('gyms', 0)
                ->where('partners.0.id', $this->own['partner']->id)->has('invoiceForm.partners', 1)
                ->where('invoiceForm.partners.0.id', $this->own['partner']->id)
                ->where('sectionCapabilities.partner_reports', true)->where('sectionCapabilities.partner_invoice_settings', false)->etc());
        $content = $this->get('/en/reports/partner-membership-sales/export?gym_id='.$this->other->id)->assertOk()->streamedContent();
        $this->assertStringContainsString('Own customer', $content);
        $this->assertStringNotContainsString('Foreign customer', $content);
        $invoice = app(PartnerMembershipInvoiceService::class)->data($this->actor, $this->filters());
        $this->assertSame(100000, $invoice['total_cents']);
        $this->post('/en/reports/partner-membership-sales/invoice', $this->filters())->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->putJson('/en/reports/partner-membership-sales/invoice-settings', $this->settings())->assertForbidden();
        $this->get('/en/reports/partner-membership-sales?partner_id='.$this->foreign['partner']->id)->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('sales.data', 0)->where('summary.count', 0)->etc());
        $this->assertSame($before, $this->state());
    }

    public function test_settings_write_requires_both_permissions_and_only_updates_the_selected_local_profiles(): void
    {
        $this->grant(['reports.partners.view', 'reports.partners.settings.update']);
        $this->putJson('/en/reports/partner-membership-sales/invoice-settings', $this->settings())->assertOk();
        $this->assertSame('Saved supplier', GymInvoiceProfile::findOrFail($this->gym->id)->details['supplier_name']);
        $this->assertSame('Saved recipient', PartnerInvoiceProfile::findOrFail($this->own['partner']->id)->details['recipient_name']);
        $before = $this->state();
        $foreign = $this->settings(); $foreign['partner_id'] = $this->foreign['partner']->id;
        $this->putJson('/en/reports/partner-membership-sales/invoice-settings', $foreign)->assertNotFound();
        $this->postJson('/en/reports/partner-membership-sales/invoice', $this->filters($this->foreign['partner']->id))->assertNotFound();
        $this->assertSame($before, $this->state());
        $this->grant(['reports.partners.view']);
        $this->forbidden(fn () => app(PartnerMembershipInvoiceService::class)->saveProfile($this->actor, $this->settings()));
    }

    public function test_disabled_module_or_any_dependency_denies_all_actions_and_locks_role_edits(): void
    {
        $this->grant(['reports.partners.view', 'reports.partners.settings.update']);
        foreach (['partner_reports', 'partners', 'memberships', 'members'] as $module) {
            GymModule::where('gym_id', $this->gym->id)->where('module_key', $module)->update(['enabled' => false]);
            $before = $this->state(); $draft = $this->draft();
            $this->get('/en/reports/partner-membership-sales')->assertForbidden();
            $this->get('/en/reports/partner-membership-sales/export')->assertForbidden();
            $this->postJson('/en/reports/partner-membership-sales/invoice', $this->filters())->assertForbidden();
            $this->putJson('/en/reports/partner-membership-sales/invoice-settings', $this->settings())->assertForbidden();
            $this->actingAs($this->super)->patchJson('/en/gym/'.$this->gym->id.'/roles', [
                'version' => $draft['version'], 'draft_uuid' => $draft['uuid'], 'roles' => ['admin' => []],
            ])->assertUnprocessable()->assertJsonValidationErrors('roles.admin');
            $this->assertSame($before, $this->state());
            $this->actingAs($this->actor);
            GymModule::where('gym_id', $this->gym->id)->where('module_key', $module)->update(['enabled' => true]);
        }
    }

    public function test_newly_authorized_roles_can_read_and_revocation_or_inactive_identity_takes_effect(): void
    {
        foreach (['super_admin', 'accountant', 'trainer'] as $role) {
            $this->grant(['reports.partners.view'], $role);
            $user = $role === 'super_admin' ? $this->super : $this->employee($role);
            $this->actingAs($user)->get('/en/reports/partner-membership-sales')->assertOk();
        }
        $this->actingAs($this->actor); $this->grant(['reports.partners.view']);
        $stale = clone $this->actor; $stale->gym_id = $this->other->id;
        $data = app(PartnerMembershipSalesReportService::class)->report($stale, []);
        $this->assertSame([$this->own['sale']->id], $data['sales']->pluck('id')->all());
        $this->grant([]);
        $this->get('/en/reports/partner-membership-sales')->assertForbidden();
        $this->grant(['reports.partners.view']);
        User::whereKey($this->actor->id)->update(['active' => false]);
        $this->get('/en/reports/partner-membership-sales')->assertForbidden();
        $this->forbidden(fn () => app(PartnerMembershipInvoiceService::class)->form($this->actor, $this->filters()));
    }

    public function test_malformed_foreign_partner_or_plan_references_do_not_expose_foreign_names(): void
    {
        $this->grant(['reports.partners.view']);
        DB::table('membership_sales')->where('id', $this->own['sale']->id)->update([
            'partner_id' => $this->foreign['partner']->id, 'membership_plan_id' => $this->foreign['plan']->id,
        ]);
        $data = app(PartnerMembershipSalesReportService::class)->report($this->actor, []);
        $this->assertCount(1, $data['sales']);
        $this->assertNotSame('Foreign partner', $data['sales'][0]['partner']);
        $this->assertNotSame('Foreign plan', $data['sales'][0]['membership']);
    }

    public function test_owner_keeps_cross_gym_reporting_and_saves_only_the_selected_partners_gym(): void
    {
        GymModule::where('gym_id', $this->other->id)->where('module_key', 'partner_reports')->update(['enabled' => false]);
        $this->actingAs($this->owner)->get('/en/reports/partner-membership-sales')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('sales.data', 2)->has('gyms', 2)->where('sectionCapabilities.partner_invoice_settings', true)->etc());
        $this->get('/en/reports/partner-membership-sales?gym_id='.$this->other->id)->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('sales.data', 1)->where('sales.data.0.id', $this->foreign['sale']->id)->etc());
        $this->putJson('/en/reports/partner-membership-sales/invoice-settings', [...$this->settings(), 'partner_id' => $this->foreign['partner']->id])->assertOk();
        $this->assertDatabaseHas('gym_invoice_profiles', ['gym_id' => $this->other->id]);
        $this->assertDatabaseMissing('gym_invoice_profiles', ['gym_id' => $this->gym->id]);
    }

    private function sale(Gym $gym, string $prefix, PaymentMethod $transfer): array
    {
        $partner = Partner::create(['gym_id' => $gym->id, 'name' => $prefix.' partner',
            'address' => $prefix.' address', 'phone' => '+37400000000', 'contact_full_name' => $prefix.' contact']);
        $person = Person::create(['name' => $prefix.' customer', 'type' => 'visitor']);
        $person->gyms()->attach($gym->id);
        $category = MembershipCategory::create(['gym_id' => $gym->id, 'slug' => strtolower($prefix)]);
        $plan = MembershipPlan::create(['gym_id' => $gym->id, 'membership_category_id' => $category->id,
            'price' => 1000, 'price_value' => 1, 'duration_type' => 'month', 'duration_value' => 1, 'active' => true]);
        $plan->translations()->create(['locale' => 'en', 'name' => $prefix.' plan']);
        $sale = MembershipSale::create(['user_id' => $this->actor->id, 'gym_id' => $gym->id, 'partner_id' => $partner->id,
            'person_id' => $person->id, 'membership_plan_id' => $plan->id, 'total_price' => 1000, 'final_price' => 1000,
            'payment_status' => 'paid', 'sold_at' => now()]);
        $sale->payments()->create(['payment_method_id' => $transfer->id, 'type' => 'payment', 'status' => 'paid', 'amount' => 1000]);
        return compact('partner', 'person', 'plan', 'sale');
    }

    private function filters(?int $partner = null): array
    {
        return ['partner_id' => $partner ?? $this->own['partner']->id,
            'start_date' => now()->startOfMonth()->toDateString(), 'end_date' => now()->endOfMonth()->toDateString()];
    }

    private function settings(): array
    {
        return ['partner_id' => $this->own['partner']->id, 'supplier_name' => 'Saved supplier', 'recipient_name' => 'Saved recipient'];
    }

    private function grant(array $permissions, string $role = 'admin'): void
    {
        $draft = $this->draft();
        $keep = array_values(array_filter($draft['roles'][$role]['permissions'], fn ($p) => ! str_starts_with($p, 'reports.partners.')));
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'], [$role => [...$keep, ...$permissions]], $draft['uuid']);
    }

    private function draft(): array
    {
        return app(GymRoleDraftSnapshot::class)->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole());
    }

    private function state(): string
    {
        return json_encode(array_map(fn ($table) => DB::table($table)->get(), ['gym_modules', 'gym_role_drafts', 'gym_role_publications',
            'roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'gym_invoice_profiles', 'partner_invoice_profiles', 'activity_logs']), JSON_THROW_ON_ERROR);
    }

    private function employee(string $role): User
    {
        $user = User::factory()->create(['gym_id' => $this->gym->id, 'active' => true]);
        DB::table('model_has_roles')->insert(['role_id' => DB::table('roles')->where('team_id', $this->gym->id)->where('name', $role)->value('id'),
            'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $this->gym->id]);
        return $user;
    }

    private function forbidden(callable $operation): void
    {
        try { $operation(); $this->fail('Expected denied access'); }
        catch (HttpException $exception) { $this->assertSame(403, $exception->getStatusCode()); }
    }

    private function maintenance(bool $active): void
    {
        $mode = Mockery::mock(MaintenanceMode::class); $mode->shouldReceive('active')->andReturn($active);
        $this->app->instance(MaintenanceMode::class, $mode);
    }
}
