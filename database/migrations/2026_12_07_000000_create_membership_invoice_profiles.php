<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_invoice_profiles', function (Blueprint $table): void {
            $table->foreignId('gym_id')->primary()->constrained()->cascadeOnDelete();
            $table->json('details');
            $table->timestamps();
        });

        Schema::create('partner_invoice_profiles', function (Blueprint $table): void {
            $table->foreignId('partner_id')->primary()->constrained()->cascadeOnDelete();
            $table->json('details');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_invoice_profiles');
        Schema::dropIfExists('gym_invoice_profiles');
    }
};
