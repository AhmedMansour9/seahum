<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A delivered order's items the customer gives back for other products, which go out in a new order.
     */
    public function up(): void
    {
        Schema::create('order_exchanges', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedBigInteger('exchange_order_id')->unique();
            $table->decimal('credit_amount', 24, 2)->default(0);
            $table->decimal('refund_amount', 24, 2)->default(0);
            $table->string('return_status', 20)->index();
            $table->json('warehouse_quantities');
            $table->json('returned_quantities')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
        Schema::create('order_exchange_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_exchange_id')->constrained('order_exchanges')->cascadeOnDelete();
            $table->unsignedBigInteger('order_detail_id')->index();
            $table->string('name');
            $table->string('variant')->nullable();
            $table->unsignedInteger('quantity');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_exchange_items');
        Schema::dropIfExists('order_exchanges');
    }
};
