<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partners', function (Blueprint $table): void {
            $table->string('account_number')->nullable()->change();
            $table->string('contract_number')->nullable()->change();
            $table->string('email')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('partners', function (Blueprint $table): void {
            $table->string('account_number')->nullable(false)->change();
            $table->string('contract_number')->nullable(false)->change();
            $table->string('email')->nullable(false)->change();
        });
    }
};
