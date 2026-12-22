<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymModule;
use App\Models\Person;
use App\Models\EntryCode;
use App\Models\EntryPermission;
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

class MemberAccessTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;
    private Gym $other;
    private User $super;
    private User $actor;
    private User $owner;
    private Person $person;
    private Person $foreign;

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
            GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => 'members', 'enabled' => true]);
            GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => 'entry_control', 'enabled' => true]);
            GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => 'contact_notes', 'enabled' => true]);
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
        $this->person = Person::query()->create($this->payload());
        $this->person->gyms()->attach($this->gym->id);
        $this->foreign = Person::query()->create([...$this->payload(), 'name' => 'Foreign']);
        $this->foreign->gyms()->attach($this->other->id);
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

    public function test_no_grants_block_direct_routes_before_validation_and_generic_delete(): void
    {
        $before = $this->person->fresh()->getAttributes();
        foreach ([['GET', '/en/person/list'], ['GET', '/en/person/create'], ['POST', '/en/person/store'],
            ['GET', '/en/person/profile/'], ['GET', '/en/person/edit/'], ['PATCH', '/en/person/update/'],
            ['GET', '/en/person/visits/'], ['POST', '/en/person/visits/'], ['POST', '/en/person/profile/ID/notes'],
            ['PATCH', '/en/person/ID/block'], ['DELETE', '/tables/people/']] as [$method, $url]) {
            $url = str_replace('ID', $this->person->id, $url);
            if (str_ends_with($url, '/')) $url .= $this->person->id;
            $this->json($method, $url, [])->assertForbidden();
        }
        $this->assertSame($before, $this->person->fresh()->getAttributes());
    }

    public function test_view_only_shows_own_clients_and_disables_actions_and_module_off_revokes_access(): void
    {
        $this->grant(['members.view']);
        $this->get('/en/person/list?gym_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('canViewMembers', true)->where('canViewMemberProfile', false)->has('people.data', 1)->where('people.data.0.id', $this->person->id)
            ->where('people.data.0.memberActions.profile', false)->where('people.data.0.memberActions.update', false)->where('people.data.0.memberActions.delete', false)->etc());
        $this->get('/en/person/profile/'.$this->person->id)->assertForbidden();
        $this->get('/en/person/profile/'.$this->foreign->id)->assertForbidden();
        $this->getJson('/documents/person/'.$this->foreign->id)->assertForbidden();
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'members')->update(['enabled' => false]);
        $this->get('/en/person/list')->assertForbidden();
        $this->get('/en/dashboard')->assertOk()->assertInertia(fn (Assert $p) => $p->where('canViewMembers', false)->etc());
    }

    public function test_creation_assigns_actual_gym_and_has_an_accessible_return_without_view(): void
    {
        $this->grant(['members.create']);
        $this->get('/en/person/create')->assertOk();
        GymModule::where('gym_id', $this->gym->id)->where('module_key', 'contact_notes')->update(['enabled' => false]);
        $this->getJson('/en/contact-notes/lookup?phone=077123456')->assertOk();
        $this->get('/en/contact-notes')->assertForbidden();
        $this->post('/en/person/store', [...$this->payload(), 'gym_id' => $this->other->id, 'gym_ids' => [$this->other->id],
            'entry_code_mode' => 'new', 'entry_code_token' => 'NEW-CARD'])->assertRedirect('/en/dashboard');
        $created = Person::query()->latest('id')->first();
        $this->assertEquals([$this->gym->id], $created->gyms->modelKeys());
        $this->get('/en/person/list')->assertForbidden();
    }

    public function test_update_does_not_grant_block_or_delete_and_cannot_move_client_or_use_foreign_card(): void
    {
        $this->grant(['members.update']);
        $this->get('/en/person/edit/'.$this->person->id)->assertOk();
        $this->patch('/en/person/update/'.$this->person->id, [...$this->payload(), 'name' => 'Edited',
            'gym_ids' => [$this->other->id]])->assertRedirect('/en/dashboard');
        $this->assertSame('Client', $this->person->fresh()->name);
        $this->assertEquals([$this->gym->id], $this->person->fresh()->gyms->modelKeys());
        $code = EntryCode::query()->create(['gym_id' => $this->other->id, 'token' => 'OTHER', 'type' => 'rfId', 'status' => true, 'activation' => false]);
        $this->patchJson('/en/person/update/'.$this->person->id, ['entry_code_id' => $code->id])->assertUnprocessable();
        $this->patchJson('/en/person/'.$this->person->id.'/block')->assertForbidden();
        $this->deleteJson('/tables/people/'.$this->person->id)->assertForbidden();
    }

    public function test_block_and_unlink_are_independent_permissions_and_mobile_identity_survives(): void
    {
        $this->grant(['members.block']);
        $this->patch('/en/person/'.$this->person->id.'/block')->assertRedirect();
        $this->assertTrue($this->person->fresh()->is_blocked);
        $this->deleteJson('/tables/people/'.$this->person->id)->assertForbidden();
        $this->grant(['members.delete']);
        $this->deleteJson('/tables/people/'.$this->person->id)->assertOk();
        $this->assertNotSoftDeleted($this->person);
        $this->assertSoftDeleted('gym_person', ['person_id' => $this->person->id, 'gym_id' => $this->gym->id]);
    }

    public function test_all_grants_cannot_mutate_foreign_clients_or_delete_shared_clients(): void
    {
        $this->grant(['members.view', 'members.profile.view', 'members.create', 'members.update', 'members.delete', 'members.block', 'members.visits.record', 'entry.scan.manual', 'contact_notes.access']);
        $before = $this->foreign->fresh()->getAttributes();
        $this->get('/en/person/edit/'.$this->foreign->id)->assertForbidden();
        $this->patchJson('/en/person/update/'.$this->foreign->id, $this->payload())->assertForbidden();
        $this->patchJson('/en/person/'.$this->foreign->id.'/block')->assertForbidden();
        $this->deleteJson('/tables/people/'.$this->foreign->id)->assertForbidden();
        $this->postJson('/en/person/visits/'.$this->foreign->id, [])->assertForbidden();
        $this->postJson('/en/person/profile/'.$this->foreign->id.'/notes', ['note' => 'Forged'])->assertForbidden();
        $this->assertSame($before, $this->foreign->fresh()->getAttributes());
        $this->person->gyms()->attach($this->other->id);
        $this->deleteJson('/tables/people/'.$this->person->id)->assertForbidden();
    }

    public function test_shared_profile_and_card_filter_do_not_expose_foreign_gym_data(): void
    {
        $this->grant(['members.view', 'members.profile.view']);
        $this->person->gyms()->attach($this->other->id);
        $code = EntryCode::query()->create(['gym_id' => $this->other->id, 'token' => 'SECRET-CARD', 'type' => 'rfId', 'status' => true, 'activation' => true]);
        EntryPermission::query()->create(['entry_code_id' => $code->id, 'relation_type' => Person::class, 'relation_id' => $this->person->id, 'status' => true]);
        $this->get('/en/person/profile/'.$this->person->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('person.gyms', 1)->where('person.gyms.0.id', $this->gym->id)->where('entryCode', null)->has('person.entry_permissions', 0)->etc());
        $this->get('/en/person/list?entry_code=SECRET-CARD')->assertOk()->assertInertia(fn (Assert $p) => $p->has('people.data', 0)->etc());
    }

    public function test_customer_scope_extension_publishes_without_changing_other_modules_or_gyms(): void
    {
        $before = $this->draft();
        $other = DB::table('gym_role_drafts')->where('gym_id', $this->other->id)->sole();
        $this->grant(['members.view']);
        $after = $this->draft();
        $this->assertContains('members', $after['modules']);
        $this->assertCount(16, $after['permission_scope']);
        $this->assertSame($before['uuid'], $after['uuid']);
        $this->assertSame((array) $other, (array) DB::table('gym_role_drafts')->where('gym_id', $this->other->id)->sole());
        $this->assertEqualsCanonicalizing([...$before['roles']['admin']['permissions'], 'members.view'], $after['roles']['admin']['permissions']);
        $this->get('/en/person/list')->assertOk();
    }

    public function test_visits_permission_allows_visit_page_without_profile_and_revocation_takes_effect(): void
    {
        $this->grant(['members.visits.record', 'entry.scan.manual']);
        $this->get('/en/person/visits/'.$this->person->id)->assertOk()->assertInertia(fn (Assert $p) => $p->where('canViewMembers', false)->where('canViewMemberProfile', false)
            ->missing('person.passport_series')->missing('person.address')->missing('person.password')->missing('person.fcm_token')->etc());
        $this->get('/en/person/profile/'.$this->person->id)->assertForbidden();
        $this->grant([]);
        $this->get('/en/person/visits/'.$this->person->id)->assertForbidden();
        $this->assertDatabaseCount('attendance_sheets', 0);
    }

    public function test_manual_card_scanning_checks_members_permissions_before_broadcast_or_attendance(): void
    {
        $code = EntryCode::query()->create(['gym_id' => $this->gym->id, 'token' => '100100', 'type' => 'rfId', 'status' => true, 'activation' => true]);
        EntryPermission::query()->create(['entry_code_id' => $code->id, 'relation_type' => Person::class, 'relation_id' => $this->person->id, 'status' => true]);
        $this->postJson('/en/person/manual-scan', ['entry_code' => '100100', 'direction' => 'enter', 'type' => 'rfId'])->assertForbidden();
        $this->grant(['members.visits.record', 'entry.scan.manual']);
        $checker = Mockery::mock(\App\Interfaces\Turnstile\CheckEntryCodeInterface::class);
        $checker->shouldReceive('checkEntryCode')->once()->andReturn((object) ['result' => $code]);
        $this->app->instance(\App\Interfaces\Turnstile\CheckEntryCodeInterface::class, $checker);
        \Illuminate\Support\Facades\Event::fake([\App\Events\TurnstileEntryDetected::class]);
        $this->postJson('/en/person/manual-scan', ['entry_code' => '100100', 'direction' => 'enter', 'type' => 'rfId'])->assertOk();
        $this->get('/en/person/visits/'.$this->person->id)->assertOk();
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'members')->update(['enabled' => false]);
        $this->postJson('/en/person/manual-scan', ['entry_code' => '100100', 'direction' => 'enter', 'type' => 'rfId'])->assertForbidden();
        $this->assertDatabaseCount('attendance_sheets', 0);
    }

    public function test_notes_require_their_own_permission_and_remain_in_the_actual_gym(): void
    {
        $seller = $this->employee('sales_manager');
        $this->person->update(['phone' => '+37499123456']);
        $this->grant(['members.view']);
        $this->postJson('/en/person/profile/'.$this->person->id.'/notes', ['note' => 'Denied', 'sales_manager_id' => $seller->id])->assertForbidden();
        $this->grant(['members.view', 'members.profile.view', 'contact_notes.access']);
        $this->post('/en/person/profile/'.$this->person->id.'/notes', ['note' => 'Allowed', 'sales_manager_id' => $seller->id])->assertRedirect();
        $this->assertDatabaseHas('contact_notes', ['note' => 'Allowed', 'user_id' => $seller->id]);
        $this->assertDatabaseMissing('contact_notes', ['note' => 'Denied']);
    }

    public function test_documents_require_member_access_and_filter_other_gyms_files(): void
    {
        $this->person->documents()->create(['gym_id' => $this->gym->id, 'type' => 'contract', 'file_path' => 'own.pdf']);
        $this->person->documents()->create(['gym_id' => $this->other->id, 'type' => 'contract', 'file_path' => 'other.pdf']);
        $this->getJson('/documents/person/'.$this->person->id)->assertForbidden();
        $this->grant(['members.view', 'members.profile.view']);
        $this->getJson('/documents/person/'.$this->person->id)->assertOk()->assertJsonCount(1)->assertJsonFragment(['file_path' => 'own.pdf']);
        $this->getJson('/documents/person/'.$this->foreign->id)->assertForbidden();
    }

    public function test_one_save_changes_multiple_modules_atomically_and_does_not_apply_a_partial_failure(): void
    {
        foreach (['staff', 'partners'] as $module) {
            GymModule::query()->create(['gym_id' => $this->gym->id, 'module_key' => $module, 'enabled' => true]);
        }
        $before = $this->draft();
        $roles = ['admin' => [...$before['roles']['admin']['permissions'], 'members.view', 'partners.view']];
        $this->actingAs($this->super)->patchJson('/en/gym/'.$this->gym->id.'/roles', [
            'draft_uuid' => $before['uuid'], 'version' => $before['version'], 'roles' => $roles])->assertOk();
        $saved = $this->draft();
        $this->assertCount(20, $saved['permission_scope']);
        $this->assertSame($before['version'] + 1, $saved['version']);
        $this->assertContains('members.view', $saved['roles']['admin']['permissions']);
        $this->assertContains('partners.view', $saved['roles']['admin']['permissions']);
        $this->patchJson('/en/gym/'.$this->gym->id.'/roles', [
            'draft_uuid' => $before['uuid'], 'version' => $before['version'], 'roles' => ['admin' => []]])->assertConflict();
        $this->assertSame($saved, $this->draft());
        DB::unprepared("CREATE TRIGGER reject_multi_module_publication BEFORE INSERT ON activity_logs WHEN NEW.action = 'gym.roles_published' BEGIN SELECT RAISE(ABORT, 'publication failure'); END");
        try {
            app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $saved['version'], ['admin' => []], $saved['uuid']);
            $this->fail('Expected publication failure.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertSame($saved, $this->draft());
        }
    }

    public function test_native_document_upload_and_delete_require_update_and_preserve_other_gyms_files(): void
    {
        Storage::fake('public');
        $own = $this->person->documents()->create(['gym_id' => $this->gym->id, 'type' => 'contract', 'file_path' => 'own.pdf']);
        $foreign = $this->person->documents()->create(['gym_id' => $this->other->id, 'type' => 'contract', 'file_path' => 'other.pdf']);
        $this->deleteJson('/documents/'.$own->id)->assertForbidden();
        $this->post('/documents/person/'.$this->person->id, ['type' => 'contract', 'documents' => [UploadedFile::fake()->create('contract.pdf', 1, 'application/pdf')]])->assertForbidden();
        $this->grant(['members.update']);
        $this->deleteJson('/documents/'.$foreign->id)->assertForbidden();
        $this->deleteJson('/documents/'.$own->id)->assertOk();
        $this->post('/documents/person/'.$this->person->id, ['type' => 'contract', 'documents' => [UploadedFile::fake()->create('contract.pdf', 1, 'application/pdf')]])->assertOk();
        $this->assertSame($this->gym->id, $this->person->documents()->latest('id')->first()->gym_id);
        $this->foreign->delete();
    }

    public function test_shared_client_identity_is_read_only_and_other_gyms_cards_survive_edit(): void
    {
        $this->grant(['members.view', 'members.update', 'members.block', 'members.delete']);
        $this->person->gyms()->attach($this->other->id);
        $foreignCard = EntryCode::query()->create(['gym_id' => $this->other->id, 'token' => 'FOREIGN-CARD', 'type' => 'rfId', 'status' => true, 'activation' => true]);
        EntryPermission::query()->create(['entry_code_id' => $foreignCard->id, 'relation_type' => Person::class, 'relation_id' => $this->person->id, 'status' => true]);
        $this->patch('/en/person/update/'.$this->person->id, [...$this->payload(), 'name' => 'Shared updated'])->assertRedirect('/en/person/list');
        $this->assertSame('Client', $this->person->fresh()->name);
        $this->assertDatabaseHas('entry_permissions', ['entry_code_id' => $foreignCard->id, 'relation_id' => $this->person->id, 'deleted_at' => null]);
        $this->assertTrue($foreignCard->fresh()->activation);
        $this->assertCount(2, $this->person->fresh()->gyms);
        $this->patch('/en/person/'.$this->person->id.'/block')->assertRedirect();
        $this->assertTrue($this->person->fresh()->is_blocked);
        $this->deleteJson('/tables/people/'.$this->person->id)->assertForbidden();
    }

    public function test_profile_only_allows_own_card_and_documents_without_list_or_menu(): void
    {
        $this->grant(['members.profile.view']);
        $this->get('/en/person/list')->assertForbidden();
        $this->get('/en/person/profile/'.$this->person->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('canViewMembers', false)->where('canViewMemberProfile', true)->etc());
        $this->getJson('/documents/person/'.$this->person->id)->assertOk();
        $this->get('/en/person/profile/'.$this->foreign->id)->assertForbidden();
        $this->getJson('/documents/person/'.$this->foreign->id)->assertForbidden();
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'members')->update(['enabled' => false]);
        $this->get('/en/person/profile/'.$this->person->id)->assertForbidden();
    }

    public function test_list_only_does_not_serialize_private_profile_fields_or_allow_documents(): void
    {
        $this->person->update(['passport_series' => 'PRIVATE', 'address' => 'Private address', 'fcm_token' => 'PRIVATE-TOKEN']);
        $this->grant(['members.view']);
        $this->get('/en/person/list')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('people.data.0.name', $this->person->name)->where('people.data.0.memberActions.profile', false)
            ->missing('people.data.0.passport_series')->missing('people.data.0.address')
            ->missing('people.data.0.fcm_token')->missing('people.data.0.password')->etc());
        $this->getJson('/documents/person/'.$this->person->id)->assertForbidden();
        $this->get('/en/person/profile/'.$this->person->id)->assertForbidden();
    }

    public function test_revoking_profile_keeps_list_and_does_not_fall_back_to_combined_view_after_review(): void
    {
        $this->grant(['members.view', 'members.profile.view']);
        $this->get('/en/person/profile/'.$this->person->id)->assertOk();
        $this->grant(['members.view']);
        $this->get('/en/person/list')->assertOk();
        $this->get('/en/person/profile/'.$this->person->id)->assertForbidden();
        $this->getJson('/documents/person/'.$this->person->id)->assertForbidden();
    }

    public function test_old_combined_grant_is_preserved_without_writes_then_split_preserves_omitted_roles(): void
    {
        $this->legacyCombinedView();
        $before = $this->definitions();
        $this->assertFalse(DB::table('permissions')->where('name', 'members.profile.view')->exists());
        $this->get('/en/person/profile/'.$this->person->id)->assertOk();
        $this->actingAs($this->super)->get('/en/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('roles', fn ($rows) => in_array('members.profile.view', collect($rows)->firstWhere('key', 'admin')['permissions'], true))
            ->etc());
        $this->assertSame($before, $this->definitions());
        $this->grant(['members.view']); // Explicitly uncheck the projected profile permission for admin only.
        $after = $this->draft();
        $this->assertContains('members.profile.view', $after['permission_scope']);
        $this->assertNotContains('members.profile.view', $after['roles']['admin']['permissions']);
        $this->assertContains('members.profile.view', $after['roles']['trainer']['permissions']);
        $this->actingAs($this->actor)->get('/en/person/profile/'.$this->person->id)->assertForbidden();
        $this->get('/en/person/list')->assertOk();
    }

    public function test_failed_split_publication_keeps_old_combined_access_and_draft_identity(): void
    {
        $this->legacyCombinedView();
        $before = $this->definitions();
        DB::unprepared("CREATE TRIGGER reject_profile_split BEFORE INSERT ON activity_logs WHEN NEW.action = 'gym.roles_published' BEGIN SELECT RAISE(ABORT, 'profile split failure'); END");
        try {
            $this->grant(['members.view']);
            $this->fail('Expected a failed publication.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertSame($before, $this->definitions());
            $this->get('/en/person/profile/'.$this->person->id)->assertOk();
        }
    }

    public function test_active_service_badges_preserve_member_permissions_and_only_show_sales_of_the_current_gym(): void
    {
        $this->person->gyms()->attach($this->other->id);
        foreach ([$this->gym, $this->other] as $gym) {
            $service = \App\Models\VisitorService::query()->create(['gym_id' => $gym->id, 'name' => 'Service '.$gym->id,
                'price' => 1000, 'active' => true]);
            \App\Models\VisitorServiceSale::query()->create(['visitor_service_id' => $service->id,
                'gym_id' => $gym->id, 'person_id' => $this->person->id, 'sold_by' => $this->super->id,
                'name' => 'Service '.$gym->id, 'price' => 1000, 'payment_method' => 'cash',
                'starts_on' => today()->subDay(), 'ends_on' => today()->addDay(), 'status' => 'active']);
        }
        GymModule::query()->create(['gym_id' => $this->gym->id, 'module_key' => 'visitor_services', 'enabled' => true]);
        $this->grant(['members.view']);
        $this->get('/en/person/list')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->missing('people.data.0.active_visitor_services')->etc());
        $this->grant(['members.view', 'visitor_services.view']);
        $this->get('/en/person/list?gym_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('people.data', 1)->has('people.data.0.active_visitor_services', 1)
            ->where('people.data.0.active_visitor_services.0.name', 'Service '.$this->gym->id)
            ->where('people.data.0.memberActions.profile', false)->where('people.data.0.memberActions.update', false)
            ->has('people.data.0.gyms', 1)->where('people.data.0.gyms.0.id', $this->gym->id)->etc());
        $this->get('/en/person/profile/'.$this->person->id)->assertForbidden();
        $this->grant([]);
        $this->get('/en/person/list')->assertForbidden();
    }

    public function test_pagination_and_append_keep_customers_scoped_and_recheck_module_access(): void
    {
        $this->grant(['members.view']);
        for ($i = 0; $i < 120; $i++) {
            $client = Person::query()->create([...$this->payload(), 'name' => 'Paged '.$i]);
            $client->gyms()->attach($this->gym->id);
        }
        foreach ([['10', 10], ['999999', 20], ['all', 100]] as [$size, $count]) {
            $this->get('/en/person/list?per_page='.$size.'&gym_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p) => $p
                ->has('people.data', $count)->where('people.total', 121)
                ->where('people.data', fn ($rows) => ! collect($rows)->contains('id', $this->foreign->id))->etc());
        }
        $headers = ['X-List-Append' => 'people'];
        $this->get('/en/person/list?per_page=all&page=2&gym_id='.$this->other->id, $headers)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('people.data', 21)->where('people.total', 121)->where('people.current_page', 2)
            ->where('people.data', fn ($rows) => ! collect($rows)->contains('id', $this->foreign->id))->etc());
        GymModule::where('gym_id', $this->gym->id)->where('module_key', 'members')->update(['enabled' => false]);
        $this->get('/en/person/list?per_page=all&page=2', $headers)->assertForbidden();
    }

    private function legacyCombinedView(): void
    {
        $permissions = config('access.modules.members.permissions');
        config()->set('access.modules.members.permissions', array_values(array_diff($permissions, ['members.profile.view'])));
        try {
            $draft = $this->draft();
            app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'], [
                'admin' => [...$draft['roles']['admin']['permissions'], 'members.view'],
                'trainer' => [...$draft['roles']['trainer']['permissions'], 'members.view'],
            ], $draft['uuid']);
        } finally {
            config()->set('access.modules.members.permissions', $permissions);
        }
    }

    private function employee(string $role): User
    {
        $u = User::factory()->create(['gym_id' => $this->gym->id, 'active' => true]);
        $id = DB::table('roles')->where('name', $role)->where('team_id', $this->gym->id)->where('guard_name', 'web')->value('id');
        DB::table('model_has_roles')->insert(['role_id' => $id, 'model_type' => $u->getMorphClass(), 'model_id' => $u->id, 'team_id' => $this->gym->id]);
        return $u;
    }

    public function test_mobile_customer_token_keeps_own_profile_access_with_scoped_staff_roles(): void
    {
        $this->person->update(['phone' => '077123456']);
        $this->foreign->update(['phone' => '091111111']);
        $before = $this->foreign->fresh()->getAttributes();
        $this->grant([]);
        $this->withToken($this->person->createToken('mobile', ['mobile'])->plainTextToken);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/mobile/v1/me')->assertOk()->assertJsonPath('data.id', $this->person->id);
        $this->putJson('/api/mobile/v1/me', ['name' => 'Mobile update', 'phone' => '+37477123456', 'id' => $this->foreign->id])->assertOk();
        $this->assertSame('Mobile update', $this->person->fresh()->name);
        $this->assertSame('37477123456', $this->person->fresh()->phone);
        $this->assertSame($before, $this->foreign->fresh()->getAttributes());
        $this->putJson('/api/mobile/v1/me', ['phone' => '+37491111111'])->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->putJson('/api/mobile/v1/me', ['phone' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->putJson('/api/mobile/v1/me', ['phone' => ['077123456']])->assertUnprocessable()->assertJsonValidationErrors('phone');
    }

    public function test_employee_session_cannot_act_as_a_mobile_customer(): void
    {
        $this->getJson('/api/mobile/v1/me')->assertForbidden();
    }

    public function test_direct_crm_service_preserves_identity_and_keeps_native_photo_upload(): void
    {
        Storage::fake('public');
        $this->grant(['members.update']);
        $before = $this->person->fresh()->getAttributes();
        $dto = \App\DTO\People\PersonDTO::fromArray([
            ...$this->payload(), 'name' => 'Forged', 'phone' => '077777777', 'password' => 'new-password',
            'image' => UploadedFile::fake()->createWithContent('local.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a9WQAAAAASUVORK5CYII=')),
        ]);
        app(\App\Services\People\PersonService::class)->update($this->person->id, $dto);
        $current = $this->person->fresh();
        foreach (['name', 'phone', 'password', 'birth_date', 'uuid', 'version'] as $field) $this->assertSame($before[$field], $current->getRawOriginal($field));
        $this->assertNotNull($current->image);
        Storage::disk('public')->assertExists($current->image);
    }

    public function test_native_staff_document_mutations_require_staff_update(): void
    {
        Storage::fake('public');
        GymModule::updateOrCreate(['gym_id' => $this->gym->id, 'module_key' => 'staff'], ['enabled' => true]);
        $save = function (array $permissions): void {
            $draft = $this->draft();
            app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'], ['admin' => $permissions], $draft['uuid']);
        };
        $save(['staff.profile.view']);
        $url = '/documents/user/'.$this->actor->id;
        $this->getJson($url)->assertOk();
        $this->post($url, ['type' => 'contract', 'documents' => [UploadedFile::fake()->create('contract.pdf', 1, 'application/pdf')]])->assertForbidden();
        $save(['staff.update']);
        $this->post($url, ['type' => 'contract', 'documents' => [UploadedFile::fake()->create('contract.pdf', 1, 'application/pdf')]])->assertOk();
        $document = $this->actor->documents()->firstOrFail();
        $this->assertSame($this->gym->id, $document->gym_id);
        $this->deleteJson('/documents/'.$document->id)->assertOk();
    }

    private function grant(array $permissions): void
    {
        $draft = $this->draft();
        $staff = array_values(array_filter($draft['roles']['admin']['permissions'], fn ($p) => ! str_starts_with($p, 'members.') && $p !== 'contact_notes.access'));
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
        return ['name' => 'Client', 'surname' => 'Test', 'type' => 'visitor', 'birth_date' => '1990-01-01'];
    }

    private function maintenance(bool $active): void
    {
        $mode = Mockery::mock(MaintenanceMode::class);
        $mode->shouldReceive('active')->andReturn($active);
        $this->app->instance(MaintenanceMode::class, $mode);
    }
}
