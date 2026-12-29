<?php

namespace Tests\Feature;

use App\DTO\User\UserDTO;
use App\Models\Gym;
use App\Models\User;
use App\Services\Users\StaffAccessService;
use App\Services\Users\UserService;
use Database\Seeders\CreateAdminUserSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PermissionTableSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Shared regression: old forms/seeds must not write into a prepared/active scoped database. */
class LegacyRoleWriteGuardTest extends TestCase
{
    use RefreshDatabase;

    private User $target;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config()->set('sync.enabled', false);
        config()->set('permission.teams', false);
        $this->seed([RoleSeeder::class, PermissionTableSeeder::class]);
        Bus::fake();
        $this->gym = Gym::query()->create(['name' => 'Reviewed gym']);
        $owner = User::factory()->create(['gym_id' => null, 'active' => true]);
        $owner->assignRole('owner');
        $this->target = User::factory()->create(['gym_id' => $this->gym->id, 'active' => true]);
        $this->target->assignRole('trainer');
        $this->actingAs($owner);
    }

    protected function tearDown(): void
    {
        config()->set('permission.teams', false);
        app(PermissionRegistrar::class)->teams = false;
        parent::tearDown();
    }

    #[DataProvider('staffWrites')]
    public function test_legacy_staff_writer_stops_before_profile_roles_cards_audit_or_dispatch(string $state, string $operation): void
    {
        $this->prepareState($state);
        $before = $this->state();
        $data = UserDTO::fromArray(['name' => 'Must not be saved', 'surname' => 'Staff',
            'email' => $operation === 'store' ? 'new-guarded@example.test' : $this->target->email,
            'roles' => ['admin'], 'active' => false, 'password' => 'temporary-fixture-secret', 'gym_id' => $this->gym->id]);
        try {
            $service = app(UserService::class);
            if ($state === 'teams') {
                // This explicit API remains the legacy writer; UserService now has a separate scoped path.
                app(StaffAccessService::class)->authorizeRoles(auth()->user(), $data->roles, $operation === 'update' ? $this->target : null);
            } else {
                $operation === 'store' ? $service->store($data) : $service->update($this->target->id, $data);
            }
            $this->fail('Expected guarded legacy staff refusal.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Legacy role operations', $error->getMessage());
        }
        $this->assertSame($before, $this->state());
        Bus::assertNothingDispatched();
    }

    public static function staffWrites(): array
    {
        $cases = [];
        foreach (['teams', 'roles', 'model_has_roles', 'model_has_permissions'] as $state) {
            foreach (['store', 'update'] as $operation) {
                $cases[$state.'-'.$operation] = [$state, $operation];
            }
        }

        return $cases;
    }

    #[DataProvider('seedWrites')]
    public function test_legacy_seeders_cannot_change_scoped_definitions_grants_or_owner_accounts(string $state, string $seeder): void
    {
        $this->prepareState($state);
        $before = $this->state();
        try {
            app($seeder)->run();
            $this->fail('Expected guarded legacy seed refusal.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Legacy role operations', $error->getMessage());
        }
        $this->assertSame($before, $this->state());
        Bus::assertNothingDispatched();
    }

    public static function seedWrites(): array
    {
        $cases = [];
        foreach (['teams', 'roles', 'model_has_roles', 'model_has_permissions'] as $state) {
            foreach ([RoleSeeder::class, PermissionTableSeeder::class, CreateAdminUserSeeder::class, DatabaseSeeder::class] as $seeder) {
                $cases[$state.'-'.$seeder] = [$state, $seeder];
            }
        }

        return $cases;
    }

    public function test_regular_legacy_seeders_retain_their_existing_idempotent_behavior(): void
    {
        $before = $this->state();
        $this->seed([RoleSeeder::class, PermissionTableSeeder::class]);
        $this->assertSame($before, $this->state());
        $this->assertFalse(config('permission.teams'));
    }

    private function prepareState(string $state): void
    {
        if ($state === 'teams') {
            config()->set('permission.teams', true);

            return;
        }
        if ($state === 'roles') {
            DB::table('roles')->where('name', 'trainer')->update(['team_id' => $this->gym->id]);
        } elseif ($state === 'model_has_roles') {
            DB::table($state)->where('model_id', $this->target->id)->update(['team_id' => $this->gym->id]);
        } else {
            DB::table($state)->insert(['permission_id' => DB::table('permissions')->value('id'),
                'model_id' => $this->target->id, 'model_type' => $this->target->getMorphClass(), 'team_id' => $this->gym->id]);
        }
    }

    private function state(): string
    {
        $state = [];
        foreach (['gyms', 'users', 'roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'model_has_permissions',
            'entry_codes', 'entry_permissions', 'trainer_freezes', 'activity_logs'] as $table) {
            $state[$table] = DB::table($table)->get()->toArray();
        }

        return json_encode($state, JSON_THROW_ON_ERROR);
    }
}
