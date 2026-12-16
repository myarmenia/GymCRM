<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('visitor_service_categories', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['gym_id', 'name']);
        });
        Schema::table('visitor_services', function (Blueprint $table) {
            $table->foreignId('visitor_service_category_id')->nullable()
                ->after('gym_id')->constrained('visitor_service_categories')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('visitor_services', function (Blueprint $table) {
            $table->dropConstrainedForeignId('visitor_service_category_id');
        });
        Schema::dropIfExists('visitor_service_categories');
    }
};
