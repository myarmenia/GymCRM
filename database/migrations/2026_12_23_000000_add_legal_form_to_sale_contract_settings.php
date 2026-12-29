<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_contract_settings', function (Blueprint $table): void {
            $table->string('legal_form', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sale_contract_settings', function (Blueprint $table): void {
            $table->dropColumn('legal_form');
        });
    }
};
