<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What one piece of an offer or box takes out of the warehouse, in kilograms per component product.
     */
    public function up(): void
    {
        Schema::create('warehouse_product_components', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id')->index();
            $table->unsignedBigInteger('component_product_id')->index();
            $table->decimal('quantity', 12, 3);
            $table->timestamps();

            $table->unique(['product_id', 'component_product_id'], 'warehouse_components_product_component_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_product_components');
    }
};
