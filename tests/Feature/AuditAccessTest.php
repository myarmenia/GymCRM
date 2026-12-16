<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Gym;
use App\Models\GymModule;
use App\Models\User;
use App\Services\Access\GymRoleDraftService;
use App\Services\Access\GymRolePublicationService;
use App\Services\Access\SectionAccessService;
use App\Services\Audit\ActivityLogService;
use App\Support\Access\GymRoleDraftSnapshot;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AuditAccessTest extends TestCase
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
        $this->gym = Gym::query()->create(['name' => 'Audit gym']);
        $this->other = Gym::query()->create(['name' => 'Other audit gym']);
        $this->owner = User::factory()->create(['gym_id' => null, 'active' => true]);
        $this->owner->assignRole('owner');
        foreach ([$this->gym, $this->other] as $gym) {
            app(GymRoleDraftService::class)->initialize($this->owner, $gym->id);
            GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => 'audit', 'enabled' => true]);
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

    public function test_editor_exposes_one_translated_audit_permission_without_changing_settings(): void
    {
        $before = $this->state();
        foreach (['hy', 'ru', 'en'] as $locale) {
            $this->actingAs($this->super)->get('/'.$locale.'/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
                ->has('permissions', 61)->where('permissions', function ($items) {
                    $audit = collect($items)->where('module', 'audit')->values();
                    return $audit->count() === 1 && $audit[0]['key'] === 'audit.view' && $audit[0]['label'] !== 'audit.view';
                })->where('moduleAvailability.audit.enabled', true)->where('sectionCapabilities.audit', false)->etc());
        }
        $this->assertSame($before, $this->state());
        $this->assertSame(['staff'], config('access_role_template.modules'));
    }

    public function test_old_role_names_alone_do_not_open_list_details_or_unrelated_permissions(): void
    {
        $log = $this->log($this->gym, $this->actor, 'local.sample');
        foreach ([$this->actor, $this->super, $this->employee('founder')] as $actor) {
            $this->actingAs($actor)->get('/en/logs')->assertForbidden();
            $this->get('/en/logs/'.$log->id)->assertForbidden();
            $this->assertFalse(app(SectionAccessService::class)->capabilities($actor)['audit']);
        }
        $this->grant(['staff.view']);
        $this->actingAs($this->actor)->get('/en/logs')->assertForbidden();
    }

    public function test_granted_role_sees_own_logs_and_scoped_filters_but_never_foreign_or_owner_records(): void
    {
        $this->grant(['audit.view']);
        $own = $this->log($this->gym, $this->actor, 'local.sample');
        $system = $this->log($this->gym, null, 'local.system');
        $otherActor = $this->employee('trainer', $this->other);
        $foreign = $this->log($this->other, $otherActor, 'foreign.secret');
        $owner = $this->log($this->gym, $this->owner, 'owner.secret');
        $historic = $this->log($this->gym, null, 'historic.owner', ['actor_is_owner' => true]);
        $global = $this->log(null, null, 'global.secret');
        $blocked = [$foreign, $owner, $historic, $global];
        $before = $this->state();
        $this->get('/en/logs?gym_id='.$this->other->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('sectionCapabilities.audit', true)
            ->where('logs.data', fn ($rows) => collect($rows)->pluck('id')->contains($own->id)
                && collect($rows)->pluck('id')->contains($system->id)
                && collect($rows)->whereIn('id', collect($blocked)->pluck('id'))->isEmpty())->etc());
        $this->get('/en/logs/'.$own->id)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('log.old_values.name', 'Before')->where('log.new_values.name', 'After')->etc());
        foreach ($blocked as $log) {
            $this->get('/en/logs/'.$log->id)->assertNotFound();
        }
        $this->assertSame($before, $this->state());
    }

    public function test_permission_can_be_delegated_to_a_role_without_legacy_log_access_and_revoked_immediately(): void
    {
        $trainer = $this->employee('trainer');
        $log = $this->log($this->gym, $this->actor, 'local.sample');
        $this->grant(['audit.view'], 'trainer');
        $this->actingAs($trainer)->get('/en/logs')->assertOk();
        $this->get('/en/logs/'.$log->id)->assertOk();
        $this->grant([], 'trainer');
        $this->get('/en/logs')->assertForbidden();
        $this->get('/en/logs/'.$log->id)->assertForbidden();
        $this->assertFalse(app(SectionAccessService::class)->capabilities($trainer)['audit']);
    }

    public function test_missing_or_disabled_module_blocks_reading_but_not_audit_writing_and_disabled_editor_rejects_changes(): void
    {
        $this->grant(['audit.view']);
        $log = $this->log($this->gym, $this->actor, 'local.sample');
        $this->get('/en/logs/'.$log->id)->assertOk();
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'audit')->update(['enabled' => false]);
        $this->get('/en/logs')->assertForbidden();
        $this->get('/en/logs/'.$log->id)->assertForbidden();
        $written = app(ActivityLogService::class)->log('local.still_recorded', 'Recorded while viewing is disabled', $this->gym);
        $this->assertSame($this->gym->id, $written->gym_id);
        $before = $this->state();
        $draft = $this->draft();
        $this->actingAs($this->super)->get('/en/gym/'.$this->gym->id.'/roles')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('moduleAvailability.audit.enabled', false)->etc());
        $this->patchJson('/en/gym/'.$this->gym->id.'/roles', ['draft_uuid' => $draft['uuid'], 'version' => $draft['version'],
            'roles' => ['admin' => array_values(array_diff($draft['roles']['admin']['permissions'], ['audit.view']))]])
            ->assertUnprocessable()->assertJsonValidationErrors('roles.admin');
        $this->assertSame($before, $this->state());
        GymModule::query()->where('gym_id', $this->gym->id)->where('module_key', 'audit')->delete();
        $this->actingAs($this->actor)->get('/en/logs')->assertForbidden();
        GymModule::query()->create(['gym_id' => $this->gym->id, 'module_key' => 'audit', 'enabled' => true]);
        $this->get('/en/logs/'.$written->id)->assertOk();
    }

    public function test_owner_sees_all_gyms_and_owner_actions_even_without_modules(): void
    {
        $foreign = $this->log($this->other, $this->actor, 'foreign.sample');
        $owner = $this->log($this->gym, $this->owner, 'owner.sample', ['actor_is_owner' => true]);
        $global = $this->log(null, null, 'global.sample');
        GymModule::query()->delete();
        $this->actingAs($this->owner)->get('/en/logs')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('sectionCapabilities.audit', true)->etc());
        foreach ([$foreign, $owner, $global] as $log) $this->get('/en/logs/'.$log->id)->assertOk();
    }

    public function test_cached_owner_relations_and_stale_gym_cannot_expand_visibility(): void
    {
        $this->grant(['audit.view']);
        $otherActor = $this->employee('admin', $this->other);
        $own = $this->log($this->gym, $this->actor, 'local.sample');
        $foreign = $this->log($this->other, $otherActor, 'foreign.secret');
        $this->actor->setRelation('roles', $this->owner->roles);
        $this->actor->gym_id = $this->other->id;
        $controller = app(\App\Http\Controllers\ActivityLogController::class);
        // Exercise the controller boundary without route middleware refreshing auth first.
        $request = \Illuminate\Http\Request::create('/en/logs');
        $request->setUserResolver(fn () => $this->actor);
        $request->headers->set('X-Inertia', 'true');
        $payload = $controller->index($request)->toResponse($request)->getData(true)['props'];
        $this->assertContains($own->id, array_column($payload['logs']['data'], 'id'));
        $this->assertNotContains($foreign->id, array_column($payload['logs']['data'], 'id'));
        DB::table('users')->where('id', $this->actor->id)->update(['active' => false]);
        $this->get('/en/logs')->assertForbidden();
    }

    public function test_logs_have_no_mutation_routes(): void
    {
        $this->grant(['audit.view']);
        $log = $this->log($this->gym, $this->actor, 'local.sample');
        $before = $this->state();
        $this->postJson('/en/logs', [])->assertStatus(405);
        $this->patchJson('/en/logs/'.$log->id, ['message' => 'Changed'])->assertStatus(405);
        $this->deleteJson('/en/logs/'.$log->id)->assertStatus(405);
        $this->assertSame($before, $this->state());
    }

    private function grant(array $permissions, string $role = 'admin'): void
    {
        $draft = $this->draft();
        $otherPermissions = array_values(array_diff($draft['roles'][$role]['permissions'], ['audit.view']));
        app(GymRoleDraftService::class)->updatePermissions($this->super, $this->gym->id, $draft['version'],
            [$role => array_values(array_unique([...$otherPermissions, ...$permissions]))], $draft['uuid']);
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

    private function log(?Gym $gym, ?User $actor, string $action, ?array $meta = null): ActivityLog
    {
        return ActivityLog::query()->create(['gym_id' => $gym?->id, 'user_id' => $actor?->id,
            'action' => $action, 'message' => 'Audit access fixture', 'loggable_type' => Gym::class,
            'loggable_id' => ($gym ?? $this->gym)->id, 'meta' => $meta,
            'changes' => [['field' => 'name', 'old' => 'Before', 'new' => 'After']]]);
    }

    private function state(): string
    {
        return json_encode(array_map(fn ($table) => DB::table($table)->get(),
            ['gym_modules', 'gym_role_drafts', 'gym_role_publications', 'roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'activity_logs']), JSON_THROW_ON_ERROR);
    }

    private function maintenance(bool $active): void
    {
        $mode = Mockery::mock(MaintenanceMode::class);
        $mode->shouldReceive('active')->andReturn($active);
        $this->app->instance(MaintenanceMode::class, $mode);
    }
}
