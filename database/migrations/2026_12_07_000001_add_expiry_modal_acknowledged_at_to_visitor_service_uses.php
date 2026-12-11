<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visitor_service_uses', function (Blueprint $table): void {
            $table->dateTime('expiry_modal_acknowledged_at')->nullable()->after('notification_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('visitor_service_uses', function (Blueprint $table): void {
            $table->dropColumn('expiry_modal_acknowledged_at');
        });
    }
};
