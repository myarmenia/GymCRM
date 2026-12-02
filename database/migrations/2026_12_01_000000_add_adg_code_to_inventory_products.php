<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('inventory_products', function (Blueprint $table): void {
            $table->string('adg_code', 32)->nullable()->after('barcode');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_products', fn (Blueprint $table) => $table->dropColumn('adg_code'));
    }
};
