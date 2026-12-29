<?php

namespace Tests\Feature;

use App\Events\TurnstileEntryDetected;
use App\Interfaces\Turnstile\CheckEntryCodeInterface;
use App\Models\EntryCode;
use App\Models\EntryPermission;
use App\Models\Gym;
use App\Models\GymModule;
use App\Models\Person;
use App\Models\User;
use App\Services\Access\EntryControlAccessService;
use App\Services\Access\GymRoleDraftService;
use App\Services\Access\GymRolePublicationService;
use App\Support\Access\GymRoleDraftSnapshot;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class EntryControlAccessTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;
    private Gym $other;
    private User $super;
    private User $actor;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Bus::fake();
        config()->set(['sync.enabled' => false, 'permission.teams' => false]);
        $this->seed(RoleSeeder::class);
        $this->gym = Gym::query()->create(['name' => 'Entry gym', 'entry_code_type' => 'rfId']);
        $this->other = Gym::query()->create(['name' => 'Foreign gym', 'entry_code_type' => 'rfId']);
        $this->owner = User::factory()->create(['gym_id' => null, 'active' => true]);
        $this->owner->assignRole('owner');
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            foreach (['staff', 'members', 'entry_control'] as $module) {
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

    public function test_module_editor_shows_five_permissions_without_writing_and_preserves_the_initial_template(): void
    {
        $before = $this->state();
        $this->actingAs($this->super)->get('/hy/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('permissions', 70)->where('permissions', fn ($items) => collect($items)->where('module', 'entry_control')->pluck('key')->all()
                === [...array_values(EntryControlAccessService::CODE_PERMISSIONS), 'entry.scan.manual'])
            ->where('moduleAvailability.entry_control.enabled', true)->etc());
        $this->assertSame($before, $this->state());
        $this->assertSame(['staff'], config('access_role_template.modules'));
    }

    public function test_role_without_code_permission_cannot_access_catalog_or_generic_writes(): void
    {
        $code = $this->code();
        $before = $this->state();
        foreach (['/list', '/create', '/edit/'.$code->id] as $path) $this->get('/en/entry-code'.$path)->assertForbidden();
        $this->postJson('/en/entry-code/store', $this->payload())->assertForbidden();
        $this->patchJson('/en/entry-code/update/'.$code->id, ['status' => false])->assertForbidden();
        $this->patchJson('/tables/entry-codes/'.$code->id.'/toggle-active', ['column' => 'status'])->assertForbidden();
        $this->deleteJson('/tables/entry-codes/'.$code->id)->assertForbidden();
        $this->assertSame($before, $this->state());
    }

    public function test_codes_permission_allows_own_catalog_but_foreign_records_and_gym_retargeting_are_denied(): void
    {
        $own = $this->code();
        $foreign = $this->code($this->other);
        $this->grant(array_values(EntryControlAccessService::CODE_PERMISSIONS));
        $this->get('/en/entry-code/list')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('entryCodeCapabilities', array_fill_keys(array_keys(EntryControlAccessService::CODE_PERMISSIONS), true))->has('entryCodes.data', 1)->where('entryCodes.data.0.id', $own->id)->etc());
        $this->get('/en/entry-code/create')->assertOk();
        $this->get('/en/entry-code/edit/'.$own->id)->assertOk();
        $this->post('/en/entry-code/store', $this->payload())->assertRedirect('/en/entry-code/list');
        $this->patch('/en/entry-code/update/'.$own->id, ['token' => 'UPDATED', 'status' => false])->assertRedirect();
        $this->assertDatabaseHas('entry_codes', ['id' => $own->id, 'token' => 'UPDATED', 'status' => false]);
        $this->patchJson('/tables/entry-codes/'.$own->id.'/toggle-active', ['column' => 'status'])->assertOk();
        $this->get('/en/entry-code/list?gym_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $page) => $page->has('entryCodes.data', 0)->etc());
        $before = $this->state();
        $this->get('/en/entry-code/edit/'.$foreign->id)->assertForbidden();
        $this->postJson('/en/entry-code/store', $this->payload($this->other))->assertForbidden();
        $this->patchJson('/en/entry-code/update/'.$own->id, ['gym_id' => $this->other->id])->assertForbidden();
        $this->patchJson('/tables/entry-codes/'.$foreign->id.'/toggle-active', ['column' => 'status'])->assertForbidden();
        $this->deleteJson('/tables/entry-codes/'.$foreign->id)->assertForbidden();
        $this->getJson('/en/entry-code/by-gym/'.$this->other->id)->assertForbidden();
        $this->assertSame($before, $this->state());
        $this->deleteJson('/tables/entry-codes/'.$own->id)->assertOk();
        $this->assertSoftDeleted($own);
    }

    public function test_disabling_module_or_its_dependency_revokes_catalog_and_manual_attendance_immediately(): void
    {
        $this->grant([...array_values(EntryControlAccessService::CODE_PERMISSIONS), 'entry.scan.manual', 'members.visits.record', 'staff.attendance.record']);
        foreach (['entry_control', 'members'] as $module) {
            GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', $module)->update(['enabled' => false]);
            $this->get('/en/entry-code/list')->assertForbidden();
            $this->postJson('/en/person/manual-scan', $this->scan())->assertForbidden();
            $this->postJson('/en/user/show/'.$this->super->id.'/attendance', ['action' => 'entry', 'manual_datetime' => '2026-12-14T10:30'])->assertForbidden();
            $this->assertDatabaseCount('attendance_sheets', 0);
            GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', $module)->update(['enabled' => true]);
        }
        $this->get('/en/entry-code/list')->assertOk();
    }

    public function test_manual_permission_requires_the_matching_customer_or_staff_permission_before_side_effects(): void
    {
        Event::fake([TurnstileEntryDetected::class]);
        $staff = $this->employee('trainer');
        $code = $this->code();
        $code->update(['activation' => true]);
        EntryPermission::query()->create(['entry_code_id' => $code->id, 'relation_type' => User::class, 'relation_id' => $staff->id, 'status' => true]);
        $checker = Mockery::mock(CheckEntryCodeInterface::class);
        $checker->shouldReceive('checkEntryCode')->times(2)->andReturn((object) ['result' => $code]);
        $this->app->instance(CheckEntryCodeInterface::class, $checker);
        $this->grant(['staff.attendance.record']);
        $this->postJson('/en/person/manual-scan', $this->scan($code))->assertForbidden();
        $this->grant(['entry.scan.manual']);
        $this->postJson('/en/person/manual-scan', $this->scan($code))->assertForbidden();
        Event::assertNotDispatched(TurnstileEntryDetected::class);
        $this->grant(['entry.scan.manual', 'members.visits.record']);
        $this->postJson('/en/person/manual-scan', $this->scan($code))->assertForbidden();
        $this->assertDatabaseCount('attendance_sheets', 0);
        Event::assertNotDispatched(TurnstileEntryDetected::class);
        $this->grant(['entry.scan.manual', 'staff.attendance.record']);
        $this->postJson('/en/person/manual-scan', $this->scan($code))->assertOk();
        $this->assertDatabaseHas('attendance_sheets', ['relation_id' => $staff->id, 'relation_type' => User::class, 'gym_id' => $this->gym->id]);
        $this->get('/en/entry-code/list')->assertForbidden();
    }

    public function test_authorized_forms_keep_card_selection_without_catalog_access_but_cannot_reveal_arbitrary_assigned_cards(): void
    {
        $free = $this->code();
        $assigned = $this->code();
        $assigned->update(['activation' => true]);
        $staff = $this->employee('trainer');
        EntryPermission::query()->create(['entry_code_id' => $assigned->id, 'relation_type' => User::class, 'relation_id' => $staff->id, 'status' => true]);
        $this->grant(['members.create']);
        $this->getJson('/en/entry-code/by-gym/'.$this->gym->id)->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $free->id);
        $this->getJson('/en/entry-code/by-gym/'.$this->gym->id.'?current_id='.$assigned->id)->assertForbidden();
        $this->getJson('/en/entry-code/by-gym/'.$this->other->id)->assertForbidden();
        $this->get('/en/entry-code/list')->assertForbidden();
        $this->grant(['staff.update']);
        $this->getJson('/en/entry-code/by-gym/'.$this->gym->id.'?current_id='.$assigned->id)->assertOk()->assertJsonCount(2);
        $this->getJson('/en/entry-code/by-gym/'.$this->gym->id.'?current_id=invalid')->assertUnprocessable();
    }

    public function test_customer_creation_can_still_issue_a_card_without_catalog_permission(): void
    {
        $this->grant(['members.create']);
        $this->post('/en/person/store', ['name' => 'Customer', 'surname' => 'Entry', 'type' => 'visitor', 'birth_date' => '1990-01-01',
            'entry_code_mode' => 'new', 'entry_code_token' => 'INLINE-123'])->assertRedirect('/en/dashboard');
        $this->assertDatabaseHas('entry_codes', ['token' => 'INLINE-123', 'gym_id' => $this->gym->id]);
        $this->get('/en/entry-code/list')->assertForbidden();
    }

    public function test_owner_can_manage_codes_without_gym_entitlements(): void
    {
        $code = $this->code($this->other);
        GymModule::query()->delete();
        $this->actingAs($this->owner)->get('/en/entry-code/list')->assertOk();
        $this->get('/en/entry-code/edit/'.$code->id)->assertOk();
    }

    public function test_cached_owner_relation_cannot_expand_code_queries_to_other_gyms(): void
    {
        $own = $this->code();
        $this->code($this->other);
        $this->grant(array_values(EntryControlAccessService::CODE_PERMISSIONS));
        $this->actor->setRelation('roles', $this->owner->roles);
        $service = app(\App\Services\EntryCodes\EntryCodeService::class);
        $this->assertSame([$own->id], $service->getAllPaginated()->getCollection()->modelKeys());
        $this->actor->setRelation('roles', $this->owner->roles);
        $this->assertSame([$this->gym->id], $service->getGymsForCurrentUser()->modelKeys());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('codeActions')]
    public function test_code_actions_are_independent_and_generic_endpoints_enforce_the_same_permission(string $action): void
    {
        $code = $this->code();
        $this->grant([EntryControlAccessService::CODE_PERMISSIONS[$action]]);
        $flags = app(EntryControlAccessService::class)->capabilities($this->actor);
        foreach ($flags as $key => $allowed) $this->assertSame($key === $action, $allowed);
        $this->get('/en/entry-code/list')->assertStatus($action === 'view' ? 200 : 403);
        $this->get('/en/entry-code/create')->assertStatus($action === 'create' ? 200 : 403);
        $this->get('/en/entry-code/edit/'.$code->id)->assertStatus($action === 'update' ? 200 : 403);
        $before = $this->state();
        foreach (['create', 'update', 'delete'] as $write) {
            if ($write === $action) continue;
            match ($write) {
                'create' => $this->postJson('/en/entry-code/store', $this->payload())->assertForbidden(),
                'update' => $this->patchJson('/en/entry-code/update/'.$code->id, ['token' => 'DENIED'])->assertForbidden(),
                'delete' => $this->deleteJson('/en/entry-code/entry-codes/'.$code->id)->assertForbidden(),
            };
        }
        if ($action !== 'update') {
            $this->patchJson('/tables/entry-codes/'.$code->id.'/toggle-active', ['column' => 'status'])->assertForbidden();
            $this->patchJson('/en/entry-code/entry-codes/'.$code->id.'/toggle-active', ['column' => 'status'])->assertForbidden();
        }
        if ($action !== 'delete') $this->deleteJson('/tables/entry-codes/'.$code->id)->assertForbidden();
        $this->assertSame($before, $this->state());
        if ($action === 'create') $this->post('/en/entry-code/store', $this->payload())->assertRedirect('/en/dashboard');
        if ($action === 'update') {
            $this->patch('/en/entry-code/update/'.$code->id, ['token' => 'UPDATED'])->assertRedirect('/en/dashboard');
            $this->patchJson('/tables/entry-codes/'.$code->id.'/toggle-active', ['column' => 'status'])->assertOk();
            $this->patchJson('/en/entry-code/entry-codes/'.$code->id.'/toggle-active', ['column' => 'status'])->assertOk();
        }
        if ($action === 'delete') $this->deleteJson('/tables/entry-codes/'.$code->id)->assertOk();
    }

    public static function codeActions(): array
    {
        return array_map(fn ($action) => [$action], array_keys(EntryControlAccessService::CODE_PERMISSIONS));
    }

    public function test_old_manage_grant_is_projected_without_writes_and_split_preserves_omitted_roles(): void
    {
        $this->legacyCodes();
        $code = $this->code();
        $before = $this->state();
        $this->get('/en/entry-code/edit/'.$code->id)->assertOk();
        $this->actingAs($this->super)->get('/en/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('roles', fn ($roles) => array_diff(array_values(EntryControlAccessService::CODE_PERMISSIONS),
                collect($roles)->firstWhere('key', 'admin')['permissions']) === [])->etc());
        $this->assertSame($before, $this->state());
        // Keep the historical manage grant, but explicitly remove the projected writes.
        $this->grant(['entry.codes.manage', 'entry.codes.view']);
        $draft = app(GymRoleDraftSnapshot::class)->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole());
        foreach (EntryControlAccessService::CODE_PERMISSIONS as $permission) {
            $this->assertContains($permission, $draft['permission_scope']);
            $this->assertContains($permission, $draft['roles']['trainer']['permissions']);
        }
        $this->actingAs($this->actor)->get('/en/entry-code/list')->assertOk();
        $this->get('/en/entry-code/edit/'.$code->id)->assertForbidden();
        $this->postJson('/en/entry-code/store', $this->payload())->assertForbidden();
        $this->deleteJson('/tables/entry-codes/'.$code->id)->assertForbidden();
        $this->actingAs($this->employee('trainer'))->get('/en/entry-code/edit/'.$code->id)->assertOk();
    }

    public function test_failed_split_publication_rolls_back_and_keeps_legacy_access(): void
    {
        $this->legacyCodes();
        $before = $this->state();
        DB::unprepared("CREATE TRIGGER reject_code_split BEFORE INSERT ON activity_logs WHEN NEW.action = 'gym.roles_published' BEGIN SELECT RAISE(ABORT, 'code split failure'); END");
        try {
            $this->grant(['entry.codes.view']);
            $this->fail('Expected failed publication.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertSame($before, $this->state());
            $this->assertSame(array_fill_keys(array_keys(EntryControlAccessService::CODE_PERMISSIONS), true),
                app(EntryControlAccessService::class)->capabilities($this->actor));
        }
    }

    public function test_historical_reserved_view_and_manual_permissions_do_not_grant_catalog_access(): void
    {
        $this->legacyCodes(['entry.view', 'entry.scan.manual']);
        $this->get('/en/entry-code/list')->assertForbidden();
        $this->get('/en/entry-code/create')->assertForbidden();
    }

    private function legacyCodes(array $grants = ['entry.codes.manage']): void
    {
        $permissions = config('access.modules.entry_control.permissions');
        $editor = config('access.modules.entry_control.editor_permissions');
        config()->set(['access.modules.entry_control.permissions' => ['entry.view', 'entry.codes.manage', 'entry.scan.manual'],
            'access.modules.entry_control.editor_permissions' => ['entry.codes.manage', 'entry.scan.manual']]);
        try {
            $draft = app(GymRoleDraftSnapshot::class)->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole());
            app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'],
                ['admin' => $grants, 'trainer' => $grants], $draft['uuid']);
        } finally {
            config()->set(['access.modules.entry_control.permissions' => $permissions,
                'access.modules.entry_control.editor_permissions' => $editor]);
        }
    }

    private function grant(array $permissions): void
    {
        $draft = app(GymRoleDraftSnapshot::class)->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole());
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'], ['admin' => $permissions], $draft['uuid']);
    }

    private function employee(string $role): User
    {
        $user = User::factory()->create(['gym_id' => $this->gym->id, 'active' => true]);
        $roleId = DB::table('roles')->where('team_id', $this->gym->id)->where('name', $role)->value('id');
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $this->gym->id]);
        return $user;
    }

    private function code(?Gym $gym = null): EntryCode
    {
        return EntryCode::query()->create(['gym_id' => ($gym ?? $this->gym)->id, 'token' => (string) random_int(100000, 999999), 'type' => 'rfId', 'status' => true, 'activation' => false]);
    }

    private function payload(?Gym $gym = null): array
    {
        return ['gym_id' => ($gym ?? $this->gym)->id, 'token' => 'CREATED-100', 'type' => 'rfId', 'activation' => false];
    }

    private function scan(?EntryCode $code = null): array
    {
        return ['entry_code' => $code?->token ?? '100100', 'direction' => 'enter', 'type' => 'rfId'];
    }

    private function state(): string
    {
        return json_encode(array_map(fn ($table) => DB::table($table)->get(),
            ['entry_codes', 'entry_permissions', 'attendance_sheets', 'gym_role_drafts', 'gym_role_publications', 'role_has_permissions', 'activity_logs']), JSON_THROW_ON_ERROR);
    }

    private function maintenance(bool $active): void
    {
        $mode = Mockery::mock(MaintenanceMode::class);
        $mode->shouldReceive('active')->andReturn($active);
        $this->app->instance(MaintenanceMode::class, $mode);
    }
}
