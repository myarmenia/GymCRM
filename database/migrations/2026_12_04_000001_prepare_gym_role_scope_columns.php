<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'roles' => 'roles_team_foreign_key_index',
        'model_has_roles' => 'model_has_roles_team_foreign_key_index',
        'model_has_permissions' => 'model_has_permissions_team_foreign_key_index',
    ];

    public function up(): void
    {
        // Expand only: legacy code continues creating global/null assignments.
        // Keep existing unique/primary keys until a separate, coordinated cutover.
        foreach (self::INDEXES as $table => $index) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'team_id')) {
                throw new RuntimeException("Expected legacy permission table [{$table}] without team_id.");
            }
        }
        foreach (self::INDEXES as $table => $index) {
            Schema::table($table, function (Blueprint $table) use ($index): void {
                $table->unsignedBigInteger('team_id')->nullable();
                $table->index('team_id', $index);
            });
        }
    }

    public function down(): void
    {
        // Once scoped data exists, dropping its context would change access.
        foreach (self::INDEXES as $table => $index) {
            if (DB::table($table)->whereNotNull('team_id')->exists()) {
                throw new RuntimeException('Cannot remove gym scope columns after scoped data has been written.');
            }
        }
        foreach (array_reverse(self::INDEXES, true) as $table => $index) {
            Schema::table($table, function (Blueprint $table) use ($index): void {
                $table->dropIndex($index);
                $table->dropColumn('team_id');
            });
        }
    }
};
