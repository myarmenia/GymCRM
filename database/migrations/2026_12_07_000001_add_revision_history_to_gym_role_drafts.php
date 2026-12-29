<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_role_drafts', function (Blueprint $table): void {
            $table->json('revision_history')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('gym_role_drafts')->whereNotNull('revision_history')->exists()) {
            throw new RuntimeException('Cannot discard tracked gym-role revision history.');
        }
        Schema::table('gym_role_drafts', fn (Blueprint $table) => $table->dropColumn('revision_history'));
    }
};
