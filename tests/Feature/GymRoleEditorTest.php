<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymRoleDraft;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\GymRoleDraftService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GymRoleEditorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // HTTP authorization tests do not depend on a previously built asset manifest.
        config()->set('sync.enabled', false);
        $this->seed(RoleSeeder::class);
    }

    public static function locales(): array
    {
        return [['en', 'Roles and permissions', 'View staff list'],
            ['ru', 'Роли и права', 'Просмотр списка сотрудников'],
            ['hy', 'Դերեր և իրավունքներ', 'Աշխատակիցների ցանկի դիտում']];
    }

    #[DataProvider('locales')]
    public function test_localized_preview_and_owner_gym_selection_do_not_initialize_or_change_any_data(string $locale, string $title, string $permission): void
    {
        $gym = Gym::query()->create(['name' => 'Selected gym']);
        $other = Gym::query()->create(['name' => 'Other gym']);
        $owner = $this->actor('owner');
        $before = $this->snapshot();
        $this->actingAs($owner)->get('/'.$locale.'/access/roles')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Gyms/Roles')->where('gym', null)->has('gyms', 2)->where('isOwner', true)
            ->where('text.title', $title)->where('roleEditorLink.label', $title)->etc());
        $this->get('/'.$locale.'/gym/'.$gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Gyms/Roles')->where('gym', ['id' => $gym->id, 'name' => 'Selected gym'])
            ->where('configured', false)->where('draft', null)->where('restrictionsActive', false)->where('storageReady', true)
            ->where('canInitialize', Route::has('gym.roles.initialize'))->has('roles', 8)->has('permissions', 8)
            ->where('roles', fn ($roles) => ! collect($roles)->pluck('key')->contains('owner'))
            ->where('permissions', fn ($rows) => collect($rows)->firstWhere('key', 'staff.view')['label'] === $permission)->etc());
        $this->assertSame($before, $this->snapshot());
        Bus::fake();
        $this->assertDatabaseCount('gym_role_drafts', 0);
    }

    public function test_owner_can_save_two_roles_without_changing_other_gyms_or_live_grants_and_identity_fields(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $other = Gym::query()->create(['name' => 'Other gym']);
        $owner = $this->actor('owner');
        $draft = app(GymRoleDraftService::class)->initialize($owner, $gym->id);
        app(GymRoleDraftService::class)->initialize($owner, $other->id);
        $otherBefore = GymRoleDraft::query()->where('gym_id', $other->id)->first()->getAttributes();
        $live = $this->live();
        $this->actingAs($owner)->patchJson('/ru/gym/'.$gym->id.'/roles', [
            ...$this->payload($draft), 'roles' => ['admin' => [], 'trainer' => ['staff.profile.view']],
            'gym_id' => $other->id, 'team_id' => $other->id, 'uuid' => (string) Str::uuid(), 'g_name' => 'owner',
        ])->assertOk()->assertJsonPath('editor.draft.version', 2)->assertJsonPath('editor.draft.uuid', $draft->uuid)
            ->assertJsonPath('editor.restrictionsActive', false)->assertJsonPath('editor.configured', true);
        $saved = $draft->fresh();
        $this->assertSame([], $saved->roles['admin']['permissions']);
        $this->assertSame(['staff.profile.view'], $saved->roles['trainer']['permissions']);
        $this->assertSame($draft->roles['founder'], $saved->roles['founder']);
        $this->assertSame($draft->template_version, $saved->template_version);
        $this->assertSame($otherBefore, GymRoleDraft::query()->where('gym_id', $other->id)->first()->getAttributes());
        $this->assertSame($live, $this->live());
        $this->get('/ru/gym/'.$gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('draft.version', 2)->where('canInitialize', false)
            ->where('roles', fn ($roles) => collect($roles)->firstWhere('key', 'admin')['permissions'] === [])->etc());
    }

    public function test_super_admin_has_no_foreign_gym_choices_and_cannot_retarget_reads_or_writes(): void
    {
        $gym = Gym::query()->create(['name' => 'Assigned']);
        $other = Gym::query()->create(['name' => 'Foreign']);
        $admin = $this->actor('super_admin', $gym);
        $draft = app(GymRoleDraftService::class)->initialize($admin, $gym->id);
        $this->actingAs($admin)->get('/en/access/roles')->assertRedirect('/en/gym/'.$gym->id.'/roles');
        $this->get('/en/gym/'.$gym->id.'/roles?gym_id='.$other->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('gym.id', $gym->id)->where('gyms', [])->where('isOwner', false)->etc());
        $this->get('/en/gym/'.$other->id.'/roles')->assertForbidden();
        $this->patchJson('/en/gym/'.$other->id.'/roles', $this->payload($draft))->assertForbidden();
        $this->patchJson('/en/gym/'.$gym->id.'/roles', [...$this->payload($draft), 'roles' => ['admin' => []]])
            ->assertOk()->assertJsonPath('editor.gyms', [])->assertJsonPath('editor.draft.version', 2);
        $this->assertDatabaseMissing('gym_role_drafts', ['gym_id' => $other->id]);
    }

    public static function deniedRoles(): array
    {
        return array_map(fn ($role) => [$role], ['admin', 'sales_manager', 'manager', 'founder', 'accountant',
            'trainer', 'cleaner', 'custom_support', 'web', null]);
    }

    #[DataProvider('deniedRoles')]
    public function test_other_roles_cannot_read_or_write_even_by_direct_request(?string $role): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $actor = $this->actor($role, $gym);
        $before = $this->snapshot();
        $this->actingAs($actor)->get('/en/access/roles')->assertForbidden();
        $this->get('/en/gym/'.$gym->id.'/roles')->assertForbidden();
        $this->patchJson('/en/gym/'.$gym->id.'/roles', ['draft_uuid' => (string) Str::uuid(), 'version' => 1, 'roles' => []])->assertForbidden();
        if (Route::has('gym.roles.initialize')) {
            $this->postJson('/en/gym/'.$gym->id.'/roles/initialize')->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_unassigned_super_admin_cannot_list_gyms_or_manage_settings(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $this->actingAs($this->actor('super_admin'))->get('/en/access/roles')->assertForbidden();
        $this->get('/en/gym/'.$gym->id.'/roles')->assertForbidden();
    }

    public function test_cached_revoked_role_cannot_keep_the_editor_open(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $actor = $this->actor('super_admin', $gym);
        $actor->load('roles');
        $actor->fresh()->syncRoles('trainer');
        $this->actingAs($actor)->get('/en/gym/'.$gym->id.'/roles')->assertForbidden();
    }

    public static function invalidPayloads(): array
    {
        return [
            [['version' => null]], [['draft_uuid' => null]], [['roles' => ['owner' => []]]],
            [['roles' => ['invented' => []]]], [['roles' => 'admin']], [['roles' => ['admin' => false]]],
            [['roles' => ['admin' => ['permission' => 'staff.view']]]], [['roles' => ['admin' => ['unknown.permission']]]],
            [['roles' => ['admin' => ['platform.access.manage']]]], [['roles' => ['admin' => ['finance.view']]]],
            [['roles' => ['admin' => ['staff.view', 'staff.view']]]], [['roles' => ['admin' => [true]]]],
        ];
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_payloads_do_not_write_any_part_of_a_draft(array $patch): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $owner = $this->actor('owner');
        $draft = app(GymRoleDraftService::class)->initialize($owner, $gym->id);
        $before = $this->snapshot();
        $this->actingAs($owner)->patchJson('/en/gym/'.$gym->id.'/roles', array_replace($this->payload($draft), $patch))
            ->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_stale_versions_or_replaced_identity_leave_newer_settings_unchanged_and_offer_a_localized_reload(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $owner = $this->actor('owner');
        $first = app(GymRoleDraftService::class)->initialize($owner, $gym->id);
        $this->actingAs($owner)->patchJson('/ru/gym/'.$gym->id.'/roles', [...$this->payload($first), 'roles' => ['admin' => []]])->assertOk();
        $before = $this->snapshot();
        $this->patchJson('/ru/gym/'.$gym->id.'/roles', [...$this->payload($first), 'roles' => ['trainer' => ['staff.profile.view']]])
            ->assertConflict()->assertJsonPath('code', 'stale_draft')->assertJsonPath('message', __('gym_roles.stale'));
        $this->patchJson('/ru/gym/'.$gym->id.'/roles', [...$this->payload($first->fresh()), 'draft_uuid' => (string) Str::uuid()])
            ->assertConflict();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_corrupt_saved_settings_are_not_rendered_as_a_new_template_or_overwritten(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $owner = $this->actor('owner');
        $draft = app(GymRoleDraftService::class)->initialize($owner, $gym->id);
        DB::table('gym_role_drafts')->update(['roles' => '{']);
        $before = $this->snapshot();
        $this->actingAs($owner)->get('/en/gym/'.$gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('configured', true)->where('canInitialize', false)->where('roles', [])->where('readProblem', __('gym_roles.invalid_draft'))->etc());
        $this->patchJson('/en/gym/'.$gym->id.'/roles', $this->payload($draft))->assertConflict();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_missing_history_migration_shows_readiness_message_and_does_not_attempt_a_save(): void
    {
        Schema::table('gym_role_drafts', fn ($table) => $table->dropColumn('revision_history'));
        $gym = Gym::query()->create(['name' => 'Gym']);
        $this->actingAs($this->actor('owner'))->get('/en/gym/'.$gym->id.'/roles')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('storageReady', false)->where('canInitialize', false)->where('roles', [])->etc());
        $this->patchJson('/en/gym/'.$gym->id.'/roles', ['draft_uuid' => (string) Str::uuid(), 'version' => 1, 'roles' => []])
            ->assertStatus(503);
        $this->assertDatabaseCount('gym_role_drafts', 0);
    }

    public function test_guests_unknown_and_deleted_gyms_are_rejected(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $this->get('/en/access/roles')->assertRedirect('/en/login');
        $this->patchJson('/en/gym/'.$gym->id.'/roles', [])->assertUnauthorized();
        $gym->delete();
        $this->actingAs($this->actor('owner'));
        foreach ([$gym->id, 9999] as $id) {
            $this->get('/en/gym/'.$id.'/roles')->assertNotFound();
        }
    }

    private function actor(?string $role, ?Gym $gym = null): User
    {
        $actor = User::factory()->create(['gym_id' => $gym?->id, 'active' => true]);
        if ($role !== null) {
            Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web'], ['g_name' => 'super_admin']);
            $actor->assignRole($role);
        }

        return $actor;
    }

    private function payload(GymRoleDraft $draft): array
    {
        return ['draft_uuid' => $draft->uuid, 'version' => $draft->version, 'roles' => []];
    }

    private function snapshot(): array
    {
        return [...$this->live(), 'drafts' => DB::table('gym_role_drafts')->get()->map(fn ($row) => (array) $row)->all(),
            'audit' => DB::table('activity_logs')->get()->map(fn ($row) => (array) $row)->all()];
    }

    private function live(): array
    {
        return collect(['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions', 'users', 'gym_modules'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->get()->map(fn ($row) => (array) $row)->all()])->all();
    }
}
