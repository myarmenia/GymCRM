<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymModule;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Services\Access\GymPermissionContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class GymPermissionContextTest extends TestCase
{
    use RefreshDatabase;

    private Gym $first;
    private Gym $second;
    private User $staff;
    private User $other;
    private User $owner;
    private int $firstRole;
    private int $secondRole;
    private int $globalAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->withoutVite();
        config()->set('database.connections.permission_foreign', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->first = Gym::query()->create(['name' => 'First']);
        $this->second = Gym::query()->create(['name' => 'Second']);
        $this->globalAdmin = Role::query()->create(['name' => 'admin', 'guard_name' => 'web', 'g_name' => 'super_admin'])->id;
        $owner = Role::query()->create(['name' => 'owner', 'guard_name' => 'web', 'g_name' => 'owner']);
        $this->firstRole = $this->role('admin', $this->first->id);
        $this->secondRole = $this->role('admin', $this->second->id);
        $staffView = Permission::query()->create(['name' => 'staff.view', 'guard_name' => 'web']);
        $partnersView = Permission::query()->create(['name' => 'partners.view', 'guard_name' => 'web']);
        DB::table('role_has_permissions')->insert([
            ['role_id' => $this->firstRole, 'permission_id' => $staffView->id],
            ['role_id' => $this->secondRole, 'permission_id' => $partnersView->id],
        ]);
        $this->staff = User::factory()->create(['active' => true, 'gym_id' => $this->first->id]);
        $this->other = User::factory()->create(['active' => true, 'gym_id' => $this->second->id]);
        $this->owner = User::factory()->create(['active' => true, 'gym_id' => null]);
        $this->attach($this->staff, $this->firstRole, $this->first->id);
        $this->attach($this->other, $this->secondRole, $this->second->id);
        $this->attach($this->owner, $owner->id, null);
        foreach ([$this->first, $this->second] as $gym) {
            foreach (['staff', 'partners'] as $module) {
                GymModule::query()->create(['gym_id' => $gym->id, 'module_key' => $module, 'enabled' => true]);
            }
        }
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();
        config()->set('permission.teams', true);
        $registrar->teams = true;
        $this->context()->reset();
    }

    public function test_fresh_user_assignment_selects_context_and_clears_reused_relations_on_exit(): void
    {
        setPermissionsTeamId($this->second->id);
        $this->staff->load(['roles', 'permissions']);
        $this->staff->gym_id = $this->second->id; // Stale caller model; database still assigns First.
        $escaped = null;
        $this->context()->forUser($this->staff, function (User $current, bool $owner) use (&$escaped): void {
            $escaped = $current;
            $this->assertFalse($owner);
            $this->assertSame($this->first->id, getPermissionsTeamId());
            $this->assertSame($this->first->id, $current->gym_id);
            $this->assertTrue($current->hasRole('admin', 'web'));
            $this->assertTrue($current->hasPermissionTo('staff.view', 'web'));
            $this->assertFalse($current->hasPermissionTo('partners.view', 'web'));
        });
        $this->assertSame($this->second->id, getPermissionsTeamId());
        $this->assertFalse($this->staff->relationLoaded('roles'));
        $this->assertFalse($escaped->relationLoaded('roles'));
        $this->assertFalse($escaped->relationLoaded('permissions'));
    }

    public function test_nested_context_does_not_reuse_role_permissions_from_another_gym(): void
    {
        // Deliberately inconsistent multi-gym data is inspected only by trusted
        // low-level scopes; forUser rejects it rather than authorizing it.
        $this->attach($this->staff, $this->secondRole, $this->second->id);
        $this->context()->gym($this->first, function (): void {
            $this->assertTrue($this->staff->hasPermissionTo('staff.view', 'web'));
            $this->context()->gym($this->second, function (): void {
                $this->assertTrue($this->staff->hasPermissionTo('partners.view', 'web'));
                $this->assertFalse($this->staff->hasPermissionTo('staff.view', 'web'));
            }, $this->staff);
            $this->assertSame($this->first->id, getPermissionsTeamId());
            $this->assertTrue($this->staff->hasPermissionTo('staff.view', 'web'));
            $this->assertFalse($this->staff->hasPermissionTo('partners.view', 'web'));
        }, $this->staff);
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_exception_restores_parent_and_clears_loaded_permissions(): void
    {
        $this->context()->gym($this->first, function (): void {
            try {
                $this->context()->gym($this->second, function (): void {
                    $this->other->load(['roles', 'permissions']);
                    throw new RuntimeException('Nested failure');
                }, $this->other);
                $this->fail('Expected failure.');
            } catch (RuntimeException $error) {
                $this->assertSame('Nested failure', $error->getMessage());
            }
            $this->assertSame($this->first->id, getPermissionsTeamId());
            $this->assertFalse($this->other->relationLoaded('roles'));
        });
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_owner_is_global_even_inside_another_gym_context(): void
    {
        $this->context()->gym($this->second, function (): void {
            $this->assertTrue($this->context()->isPlatformOwner($this->owner));
            $this->context()->forUser($this->owner, function (User $current, bool $owner): void {
                $this->assertTrue($owner);
                $this->assertNull(getPermissionsTeamId());
                $this->assertTrue($current->hasRole('owner', 'web'));
            });
            $this->assertSame($this->second->id, getPermissionsTeamId());
            $this->assertTrue(app(AccessService::class)->allows($this->owner, 'platform.access.manage'));
            $this->assertTrue(app(AccessService::class)->allows($this->owner, 'staff.view', $this->first));
            $this->assertSame($this->second->id, getPermissionsTeamId());
        });
    }

    public function test_founder_keeps_its_gym_and_never_becomes_platform_owner(): void
    {
        DB::table('model_has_roles')->where('model_id', $this->staff->id)->delete();
        $this->attach($this->staff, $this->role('founder', $this->first->id), $this->first->id);
        $this->context()->forUser($this->staff, function (User $current, bool $owner): void {
            $this->assertFalse($owner);
            $this->assertSame($this->first->id, getPermissionsTeamId());
            $this->assertTrue($current->hasRole('founder', 'web'));
        });
        $this->assertFalse(app(AccessService::class)->allows($this->staff, 'platform.access.manage'));
    }

    #[DataProvider('invalidActors')]
    public function test_invalid_or_unmigrated_actor_cannot_enter_authorized_context(string $state): void
    {
        $actor = $this->staff;
        match ($state) {
            'inactive' => DB::table('users')->where('id', $actor->id)->update(['active' => false]),
            'deleted' => DB::table('users')->where('id', $actor->id)->update(['deleted_at' => now()]),
            'unassigned' => DB::table('users')->where('id', $actor->id)->update(['gym_id' => null]),
            'moved' => DB::table('users')->where('id', $actor->id)->update(['gym_id' => $this->second->id]),
            'deleted-gym' => $this->first->delete(),
            'global-fallback' => DB::table('model_has_roles')->where('model_id', $actor->id)->update(['role_id' => $this->globalAdmin]),
            'null-pivot' => DB::table('model_has_roles')->where('model_id', $actor->id)->update(['team_id' => null]),
            'foreign-pivot' => $this->attach($actor, $this->secondRole, $this->second->id),
            'scoped-owner' => $this->attach($actor, $this->role('owner', $this->first->id), $this->first->id),
            'api-owner' => $this->attach($actor, $this->role('owner', $this->first->id, 'api'), $this->first->id),
            'foreign-model' => $actor->setConnection('permission_foreign'),
            'unbound-model' => $actor->setConnection(null),
            'unsaved' => $actor = new User,
            default => throw new LogicException('Unknown fixture state.'),
        };
        $called = false;
        setPermissionsTeamId($this->second->id);
        try {
            $this->context()->forUser($actor, function () use (&$called): void { $called = true; });
            $this->fail('Invalid assignments must not authorize a callback.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertFalse($called);
        $this->assertFalse(app(AccessService::class)->allows($actor, 'staff.view', $this->first));
        $this->assertFalse(app(AccessService::class)->allows($actor, 'platform.access.manage'));
        $this->assertSame($this->second->id, getPermissionsTeamId());
    }

    public static function invalidActors(): array
    {
        return array_map(fn ($state) => [$state], ['inactive', 'deleted', 'unassigned', 'moved', 'deleted-gym',
            'global-fallback', 'null-pivot', 'foreign-pivot', 'scoped-owner', 'api-owner', 'foreign-model', 'unbound-model', 'unsaved']);
    }

    public function test_capability_check_uses_own_gym_instead_of_ambient_role_or_direct_grants(): void
    {
        $service = app(AccessService::class);
        setPermissionsTeamId($this->second->id);
        $this->assertTrue($service->allows($this->staff, 'staff.view', $this->first));
        $this->assertFalse($service->allows($this->staff, 'partners.view', $this->second));
        $permission = Permission::query()->where('name', 'partners.view')->sole();
        DB::table('model_has_permissions')->insert(['permission_id' => $permission->id, 'model_type' => $this->staff->getMorphClass(),
            'model_id' => $this->staff->id, 'team_id' => $this->second->id]);
        $this->assertFalse($service->allows($this->staff, 'partners.view', $this->first));
        DB::table('model_has_permissions')->where('model_id', $this->staff->id)->update(['team_id' => $this->first->id]);
        $this->assertTrue($service->allows($this->staff, 'partners.view', $this->first));
        GymModule::query()->where('gym_id', $this->first->id)->where('module_key', 'partners')->update(['enabled' => false]);
        $this->assertFalse($service->allows($this->staff, 'partners.view', $this->first));
        $this->assertSame($this->second->id, getPermissionsTeamId());
    }

    public function test_http_alias_precedes_binding_and_role_checks_and_ignores_submitted_gym(): void
    {
        $bindingTeam = null;
        Route::bind('permissionGym', function ($value) use (&$bindingTeam) { $bindingTeam = getPermissionsTeamId(); return $value; });
        Route::middleware(['web', 'auth', 'role:admin', 'gym.permissions'])->get('/__permission-context/{permissionGym}', function (Request $request) {
            return ['context' => getPermissionsTeamId(), 'actor_gym' => $request->user()->gym_id,
                'auth_gym' => Auth::user()->gym_id, 'staff' => $request->user()->hasPermissionTo('staff.view', 'web')];
        });
        $this->staff->gym_id = $this->second->id;
        setPermissionsTeamId($this->second->id);
        $this->actingAs($this->staff)->get('/__permission-context/'.$this->second->id.'?gym_id='.$this->second->id)
            ->assertOk()->assertJson(['context' => $this->first->id, 'actor_gym' => $this->first->id, 'auth_gym' => $this->first->id, 'staff' => true]);
        $this->assertSame($this->first->id, $bindingTeam);
        $this->assertNull(getPermissionsTeamId());
        $this->assertFalse($this->staff->relationLoaded('roles'));
    }

    public function test_sequential_requests_owner_and_errors_leave_no_gym_context(): void
    {
        Route::middleware(['web', 'auth', 'gym.permissions'])->get('/__permission-sequence', fn () => ['context' => getPermissionsTeamId()]);
        Route::middleware(['web', 'auth', 'gym.permissions'])->get('/__permission-failure', fn () => abort(403));
        $this->actingAs($this->staff)->get('/__permission-sequence')->assertOk()->assertJson(['context' => $this->first->id]);
        $this->assertNull(getPermissionsTeamId());
        $this->actingAs($this->other)->get('/__permission-sequence')->assertOk()->assertJson(['context' => $this->second->id]);
        $this->actingAs($this->owner)->get('/__permission-sequence')->assertOk()->assertJson(['context' => null]);
        $this->actingAs($this->staff)->get('/__permission-failure')->assertForbidden();
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_http_exception_and_guest_route_also_clear_dirty_context(): void
    {
        Route::middleware(['web', 'auth', 'gym.permissions'])->get('/__permission-throws', fn () => throw new RuntimeException('Context request failure'));
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->staff)->get('/__permission-throws');
            $this->fail('Expected request failure.');
        } catch (RuntimeException $error) {
            $this->assertSame('Context request failure', $error->getMessage());
        }
        $this->assertNull(getPermissionsTeamId());
        $this->withExceptionHandling();
        Auth::forgetGuards();
        setPermissionsTeamId($this->first->id);
        $this->get('/up')->assertOk();
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_unknown_deleted_and_foreign_gym_models_cannot_select_context(): void
    {
        foreach ([new Gym, (clone $this->first)->setConnection('permission_foreign'), (clone $this->first)->setConnection(null)] as $gym) {
            try {
                $this->context()->gym($gym, fn () => $this->fail('Must not enter foreign scope.'));
                $this->fail('Expected rejection.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
        }
        $this->second->delete();
        $this->expectException(HttpException::class);
        $this->context()->gymUuid($this->second->uuid, fn () => $this->fail('Deleted gym must be denied.'));
    }

    public function test_uuid_resolution_uses_local_database_and_never_restores_context_to_a_different_connection(): void
    {
        $original = DB::getDefaultConnection();
        config()->set('database.connections.permission_foreign', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        DB::purge('permission_foreign');
        try {
            DB::connection('permission_foreign')->getSchemaBuilder()->create('gyms', function ($table): void {
                $table->id(); $table->uuid('uuid'); $table->softDeletes();
            });
            DB::connection('permission_foreign')->table('gyms')->insert(['id' => 91, 'uuid' => $this->first->uuid]);
            $this->context()->gymUuid($this->first->uuid, fn () => $this->assertSame($this->first->id, getPermissionsTeamId()));
            DB::setDefaultConnection('permission_foreign');
            $this->context()->gymUuid($this->first->uuid, fn () => $this->assertSame(91, getPermissionsTeamId()));
            DB::setDefaultConnection($original);
            setPermissionsTeamId($this->second->id);
            $this->context()->gym($this->first, fn () => DB::setDefaultConnection('permission_foreign'));
            $this->assertNull(getPermissionsTeamId());
        } finally {
            DB::setDefaultConnection($original);
            DB::purge('permission_foreign');
        }
    }

    public function test_legacy_mode_does_not_enable_filtering_and_hot_configuration_changes_are_rejected(): void
    {
        config()->set('permission.teams', false);
        app(PermissionRegistrar::class)->teams = false;
        setPermissionsTeamId($this->second->id);
        $this->context()->gym($this->first, fn () => $this->assertSame($this->second->id, getPermissionsTeamId()));
        app(PermissionRegistrar::class)->teams = true;
        $this->expectException(LogicException::class);
        $this->context()->gym($this->first, fn () => $this->fail('Mismatched registrar must not enter context.'));
    }

    public function test_wildcard_cache_is_cleared_between_gym_contexts(): void
    {
        $wildcard = Permission::query()->create(['name' => 'staff.*', 'guard_name' => 'web']);
        DB::table('role_has_permissions')->insert(['role_id' => $this->firstRole, 'permission_id' => $wildcard->id]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config()->set('permission.enable_wildcard_permission', true);
        $this->attach($this->staff, $this->secondRole, $this->second->id);
        $this->context()->gym($this->first, function (): void {
            $this->assertTrue($this->staff->hasPermissionTo('staff.update', 'web'));
            $this->context()->gym($this->second, fn () => $this->assertFalse($this->staff->hasPermissionTo('staff.update', 'web')), $this->staff);
            $this->assertTrue($this->staff->hasPermissionTo('staff.update', 'web'));
        }, $this->staff);
    }

    private function role(string $name, int $gym, string $guard = 'web'): int
    {
        return DB::table('roles')->insertGetId(['name' => $name, 'guard_name' => $guard, 'g_name' => 'super_admin', 'team_id' => $gym]);
    }

    private function attach(User $user, int $role, ?int $gym): void
    {
        DB::table('model_has_roles')->insert(['role_id' => $role, 'model_id' => $user->id, 'model_type' => $user->getMorphClass(), 'team_id' => $gym]);
    }

    private function context(): GymPermissionContext
    {
        return app(GymPermissionContext::class);
    }
}
