<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymModule;
use App\Models\Partner;
use App\Models\User;
use App\Services\Access\GymRoleDraftService;
use App\Services\Access\GymRolePublicationService;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PartnerAccessTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;
    private Gym $other;
    private User $super;
    private User $actor;
    private User $owner;
    private Partner $partner;
    private Partner $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Bus::fake();
        config()->set(['sync.enabled' => false, 'permission.teams' => false]);
        $this->seed(RoleSeeder::class);
        $this->gym = Gym::query()->create(['name' => 'Partners gym']);
        $this->other = Gym::query()->create(['name' => 'Other gym']);
        $this->owner = User::factory()->create(['gym_id' => null, 'active' => true]);
        $this->owner->assignRole('owner');
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => 'partners', 'enabled' => true]);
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
        $this->partner = Partner::query()->create([...$this->payload(), 'gym_id' => $this->gym->id]);
        $this->foreign = Partner::query()->create([...$this->payload(), 'gym_id' => $this->other->id]);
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

    public function test_editor_offers_partner_permissions_without_changing_saved_scope_on_read(): void
    {
        $before = $this->definitions();
        $this->actingAs($this->super)->get('/en/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('permissions', 70)->where('permissions', fn ($permissions) => collect($permissions)->contains('key', 'partners.view'))->etc());
        $this->assertSame($before, $this->definitions());
        $this->assertNotContains('partners', json_decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->value('modules'), true));
    }

    public function test_explicit_partner_grant_extends_scope_and_publishes_without_resetting_staff_or_other_gyms(): void
    {
        $staff = $this->draft()['roles']['admin']['permissions'];
        $other = DB::table('gym_role_drafts')->where('gym_id', $this->other->id)->sole();
        $before = $this->draft();
        $this->actingAs($this->super)->patchJson('/en/gym/'.$this->gym->id.'/roles', ['draft_uuid' => $before['uuid'], 'version' => $before['version'],
            'roles' => ['admin' => [...$staff, 'partners.view']]])->assertOk();
        $after = $this->draft();
        $this->assertEqualsCanonicalizing([...$staff, 'partners.view'], $after['roles']['admin']['permissions']);
        $this->assertCount(12, $after['permission_scope']);
        $this->assertSame($before['uuid'], $after['uuid']);
        $this->assertSame($before['revision_history'][1], $after['revision_history'][1]);
        $this->assertSame((array) $other, (array) DB::table('gym_role_drafts')->where('gym_id', $this->other->id)->sole());
        $this->actingAs($this->actor)->get('/en/partner/list')->assertOk();
        $version = $after['version'];
        $this->grant(['partners.view']);
        $this->assertSame($version, $this->draft()['version']);
    }

    public function test_failed_publication_rolls_back_the_new_permission_scope_and_grants(): void
    {
        $before = $this->definitions();
        DB::unprepared("CREATE TRIGGER reject_partner_publication BEFORE INSERT ON activity_logs WHEN NEW.action = 'gym.roles_published' BEGIN SELECT RAISE(ABORT, 'partner publication failure'); END");
        try {
            $this->grant(['partners.view']);
            $this->fail('Expected publication failure.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertSame($before, $this->definitions());
        }
    }

    public function test_scope_extension_preserves_previously_published_partner_grants_for_omitted_roles(): void
    {
        $permissionId = DB::table('permissions')->insertGetId(['name' => 'partners.view', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        $globalAdmin = DB::table('roles')->where('name', 'admin')->whereNull('team_id')->where('guard_name', 'web')->value('id');
        DB::table('role_has_permissions')->insert(['role_id' => $globalAdmin, 'permission_id' => $permissionId]);
        $gym = Gym::query()->create(['name' => 'Inherited legacy grants']);
        GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => 'partners', 'enabled' => true]);
        app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
        $super = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $id = DB::table('roles')->where('name', 'super_admin')->where('team_id', $gym->id)->value('id');
        DB::table('model_has_roles')->insert(['role_id' => $id, 'model_type' => $super->getMorphClass(), 'model_id' => $super->id, 'team_id' => $gym->id]);
        $row = DB::table('gym_role_drafts')->where('gym_id', $gym->id)->sole();
        $service = app(GymRoleDraftService::class);
        $before = app(\App\Support\Access\GymRoleDraftSnapshot::class)->decode($row);
        $editor = $service->editorConfiguration($before, $gym->id);
        $this->assertContains('partners.view', $editor['roles']['admin']['permissions']);
        $service->updatePermissions($super, $gym->id, $row->version, ['trainer' => ['partners.create']], $row->uuid);
        $packet = app(GymRolePublicationService::class)->snapshot(DB::connection(), $gym->uuid);
        $this->assertContains('partners.view', $packet['roles']['admin']['permissions']);
        $this->assertSame(['partners.create'], $packet['roles']['trainer']['permissions']);
    }

    public function test_missing_permissions_block_all_direct_partner_and_generic_mutations(): void
    {
        $before = $this->partner->fresh()->getAttributes();
        foreach ([['get', '/en/partner/list'], ['get', '/en/partner/create'], ['get', '/en/partner/edit/'.$this->partner->id],
            ['post', '/en/partner/store'], ['patch', '/en/partner/update/'.$this->partner->id],
            ['patch', '/tables/partners/'.$this->partner->id.'/toggle-active'], ['delete', '/tables/partners/'.$this->partner->id],
            ['patch', '/en/partner/partners/'.$this->partner->id.'/toggle-active'], ['delete', '/en/partner/partners/'.$this->partner->id]] as [$method, $url]) {
            $this->json(strtoupper($method), $url, [...$this->payload(), 'column' => 'status'])->assertForbidden();
        }
        $this->assertSame($before, $this->partner->fresh()->getAttributes());
        $this->assertDatabaseCount('partners', 2);
    }

    public function test_view_only_controls_menu_and_buttons_and_module_disable_blocks_list(): void
    {
        $this->grant(['partners.view']);
        $this->get('/en/partner/list')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('canViewPartners', true)->where('partnerCapabilities', ['view' => true, 'create' => false, 'update' => false, 'delete' => false])
            ->has('partners.data', 1)->where('partners.data.0.id', $this->partner->id)->etc());
        $this->get('/en/partner/create')->assertForbidden();
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'partners')->update(['enabled' => false]);
        $this->get('/en/partner/list')->assertForbidden();
        $this->get('/en/dashboard')->assertOk()->assertInertia(fn (Assert $p) => $p->where('canViewPartners', false)->etc());
    }

    public function test_create_only_assigns_the_actual_gym_and_redirects_to_accessible_dashboard(): void
    {
        $this->grant(['partners.create']);
        $this->get('/en/partner/create')->assertOk()->assertInertia(fn (Assert $p) => $p->where('canViewPartners', false)->etc());
        $this->post('/en/partner/store', [...$this->payload(), 'gym_id' => $this->other->id])->assertRedirect('/en/dashboard');
        $this->assertSame($this->gym->id, Partner::query()->latest('id')->first()->gym_id);
        $this->get('/en/partner/list')->assertForbidden();
    }

    public function test_update_and_status_changes_use_update_permission_without_allowing_gym_moves(): void
    {
        $this->grant(['partners.update']);
        $this->get('/en/partner/edit/'.$this->partner->id)->assertOk();
        $this->patch('/en/partner/update/'.$this->partner->id, ['name' => 'Changed', 'gym_id' => $this->other->id])->assertRedirect('/en/dashboard');
        $this->assertSame('Changed', $this->partner->fresh()->name);
        $this->assertSame($this->gym->id, $this->partner->fresh()->gym_id);
        $this->patchJson('/tables/partners/'.$this->partner->id.'/toggle-active', ['column' => 'status'])->assertOk();
        $this->assertFalse((bool) $this->partner->fresh()->status);
        $this->deleteJson('/tables/partners/'.$this->partner->id)->assertForbidden();
    }

    public function test_delete_is_separate_from_update_and_works_through_localized_and_generic_routes(): void
    {
        $this->grant(['partners.delete']);
        $this->patchJson('/tables/partners/'.$this->partner->id.'/toggle-active', ['column' => 'status'])->assertForbidden();
        $this->deleteJson('/en/partner/partners/'.$this->partner->id)->assertOk();
        $this->assertSoftDeleted($this->partner);
    }

    public function test_all_partner_grants_still_refuse_foreign_records_and_forged_gym_filters(): void
    {
        $this->grant(['partners.view', 'partners.create', 'partners.update', 'partners.delete']);
        $before = $this->foreign->fresh()->getAttributes();
        $this->get('/en/partner/list?gym_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p) => $p->has('partners.data', 1)->where('partners.data.0.id', $this->partner->id)->etc());
        $this->get('/en/partner/edit/'.$this->foreign->id)->assertForbidden();
        $this->patchJson('/en/partner/update/'.$this->foreign->id, $this->payload())->assertForbidden();
        $this->patchJson('/tables/partners/'.$this->foreign->id.'/toggle-active', ['column' => 'status'])->assertForbidden();
        $this->deleteJson('/tables/partners/'.$this->foreign->id)->assertForbidden();
        $this->assertSame($before, $this->foreign->fresh()->getAttributes());
    }

    public function test_partner_documents_obey_module_permissions_and_gym_ownership(): void
    {
        Storage::fake('public');
        $doc = $this->partner->documents()->create(['gym_id' => $this->gym->id, 'type' => 'contract', 'file_path' => 'partner.pdf']);
        $foreignDoc = $this->foreign->documents()->create(['gym_id' => $this->other->id, 'type' => 'contract', 'file_path' => 'foreign.pdf']);
        $this->getJson('/documents/partner/'.$this->partner->id)->assertForbidden();
        $this->deleteJson('/documents/'.$doc->id)->assertForbidden();
        $this->grant(['partners.update']);
        $this->getJson('/documents/partner/'.$this->partner->id)->assertOk();
        $this->post('/documents/partner/'.$this->foreign->id, ['type' => 'contract', 'documents' => [UploadedFile::fake()->create('contract.pdf', 1, 'application/pdf')]])->assertForbidden();
        $this->deleteJson('/documents/'.$foreignDoc->id)->assertForbidden();
        $this->deleteJson('/documents/'.$doc->id)->assertOk();
        $this->assertDatabaseMissing('documents', ['id' => $doc->id]);
    }

    public function test_deleted_partner_cannot_bypass_document_authorization(): void
    {
        $doc = $this->foreign->documents()->create(['gym_id' => $this->other->id, 'type' => 'contract', 'file_path' => 'foreign.pdf']);
        $this->foreign->delete();
        $this->deleteJson('/documents/'.$doc->id)->assertNotFound();
        $this->assertDatabaseHas('documents', ['id' => $doc->id]);
    }

    public function test_module_off_blocks_all_actions_even_when_role_grants_exist(): void
    {
        $this->grant(['partners.view', 'partners.create', 'partners.update', 'partners.delete']);
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'partners')->update(['enabled' => false]);
        $this->test_missing_permissions_block_all_direct_partner_and_generic_mutations();
    }

    private function employee(string $role): User
    {
        $u = User::factory()->create(['gym_id' => $this->gym->id, 'active' => true]);
        $id = DB::table('roles')->where('name', $role)->where('team_id', $this->gym->id)->where('guard_name', 'web')->value('id');
        DB::table('model_has_roles')->insert(['role_id' => $id, 'model_type' => $u->getMorphClass(), 'model_id' => $u->id, 'team_id' => $this->gym->id]);
        return $u;
    }

    private function grant(array $permissions): void
    {
        $draft = $this->draft();
        $staff = array_values(array_filter($draft['roles']['admin']['permissions'], fn ($p) => ! str_starts_with($p, 'partners.')));
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'], ['admin' => [...$staff, ...$permissions]], $draft['uuid']);
    }

    private function draft(): array
    {
        return app(\App\Support\Access\GymRoleDraftSnapshot::class)->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole());
    }

    private function definitions(): string
    {
        return json_encode([DB::table('gym_role_drafts')->get(), DB::table('gym_role_publications')->get(), DB::table('role_has_permissions')->get()], JSON_THROW_ON_ERROR);
    }

    private function payload(): array
    {
        return ['name' => 'Partner', 'account_number' => '1234', 'contract_number' => 'C-1', 'address' => 'Address',
            'phone' => '123456789', 'email' => 'partner@example.test', 'contact_full_name' => 'Contact', 'contact_phone' => null];
    }

    private function maintenance(bool $active): void
    {
        $m = Mockery::mock(MaintenanceMode::class);
        $m->shouldReceive('active')->andReturn($active);
        $m->shouldReceive('data')->andReturn([]);
        app()->instance(MaintenanceMode::class, $m);
    }
}
