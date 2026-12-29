<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class GymModuleMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('database.connections.gym_module_migration_test', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]);
        DB::purge('gym_module_migration_test');
        DB::setDefaultConnection('gym_module_migration_test');
        Schema::create('gyms', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->softDeletes();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        DB::table('gyms')->insert([
            ['id' => 1, 'name' => 'Existing gym', 'deleted_at' => null],
            ['id' => 2, 'name' => 'Deleted gym', 'deleted_at' => '2026-12-01 10:00:00'],
        ]);
        DB::table('roles')->insert(['id' => 7, 'name' => 'trainer']);
    }

    public function test_migration_and_rollback_preserve_existing_gyms_and_roles_without_backfilling_modules(): void
    {
        $gyms = DB::table('gyms')->get()->toArray();
        $roles = DB::table('roles')->get()->toArray();
        $migration = $this->migration();
        $migration->up();
        $this->assertTrue(Schema::hasColumns('gym_modules', ['gym_id', 'module_key', 'enabled', 'uuid', 'version', 'created_at', 'updated_at']));
        $this->assertDatabaseCount('gym_modules', 0);
        $this->assertEquals($gyms, DB::table('gyms')->get()->toArray());
        $this->assertEquals($roles, DB::table('roles')->get()->toArray());
        $this->insertModule(1);
        $this->assertFalse((bool) DB::table('gym_modules')->value('enabled'));
        $this->assertSame(1, (int) DB::table('gym_modules')->value('version'));

        $migration->down();
        $this->assertFalse(Schema::hasTable('gym_modules'));
        $this->assertEquals($gyms, DB::table('gyms')->get()->toArray());
        $this->assertEquals($roles, DB::table('roles')->get()->toArray());
        $migration->up();
        $this->assertDatabaseCount('gym_modules', 0);
    }

    public function test_hard_deleting_a_gym_only_cascades_its_own_module_settings(): void
    {
        $this->migration()->up();
        $this->insertModule(1);
        $this->insertModule(2);
        DB::table('gyms')->where('id', 1)->delete();

        $this->assertDatabaseMissing('gym_modules', ['gym_id' => 1]);
        $this->assertDatabaseHas('gym_modules', ['gym_id' => 2, 'module_key' => 'finance']);
        $this->assertDatabaseCount('roles', 1);
    }

    public function test_module_settings_cannot_reference_a_missing_gym(): void
    {
        $this->migration()->up();
        $this->expectException(QueryException::class);
        $this->insertModule(999);
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_04_000000_create_gym_modules_table.php');
    }

    private function insertModule(int $gymId): void
    {
        DB::table('gym_modules')->insert([
            'gym_id' => $gymId, 'module_key' => 'finance', 'uuid' => (string) Str::uuid(),
        ]);
    }
}
