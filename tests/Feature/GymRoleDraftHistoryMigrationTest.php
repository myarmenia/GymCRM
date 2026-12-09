<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class GymRoleDraftHistoryMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('database.connections.draft_history_migration', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        DB::purge('draft_history_migration');
        DB::setDefaultConnection('draft_history_migration');
        Schema::create('gym_role_drafts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('version');
            $table->json('roles');
        });
        DB::table('gym_role_drafts')->insert(['version' => 7, 'roles' => '{"admin":{"permissions":[]}}']);
    }

    public function test_expansion_and_empty_history_rollback_preserve_existing_drafts(): void
    {
        $before = (array) DB::table('gym_role_drafts')->first();
        $this->migration()->up();
        $after = (array) DB::table('gym_role_drafts')->first();
        $this->assertNull($after['revision_history']);
        unset($after['revision_history']);
        $this->assertSame($before, $after);
        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('gym_role_drafts', 'revision_history'));
        $this->assertSame($before, (array) DB::table('gym_role_drafts')->first());
    }

    public function test_rollback_cannot_discard_recorded_ancestry(): void
    {
        $this->migration()->up();
        DB::table('gym_role_drafts')->update(['revision_history' => '{"7":"'.str_repeat('a', 64).'"}']);
        try {
            $this->migration()->down();
            $this->fail('Expected saved-history protection.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Cannot discard tracked', $error->getMessage());
            $this->assertTrue(Schema::hasColumn('gym_role_drafts', 'revision_history'));
            $this->assertDatabaseCount('gym_role_drafts', 1);
        }
    }

    public function test_missing_storage_is_not_silently_created(): void
    {
        Schema::drop('gym_role_drafts');
        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->migration()->up();
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_07_000001_add_revision_history_to_gym_role_drafts.php');
    }
}
