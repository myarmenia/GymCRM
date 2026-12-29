<?php

namespace Tests\Feature;

use App\Models\FinancialCategory;
use App\Models\FinancialTransaction;
use App\Models\Gym;
use App\Models\GymModule;
use App\Models\PaymentMethod;
use App\Models\Purchase;
use App\Models\User;
use App\Services\Access\FinanceAccessService;
use App\Services\Access\GymRoleDraftService;
use App\Services\Access\GymRolePublicationService;
use App\Services\Finance\DailyCashboxService;
use App\Services\Finance\FinancialLedgerService;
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

class FinanceAccessTest extends TestCase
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
        $this->gym = Gym::query()->create(['name' => 'Finance gym']);
        $this->other = Gym::query()->create(['name' => 'Other finance gym']);
        $this->owner = User::factory()->create(['gym_id' => null, 'active' => true]);
        $this->owner->assignRole('owner');
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => 'finance', 'enabled' => true]);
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

    public function test_editor_exposes_five_translated_rows_without_modifying_settings(): void
    {
        $before = $this->state();
        foreach (['hy', 'ru', 'en'] as $locale) {
            $this->actingAs($this->super)->get('/'.$locale.'/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
                ->has('permissions', 70)->where('permissions', function ($items) {
                    $rows = collect($items)->where('module', 'finance');
                    return $rows->pluck('key')->values()->all() === array_values(FinanceAccessService::PERMISSIONS)
                        && $rows->every(fn ($row) => $row['label'] !== $row['key']);
                })->where('financeCapabilities', $this->capabilities())->etc());
        }
        $this->assertSame($before, $this->state());
        $this->assertSame(['staff'], config('access_role_template.modules'));
    }

    public function test_role_alone_does_not_authorize_any_financial_endpoint(): void
    {
        $transaction = $this->transaction();
        $before = $this->state();
        foreach (['finance', 'finance/export', 'finance/print', 'my-daily-cashbox'] as $path) $this->get('/en/'.$path)->assertForbidden();
        $this->postJson('/en/finance/transactions', $this->payload())->assertForbidden();
        $this->postJson('/en/finance/categories', ['name' => 'Test', 'direction' => 'income'])->assertForbidden();
        $this->postJson('/en/finance/transactions/'.$transaction->id.'/reverse', ['reason' => 'Correction'])->assertForbidden();
        $this->assertSame($before, $this->state());
    }

    public function test_view_permission_scopes_list_balances_print_export_categories_and_creators(): void
    {
        $own = $this->transaction(description: 'Own cash operation');
        $foreignActor = $this->employee('admin', $this->other);
        $foreignCategory = FinancialCategory::query()->create(['gym_id' => $this->other->id,
            'code' => 'custom:'.Str::uuid(), 'name' => 'Foreign confidential category', 'direction' => 'income', 'is_system' => false, 'is_active' => true]);
        $this->transaction($this->other, $foreignActor, 'Foreign confidential transaction', $foreignCategory);
        $this->grant(['finance.view']);
        $this->get('/en/finance?gym_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('transactions.data', 1)->where('transactions.data.0.id', $own->id)
            ->where('summary.balance', 100)->where('summary.income', 100)->has('gyms', 0)
            ->where('categories', fn ($rows) => ! collect($rows)->contains('id', $foreignCategory->id))
            ->where('creators', fn ($rows) => collect($rows)->pluck('id')->all() === [$this->actor->id])
            ->where('financeCapabilities', $this->capabilities(['view']))->etc());
        foreach (['print', 'export'] as $action) {
            $response = $this->get('/en/finance/'.$action.'?gym_id='.$this->other->id)->assertOk();
            $content = $action === 'export' ? $response->streamedContent() : $response->getContent();
            $this->assertStringContainsString('Own cash operation', $content);
            $this->assertStringNotContainsString('Foreign confidential', $content);
            $response = $this->get('/en/finance/'.$action.'?creator_id='.$foreignActor->id.'&category_id='.$foreignCategory->id)->assertOk();
            $content = $action === 'export' ? $response->streamedContent() : $response->getContent();
            $this->assertStringNotContainsString('Foreign confidential', $content);
            $this->assertStringNotContainsString($foreignActor->name, $content);
        }
        $before = $this->state();
        $this->postJson('/en/finance/transactions', $this->payload())->assertForbidden();
        $this->postJson('/en/finance/categories', ['name' => 'Blocked', 'direction' => 'income'])->assertForbidden();
        $this->postJson('/en/finance/transactions/'.$own->id.'/reverse', ['reason' => 'Blocked'])->assertForbidden();
        $this->get('/en/my-daily-cashbox')->assertForbidden();
        $this->assertSame($before, $this->state());
    }

    public function test_create_permission_cannot_reverse_manage_categories_or_target_foreign_gym(): void
    {
        $this->grant(['finance.view', 'finance.transactions.create']);
        $this->post('/en/finance/transactions', [...$this->payload(), 'gym_id' => $this->other->id])->assertRedirect();
        $transaction = FinancialTransaction::query()->sole();
        $this->assertSame($this->gym->id, $transaction->gym_id);
        $this->assertSame($this->actor->id, $transaction->created_by);
        $this->assertEquals(100, $transaction->amount);
        $this->get('/en/finance')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('financeCapabilities', $this->capabilities(['view', 'create']))->etc());
        $this->postJson('/en/finance/transactions/'.$transaction->id.'/reverse', ['reason' => 'Blocked'])->assertForbidden();
        $this->postJson('/en/finance/categories', ['name' => 'Blocked', 'direction' => 'income'])->assertForbidden();
        $foreign = FinancialCategory::query()->create(['gym_id' => $this->other->id, 'code' => 'custom:'.Str::uuid(),
            'name' => 'Foreign', 'direction' => 'income', 'is_system' => false, 'is_active' => true]);
        $before = $this->state();
        $this->postJson('/en/finance/transactions', [...$this->payload(), 'category_id' => $foreign->id])->assertUnprocessable();
        $this->assertSame($before, $this->state());
    }

    public function test_reversal_is_scoped_to_locked_record_and_preserves_money_history_and_business_rules(): void
    {
        $own = $this->transaction();
        $foreign = $this->transaction($this->other);
        $automatic = $this->transaction(description: 'Automatic');
        $automatic->update(['source_type' => 'purchase']);
        $this->grant(['finance.view', 'finance.transactions.reverse']);
        $this->get('/en/finance')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('financeCapabilities', $this->capabilities(['view', 'reverse']))->etc());
        $before = $this->state();
        $this->postJson('/en/finance/transactions/'.$foreign->id.'/reverse', ['reason' => 'Foreign'])->assertForbidden();
        $this->postJson('/en/finance/transactions/'.$automatic->id.'/reverse', ['reason' => 'Automatic'])->assertUnprocessable();
        $this->postJson('/en/finance/transactions', $this->payload())->assertForbidden();
        $this->assertSame($before, $this->state());
        $this->post('/en/finance/transactions/'.$own->id.'/reverse', ['reason' => 'Correction'])->assertRedirect();
        $this->assertSame('reversed', $own->fresh()->status);
        $reversal = FinancialTransaction::query()->where('reversal_of_id', $own->id)->sole();
        $this->assertSame('expense', $reversal->direction);
        $this->assertEquals($own->amount, $reversal->amount);
        $this->assertSame($this->actor->id, $reversal->created_by);
        $before = $this->state();
        $this->postJson('/en/finance/transactions/'.$own->id.'/reverse', ['reason' => 'Again'])->assertUnprocessable();
        $this->assertSame($before, $this->state());
        // A stale model must not authorize a row whose real gym has changed.
        $stale = $this->transaction();
        DB::table('financial_transactions')->where('id', $stale->id)->update(['gym_id' => $this->other->id]);
        try {
            app(FinancialLedgerService::class)->reverse($this->actor, $stale, 'Stale model');
            $this->fail('The locked gym must be checked.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame('posted', $stale->fresh()->status);
    }

    public function test_category_permission_creates_only_own_categories_without_transaction_write_access(): void
    {
        $this->grant(['finance.view', 'finance.categories.manage']);
        $this->post('/en/finance/categories', ['gym_id' => $this->other->id, 'name' => 'Utilities', 'direction' => 'expense'])->assertRedirect();
        $this->assertDatabaseHas('financial_categories', ['name' => 'Utilities', 'gym_id' => $this->gym->id, 'is_system' => false]);
        $this->postJson('/en/finance/transactions', $this->payload())->assertForbidden();
        $this->get('/en/finance')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('financeCapabilities', $this->capabilities(['view', 'categories']))->etc());
    }

    public function test_actions_require_ledger_visibility_and_export_flag_alone_does_not_grant_it(): void
    {
        $this->grant(['finance.export', 'finance.transactions.create', 'finance.transactions.reverse', 'finance.categories.manage']);
        $transaction = $this->transaction();
        $before = $this->state();
        foreach (['finance', 'finance/export', 'finance/print'] as $path) $this->get('/en/'.$path)->assertForbidden();
        $this->postJson('/en/finance/transactions', $this->payload())->assertForbidden();
        $this->postJson('/en/finance/categories', ['name' => 'Hidden', 'direction' => 'income'])->assertForbidden();
        $this->postJson('/en/finance/transactions/'.$transaction->id.'/reverse', ['reason' => 'Hidden'])->assertForbidden();
        $this->assertSame($this->capabilities(), app(FinanceAccessService::class)->capabilities($this->actor));
        $this->assertSame($before, $this->state());
    }

    public function test_personal_cashbox_is_independent_and_ignores_requested_user_gym_or_date(): void
    {
        $this->travelTo(now()->setTime(12, 0));
        $own = $this->transaction(description: 'Own daily expense');
        $own->update(['direction' => 'expense']);
        $other = $this->employee('admin');
        $this->transaction(actor: $other, description: 'Another employee')->update(['direction' => 'expense']);
        $this->transaction($this->other, description: 'Another gym')->update(['direction' => 'expense']);
        $this->transaction(description: 'Previous day')->update(['direction' => 'expense', 'occurred_at' => now()->subDay()]);
        $this->transaction(description: 'Own manual income 2000')->update(['amount' => 2000]);
        $this->transaction(description: 'Own manual income 100');
        $this->grant(['finance.cashbox.view_own']);
        $this->get('/en/my-daily-cashbox?gym_id='.$this->other->id.'&user_id='.$other->id.'&date=2000-01-01')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Finance/DailyCashbox')->has('entries.data', 3)
            ->where('entries.data', fn ($rows) => collect($rows)->pluck('description')->sort()->values()->all()
                === ['Own daily expense', 'Own manual income 100', 'Own manual income 2000'])
            ->where('summary.received_amount', 2100)->where('summary.expense_amount', 100)
            ->where('summary.net_amount', 2000)->where('summary.payments_count', 2)
            ->where('financeCapabilities', $this->capabilities(['ownCashbox']))->etc());
        foreach (['finance', 'finance/export', 'finance/print'] as $path) $this->get('/en/'.$path)->assertForbidden();
        $this->postJson('/en/finance/transactions', $this->payload())->assertForbidden();
        $this->travelBack();
    }

    public function test_module_off_revokes_all_access_and_locks_editor_but_automatic_ledger_still_records(): void
    {
        $this->grant(array_values(FinanceAccessService::PERMISSIONS));
        $this->get('/en/finance')->assertOk();
        $this->get('/en/my-daily-cashbox')->assertOk();
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'finance')->update(['enabled' => false]);
        $before = $this->state();
        $this->assertSame($this->capabilities(), app(FinanceAccessService::class)->capabilities($this->actor));
        foreach (['finance', 'finance/export', 'finance/print', 'my-daily-cashbox'] as $path) $this->get('/en/'.$path)->assertForbidden();
        $this->postJson('/en/finance/transactions', $this->payload())->assertForbidden();
        $draft = $this->draft();
        $this->actingAs($this->super)->get('/en/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('moduleAvailability.finance.enabled', false)->etc());
        $this->patchJson('/en/gym/'.$this->gym->id.'/roles', ['draft_uuid' => $draft['uuid'], 'version' => $draft['version'], 'roles' => ['admin' => []]])->assertUnprocessable()->assertJsonValidationErrors('roles.admin');
        $this->assertSame($before, $this->state());
        $purchase = Purchase::query()->create(['gym_id' => $this->gym->id, 'token' => (string) Str::uuid(),
            'subtotal' => 125, 'tax' => 0, 'discount' => 0, 'total' => 125, 'status' => 'completed', 'payment_method_id' => $this->cash->id]);
        $service = app(FinancialLedgerService::class);
        $first = $service->recordProductSale($purchase);
        $this->assertSame($first->id, $service->recordProductSale($purchase)->id);
        $this->assertDatabaseCount('financial_transactions', 1);
        $this->assertEquals(125, $first->amount);
    }

    public function test_revocation_fresh_gym_and_inactive_identity_cannot_reuse_cached_access(): void
    {
        $this->grant(['finance.view', 'finance.transactions.create', 'finance.cashbox.view_own']);
        $this->get('/en/finance')->assertOk();
        $this->actor->load('roles.permissions');
        $this->grant([]);
        $this->assertSame($this->capabilities(), app(FinanceAccessService::class)->capabilities($this->actor));
        $this->postJson('/en/finance/transactions', $this->payload())->assertForbidden();
        $this->grant(['finance.view', 'finance.transactions.create', 'finance.cashbox.view_own']);
        $this->actor->gym_id = $this->other->id; // An in-memory spoof cannot change the persisted scope.
        $page = app(FinancialLedgerService::class)->pageData($this->actor, ['gym_id' => $this->other->id]);
        $this->assertSame($this->gym->id, $page['filters']['gym_id']);
        User::query()->whereKey($this->actor->id)->update(['active' => false]);
        $this->assertSame($this->capabilities(), app(FinanceAccessService::class)->capabilities($this->actor));
        $this->get('/en/finance')->assertForbidden();
    }

    public function test_owner_can_review_all_gyms_but_removed_owner_cannot_reuse_loaded_role(): void
    {
        $this->transaction();
        $this->transaction($this->other);
        $this->actingAs($this->owner)->get('/en/finance')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('transactions.data', 2)->has('gyms', 2)
            ->where('financeCapabilities', $this->capabilities(['view', 'create', 'reverse', 'categories']))->etc());
        $this->post('/en/finance/transactions', [...$this->payload(), 'gym_id' => $this->other->id])->assertRedirect();
        $this->assertDatabaseCount('financial_transactions', 3);
        $this->owner->load('roles');
        DB::table('model_has_roles')->where('model_id', $this->owner->id)->where('model_type', $this->owner->getMorphClass())->delete();
        $this->assertSame($this->capabilities(), app(FinanceAccessService::class)->capabilities($this->owner));
        $this->get('/en/finance')->assertForbidden();
    }

    public function test_customer_lookup_requires_finance_view_and_rechecks_module(): void
    {
        $url = '/en/finance/customers?category_id=999999&gym_id='.$this->other->id.'&q=Client';
        $this->getJson($url)->assertForbidden();
        $this->grant(['finance.cashbox.view_own']);
        $this->getJson($url)->assertForbidden();
        $this->grant(['finance.view']);
        $this->getJson($url)->assertOk()->assertExactJson([]);
        GymModule::where('gym_id', $this->gym->id)->where('module_key', 'finance')->update(['enabled' => false]);
        $this->getJson($url)->assertForbidden();
    }

    private function capabilities(array $allowed = []): array
    {
        return array_map(fn ($key) => in_array($key, $allowed, true), array_combine(array_keys(FinanceAccessService::PERMISSIONS), array_keys(FinanceAccessService::PERMISSIONS)));
    }

    private function transaction(?Gym $gym = null, ?User $actor = null, string $description = 'Manual entry', ?FinancialCategory $category = null): FinancialTransaction
    {
        return FinancialTransaction::query()->create(['gym_id' => ($gym ?? $this->gym)->id,
            'financial_category_id' => $category?->id ?? FinancialCategory::query()->where('code', 'manual_income')->value('id'),
            'payment_method_id' => $this->cash->id, 'direction' => 'income', 'amount' => 100, 'currency' => 'AMD',
            'source_type' => 'manual', 'status' => 'posted', 'occurred_at' => now(), 'created_by' => ($actor ?? $this->actor)->id,
            'description' => $description, 'idempotency_key' => 'fixture:'.Str::uuid()]);
    }

    private function payload(): array
    {
        return ['direction' => 'income', 'category_id' => FinancialCategory::query()->where('code', 'manual_income')->value('id'),
            'amount' => 100, 'payment_method_id' => $this->cash->id, 'description' => 'Manual receipt'];
    }

    private function grant(array $permissions): void
    {
        $draft = $this->draft();
        $other = array_values(array_diff($draft['roles']['admin']['permissions'], config('access.modules.finance.permissions')));
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'],
            ['admin' => [...$other, ...$permissions]], $draft['uuid']);
    }

    private function state(): string
    {
        return json_encode(array_map(fn ($table) => DB::table($table)->get(), ['financial_categories', 'financial_transactions',
            'gym_modules', 'gym_role_drafts', 'gym_role_publications', 'roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'activity_logs']), JSON_THROW_ON_ERROR);
    }

    private function draft(): array
    {
        return app(GymRoleDraftSnapshot::class)->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole());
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
