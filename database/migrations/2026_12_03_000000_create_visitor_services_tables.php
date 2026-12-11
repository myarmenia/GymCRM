<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('visitor_services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->decimal('price', 12, 2)->default(0);
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->unsignedInteger('visits_limit')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['gym_id', 'active']);
        });

        Schema::create('visitor_service_sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visitor_service_id')->constrained()->restrictOnDelete();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $table->foreignId('sold_by')->constrained('users')->restrictOnDelete();
            $table->string('name');
            $table->decimal('price', 12, 2);
            $table->string('payment_method');
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->unsignedInteger('visits_limit')->nullable();
            $table->unsignedInteger('visits_used')->default(0);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('status')->default('active');
            $table->timestamps();
            $table->index(['gym_id', 'person_id', 'status', 'starts_on', 'ends_on'], 'visitor_sale_access_idx');
        });

        Schema::create('visitor_service_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visitor_service_sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('attendance_id')->constrained('attendance_sheets')->cascadeOnDelete();
            $table->dateTime('started_at');
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('notification_sent_at')->nullable();
            $table->timestamps();
            $table->index(['expires_at', 'notification_sent_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_service_uses');
        Schema::dropIfExists('visitor_service_sales');
        Schema::dropIfExists('visitor_services');
    }
};
