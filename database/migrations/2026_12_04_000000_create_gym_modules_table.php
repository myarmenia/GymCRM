<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Storage only: no backfill, default grants, or runtime enforcement.
        Schema::create('gym_modules', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('version')->default(1);
            $table->foreignId('gym_id')->constrained('gyms')->cascadeOnDelete();
            $table->string('module_key', 100);
            $table->boolean('enabled')->default(false);
            $table->timestamps();

            $table->unique(['gym_id', 'module_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_modules');
    }
};
