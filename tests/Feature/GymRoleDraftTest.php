<?php

namespace Tests\Feature;

use App\Events\GymRoleDraftChanged;
use App\Models\ActivityLog;
use App\Models\Gym;
use App\Models\GymRoleDraft;
use App\Models\User;
use App\Services\Access\GymRoleDraftService;
use App\Services\Audit\ActivityLogService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class GymRoleDraftTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('sync.enabled', false);
        $this->seed(RoleSeeder::class);
    }

    public function test_three_gyms_receive_identical_independent_initial_roles_without_live_grant_or_assignment_changes(): void
    {
        $owner = $this->actor('owner');
        $gyms = collect(range(1, 3))->map(fn ($n) => Gym::query()->create(['name' => 'Gym '.$n]));
        $before = $this->liveSnapshot();
        Bus::fake();
        // Service isolation: native SEV after-commit delivery has dedicated tests.
        Event::fake([GymRoleDraftChanged::class]);
        config()->set('sync.enabled', true);
        $service = app(GymRoleDraftService::class);
        $drafts = $gyms->map(fn ($gym) => $service->initialize($owner, $gym->id));
        $this->assertSame(3, $drafts->pluck('uuid')->unique()->count());
        $this->assertSame(1, $drafts->pluck('roles')->unique()->count());
        $this->assertSame([1, 1, 1], $drafts->pluck('version')->all());
        $this->assertCount(8, $drafts->first()->roles);
        $this->assertArrayNotHasKey('owner', $drafts->first()->roles);
        $this->assertSame($gyms->first()->id, $drafts->first()->gym->id);
        $this->assertSame($before, $this->liveSnapshot());
        $this->assertFalse(config('permission.teams'));
        $this->assertDatabaseCount('activity_logs', 3);
        $this->artisan('access:role-template')->assertSuccessful();
        $this->artisan('access:role-template', ['--json' => true])->assertSuccessful();
        $this->assertDatabaseCount('gym_role_drafts', 3);
        Bus::assertNothingDispatched();
    }

    public function test_reinitialization_preserves_manual_empty_permissions_even_when_the_template_changes_or_is_invalid(): void
    {
        $owner = $this->actor('owner');
        $gym = Gym::query()->create(['name' => 'Gym']);
        $other = Gym::query()->create(['name' => 'Other gym']);
        $service = app(GymRoleDraftService::class);
        $first = $service->initialize($owner, $gym->id);
        $second = $service->initialize($owner, $other->id);
        $edited = $service->updatePermissions($this->actor('super_admin', $gym), $gym->id, 1, ['admin' => []]);
        $before = $this->attributes($edited);
        $this->assertSame(2, $edited->version);
        $this->assertSame($first->uuid, $edited->uuid);
        config()->set('access_role_template.version', 2);
        config()->set('access_role_template.roles.trainer.permissions', ['staff.profile.view']);
        $this->assertSame($before, $this->attributes($service->initialize($owner, $gym->id)));
        $this->assertSame($this->attributes($second), $this->attributes($second->fresh()));
        $new = Gym::query()->create(['name' => 'New gym']);
        $third = $service->initialize($owner, $new->id);
        $this->assertSame(2, $third->template_version);
        $this->assertSame(['staff.profile.view'], $third->roles['trainer']['permissions']);
        config()->set('access_role_template', []);
        $this->assertSame($before, $this->attributes($service->initialize($owner, $gym->id)));
    }

    public function test_super_admin_edits_only_their_own_draft_and_omitted_roles_keep_saved_values(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $admin = $this->actor('super_admin', $gym);
        $service = app(GymRoleDraftService::class);
        $this->assertNull($service->find($admin, $gym->id));
        $this->assertDatabaseCount('gym_role_drafts', 0);
        $draft = $service->initialize($admin, $gym->id);
        $before = $draft->roles;
        $result = $service->updatePermissions($admin, $gym->id, 1, ['trainer' => ['staff.profile.view']]);
        $before['trainer']['permissions'] = ['staff.profile.view'];
        $this->assertSame($before, $result->roles);
        $this->assertSame(1, $result->template_version);
        $this->assertSame($result->uuid, $service->find($admin, $gym->id)->uuid);
        $this->assertSame('gym.role_draft_updated', ActivityLog::query()->latest('id')->first()->action);
    }

    public static function unauthorizedRoles(): array
    {
        return array_map(fn ($role) => [$role], ['admin', 'sales_manager', 'manager', 'founder', 'accountant', 'trainer', 'cleaner', null]);
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_other_roles_cannot_initialize_read_or_edit_a_draft(?string $role): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $owner = $this->actor('owner');
        $actor = $this->actor($role, $gym);
        $service = app(GymRoleDraftService::class);
        $draft = $this->attributes($service->initialize($owner, $gym->id));
        $this->denied(fn () => $service->initialize($actor, $gym->id));
        $this->denied(fn () => $service->find($actor, $gym->id));
        $this->denied(fn () => $service->updatePermissions($actor, $gym->id, 1, ['admin' => []]));
        $this->assertSame($draft, $this->attributes(GymRoleDraft::query()->sole()));
        $this->assertDatabaseCount('activity_logs', 1);
    }

    public function test_foreign_or_unassigned_super_admin_and_an_unsaved_user_cannot_access_drafts(): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $other = Gym::query()->create(['name' => 'Other']);
        $service = app(GymRoleDraftService::class);
        foreach ([$this->actor('super_admin', $other), $this->actor('super_admin'), new User] as $actor) {
            $this->denied(fn () => $service->initialize($actor, $gym->id));
            $this->denied(fn () => $service->find($actor, $gym->id));
            $this->denied(fn () => $service->updatePermissions($actor, $gym->id, 1, []));
        }
        $this->assertDatabaseCount('gym_role_drafts', 0);
    }

    public static function revokedActors(): array
    {
        return [['role'], ['gym'], ['inactive'], ['deleted']];
    }

    #[DataProvider('revokedActors')]
    public function test_cached_super_admin_cannot_keep_revoked_access(string $change): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $other = Gym::query()->create(['name' => 'Other']);
        $actor = $this->actor('super_admin', $gym);
        $actor->load('roles');
        match ($change) {
            'role' => $actor->fresh()->syncRoles(['trainer']),
            'gym' => DB::table('users')->where('id', $actor->id)->update(['gym_id' => $other->id]),
            'inactive' => DB::table('users')->where('id', $actor->id)->update(['active' => false]),
            'deleted' => DB::table('users')->where('id', $actor->id)->update(['deleted_at' => now()]),
        };
        $this->denied(fn () => app(GymRoleDraftService::class)->initialize($actor, $gym->id));
        $this->assertDatabaseCount('gym_role_drafts', 0);
    }

    public static function invalidPatches(): array
    {
        return [
            [['owner' => []]], [['unknown' => []]], [[[]]], [['admin' => 'staff.view']],
            [['admin' => ['unknown.permission']]], [['admin' => ['platform.access.manage']]],
            [['admin' => ['future_reports.view']]], [['admin' => ['staff.view', 'staff.view']]],
            [['admin' => [true]]], [['trainer' => ['staff.view'], 'admin' => ['future_reports.view']]],
        ];
    }

    #[DataProvider('invalidPatches')]
    public function test_invalid_or_unreviewed_patches_never_partially_write(array $changes): void
    {
        config()->set('access.modules.future_reports', ['label' => 'Future reports', 'assignment_scope' => 'gym',
            'requires' => [], 'permissions' => ['future_reports.view']]);
        $owner = $this->actor('owner');
        $gym = Gym::query()->create(['name' => 'Gym']);
        $service = app(GymRoleDraftService::class);
        $draft = $service->initialize($owner, $gym->id);
        try {
            $service->updatePermissions($this->actor('super_admin', $gym), $gym->id, 1, $changes);
            $this->fail('Expected rejected draft patch.');
        } catch (ValidationException) {
            $this->assertSame($this->attributes($draft), $this->attributes($draft->fresh()));
            $this->assertDatabaseCount('activity_logs', 1);
        }
    }

    public function test_stale_writes_cannot_overwrite_newer_edits_and_unchanged_saves_do_not_create_versions_or_logs(): void
    {
        $owner = $this->actor('owner');
        $gym = Gym::query()->create(['name' => 'Gym']);
        $service = app(GymRoleDraftService::class);
        $first = $service->initialize($owner, $gym->id);
        $this->travel(1)->minutes();
        $saved = $service->updatePermissions($this->actor('super_admin', $gym), $gym->id, 1, [
            'admin' => array_reverse($first->roles['admin']['permissions']),
        ]);
        $this->assertSame($this->attributes($first), $this->attributes($saved));
        $this->assertDatabaseCount('activity_logs', 1);
        $updated = $service->updatePermissions($this->actor('super_admin', $gym), $gym->id, 1, ['admin' => []]);
        $this->denied(fn () => $service->updatePermissions($this->actor('super_admin', $gym), $gym->id, 1, ['admin' => ['staff.view']]), 409);
        $this->assertSame($this->attributes($updated), $this->attributes($updated->fresh()));
        $this->assertDatabaseCount('activity_logs', 2);
    }

    public function test_failed_audit_rolls_back_initialization_and_updates(): void
    {
        $owner = $this->actor('owner');
        $gym = Gym::query()->create(['name' => 'Gym']);
        $this->mock(ActivityLogService::class)->shouldReceive('log')->once()->andThrow(new RuntimeException('audit unavailable'));
        try {
            app(GymRoleDraftService::class)->initialize($owner, $gym->id);
            $this->fail('Expected failed audit.');
        } catch (RuntimeException $error) {
            $this->assertSame('audit unavailable', $error->getMessage());
            $this->assertDatabaseCount('gym_role_drafts', 0);
        }
        $this->app->forgetInstance(ActivityLogService::class);
        $draft = app(GymRoleDraftService::class)->initialize($owner, $gym->id);
        $this->mock(ActivityLogService::class)->shouldReceive('log')->once()->andThrow(new RuntimeException('audit unavailable'));
        try {
            app(GymRoleDraftService::class)->updatePermissions($this->actor('super_admin', $gym), $gym->id, 1, ['admin' => []]);
            $this->fail('Expected failed audit.');
        } catch (RuntimeException $error) {
            $this->assertSame('audit unavailable', $error->getMessage());
            $this->assertSame($this->attributes($draft), $this->attributes($draft->fresh()));
            $this->assertDatabaseCount('activity_logs', 1);
        }
    }

    public function test_same_numeric_user_id_from_another_connection_cannot_authorize_local_drafts(): void
    {
        $actor = $this->actor('owner');
        $gym = Gym::query()->create(['name' => 'Gym']);
        config()->set('database.connections.role_draft_foreign', config('database.connections.sqlite'));
        $foreign = $actor->replicate();
        $foreign->setRawAttributes($actor->getAttributes());
        $foreign->exists = true;
        $foreign->setConnection('role_draft_foreign');
        $this->denied(fn () => app(GymRoleDraftService::class)->initialize($foreign, $gym->id));
        $this->assertDatabaseCount('gym_role_drafts', 0);
    }

    public function test_deleted_gyms_cannot_be_initialized_even_by_owner(): void
    {
        $owner = $this->actor('owner');
        $gym = Gym::query()->create(['name' => 'Gym']);
        $gym->delete();
        $this->expectException(ModelNotFoundException::class);
        app(GymRoleDraftService::class)->initialize($owner, $gym->id);
    }

    public function test_editing_an_uninitialized_gym_does_not_silently_create_a_draft(): void
    {
        $owner = $this->actor('owner');
        $gym = Gym::query()->create(['name' => 'Gym']);
        try {
            app(GymRoleDraftService::class)->updatePermissions($this->actor('super_admin', $gym), $gym->id, 1, ['admin' => []]);
            $this->fail('Expected missing draft.');
        } catch (ModelNotFoundException) {
            $this->assertDatabaseCount('gym_role_drafts', 0);
            $this->assertDatabaseCount('activity_logs', 0);
        }
    }

    private function actor(?string $role, ?Gym $gym = null): User
    {
        $actor = User::factory()->create(['gym_id' => $gym?->id, 'active' => true]);
        if ($role !== null) {
            $actor->assignRole($role);
        }

        return $actor;
    }

    private function denied(callable $call, int $status = 403): void
    {
        try {
            $call();
            $this->fail('Expected HTTP '.$status);
        } catch (HttpException $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }

    private function attributes(GymRoleDraft $draft): array
    {
        $attributes = $draft->getAttributes();
        ksort($attributes);

        return $attributes;
    }

    private function liveSnapshot(): array
    {
        return collect(['users', 'gyms', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions',
            'role_has_permissions', 'gym_modules'])->mapWithKeys(fn ($table) => [
                $table => DB::table($table)->get()->map(fn ($row) => (array) $row)->all(),
            ])->all();
    }
}
