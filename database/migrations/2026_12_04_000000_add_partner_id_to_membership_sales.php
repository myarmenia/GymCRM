<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membership_sales', function (Blueprint $table): void {
            $table->foreignId('partner_id')->nullable()->constrained('partners')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('membership_sales', fn (Blueprint $table) => $table->dropConstrainedForeignId('partner_id'));
    }
};

