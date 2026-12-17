<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymModule;
use App\Models\User;
use App\Services\Access\GymRoleDraftService;
use App\Services\Access\GymRolePublicationService;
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

class ManualSyncEditorTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;
    private Gym $other;
    private User $owner;
    private User $super;
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Bus::fake();
        config()->set(['sync.enabled' => false, 'permission.teams' => false]);
        $this->seed(RoleSeeder::class);
        $this->gym = Gym::query()->create(['name' => 'Manual sync gym']);
        $this->other = Gym::query()->create(['name' => 'Other sync gym']);
        $this->owner = User::factory()->create(['gym_id' => null, 'active' => true]);
        $this->owner->assignRole('owner');
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            foreach (['staff', 'synchronization'] as $module) GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => $module, 'enabled' => true]);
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



    public function test_editor_has_one_translated_sync_checkbox_without_initial_grants_or_read_writes(): void
    {
        $before = $this->state();
        foreach (['en', 'hy', 'ru'] as $locale) {
            $this->actingAs($this->super)->get('/'.$locale.'/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
                ->has('permissions', 70)->where('permissions', function ($rows) {
                    $rows = collect($rows)->where('module', 'synchronization');
                    return $rows->count() === 1 && $rows->first()['key'] === 'sync.reconcile'
                        && $rows->first()['label'] !== 'sync.reconcile';
                })->where('sectionCapabilities.synchronization', false)->etc());
        }
        $this->assertSame($before, $this->state());
        $this->assertSame(['staff'], config('access_role_template.modules'));
    }

    public function test_explicit_sync_edit_extends_complete_scope_without_granting_other_roles_or_changing_assignments(): void
    {
        $assignments = DB::table('model_has_roles')->get()->toJson();
        $before = $this->draft();
        $other = DB::table('gym_role_drafts')->where('gym_id', $this->other->id)->sole();
        $this->grant();
        $after = $this->draft();
        $this->assertContains('sync.view', $after['permission_scope']);
        $this->assertContains('sync.reconcile', $after['permission_scope']);
        $this->assertCount(10, $after['permission_scope']);
        $this->assertSame($before['roles']['trainer'], $after['roles']['trainer']);
        $this->assertSame($assignments, DB::table('model_has_roles')->get()->toJson());
        $this->assertEquals($other, DB::table('gym_role_drafts')->where('gym_id', $this->other->id)->sole());
        $this->assertTrue(app(\App\Services\Access\SectionAccessService::class)->allows('synchronization', $this->actor));
        $this->grant([]);
        $this->assertFalse(app(\App\Services\Access\SectionAccessService::class)->allows('synchronization', $this->actor));
    }

    public function test_disabled_sync_module_blocks_permission_edit_without_erasing_saved_grant(): void
    {
        $this->grant();
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'synchronization')->update(['enabled' => false]);
        $before = $this->state(); $draft = $this->draft();
        $this->actingAs($this->super)->patchJson('/en/gym/'.$this->gym->id.'/roles', [
            'version' => $draft['version'], 'draft_uuid' => $draft['uuid'],
            'roles' => ['admin' => array_values(array_diff($draft['roles']['admin']['permissions'], ['sync.reconcile']))],
        ])->assertUnprocessable()->assertJsonValidationErrors('roles.admin');
        $this->assertSame($before, $this->state());
        $this->assertContains('sync.reconcile', $this->draft()['roles']['admin']['permissions']);
        $this->assertFalse(app(\App\Services\Access\SectionAccessService::class)->allows('synchronization', $this->actor));
    }

    public function test_hidden_sync_view_alone_does_not_open_manual_sync_and_module_is_independent_of_staff(): void
    {
        $this->grant(['sync.view']);
        $this->assertFalse(app(\App\Services\Access\SectionAccessService::class)->allows('synchronization', $this->actor));
        $this->grant();
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'staff')->update(['enabled' => false]);
        $this->assertTrue(app(\App\Services\Access\SectionAccessService::class)->allows('synchronization', $this->actor));
    }
    private function grant(array $permissions = ['sync.reconcile'], string $role = 'admin'): void
    {
        $draft = $this->draft();
        $other = array_values(array_diff($draft['roles'][$role]['permissions'], ['sync.reconcile', 'sync.view']));
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'],
            [$role => [...$other, ...$permissions]], $draft['uuid']);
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
