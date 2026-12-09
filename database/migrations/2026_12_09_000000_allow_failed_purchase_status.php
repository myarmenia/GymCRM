<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table): void {
            $table->string('status', 20)->default('pending')->change();
        });
    }

    public function down(): void
    {
        DB::table('purchases')->where('status', 'failed')->update(['status' => 'pending']);
        Schema::table('purchases', function (Blueprint $table): void {
            $table->enum('status', ['pending', 'completed', 'cancelled', 'refunded'])
                ->default('pending')->change();
        });
    }
};
