<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Any number of alerts instead of two; the counting restarts, so a balance already under one of them alerts again.
     */
    public function up(): void
    {
        Schema::table('ads_balance_monitors', function (Blueprint $table) {
            $table->json('alert_thresholds')->nullable();
        });
        DB::table('ads_balance_monitors')->update(['alert_thresholds' => json_encode([300, 200, 100, 0]), 'alert_level' => 0]);
        Schema::table('ads_balance_monitors', function (Blueprint $table) {
            $table->dropColumn(['warning_threshold', 'urgent_threshold']);
        });
    }

    public function down(): void
    {
        Schema::table('ads_balance_monitors', function (Blueprint $table) {
            $table->decimal('warning_threshold', 14, 2)->default(500);
            $table->decimal('urgent_threshold', 14, 2)->default(200);
            $table->dropColumn('alert_thresholds');
        });
        DB::table('ads_balance_monitors')->update(['alert_level' => 0]);
    }
};
