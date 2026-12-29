<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Isolated configuration drafts; never seed Spatie roles or assignments.
        Schema::create('gym_role_drafts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('version')->default(1);
            $table->foreignId('gym_id')->unique()->constrained('gyms')->cascadeOnDelete();
            $table->string('template_key', 100);
            $table->unsignedInteger('template_version');
            $table->string('guard_name', 100);
            $table->json('modules');
            $table->json('permission_scope');
            $table->json('roles');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('gym_role_drafts') && DB::table('gym_role_drafts')->exists()) {
            throw new RuntimeException('Cannot drop saved gym-role drafts; export and explicitly resolve them first.');
        }
        Schema::dropIfExists('gym_role_drafts');
    }
};
