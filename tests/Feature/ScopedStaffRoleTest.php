<?php

namespace Tests\Feature;

use App\DTO\User\UserDTO;
use App\Enums\Sync\AggregateType;
use App\Jobs\SyncAggregateJob;
use App\Models\Gym;
use App\Models\GymModule;
use App\Models\User;
use App\Services\Access\GymRoleDraftService;
use App\Services\Access\GymRolePublicationService;
use App\Services\Gyms\GymService;
use App\Services\Users\ScopedStaffRoleService;
use App\Services\Users\StaffAccessService;
use App\Services\Users\UserService;
use App\Support\Access\GymRoleDraftSnapshot;
use Closure;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Same application-level scoped staff behavior in SEV and native SPITAK. */
class ScopedStaffRoleTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private Gym $other;

    private User $owner;

    private User $admin;

    private User $staff;

    private User $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Bus::fake();
        config()->set('sync.enabled', false);
        config()->set('permission.teams', false);
        $this->seed(RoleSeeder::class);
        $this->gym = Gym::query()->create(['name' => 'First gym']);
        $this->other = Gym::query()->create(['name' => 'Second gym']);
        $this->owner = User::factory()->create(['gym_id' => null, 'active' => true]);
        $this->owner->assignRole('owner');
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => 'staff', 'enabled' => true]);
        }
        $this->maintenance(true);
        config()->set('permission.teams', true);
        app(PermissionRegistrar::class)->teams = true;
        foreach ([$this->gym, $this->other] as $gym) {
            $publisher = app(GymRolePublicationService::class);
            $publisher->publish($gym->uuid, $publisher->plan($gym->uuid)['fingerprint']);
        }
        $this->admin = $this->employee($this->gym, 'admin');
        $this->staff = $this->employee($this->gym, 'trainer');
        $this->foreign = $this->employee($this->other, 'trainer');
        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        config()->set('permission.teams', false);
        app(PermissionRegistrar::class)->teams = false;
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        parent::tearDown();
    }

    public function test_scoped_owner_cannot_open_or_save_gym_roles_but_can_assign_the_first_super_admin(): void
    {
        $this->withoutVite();
        $this->maintenance(false);
        $before = $this->state();
        $draft = DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole();
        $this->get('/en/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page->where('roleEditorLink', null)->etc());
        $this->get('/en/access/roles')->assertForbidden();
        $this->get('/en/gym/'.$this->gym->id.'/roles')->assertForbidden();
        $this->patchJson('/en/gym/'.$this->gym->id.'/roles', ['draft_uuid' => $draft->uuid, 'version' => $draft->version, 'roles' => ['admin' => []]])->assertForbidden();
        if (\Illuminate\Support\Facades\Route::has('gym.roles.initialize')) {
            $this->postJson('/en/gym/'.$this->gym->id.'/roles/initialize')->assertForbidden();
        }
        $this->blocked(fn () => app(GymRoleDraftService::class)->updatePermissions($this->owner, $this->gym->id, $draft->version, ['admin' => []], $draft->uuid), HttpException::class);
        $this->assertSame($before, $this->state());
        $created = app(UserService::class)->store($this->data($this->gym, ['super_admin']));
        $this->assertSame(['super_admin'], $this->roleNames($created));
        $this->assertSame($this->gym->id, $created->gym_id);
        $this->actingAs($created)->get('/en/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('roleEditorLink.label', __('gym_roles.title'))->where('gyms', [])->etc());
    }

    public function test_owner_selects_a_gym_before_receiving_only_its_published_roles(): void
    {
        $before = $this->state();
        $empty = $this->staffOptions();
        $this->assertSame([], $empty['roles']);
        $this->assertNull($empty['rolePublication']);
        $this->assertTrue($empty['canSelectGym']);
        $a = $this->staffOptions($this->gym);
        $b = $this->staffOptions($this->other);
        $this->assertCount(8, $a['roles']);
        $this->assertNotContains('owner', array_column($a['roles'], 'name'));
        $this->assertNotSame($a['rolePublication'], $b['rolePublication']);
        $this->assertSame($before, $this->state());
    }

    public function test_entity_role_queries_preserve_owner_trainer_visibility_without_an_ambient_team(): void
    {
        setPermissionsTeamId(null);
        $this->assertEqualsCanonicalizing([$this->staff->id, $this->foreign->id], User::query()->withTrainerRole()->pluck('id')->all());
        $page = app(\App\Repositories\Trainer\TrainerRepository::class)->paginateForUser($this->owner);
        $this->assertEqualsCanonicalizing([$this->staff->id, $this->foreign->id], $page->getCollection()->modelKeys());
        setPermissionsTeamId($this->other->id);
        $this->assertSame([$this->staff->id], User::query()->withTrainerRole()->where('gym_id', $this->gym->id)->pluck('id')->all());
        $this->staff->setRelation('roles', $this->owner->roles()->get());
        $this->assertTrue($this->staff->hasStoredRoleName('trainer'));
        $this->assertFalse($this->staff->hasStoredRoleName('owner'));
    }

    public function test_entity_role_queries_reject_foreign_legacy_and_other_model_assignments(): void
    {
        $this->foreign->forceFill(['gym_id' => $this->gym->id])->saveQuietly();
        $legacy = User::factory()->create(['gym_id' => $this->gym->id, 'active' => true]);
        $globalTrainer = DB::table('roles')->whereNull('team_id')->where('name', 'trainer')->where('guard_name', 'web')->value('id');
        DB::table('model_has_roles')->insert(['role_id' => $globalTrainer, 'model_type' => $legacy->getMorphClass(), 'model_id' => $legacy->id, 'team_id' => null]);
        $orphan = User::factory()->create(['gym_id' => $this->gym->id, 'active' => true]);
        $localTrainer = DB::table('roles')->where('team_id', $this->gym->id)->where('name', 'trainer')->where('guard_name', 'web')->value('id');
        DB::table('model_has_roles')->insert(['role_id' => $localTrainer, 'model_type' => \App\Models\Person::class, 'model_id' => $orphan->id, 'team_id' => $this->gym->id]);
        $this->assertSame([$this->staff->id], User::query()->withTrainerRole()->pluck('id')->all());
        $this->assertFalse($this->foreign->hasStoredRoleName('trainer'));
        $this->assertFalse($legacy->hasStoredRoleName('trainer'));
        $this->assertFalse($orphan->hasStoredRoleName('trainer'));
    }

    public function test_global_owner_membership_and_exclusion_are_independent_of_the_viewers_team(): void
    {
        setPermissionsTeamId($this->gym->id);
        $this->assertSame([$this->owner->id], User::query()->withStoredRoleNames(['owner'])->pluck('id')->all());
        $this->assertNotContains($this->owner->id, User::query()->withoutStoredRoleNames(['owner'])->pluck('id')->all());
        $this->assertTrue($this->owner->hasStoredRoleName('owner'));
        $this->assertSame($this->gym->id, getPermissionsTeamId());
    }

    public function test_owner_reminder_recipients_include_each_gyms_scoped_sales_roles(): void
    {
        $first = $this->employee($this->gym, 'sales_manager');
        $second = $this->employee($this->other, 'sales_manager');
        $this->assertEqualsCanonicalizing([$this->admin->id, $first->id, $second->id],
            app(\App\Services\Reminders\ReminderService::class)->defaultMembershipRecipients($this->owner)->all());
        setPermissionsTeamId($this->other->id);
        $this->assertSame([$first->id], User::query()->withStoredRoleNames(['sales_manager'])->where('gym_id', $this->gym->id)->pluck('id')->all());
    }

    public function test_new_gym_gets_usable_roles_atomically_during_normal_operation(): void
    {
        $this->maintenance(false);
        $gym = app(GymService::class)->create(['name' => 'New scoped gym']);
        $draft = DB::table('gym_role_drafts')->where('gym_id', $gym->id)->sole();
        $publication = app(GymRolePublicationService::class)->snapshot(DB::connection(), $gym->uuid);
        $this->assertSame(1, $publication['version']);
        $this->assertSame($draft->uuid, $publication['draft']['uuid']);
        $this->assertCount(8, $this->staffOptions($gym)['roles']);
        $this->assertSame(0, DB::table('roles')->where('team_id', $gym->id)->where('name', 'owner')->count());
        app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
        $this->assertSame(1, DB::table('gym_role_publications')->where('gym_id', $gym->id)->count());
    }

    public function test_new_gym_and_draft_roll_back_if_initial_publication_fails(): void
    {
        $this->maintenance(false);
        DB::unprepared("CREATE TRIGGER reject_initial_publication BEFORE INSERT ON activity_logs WHEN NEW.action = 'gym.roles_published' BEGIN SELECT RAISE(ABORT, 'fixture initial publication failure'); END");
        $before = $this->state();
        try {
            app(GymService::class)->create(['name' => 'Rejected scoped gym']);
            $this->fail('Expected publication failure.');
        } catch (QueryException) {
            $this->assertSame($before, $this->state());
            $this->assertFalse(Gym::query()->where('name', 'Rejected scoped gym')->exists());
        }
    }

    public function test_initialization_cannot_adopt_a_gym_with_an_existing_employee(): void
    {
        $this->maintenance(false);
        $gym = Gym::query()->create(['name' => 'Existing gym without a publication']);
        User::factory()->create(['gym_id' => $gym->id, 'active' => false, 'deleted_at' => now()]);
        $before = $this->state();
        try {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            $this->fail('Expected existing employee refusal.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('empty gym', $error->getMessage());
            $this->assertSame($before, $this->state());
        }
    }

    public function test_owner_creates_a_staff_member_with_exact_selected_gym_ids_and_multiple_roles(): void
    {
        $protected = $this->definitions();
        $data = $this->data($this->other, ['trainer', 'cleaner']);
        $created = app(UserService::class)->store($data);
        $this->assertSame($this->other->id, $created->gym_id);
        $this->assertSame(['cleaner', 'trainer'], $this->roleNames($created));
        $this->assertSame([$this->other->id, $this->other->id], DB::table('model_has_roles')->where('model_id', $created->id)->pluck('team_id')->all());
        $this->assertSame($protected, $this->definitions());
        $this->assertNull(getPermissionsTeamId());
        Bus::assertNothingDispatched();
    }

    public function test_admin_uses_fresh_own_gym_roles_even_with_a_cached_owner_and_foreign_ambient_context(): void
    {
        $this->actingAs($this->admin);
        $this->admin->setRelation('roles', $this->owner->roles()->get());
        setPermissionsTeamId($this->other->id);
        $options = $this->staffOptions();
        $this->assertSame($this->gym->id, $options['staffGymId']);
        $this->assertFalse($options['canSelectGym']);
        $this->assertNotContains('super_admin', array_column($options['roles'], 'name'));
        $created = app(UserService::class)->store($this->data($this->gym, ['manager']));
        $this->assertSame($this->gym->id, $created->gym_id);
        $this->assertSame(['manager'], $this->roleNames($created));
        $this->assertSame($this->other->id, getPermissionsTeamId());
    }

    public function test_role_only_update_bumps_version_and_preserves_other_gym_and_definitions(): void
    {
        $this->actingAs($this->admin);
        $data = $this->data($this->gym, ['manager', 'trainer'], $this->staff);
        $other = $this->foreign->fresh()->getAttributes();
        $definitions = $this->definitions();
        $beforeVersion = (int) $this->staff->version;
        $updated = app(UserService::class)->update($this->staff->id, $data);
        $this->assertSame($beforeVersion + 1, (int) $updated->version);
        $this->assertSame(['manager', 'trainer'], $this->roleNames($updated));
        $this->assertSame($other, $this->foreign->fresh()->getAttributes());
        $this->assertSame($definitions, $this->definitions());
    }

    public function test_unavailable_existing_role_can_be_retained_but_not_added_or_removed(): void
    {
        $super = $this->employee($this->gym, 'super_admin');
        $this->actingAs($this->admin);
        $options = $this->staffOptions(null, $super);
        $this->assertContains('super_admin', array_column($options['roles'], 'name'));
        app(UserService::class)->update($super->id, $this->data($this->gym, ['super_admin', 'manager'], $super));
        $this->assertSame(['manager', 'super_admin'], $this->roleNames($super));
        $this->blocked(fn () => app(UserService::class)->update($super->id, $this->data($this->gym, ['manager'], $super->fresh())), HttpException::class);
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $this->data($this->gym, ['super_admin'], $this->staff)), HttpException::class);
    }

    #[DataProvider('invalidNames')]
    public function test_unreviewed_or_mixed_role_values_never_change_profiles_or_assignments(array $names): void
    {
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $this->data($this->gym, $names, $this->staff)), ValidationException::class);
    }

    public static function invalidNames(): array
    {
        return [[['owner']], [['trainer', 'owner']], [['ADMIN']], [['missing']], [[123]], [[['name' => 'trainer']]], [['trainer', 'trainer']], [[]]];
    }

    public function test_admin_cannot_choose_another_gym_or_edit_its_employee(): void
    {
        $this->actingAs($this->admin);
        $this->blocked(fn () => $this->staffOptions($this->other), HttpException::class);
        $data = $this->data($this->gym, ['manager']);
        $data->gym_id = $this->other->id;
        $this->blocked(fn () => app(UserService::class)->store($data), HttpException::class);
        $this->blocked(fn () => app(UserService::class)->update($this->foreign->id, $this->data($this->other, ['manager'], $this->foreign)), HttpException::class);
    }

    public function test_owner_cannot_move_an_employee_or_change_platform_owner_via_the_scoped_staff_form(): void
    {
        $data = $this->data($this->gym, ['trainer'], $this->staff);
        $data->gym_id = $this->other->id;
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $data), ValidationException::class);
        $this->blocked(fn () => $this->staffOptions(null, $this->owner), HttpException::class);
    }

    public function test_missing_or_stale_employee_review_version_is_refused(): void
    {
        $data = $this->data($this->gym, ['manager'], $this->staff);
        $data->staff_version = null;
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $data), ValidationException::class);
        $data->staff_version = (int) $this->staff->version;
        DB::table('users')->where('id', $this->staff->id)->increment('version');
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $data), ValidationException::class);
    }

    public function test_published_grant_change_after_form_load_requires_review_without_increasing_employee_access(): void
    {
        $data = $this->data($this->gym, ['trainer'], $this->staff);
        $this->publishTrainerView();
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $data), ValidationException::class);
    }

    public function test_other_gym_or_missing_publication_reference_is_refused(): void
    {
        $data = $this->data($this->gym, ['trainer'], $this->staff);
        $data->role_publication = $this->staffOptions($this->other)['rolePublication'];
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $data), ValidationException::class);
        $data->role_publication = null;
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $data), ValidationException::class);
    }

    public function test_manual_published_role_drift_stops_before_staff_writes(): void
    {
        $data = $this->data($this->gym, ['trainer'], $this->staff);
        DB::table('role_has_permissions')->where('role_id', $this->roleId($this->gym, 'admin'))->delete();
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $data), RuntimeException::class);
    }

    public function test_running_application_uses_reviewed_scoped_staff_writes_without_maintenance(): void
    {
        $data = $this->data($this->gym, ['trainer'], $this->staff);
        $data->name = 'Normal scoped edit';
        $this->maintenance(false);
        app(UserService::class)->update($this->staff->id, $data);
        $this->assertSame('Normal scoped edit', $this->staff->fresh()->name);
    }

    public function test_scoped_editor_save_publishes_locally_and_queues_only_after_commit(): void
    {
        $this->actingAs($super = $this->employee($this->gym, 'super_admin'));
        $this->maintenance(false);
        config()->set('sync.enabled', true);
        $draft = DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole();
        $response = $this->patchJson(route('gym.roles.update', ['locale' => 'en', 'gym' => $this->gym->id]), [
            'version' => $draft->version, 'draft_uuid' => $draft->uuid, 'roles' => ['trainer' => ['staff.view']],
        ])->assertOk()->assertJsonPath('editor.restrictionsActive', true);
        $publication = app(GymRolePublicationService::class)->snapshot(DB::connection(), $this->gym->uuid);
        $this->assertSame(['staff.view'], $publication['roles']['trainer']['permissions']);
        $this->assertSame(2, $publication['version']);
        if (class_exists(SyncAggregateJob::class)) {
            Bus::assertDispatched(SyncAggregateJob::class, fn ($job) => $job->type === AggregateType::GymRolePublication && $job->afterCommit === true);
        }
        $this->actingAs($this->staff)->get(route('user.list', ['locale' => 'en']))->assertOk();
    }

    public function test_saving_an_already_received_draft_can_publish_it_without_changing_checkboxes(): void
    {
        $this->actingAs($super = $this->employee($this->gym, 'super_admin'));
        $this->maintenance(false);
        $codec = app(GymRoleDraftSnapshot::class);
        $before = $codec->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole());
        $draft = $before;
        $draft['version']++;
        $draft['roles']['trainer']['permissions'] = ['staff.view'];
        $draft['revision_history'] = $codec->nextHistory($before, (object) $draft);
        DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->update($codec->payload($draft));
        $this->patchJson(route('gym.roles.update', ['locale' => 'en', 'gym' => $this->gym->id]), [
            'version' => $draft['version'], 'draft_uuid' => $draft['uuid'], 'roles' => ['trainer' => ['staff.view']],
        ])->assertOk();
        $publication = app(GymRolePublicationService::class)->snapshot(DB::connection(), $this->gym->uuid);
        $this->assertSame(['staff.view'], $publication['roles']['trainer']['permissions']);
        $this->assertSame(2, $publication['version']);
    }

    public function test_publication_failure_rolls_back_the_editor_draft_and_user_audit_together(): void
    {
        $this->actingAs($super = $this->employee($this->gym, 'super_admin'));
        $this->maintenance(false);
        $draft = DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole();
        DB::unprepared("CREATE TRIGGER reject_editor_publication BEFORE INSERT ON activity_logs WHEN NEW.action = 'gym.roles_published' BEGIN SELECT RAISE(ABORT, 'fixture publication failure'); END");
        $this->blocked(fn () => app(GymRoleDraftService::class)->updatePermissions($super, $this->gym->id,
            $draft->version, ['trainer' => ['staff.view']], $draft->uuid), QueryException::class);
    }

    public function test_direct_permission_or_unconverted_target_assignment_requires_review(): void
    {
        $data = $this->data($this->gym, ['trainer'], $this->staff);
        DB::table('model_has_permissions')->insert(['permission_id' => DB::table('permissions')->value('id'),
            'model_id' => $this->staff->id, 'model_type' => $this->staff->getMorphClass(), 'team_id' => $this->gym->id]);
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $data), HttpException::class);
        DB::table('model_has_permissions')->delete();
        DB::table('model_has_roles')->where('model_id', $this->staff->id)->update(['team_id' => null,
            'role_id' => DB::table('roles')->where('name', 'trainer')->whereNull('team_id')->value('id')]);
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $data), HttpException::class);
    }

    public function test_inactive_or_non_management_actor_cannot_use_cached_authority(): void
    {
        $this->actingAs($this->admin);
        DB::table('users')->where('id', $this->admin->id)->update(['active' => false]);
        $this->blocked(fn () => $this->staffOptions(), HttpException::class);
        $this->actingAs($this->staff);
        $this->blocked(fn () => $this->staffOptions(), HttpException::class);
    }

    public function test_foreign_or_occupied_cards_are_rejected_before_any_role_or_profile_write(): void
    {
        $code = DB::table('entry_codes')->insertGetId(['uuid' => (string) Str::uuid(),
            'gym_id' => $this->other->id, 'token' => 'fixture-only', 'type' => 'rfId']);
        $data = $this->data($this->gym, ['manager'], $this->staff);
        $data->entry_code_id = $code;
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $data), ValidationException::class);
        DB::table('entry_codes')->where('id', $code)->update(['gym_id' => $this->gym->id]);
        DB::table('entry_permissions')->insert(['uuid' => (string) Str::uuid(), 'entry_code_id' => $code,
            'relation_id' => $this->admin->id, 'relation_type' => $this->admin->getMorphClass(), 'status' => true]);
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $data), ValidationException::class);
    }

    public function test_create_and_edit_pages_and_json_endpoint_use_scoped_options(): void
    {
        $this->maintenance(false);
        $this->get(route('user.create', ['locale' => 'en']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Users/Create')->where('scopedRoleSelection', true)->where('roles', [])->where('rolePublication', null)->etc());
        $this->getJson(route('user.role-options', ['locale' => 'en', 'gym_id' => $this->other->id]))
            ->assertOk()->assertJsonPath('staffGymId', $this->other->id)->assertJsonCount(8, 'roles');
        $this->actingAs($this->admin)->get(route('user.edit', ['locale' => 'en', 'id' => $this->staff->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Users/Edit')
            ->where('scopedRoleSelection', true)->where('selectedRoleNames', ['trainer'])->where('canSelectGym', false)->etc());
        $this->getJson(route('user.role-options', ['locale' => 'en', 'gym_id' => $this->other->id]))->assertForbidden();
    }

    public function test_http_save_requires_the_reviewed_employee_and_publication_versions(): void
    {
        // A rehearsal operator bypasses the maintenance response; the writer still checks maintenance itself.
        $this->withoutMiddleware(PreventRequestsDuringMaintenance::class);
        $options = $this->staffOptions($this->gym, $this->staff);
        $payload = ['name' => 'Reviewed employee', 'surname' => 'Staff', 'email' => $this->staff->email,
            'gym_id' => $this->gym->id, 'active' => true, 'roles' => ['manager'],
            'role_publication' => $options['rolePublication'], 'staff_version' => $this->staff->version];
        $this->patchJson(route('user.update', ['locale' => 'en', 'id' => $this->staff->id]), $payload)->assertRedirect();
        $this->assertSame(['manager'], $this->roleNames($this->staff));
        $before = $this->state();
        $this->patchJson(route('user.update', ['locale' => 'en', 'id' => $this->staff->id]), [...$payload, 'roles' => ['admin']])
            ->assertUnprocessable()->assertJsonValidationErrors('roles');
        $this->assertSame($before, $this->state());
    }

    public function test_late_failure_rolls_back_profile_and_assignments_and_restores_context(): void
    {
        $data = $this->data($this->gym, ['manager'], $this->staff);
        setPermissionsTeamId($this->other->id);
        $this->blocked(fn () => DB::transaction(fn () => app(StaffAccessService::class)
            ->withRoles(auth()->user(), $data, $this->staff, function ($roles) {
                $this->staff->update(['name' => 'Must roll back']);
                app(StaffAccessService::class)->assignRoles($this->staff, $roles, true);
                throw new RuntimeException('Rehearsed late write failure.');
            })), RuntimeException::class);
        $this->assertSame($this->other->id, getPermissionsTeamId());
    }

    public function test_scoped_lists_filter_and_display_the_correct_roles_without_an_ambient_team(): void
    {
        $this->maintenance(false);
        setPermissionsTeamId($this->other->id);
        $this->actingAs($this->admin)->get(route('user.list', ['locale' => 'en', 'role' => 'trainer', 'gym_id' => $this->other->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Users/List')
            ->where('users.data.0.id', $this->staff->id)->where('users.data.0.roles', [['name' => 'trainer']])
            ->where('users.total', 1)->where('canViewGymColumn', false)->where('canViewStaffList', true)
            ->where('staffCapabilities.create', true)->etc());
        $this->actingAs($this->owner)->get(route('user.list', ['locale' => 'en', 'role' => 'trainer']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('users.total', 2)
            ->where('users.data', fn ($rows) => collect($rows)->every(fn ($row) => $row['roles'] === [['name' => 'trainer']]))
            ->where('canViewGymColumn', true)->etc());
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_scoped_list_rejects_array_filters_and_ignores_arbitrary_relation_filters(): void
    {
        $this->maintenance(false);
        $this->actingAs($this->admin)->getJson(route('user.list', ['locale' => 'en', 'role' => ['trainer']]))->assertUnprocessable();
        $this->get(route('user.list', ['locale' => 'en', 'roles.name' => 'owner']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('users.total', 2)->etc());
        $this->getJson(route('user.list', ['locale' => 'en', 'name' => ['invalid']]))->assertUnprocessable();
    }

    public function test_staff_view_and_profile_permissions_are_independent_and_take_effect_after_publication(): void
    {
        $this->maintenance(false);
        $this->actingAs($this->staff)->get(route('user.list', ['locale' => 'en']))->assertForbidden();
        $this->maintenance(true);
        $this->publishPermissions('trainer', ['staff.view']);
        $this->maintenance(false);
        $this->get(route('user.list', ['locale' => 'en']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('canViewStaffList', true)->where('staffCapabilities.create', false)
            ->where('users.data', fn ($rows) => collect($rows)->every(fn ($row) => ! in_array(true, $row['staffActions'], true)))->etc());
        $this->get(route('user.show', ['locale' => 'en', 'id' => $this->admin->id]))->assertForbidden();
        $this->maintenance(true);
        $this->publishPermissions('trainer', ['staff.profile.view']);
        $this->maintenance(false);
        $this->get(route('user.list', ['locale' => 'en']))->assertForbidden();
        $this->get(route('user.show', ['locale' => 'en', 'id' => $this->admin->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canViewStaffList', false)->where('canRecordStaffAttendance', false)->etc());
    }

    public function test_disabling_staff_blocks_gym_permissions_but_owner_can_review_the_gym(): void
    {
        GymModule::query()->where('gym_id', $this->gym->id)->update(['enabled' => false]);
        $this->maintenance(false);
        $this->actingAs($this->admin);
        foreach (['user.list', 'user.create'] as $route) {
            $this->get(route($route, ['locale' => 'en']))->assertForbidden();
        }
        $this->get(route('user.show', ['locale' => 'en', 'id' => $this->staff->id]))->assertForbidden();
        $this->get(route('user.edit', ['locale' => 'en', 'id' => $this->staff->id]))->assertForbidden();
        $this->actingAs($this->owner)->get(route('user.show', ['locale' => 'en', 'id' => $this->staff->id]))->assertOk();
    }

    public function test_edit_exposes_a_review_version_even_though_user_serialization_hides_version(): void
    {
        $this->maintenance(false);
        $this->actingAs($this->admin)->get(route('user.edit', ['locale' => 'en', 'id' => $this->staff->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('staffVersion', (int) $this->staff->version)
            ->missing('user.version')->where('canAssignStaffRoles', true)->where('canChangeStaffStatus', true)->etc());
    }

    public function test_profile_update_does_not_imply_role_assignment_or_status_changes(): void
    {
        $this->publishPermissions('admin', ['staff.update']);
        $this->actingAs($this->admin);
        $options = $this->staffOptions(null, $this->staff);
        $this->assertFalse($options['canAssignStaffRoles']);
        $this->assertFalse($options['canChangeStaffStatus']);
        $data = $this->data($this->gym, ['trainer'], $this->staff);
        $data->name = 'Allowed profile edit';
        app(UserService::class)->update($this->staff->id, $data);
        $data = $this->data($this->gym, ['trainer'], $this->staff->fresh());
        $data->active = false;
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $data), HttpException::class);
        $data->active = true;
        $data->roles = ['manager'];
        $this->blocked(fn () => app(UserService::class)->update($this->staff->id, $data), HttpException::class);
        $this->maintenance(false);
        $this->get(route('user.create', ['locale' => 'en']))->assertForbidden();
    }

    public function test_generic_status_permission_cannot_delete_edit_or_touch_a_foreign_gym(): void
    {
        $this->publishPermissions('trainer', ['staff.status.update']);
        $this->withoutMiddleware(PreventRequestsDuringMaintenance::class);
        $this->actingAs($this->staff);
        $target = $this->employee($this->gym, 'cleaner');
        $this->patchJson('/tables/users/'.$target->id.'/toggle-active')->assertOk()->assertJsonPath('active', false);
        $this->assertFalse($target->fresh()->active);
        $before = $this->state();
        $this->deleteJson('/tables/users/'.$target->id)->assertForbidden();
        $this->patchJson('/tables/users/'.$this->foreign->id.'/toggle-active')->assertForbidden();
        $this->patchJson('/tables/users/'.$this->owner->id.'/toggle-active')->assertForbidden();
        $this->assertSame($before, $this->state());
        $this->maintenance(false);
        $this->get(route('user.edit', ['locale' => 'en', 'id' => $target->id]))->assertForbidden();
    }

    public function test_unassigned_targets_cannot_borrow_the_actors_gym_for_any_staff_operation(): void
    {
        $target = User::factory()->create(['gym_id' => null, 'active' => true]);
        $roles = app(ScopedStaffRoleService::class);
        foreach ([$this->admin, $this->owner] as $actor) {
            foreach (['staff.profile.view', 'staff.update', 'staff.status.update', 'staff.delete', 'staff.attendance.record'] as $permission) {
                $this->assertFalse($roles->can($actor, $permission, $target));
            }
        }
    }

    public function test_generic_delete_requires_its_own_permission(): void
    {
        $this->publishPermissions('trainer', ['staff.delete']);
        $this->withoutMiddleware(PreventRequestsDuringMaintenance::class);
        $this->actingAs($this->staff);
        $target = $this->employee($this->gym, 'cleaner');
        $this->patchJson('/tables/users/'.$target->id.'/toggle-active')->assertForbidden();
        $this->deleteJson('/tables/users/'.$target->id)->assertOk();
        $this->assertSoftDeleted($target);
        $this->deleteJson('/tables/users/'.$this->foreign->id)->assertForbidden();
    }

    public function test_attendance_requires_its_own_permission_and_same_gym_even_without_profile_access(): void
    {
        foreach (['members', 'entry_control'] as $module) {
            GymModule::query()->create(['gym_id' => $this->gym->id, 'module_key' => $module, 'enabled' => true]);
        }
        $this->withoutMiddleware(PreventRequestsDuringMaintenance::class);
        $this->publishPermissions('trainer', ['staff.profile.view']);
        $this->actingAs($this->staff);
        $payload = ['action' => 'entry', 'manual_datetime' => '2026-12-09T10:30'];
        $this->postJson(route('user.attendance.store', ['locale' => 'en', 'id' => $this->admin->id]), $payload)->assertForbidden();
        $this->assertDatabaseCount('attendance_sheets', 0);
        $this->publishPermissions('trainer', ['staff.attendance.record', 'entry.scan.manual']);
        $this->postJson(route('user.attendance.store', ['locale' => 'en', 'id' => $this->admin->id]), $payload)->assertRedirect();
        $this->assertDatabaseHas('attendance_sheets', ['relation_id' => $this->admin->id, 'gym_id' => $this->gym->id, 'direction' => 'entry']);
        $this->postJson(route('user.attendance.store', ['locale' => 'en', 'id' => $this->foreign->id]), $payload)->assertForbidden();
        $this->maintenance(false);
        $this->get(route('user.show', ['locale' => 'en', 'id' => $this->admin->id]))->assertForbidden();
    }

    private function data(Gym $gym, array $roles, ?User $target = null): UserDTO
    {
        return UserDTO::fromArray(['name' => $target?->name ?? 'Scoped staff', 'surname' => $target?->surname ?? 'Fixture',
            'email' => $target?->email ?? 'new-scoped@example.test', 'roles' => $roles, 'gym_id' => $gym->id,
            'active' => $target?->active ?? true, 'password' => $target ? null : 'fixture-staff-password',
            'role_publication' => $this->staffOptions($gym, $target)['rolePublication'], 'staff_version' => $target?->version]);
    }

    private function staffOptions(?Gym $gym = null, ?User $target = null): array
    {
        return app(ScopedStaffRoleService::class)->options(auth()->user(), $gym?->id, $target);
    }

    private function employee(Gym $gym, string $role): User
    {
        $user = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        DB::table('model_has_roles')->insert(['model_id' => $user->id, 'model_type' => $user->getMorphClass(),
            'role_id' => $this->roleId($gym, $role), 'team_id' => $gym->id]);

        return $user;
    }

    private function roleId(Gym $gym, string $name): int
    {
        return (int) DB::table('roles')->where('name', $name)->where('team_id', $gym->id)->value('id');
    }

    private function roleNames(User $user): array
    {
        return DB::table('model_has_roles as a')->join('roles as r', 'r.id', '=', 'a.role_id')->where('a.model_id', $user->id)
            ->where('a.model_type', $user->getMorphClass())->orderBy('r.name')->pluck('r.name')->all();
    }

    private function publishTrainerView(): void
    {
        $this->publishPermissions('trainer', ['staff.view']);
    }

    private function publishPermissions(string $role, array $permissions): void
    {
        $codec = app(GymRoleDraftSnapshot::class);
        $before = $codec->decode(DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->sole());
        $draft = $before;
        if (in_array('entry.scan.manual', $permissions, true)) {
            $draft['modules'][] = 'entry_control';
            $draft['permission_scope'] = array_values(array_unique([...$draft['permission_scope'], ...config('access.modules.entry_control.permissions')]));
            sort($draft['modules']);
            sort($draft['permission_scope']);
        }
        $draft['version']++;
        $draft['roles'][$role]['permissions'] = $permissions;
        $draft['revision_history'] = $codec->nextHistory($before, (object) $draft);
        DB::table('gym_role_drafts')->where('gym_id', $this->gym->id)->update($codec->payload($draft));
        $publisher = app(GymRolePublicationService::class);
        $publisher->publish($this->gym->uuid, $publisher->plan($this->gym->uuid)['fingerprint']);
    }

    private function state(): string
    {
        $state = [];
        foreach (['gyms', 'users', 'roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'model_has_permissions',
            'entry_codes', 'entry_permissions', 'trainer_freezes', 'activity_logs', 'gym_role_drafts', 'gym_role_publications'] as $table) {
            $state[$table] = DB::table($table)->get()->toArray();
        }

        return json_encode($state, JSON_THROW_ON_ERROR);
    }

    private function definitions(): string
    {
        return json_encode([DB::table('roles')->get(), DB::table('role_has_permissions')->get(), DB::table('gym_role_publications')->get()], JSON_THROW_ON_ERROR);
    }

    private function blocked(Closure $work, string $exception): void
    {
        $before = $this->state();
        try {
            $work();
            $this->fail('Expected scoped staff refusal.');
        } catch (\Throwable $error) {
            $this->assertInstanceOf($exception, $error);
        }
        $this->assertSame($before, $this->state());
    }

    private function maintenance(bool $active): void
    {
        $maintenance = Mockery::mock(MaintenanceMode::class);
        $maintenance->shouldReceive('active')->andReturn($active);
        $maintenance->shouldReceive('data')->andReturn([]);
        app()->instance(MaintenanceMode::class, $maintenance);
    }
}
