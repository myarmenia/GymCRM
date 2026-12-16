<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_products', function (Blueprint $table): void {
            $table->string('sku')->nullable()->change();
        });

        DB::table('inventory_products')->where('sku', '')->update(['sku' => null]);
    }

    public function down(): void
    {
        DB::table('inventory_products')->whereNull('sku')->orderBy('id')->chunkById(100, function ($products): void {
            foreach ($products as $product) {
                DB::table('inventory_products')->where('id', $product->id)
                    ->update(['sku' => 'restored-'.Str::uuid()]);
            }
        });

        Schema::table('inventory_products', function (Blueprint $table): void {
            $table->string('sku')->nullable(false)->change();
        });
    }
};
