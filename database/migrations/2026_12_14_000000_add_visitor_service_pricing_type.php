<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('visitor_services', function (Blueprint $table) {
            $table->string('pricing_type', 16)->nullable();
        });
        Schema::table('visitor_service_sales', function (Blueprint $table) {
            $table->string('pricing_type', 16)->nullable();
            $table->decimal('unit_price', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('visitor_service_sales', fn (Blueprint $table) => $table->dropColumn(['pricing_type', 'unit_price']));
        Schema::table('visitor_services', fn (Blueprint $table) => $table->dropColumn('pricing_type'));
    }
};
