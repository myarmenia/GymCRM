<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ScopedRoleUniquenessMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_03_31_120753_create_permission_tables.php'))->up();
        (require database_path('migrations/2026_12_04_000001_prepare_gym_role_scope_columns.php'))->up();
        DB::table('roles')->insert(['id' => 41, 'name' => 'admin', 'guard_name' => 'web']);
        DB::table('permissions')->insert(['id' => 91, 'name' => 'staff.view', 'guard_name' => 'web']);
        DB::table('model_has_roles')->insert(['role_id' => 41, 'model_id' => 5, 'model_type' => 'App\\Models\\User']);
        DB::table('role_has_permissions')->insert(['role_id' => 41, 'permission_id' => 91]);
        DB::table('model_has_permissions')->insert(['permission_id' => 91, 'model_id' => 5, 'model_type' => 'App\\Models\\User']);
    }

    public function test_migration_and_empty_scope_rollback_preserve_ids_grants_assignments_and_global_uniqueness(): void
    {
        $before = $this->snapshot();
        $this->migration()->up();
        $this->assertSame(0, DB::table('roles')->value('scope_key'));
        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(config('permission.teams'));
        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('roles', 'scope_key'));
        $this->assertSame($before, $this->snapshot());
        $this->expectException(QueryException::class);
        DB::table('roles')->insert(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_same_role_name_can_exist_in_different_gyms_with_a_separate_global_role(): void
    {
        $this->migration()->up();
        DB::table('roles')->insert([
            ['id' => 51, 'name' => 'admin', 'guard_name' => 'web', 'team_id' => 9],
            ['id' => 52, 'name' => 'admin', 'guard_name' => 'web', 'team_id' => 27],
        ]);
        $this->assertSame([0, 9, 27], DB::table('roles')->orderBy('id')->pluck('scope_key')->all());
        $this->assertDatabaseHas('model_has_roles', ['role_id' => 41, 'model_id' => 5, 'team_id' => null]);
        $this->assertDatabaseCount('role_has_permissions', 1);
    }

    #[DataProvider('duplicateScopes')]
    public function test_duplicate_names_remain_forbidden_within_a_scope(?int $scope): void
    {
        $this->migration()->up();
        if ($scope !== null && $scope !== 0) {
            DB::table('roles')->insert(['name' => 'admin', 'guard_name' => 'web', 'team_id' => $scope]);
        }
        $this->expectException(QueryException::class);
        DB::table('roles')->insert(['name' => 'admin', 'guard_name' => 'web', 'team_id' => $scope]);
    }

    public static function duplicateScopes(): array
    {
        return ['global-null' => [null], 'reserved-zero' => [0], 'gym' => [9]];
    }

    #[DataProvider('permissionTables')]
    public function test_populated_scope_blocks_rollback_without_losing_any_data(string $table): void
    {
        $this->migration()->up();
        DB::table($table)->update(['team_id' => 9]);
        $before = $this->snapshot();
        try {
            $this->migration()->down();
            $this->fail('Scoped data must not lose its uniqueness protection.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('empty prepared permission scopes', $error->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('roles', 'scope_key'));
        $this->assertSame($before, $this->snapshot());
    }

    public static function permissionTables(): array
    {
        return [['roles'], ['model_has_roles'], ['model_has_permissions']];
    }

    public function test_missing_preparation_blocks_migration_before_any_schema_change(): void
    {
        (require database_path('migrations/2026_12_04_000001_prepare_gym_role_scope_columns.php'))->down();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('empty prepared permission scopes');
        $this->migration()->up();
    }

    public function test_team_mode_blocks_schema_preparation(): void
    {
        config()->set('permission.teams', true);
        $this->expectException(RuntimeException::class);
        $this->migration()->up();
    }

    public function test_existing_scope_key_is_not_silently_adopted(): void
    {
        Schema::table('roles', fn ($table) => $table->unsignedBigInteger('scope_key')->nullable());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unexpected existing role scope key');
        $this->migration()->up();
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['roles', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
            $result[$table] = DB::table($table)->get()->map(function ($row): array {
                $data = (array) $row; unset($data['scope_key']); return $data;
            })->all();
        }

        return $result;
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_07_000002_prepare_scoped_role_uniqueness.php');
    }
}
