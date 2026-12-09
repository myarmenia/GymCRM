<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class GymRoleDraftMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('database.connections.role_draft_migration', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]);
        DB::purge('role_draft_migration');
        DB::setDefaultConnection('role_draft_migration');
        Schema::create('gyms', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        DB::table('gyms')->insert([['id' => 1, 'name' => 'One'], ['id' => 2, 'name' => 'Two']]);
        DB::table('roles')->insert(['id' => 7, 'name' => 'trainer']);
    }

    public function test_migration_creates_empty_draft_storage_and_empty_rollback_preserves_legacy_data(): void
    {
        $gyms = DB::table('gyms')->get()->toArray();
        $roles = DB::table('roles')->get()->toArray();
        $this->migration()->up();
        $this->assertTrue(Schema::hasColumns('gym_role_drafts', ['uuid', 'version', 'gym_id',
            'template_key', 'template_version', 'guard_name', 'modules', 'permission_scope', 'roles']));
        $this->assertDatabaseCount('gym_role_drafts', 0);
        $this->migration()->down();
        $this->assertFalse(Schema::hasTable('gym_role_drafts'));
        $this->assertEquals($gyms, DB::table('gyms')->get()->toArray());
        $this->assertEquals($roles, DB::table('roles')->get()->toArray());
    }

    public function test_rollback_refuses_to_discard_saved_drafts(): void
    {
        $this->migration()->up();
        $this->insert(1);
        try {
            $this->migration()->down();
            $this->fail('Expected protection of saved draft data.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Cannot drop saved', $error->getMessage());
            $this->assertDatabaseCount('gym_role_drafts', 1);
            $this->assertDatabaseCount('roles', 1);
        }
    }

    public function test_one_gym_cannot_have_duplicate_draft_packages(): void
    {
        $this->migration()->up();
        $this->insert(1);
        $this->expectException(QueryException::class);
        $this->insert(1);
    }

    public function test_missing_gyms_cannot_receive_a_draft(): void
    {
        $this->migration()->up();
        $this->expectException(QueryException::class);
        $this->insert(999);
    }

    public function test_hard_deleting_one_gym_only_removes_its_own_draft(): void
    {
        $this->migration()->up();
        $this->insert(1);
        $this->insert(2);
        DB::table('gyms')->where('id', 1)->delete();
        $this->assertDatabaseCount('gym_role_drafts', 1);
        $this->assertDatabaseHas('gym_role_drafts', ['gym_id' => 2]);
        $this->assertDatabaseCount('roles', 1);
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_07_000000_create_gym_role_drafts_table.php');
    }

    private function insert(int $gymId): void
    {
        DB::table('gym_role_drafts')->insert(['uuid' => (string) Str::uuid(), 'gym_id' => $gymId,
            'template_key' => 'gym_staff', 'template_version' => 1, 'guard_name' => 'web',
            'modules' => '["staff"]', 'permission_scope' => '["staff.view"]', 'roles' => '{}']);
    }
}
