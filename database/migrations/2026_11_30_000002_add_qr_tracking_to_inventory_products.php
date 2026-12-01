<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('inventory_products', function (Blueprint $table): void {
            $table->boolean('is_qr_type')->default(false)->after('status');
        });

        Schema::create('inventory_product_qr_codes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('version')->default(1);
            $table->foreignId('inventory_product_id')->constrained('inventory_products')->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->text('code');
            $table->char('code_hash', 64)->unique();
            $table->string('status')->default('available');
            $table->uuid('sold_purchase_item_uuid')->nullable();
            $table->uuid('consumed_product_consumption_uuid')->nullable();
            $table->timestamps();
            $table->index(['inventory_product_id', 'warehouse_id', 'status'], 'product_qr_stock_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_product_qr_codes');
        Schema::table('inventory_products', fn (Blueprint $table) => $table->dropColumn('is_qr_type'));
    }
};
