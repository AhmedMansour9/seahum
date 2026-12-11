<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every delivery app account works from one branch; existing in-house accounts start on the main warehouse.
     */
    public function up(): void
    {
        Schema::table('delivery_men', function (Blueprint $table) {
            $table->foreignId('warehouse_id')->nullable()->after('app_role')->constrained('warehouses')->nullOnDelete();
        });

        $mainWarehouseId = DB::table('warehouses')->where('is_main', true)->orderBy('id')->value('id');
        if ($mainWarehouseId) {
            DB::table('delivery_men')->where(fn ($query) => $query->whereNull('seller_id')->orWhere('seller_id', 0))->update(['warehouse_id' => $mainWarehouseId]);
        }
    }

    public function down(): void
    {
        Schema::table('delivery_men', function (Blueprint $table) {
            $table->dropConstrainedForeignId('warehouse_id');
        });
    }
};
