<?php

namespace Tests\Feature;

use App\Models\{Gym, GymModule, User, Person, VisitorService, VisitorServiceCategory, VisitorServiceSale, HdmConfig};
use App\Services\Access\{GymRoleDraftService, GymRolePublicationService, VisitorServiceAccessService};
use App\Services\Hdm\{HdmPrintService, HdmOperationService};
use App\Services\VisitorServices\VisitorServiceAccess;
use App\Support\Access\GymRoleDraftSnapshot;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, DB};
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class VisitorServicePermissionTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;
    private Gym $other;
    private User $owner;
    private User $super;
    private User $actor;
    private Person $person;
    private VisitorService $service;
    private VisitorServiceSale $sale;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Bus::fake();
        config()->set(['sync.enabled' => false, 'permission.teams' => false]);
        $this->seed(RoleSeeder::class);
        $this->gym = Gym::query()->create(['name' => 'Services gym']);
        $this->other = Gym::query()->create(['name' => 'Other services gym']);
        $this->owner = User::factory()->create(['gym_id' => null, 'active' => true]);
        $this->owner->assignRole('owner');
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            foreach (['members', 'visitor_services', 'entry_control'] as $module) {
                GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => $module, 'enabled' => true]);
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
        $this->person = Person::query()->create(['name' => 'Client', 'surname' => 'Test', 'type' => 'visitor']);
        $this->person->gyms()->attach($this->gym->id);
        $this->service = $this->service($this->gym);
        $this->sale = VisitorServiceSale::query()->create([
            'visitor_service_id' => $this->service->id, 'gym_id' => $this->gym->id,
            'person_id' => $this->person->id, 'sold_by' => $this->actor->id,
            'name' => 'Purchased service', 'price' => 1000, 'payment_method' => 'cash',
            'visits_limit' => 2, 'starts_on' => today()->subDay(), 'ends_on' => today()->addDay(), 'status' => 'active',
        ]);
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

    public function test_editor_exposes_four_translated_rows_without_automatic_grants_or_read_writes(): void
    {
        $before = $this->state();
        foreach (['hy', 'ru', 'en'] as $locale) {
            $this->actingAs($this->super)->get('/'.$locale.'/gym/'.$this->gym->id.'/roles')->assertOk()
                ->assertInertia(fn (Assert $p) => $p->has('permissions', 70)->where('permissions', function ($rows) {
                    $services = collect($rows)->where('module', 'visitor_services');
                    return $services->pluck('key')->all() === array_values(VisitorServiceAccessService::PERMISSIONS)
                        && $services->every(fn ($row) => $row['label'] !== $row['key']);
                })->etc());
        }
        $this->assertSame($before, $this->state());
        $this->assertSame(['staff'], config('access_role_template.modules'));
        foreach ($this->draft()['roles'] as $role) {
            $this->assertSame([], array_values(array_intersect(array_values(VisitorServiceAccessService::PERMISSIONS), $role['permissions'])));
        }
    }

    public static function grants(): array
    {
        return [
            'none' => [[], false, false, false, false],
            'view' => [['view'], true, false, false, false],
            'manage without view' => [['manage'], false, false, false, false],
            'sell without view' => [['sell'], false, false, false, false],
            'cancel without view' => [['cancel'], false, false, false, false],
            'view and manage' => [['view', 'manage'], true, true, false, false],
            'view and sell' => [['view', 'sell'], true, false, true, false],
            'view and cancel' => [['view', 'cancel'], true, false, false, true],
            'all' => [['view', 'manage', 'sell', 'cancel'], true, true, true, true],
        ];
    }

    #[DataProvider('grants')]
    public function test_each_action_uses_its_saved_permission_and_view_is_required(array $actions, bool $view, bool $manage, bool $sell, bool $cancel): void
    {
        $this->grant(array_map(fn ($action) => VisitorServiceAccessService::PERMISSIONS[$action], $actions));
        $this->assertSame(compact('view', 'manage', 'sell', 'cancel') + ['entry' => false],
            app(VisitorServiceAccessService::class)->capabilities($this->actor));
        foreach (['', '/categories', '/sales', '/expired-sessions'] as $path) {
            $this->getJson('/en/visitor-services'.$path)->assertStatus($view ? 200 : 403);
        }
        $this->get('/en/visitor-services/create')->assertStatus($manage ? 200 : 403);
        $this->get('/en/visitor-services/people/'.$this->person->id.'/sell')->assertStatus($sell ? 200 : 403);
        $this->getJson('/en/visitor-services/people?q=Client')->assertStatus($sell ? 200 : 403);
        $this->putJson('/en/visitor-services/categories/'.$this->service->visitor_service_category_id,
            ['name' => 'Changed category', 'active' => true])->assertStatus($manage ? 302 : 403);
        $this->postJson('/en/visitor-services/sales', $this->payload())->assertStatus($sell ? 200 : 403);
        $this->mock(HdmPrintService::class)->shouldReceive('prepareVisitorServiceReturnData')
            ->times($cancel ? 1 : 0)->andReturn(['success' => true, 'need_print' => false]);
        $this->patchJson('/en/visitor-services/sales/'.$this->sale->id.'/cancel')->assertStatus($cancel ? 200 : 403);
        $this->assertSame($cancel ? 'cancelled' : 'active', $this->sale->fresh()->status);
        $this->assertSame($sell ? 2 : 1, VisitorServiceSale::query()->count());
        $this->postJson('/en/visitor-services/sales/'.$this->sale->id.'/entry', ['action' => 'entry'])->assertForbidden();
        $this->assertDatabaseCount('attendance_sheets', 0);
    }

    public function test_roles_outside_the_legacy_allowlist_can_receive_explicit_permissions_including_super_admin_sales(): void
    {
        foreach (['accountant', 'trainer', 'super_admin'] as $role) {
            $this->grant(['visitor_services.view', 'visitor_services.sell'], $role);
            $user = $role === 'super_admin' ? $this->super : $this->employee($role);
            $this->actingAs($user)->postJson('/en/visitor-services/sales', $this->payload())->assertOk();
        }
        $this->assertDatabaseCount('visitor_service_sales', 4);
    }

    public function test_foreign_records_and_customer_references_never_cross_the_gym_boundary(): void
    {
        $this->grant(array_values(VisitorServiceAccessService::PERMISSIONS));
        $foreign = $this->service($this->other);
        $this->get('/en/visitor-services/services/'.$foreign->id.'/edit')->assertNotFound();
        $this->putJson('/en/visitor-services/services/'.$foreign->id, [])->assertNotFound();
        $this->get('/en/visitor-services/categories/'.$foreign->visitor_service_category_id.'/edit')->assertNotFound();
        $this->postJson('/en/visitor-services/sales', [...$this->payload(), 'visitor_service_id' => $foreign->id])->assertUnprocessable();
        $this->person->gyms()->detach($this->gym->id);
        $this->postJson('/en/visitor-services/sales', $this->payload())->assertUnprocessable();
        $this->get('/en/visitor-services/people/'.$this->person->id.'/sell')->assertNotFound();
        $this->assertDatabaseCount('visitor_service_sales', 1);
    }

    public function test_malformed_category_links_do_not_expose_another_gym_or_allow_a_sale(): void
    {
        $this->grant(['visitor_services.view', 'visitor_services.sell']);
        $foreign = $this->service($this->other);
        $ownCategory = $this->service->visitor_service_category_id;
        $this->service->update(['visitor_service_category_id' => $foreign->visitor_service_category_id]);
        $foreign->update(['visitor_service_category_id' => $ownCategory]);
        $this->get('/en/visitor-services')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('services.data', 1)->where('services.data.0.category', null)->etc());
        $this->get('/en/visitor-services/categories')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('categories.data', 1)->where('categories.data.0.services_count', 0)->etc());
        $this->postJson('/en/visitor-services/sales', $this->payload())->assertNotFound();
        $this->assertDatabaseCount('visitor_service_sales', 1);
    }

    public function test_manual_entry_requires_existing_customer_and_entry_control_permissions(): void
    {
        $this->grant(['visitor_services.view', 'members.visits.record']);
        $url = '/en/visitor-services/sales/'.$this->sale->id.'/entry';
        $this->postJson($url, ['action' => 'entry'])->assertForbidden();
        $this->grant(['visitor_services.view', 'members.visits.record', 'entry.scan.manual']);
        $this->postJson($url, ['action' => 'entry'])->assertOk();
        $this->assertSame(1, (int) $this->sale->fresh()->visits_used);
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'entry_control')->update(['enabled' => false]);
        $this->postJson($url, ['action' => 'entry'])->assertForbidden();
        $this->assertDatabaseCount('attendance_sheets', 1);
    }

    public function test_generic_manual_scanner_cannot_bypass_service_permissions(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\TurnstileEntryDetected::class]);
        $code = \App\Models\EntryCode::query()->create(['gym_id' => $this->gym->id, 'token' => 'SERVICE-100',
            'type' => 'rfId', 'status' => true, 'activation' => true]);
        \App\Models\EntryPermission::query()->create(['entry_code_id' => $code->id,
            'relation_type' => Person::class, 'relation_id' => $this->person->id, 'status' => true]);
        $checker = Mockery::mock(\App\Interfaces\Turnstile\CheckEntryCodeInterface::class);
        $checker->shouldReceive('checkEntryCode')->times(3)->andReturn((object) ['result' => $code]);
        $this->app->instance(\App\Interfaces\Turnstile\CheckEntryCodeInterface::class, $checker);
        $payload = ['entry_code' => $code->token, 'direction' => 'enter', 'type' => 'rfId'];
        $this->grant(['members.visits.record', 'entry.scan.manual']);
        $this->postJson('/en/person/manual-scan', $payload)->assertForbidden();
        $this->grant(['visitor_services.view', 'members.visits.record', 'entry.scan.manual']);
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'visitor_services')->update(['enabled' => false]);
        $this->postJson('/en/person/manual-scan', $payload)->assertForbidden();
        $this->assertDatabaseCount('attendance_sheets', 0);
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'visitor_services')->update(['enabled' => true]);
        $this->postJson('/en/person/manual-scan', $payload)->assertOk()->assertJsonPath('result.access_allowed', true);
        $this->assertDatabaseCount('attendance_sheets', 1);
        $this->assertSame(1, (int) $this->sale->fresh()->visits_used);
    }

    public function test_disabled_modules_lock_the_editor_and_http_access_without_cancelling_paid_services(): void
    {
        $this->grant(array_values(VisitorServiceAccessService::PERMISSIONS));
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'visitor_services')->update(['enabled' => false]);
        $draft = $this->draft(); $before = $this->state();
        $this->actingAs($this->super)->patchJson('/en/gym/'.$this->gym->id.'/roles', [
            'version' => $draft['version'], 'draft_uuid' => $draft['uuid'], 'roles' => ['admin' => []],
        ])->assertUnprocessable()->assertJsonValidationErrors('roles.admin');
        $this->assertSame($before, $this->state());
        $this->actingAs($this->actor)->get('/en/visitor-services')->assertForbidden();
        $this->assertTrue(app(VisitorServiceAccess::class)->canEnter($this->person, $this->gym->id, now()));
        $this->assertSame('active', $this->sale->fresh()->status);
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'visitor_services')->update(['enabled' => true]);
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'members')->update(['enabled' => false]);
        $this->get('/en/visitor-services')->assertForbidden();
    }

    public function test_read_only_sales_do_not_expose_gateway_credentials_and_changes_revoke_access(): void
    {
        $this->grant(['visitor_services.view']);
        $this->get('/en/visitor-services/sales')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('gateway', [])->where('visitorServiceCapabilities.cancel', false)->has('sales.data', 1)->etc());
        $this->grant([]);
        $this->get('/en/visitor-services')->assertForbidden();
        $this->grant(['visitor_services.view']);
        User::query()->whereKey($this->actor->id)->update(['active' => false]);
        $this->get('/en/visitor-services')->assertForbidden();
        $this->assertFalse(app(VisitorServiceAccessService::class)->capabilities($this->actor)['view']);
    }

    public function test_fiscal_service_callbacks_follow_sale_or_cancel_permission_and_the_persisted_gym(): void
    {
        $config = HdmConfig::query()->create(['gym_id' => $this->gym->id, 'name' => 'Local test',
            'ip' => '127.0.0.1', 'port' => 8080, 'password' => 'test', 'status' => true]);
        $operation = $this->sale->hdmOperations()->create(['hdm_config_id' => $config->id,
            'user_id' => $this->actor->id, 'transaction_type' => 'sale', 'status' => 'pending']);
        $this->mock(HdmOperationService::class)->shouldReceive('updateStatus')->twice()->andReturn(['success' => true, 'message' => 'test']);
        $payload = ['operation_id' => $operation->id, 'status' => 'success'];
        $this->grant(['visitor_services.view']);
        $this->postJson('/en/hdm/update-operation-status', $payload)->assertForbidden();
        $this->grant(['visitor_services.view', 'visitor_services.sell']);
        $this->postJson('/en/hdm/update-operation-status', $payload)->assertOk();
        $operation->update(['transaction_type' => 'refund']);
        $this->postJson('/en/hdm/update-operation-status', $payload)->assertForbidden();
        $this->grant(['visitor_services.view', 'visitor_services.cancel']);
        $this->postJson('/en/hdm/update-operation-status', $payload)->assertOk();
        DB::table('hdm_configs')->where('id', $config->id)->update(['gym_id' => $this->other->id]);
        $this->postJson('/en/hdm/update-operation-status', $payload)->assertForbidden();
    }

    public function test_expiry_command_uses_current_gym_view_permission_instead_of_global_role_names(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\VisitorServiceSessionExpired::class]);
        $this->grant(['visitor_services.view']);
        $this->grant(['visitor_services.view'], 'accountant');
        $reader = $this->employee('accountant');
        $this->employee('manager'); // A legacy role alone must not expose service notifications.
        $attendance = \App\Models\AttendanceSheet::query()->create([
            'relation_type' => Person::class, 'relation_id' => $this->person->id,
            'gym_id' => $this->gym->id, 'date' => now()->subMinutes(10), 'direction' => 'enter',
        ]);
        $session = \App\Models\VisitorServiceUse::query()->create([
            'visitor_service_sale_id' => $this->sale->id, 'attendance_id' => $attendance->id,
            'started_at' => now()->subMinutes(10),
            'expires_at' => now()->subMinute(), 'expiry_alerts_enabled' => true,
        ]);
        $expected = [$this->actor->id, $reader->id];
        $this->mock(\App\Services\Notifications\NotificationService::class)
            ->shouldReceive('createForRecipientIds')->once()->withArgs(function ($sender, $payload, $ids) use ($expected) {
                $this->assertEqualsCanonicalizing($expected, $ids->all());
                return true;
            })->andReturn(2);
        $this->artisan('visitor-services:notify-expired')->assertSuccessful();
        $this->assertNotNull($session->fresh()->notification_sent_at);
        $session->update(['notification_sent_at' => null]);
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'visitor_services')->update(['enabled' => false]);
        $this->artisan('visitor-services:notify-expired')->assertSuccessful();
        $this->assertNull($session->fresh()->notification_sent_at);
    }

    public function test_own_role_cannot_use_another_gym_or_stale_identity_to_gain_service_access(): void
    {
        $this->grant(['visitor_services.view']);
        $this->actor->gym_id = $this->other->id;
        $this->assertTrue(app(VisitorServiceAccessService::class)->capabilities($this->actor)['view']);
        User::query()->whereKey($this->actor->id)->update(['gym_id' => $this->other->id]);
        $this->assertFalse(app(VisitorServiceAccessService::class)->capabilities($this->actor)['view']);
        $this->get('/en/visitor-services')->assertForbidden();
    }

    private function payload(): array
    {
        return ['visitor_service_id' => $this->service->id, 'person_id' => $this->person->id,
            'starts_on' => today()->toDateString(), 'ends_on' => today()->addDay()->toDateString(),
            'payment_method' => 'cash', 'quantity' => 1];
    }

    private function service(Gym $gym): VisitorService
    {
        $category = VisitorServiceCategory::query()->create(['gym_id' => $gym->id, 'name' => 'Category', 'active' => true]);
        return VisitorService::query()->create(['gym_id' => $gym->id, 'visitor_service_category_id' => $category->id,
            'name' => 'Service', 'price' => 1000, 'pricing_type' => 'visit', 'active' => true]);
    }

    private function grant(array $permissions, string $role = 'admin'): void
    {
        $draft = $this->draft();
        $keep = array_values(array_filter($draft['roles'][$role]['permissions'], fn ($p) =>
            ! str_starts_with($p, 'visitor_services.') && ! in_array($p, ['members.visits.record', 'entry.scan.manual'], true)));
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'],
            [$role => [...$keep, ...$permissions]], $draft['uuid']);
    }

    private function draft(): array
    {
        return app(GymRoleDraftSnapshot::class)->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole());
    }

    private function state(): string
    {
        return json_encode(array_map(fn ($table) => DB::table($table)->get(), ['gym_modules', 'gym_role_drafts',
            'gym_role_publications', 'roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'activity_logs']), JSON_THROW_ON_ERROR);
    }

    private function employee(string $role): User
    {
        $user = User::factory()->create(['gym_id' => $this->gym->id, 'active' => true]);
        $roleId = DB::table('roles')->where('team_id', $this->gym->id)->where('name', $role)->value('id');
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $this->gym->id]);
        return $user;
    }

    private function maintenance(bool $active): void
    {
        $mode = Mockery::mock(MaintenanceMode::class);
        $mode->shouldReceive('active')->andReturn($active);
        $this->app->instance(MaintenanceMode::class, $mode);
    }
}
