<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_promotion_customers', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 10)->unique();
            $table->string('name')->nullable();
            $table->timestamp('last_delivered_at')->nullable();
            $table->unsignedInteger('delivered_orders_count')->default(0);
            $table->string('status', 20)->nullable()->index();
            $table->timestamp('messaged_at')->nullable()->index();
            $table->unsignedBigInteger('handled_by')->nullable();
            $table->unsignedBigInteger('app_order_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_promotion_customers');
    }
};
