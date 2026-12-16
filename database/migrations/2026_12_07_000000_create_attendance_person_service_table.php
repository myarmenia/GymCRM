<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_person_service', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('attendance_sheet_id')->constrained('attendance_sheets')->cascadeOnDelete();
            $table->foreignId('visitor_service_sale_id')->constrained('visitor_service_sales')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['attendance_sheet_id', 'visitor_service_sale_id'], 'att_person_service_unique');
        });

        DB::table('visitor_service_uses')->select(['id', 'attendance_id', 'visitor_service_sale_id', 'created_at', 'updated_at'])
            ->orderBy('id')->chunkById(500, function ($uses): void {
                DB::table('attendance_person_service')->insertOrIgnore($uses->map(fn ($use) => [
                    'attendance_sheet_id' => $use->attendance_id,
                    'visitor_service_sale_id' => $use->visitor_service_sale_id,
                    'created_at' => $use->created_at,
                    'updated_at' => $use->updated_at,
                ])->all());
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_person_service');
    }
};
