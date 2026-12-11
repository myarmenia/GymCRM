<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_product_batches', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('version')->default(1);
            $table->foreignId('inventory_product_id')->constrained('inventory_products')->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            $table->json('qr_codes')->nullable();
            $table->uuid('received_by_uuid')->nullable();
            $table->timestamps();
            $table->index(['inventory_product_id', 'warehouse_id', 'created_at'], 'product_batches_history_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_product_batches');
    }
};
