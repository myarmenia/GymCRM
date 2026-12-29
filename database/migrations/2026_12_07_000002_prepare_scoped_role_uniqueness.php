<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const UNIQUE = 'roles_scope_name_guard_unique';

    public function up(): void
    {
        $this->assertLegacyState();
        if (Schema::hasColumn('roles', 'scope_key')) {
            throw new RuntimeException('Unexpected existing role scope key; review partial schema changes.');
        }
        $legacy = collect(Schema::getIndexes('roles'))->filter(fn ($index) => $index['unique']
            && $index['columns'] === ['name', 'guard_name']);
        if ($legacy->count() !== 1 || $legacy->first()['name'] !== 'roles_name_guard_name_unique') {
            throw new RuntimeException('Expected the original role name/guard unique index.');
        }

        // NULL cannot enforce global uniqueness in a normal composite index.
        // Reserve zero for global roles; gym IDs are strictly positive.
        Schema::table('roles', fn (Blueprint $table) => $table->unsignedBigInteger('scope_key')->virtualAs('coalesce(team_id, 0)'));
        // Install the replacement BEFORE removing the original constraint.
        Schema::table('roles', fn (Blueprint $table) => $table->unique(['scope_key', 'name', 'guard_name'], self::UNIQUE));
        Schema::table('roles', fn (Blueprint $table) => $table->dropUnique('roles_name_guard_name_unique'));
    }

    public function down(): void
    {
        $this->assertLegacyState();
        // Restore the original constraint before dropping its replacement.
        Schema::table('roles', fn (Blueprint $table) => $table->unique(['name', 'guard_name'], 'roles_name_guard_name_unique'));
        Schema::table('roles', fn (Blueprint $table) => $table->dropUnique(self::UNIQUE));
        Schema::table('roles', fn (Blueprint $table) => $table->dropColumn('scope_key'));
    }

    private function assertLegacyState(): void
    {
        if (config('permission.teams') || config('permission.column_names.team_foreign_key') !== 'team_id'
            || config('permission.table_names.roles') !== 'roles') {
            throw new RuntimeException('Role uniqueness preparation expects the current legacy permission configuration.');
        }
        foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $table) {
            if (! Schema::hasColumn($table, 'team_id') || DB::table($table)->whereNotNull('team_id')->exists()) {
                throw new RuntimeException('Role uniqueness preparation/rollback requires empty prepared permission scopes.');
            }
        }
    }
};
