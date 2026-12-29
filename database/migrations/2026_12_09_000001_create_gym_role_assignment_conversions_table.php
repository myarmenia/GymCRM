<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_role_assignment_conversions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('gym_id')->unique()->constrained('gyms')->restrictOnDelete();
            $table->unsignedBigInteger('version');
            $table->string('state', 20);
            $table->char('fingerprint', 64);
            $table->json('payload');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('gym_role_assignment_conversions') && DB::table('gym_role_assignment_conversions')->exists()) {
            throw new RuntimeException('Cannot drop saved employee conversion receipts; explicitly resolve their history first.');
        }
        Schema::dropIfExists('gym_role_assignment_conversions');
    }
};
