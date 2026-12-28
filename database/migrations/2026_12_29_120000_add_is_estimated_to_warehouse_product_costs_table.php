<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Costs worked out from the selling price, until staff type the real one.
     */
    public function up(): void
    {
        Schema::table('warehouse_product_costs', function (Blueprint $table) {
            $table->boolean('is_estimated')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_product_costs', function (Blueprint $table) {
            $table->dropColumn('is_estimated');
        });
    }
};
