<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * EasyOrders order lines carry only a product name: a link tells the warehouse which product (or offer) such a line takes out.
     */
    public function up(): void
    {
        Schema::create('warehouse_easy_orders_links', function (Blueprint $table) {
            $table->id();
            $table->string('item_key', 40)->unique();
            $table->string('item_name');
            $table->string('item_variant')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->decimal('quantity', 10, 3)->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_easy_orders_links');
    }
};
