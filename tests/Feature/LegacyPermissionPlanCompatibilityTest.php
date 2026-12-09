<?php

namespace Tests\Feature;

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Products\ProductsController;
use App\Http\Controllers\Users\UserController;
use App\Http\Controllers\Trainer\TrainerController;
use App\Http\Controllers\Sync\SyncReconciliationController;
use App\Models\Gym;
use App\Models\InventoryProduct;
use App\Models\Role;
use App\Models\TrainerFreeze;
use App\Models\User;
use App\Services\Finance\FinancialLedgerService;
use App\Services\SalaryPayouts\SalaryPayoutService;
use App\Services\TableService;
use App\Services\Users\StaffAccessService;
use App\Services\Trainer\TrainerFreezeService;
use App\Support\Access\LegacyPermissionPlan;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class LegacyPermissionPlanCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return array_map(fn ($role) => [$role], ['owner', 'super_admin', 'admin', 'sales_manager', 'manager', 'founder',
            'accountant', 'trainer', 'cleaner', 'custom_support', null]);
    }

    #[DataProvider('roles')]
    public function test_candidate_roles_match_actual_legacy_guards_without_replacing_them(?string $role): void
    {
        $gym = Gym::query()->create(['name' => 'Gym']);
        $actor = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $target = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        if ($role !== null) {
            $actor->assignRole(Role::query()->create(['name' => $role, 'guard_name' => 'web', 'g_name' => 'super_admin']));
        }
        $this->actingAs($actor);
        $request = Request::create('/');
        $request->setUserResolver(fn () => $actor);
        $rows = collect(app(LegacyPermissionPlan::class)->report()['permissions'])->keyBy('permission');
        $checks = [
            ['staff.view', StaffAccessService::class, 'authorizeList', [$actor]],
            ['staff.create', StaffAccessService::class, 'authorizeManagement', [$actor]],
            ['staff.attendance.record', UserController::class, 'authorizeStaffAttendance', []],
            ['products.create', ProductsController::class, 'authorizeInventoryManagement', []],
            ['finance.transactions.create', FinancialLedgerService::class, 'authorizeManager', [$actor]],
            ['salaries.pay', SalaryPayoutService::class, 'authorizeManager', [$actor]],
            ['audit.view', ActivityLogController::class, 'authorizedUser', [$request]],
        ];
        if (class_exists(SyncReconciliationController::class)) {
            config()->set('sync.enabled', true);
            $checks[] = ['sync.reconcile', SyncReconciliationController::class, 'authorizeReconciliation', []];
        }
        foreach ($checks as [$permission, $class, $method, $args]) {
            $instance = (new ReflectionClass($class))->newInstanceWithoutConstructor();
            $allowed = $this->legacyAllows(fn () => (new ReflectionMethod($class, $method))->invokeArgs($instance, $args));
            $this->assertSame($role !== null && in_array($role, $rows[$permission]['legacy_roles'], true), $allowed, $permission);
        }
        $freezeService = $this->mock(TrainerFreezeService::class);
        $data = ['start_date' => now()->addDays(2)->toDateString(), 'end_date' => now()->addDays(3)->toDateString()];
        $freezeExpected = $role !== null && in_array($role, $rows['trainers.freeze']['legacy_roles'], true);
        $cancelExpected = $role !== null && in_array($role, $rows['trainers.freezes.cancel']['legacy_roles'], true);
        $freezeService->shouldReceive('freeze')->times((int) $freezeExpected)->with($target->id, $data)->andReturn(new TrainerFreeze);
        $freezeService->shouldReceive('cancel')->times((int) $cancelExpected)->with($target->id, 123)->andReturn(new TrainerFreeze);
        $controller = (new ReflectionClass(TrainerController::class))->newInstanceWithoutConstructor();
        $this->assertSame($freezeExpected, $this->legacyAllows(fn () => $controller->freeze(
            Request::create('/', 'POST', $data), 'hy', $target->id, $freezeService,
        )));
        $this->assertSame($cancelExpected, $this->legacyAllows(fn () => $controller->cancelFreeze(
            'hy', $target->id, 123, $freezeService,
        )));
        $tables = app(TableService::class);
        foreach (['staff.delete' => $target, 'staff.status.update' => $target,
            'products.delete' => new InventoryProduct(['gym_id' => $gym->id])] as $permission => $record) {
            $allowed = $this->legacyAllows(fn () => (new ReflectionMethod($tables, 'ensureCanUseGenericMutation'))->invoke($tables, $record));
            $this->assertSame($role !== null && in_array($role, $rows[$permission]['legacy_roles'], true), $allowed, $permission);
        }
    }

    public function test_plan_and_both_command_formats_preserve_grants_modules_live_access_and_queues(): void
    {
        $this->seed(RoleSeeder::class);
        $gym = Gym::query()->create(['name' => 'Gym']);
        $user = User::factory()->create(['gym_id' => $gym->id, 'active' => true]);
        $user->assignRole('admin');
        $this->actingAs($user)->get('/hy/user/list')->assertOk();
        $before = $this->snapshot();
        Bus::fake();
        config()->set('sync.enabled', true);
        $report = app(LegacyPermissionPlan::class)->report();
        $this->assertFalse($report['applies_changes']);
        $this->artisan('access:permissions-plan', ['--module' => 'staff'])->assertSuccessful();
        $this->artisan('access:permissions-plan', ['--module' => 'staff', '--json' => true])->assertSuccessful();
        $this->artisan('access:permissions-plan', ['--module' => 'not_a_module'])->assertExitCode(2);
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('permissions', 0);
        $this->assertFalse(config('permission.teams'));
        $this->actingAs($user)->get('/hy/user/list')->assertOk();
        Bus::assertNothingDispatched();
    }

    private function legacyAllows(callable $check): bool
    {
        try {
            $check();

            return true;
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());

            return false;
        }
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['users', 'gyms', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions', 'gym_modules', 'activity_logs'] as $table) {
            $result[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }

        return $result;
    }
}
