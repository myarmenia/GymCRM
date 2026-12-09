<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class GymRoleScopeMigrationTest extends TestCase
{
    private const TABLES = ['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'];

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('database.connections.role_scope_migration_test', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]);
        DB::purge('role_scope_migration_test');
        DB::setDefaultConnection('role_scope_migration_test');
        (require database_path('migrations/2026_03_31_120753_create_permission_tables.php'))->up();
        DB::table('roles')->insert(['id' => 41, 'name' => 'admin', 'guard_name' => 'web']);
        DB::table('permissions')->insert(['id' => 91, 'name' => 'product-list', 'guard_name' => 'web']);
        DB::table('model_has_roles')->insert(['role_id' => 41, 'model_id' => 73, 'model_type' => 'App\\Models\\User']);
        DB::table('model_has_permissions')->insert(['permission_id' => 91, 'model_id' => 73, 'model_type' => 'App\\Models\\User']);
        DB::table('role_has_permissions')->insert(['role_id' => 41, 'permission_id' => 91]);
    }

    public function test_migration_adds_only_empty_scope_columns_and_preserves_all_legacy_data_and_keys(): void
    {
        $before = $this->snapshot();
        $migration = $this->migration();
        $migration->up();
        foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'team_id'));
            $this->assertSame(0, DB::table($table)->whereNotNull('team_id')->count());
            $this->assertTrue(collect(Schema::getIndexes($table))->contains(fn ($index) => $index['columns'] === ['team_id']));
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(config('permission.teams'));
        $migration->down();
        foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'team_id'));
        }
        $this->assertSame($before, $this->snapshot());
        $migration->up();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_legacy_role_and_pivot_inserts_still_work_without_specifying_scope(): void
    {
        $this->migration()->up();
        DB::table('roles')->insert(['id' => 42, 'name' => 'founder', 'guard_name' => 'web']);
        // Existing user synchronization deletes/reinserts these exact columns.
        DB::table('model_has_roles')->where('model_id', 73)->delete();
        DB::table('model_has_roles')->insert(['role_id' => 42, 'model_id' => 73, 'model_type' => 'App\\Models\\User']);
        DB::table('model_has_permissions')->insert(['permission_id' => 91, 'model_id' => 74, 'model_type' => 'App\\Models\\User']);
        $this->assertDatabaseHas('roles', ['id' => 42, 'team_id' => null]);
        $this->assertDatabaseHas('model_has_roles', ['role_id' => 42, 'model_id' => 73, 'team_id' => null]);
        $this->assertDatabaseHas('model_has_permissions', ['model_id' => 74, 'team_id' => null]);
    }

    public function test_existing_role_unique_constraint_still_prevents_early_duplicate_gym_roles(): void
    {
        $this->migration()->up();
        $this->expectException(QueryException::class);
        DB::table('roles')->insert(['name' => 'admin', 'guard_name' => 'web', 'team_id' => 12]);
    }

    public function test_preflight_failure_does_not_partly_modify_other_tables(): void
    {
        Schema::drop('model_has_permissions');
        try {
            $this->migration()->up();
            $this->fail('A missing legacy table must stop the expansion.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('model_has_permissions', $exception->getMessage());
        }
        $this->assertFalse(Schema::hasColumn('roles', 'team_id'));
        $this->assertFalse(Schema::hasColumn('model_has_roles', 'team_id'));
    }

    public function test_existing_scope_columns_are_not_silently_adopted_or_overwritten(): void
    {
        Schema::table('model_has_permissions', fn ($table) => $table->unsignedBigInteger('team_id')->nullable());
        try {
            $this->migration()->up();
            $this->fail('Existing scope needs explicit reconciliation.');
        } catch (RuntimeException) {
            $this->assertFalse(Schema::hasColumn('roles', 'team_id'));
            $this->assertFalse(Schema::hasColumn('model_has_roles', 'team_id'));
        }
    }

    public function test_rollback_refuses_to_discard_nonempty_scope_without_touching_any_table(): void
    {
        $this->migration()->up();
        DB::table('model_has_permissions')->update(['team_id' => 12]);
        try {
            $this->migration()->down();
            $this->fail('Rollback must preserve a populated scope.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('scoped data', $exception->getMessage());
        }
        foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'team_id'));
        }
        $this->assertDatabaseHas('model_has_permissions', ['model_id' => 73, 'team_id' => 12]);
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_04_000001_prepare_gym_role_scope_columns.php');
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (self::TABLES as $table) {
            $result[$table] = DB::table($table)->get()->map(function ($row) {
                $row = (array) $row;
                unset($row['team_id']);

                return $row;
            })->all();
        }

        return $result;
    }
}
