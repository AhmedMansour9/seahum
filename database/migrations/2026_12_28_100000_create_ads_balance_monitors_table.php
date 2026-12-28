<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row: the last known state of the prepaid Meta ad account and the alert already sent for it.
     */
    public function up(): void
    {
        Schema::create('ads_balance_monitors', function (Blueprint $table) {
            $table->id();
            $table->decimal('recorded_balance', 14, 2)->nullable();
            $table->decimal('recorded_spent', 16, 2)->nullable();
            $table->timestamp('recorded_at')->nullable();
            $table->decimal('amount_spent', 16, 2)->nullable();
            $table->decimal('meta_balance', 14, 2)->nullable();
            $table->boolean('uses_meta_balance')->default(true);
            $table->string('currency', 10)->nullable();
            $table->json('spend_samples')->nullable();
            $table->decimal('warning_threshold', 14, 2)->default(500);
            $table->decimal('urgent_threshold', 14, 2)->default(200);
            $table->unsignedTinyInteger('alert_level')->default(0);
            $table->timestamp('checked_at')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('failure_notified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ads_balance_monitors');
    }
};
