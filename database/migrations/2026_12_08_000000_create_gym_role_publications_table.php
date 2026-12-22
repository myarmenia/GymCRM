<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_role_publications', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('version');
            $table->foreignId('gym_id')->unique()->constrained('gyms')->restrictOnDelete();
            $table->char('fingerprint', 64);
            $table->json('payload');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('gym_role_publications') && DB::table('gym_role_publications')->exists()) {
            throw new RuntimeException('Cannot drop published gym-role history; explicitly resolve saved publications first.');
        }
        Schema::dropIfExists('gym_role_publications');
    }
};
