<?php

use App\Enums\Warehouse\WarehouseDispatchStatus;
use App\Services\WarehouseOrderService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Orders that left the warehouse and went back to waiting before this was followed: staff confirm their goods came back,
 * so they are on the packing list again and taken out when they leave.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('warehouse_order_dispatches')
            ->where('status', WarehouseDispatchStatus::Dispatched->value)
            ->whereIn('order_id', DB::table('orders')->whereIn('order_status', ['pending', ...WarehouseOrderService::AWAITING_DISPATCH_STATUSES])->select('id'))
            ->update(['status' => WarehouseDispatchStatus::ReturnPending->value, 'updated_at' => now()]);
    }

    public function down(): void
    {
    }
};
