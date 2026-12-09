<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('visitor_services', function (Blueprint $table) {
            $table->uuid('uuid')->nullable()->unique();
            $table->unsignedInteger('version')->default(1);
            $table->string('adg_code')->nullable();
        });
        Schema::table('visitor_service_sales', function (Blueprint $table) {
            $table->uuid('uuid')->nullable()->unique();
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_hdm')->default(false);
            $table->foreignId('payment_method_id')->nullable()->constrained('payment_methods')->nullOnDelete();
            $table->string('adg_code')->nullable();
        });
        Schema::table('visitor_service_uses', function (Blueprint $table) {
            $table->uuid('uuid')->nullable()->unique();
            $table->unsignedInteger('version')->default(1);
        });

        foreach (['visitor_services', 'visitor_service_sales', 'visitor_service_uses'] as $name) {
            DB::table($name)->whereNull('uuid')->orderBy('id')->chunkById(200, function ($rows) use ($name) {
                foreach ($rows as $row) {
                    DB::table($name)->where('id', $row->id)->update(['uuid' => (string) Str::uuid()]);
                }
            });
        }
    }

    public function down(): void
    {
        Schema::table('visitor_service_uses', fn (Blueprint $table) => $table->dropColumn(['uuid', 'version']));
        Schema::table('visitor_service_sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_method_id');
            $table->dropColumn(['uuid', 'version', 'is_hdm', 'adg_code']);
        });
        Schema::table('visitor_services', fn (Blueprint $table) => $table->dropColumn(['uuid', 'version', 'adg_code']));
    }
};
