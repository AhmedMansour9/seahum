<?php

use App\Enums\DeliveryZone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const GOVERNORATES_COST = 120;

    /**
     * The shipping method in use becomes the Cairo and Giza one, and a method for the other governorates is
     * added switched off: nothing changes for customers until it is switched on.
     */
    public function up(): void
    {
        Schema::table('shipping_methods', function (Blueprint $table) {
            $table->string('delivery_zone', 30)->nullable()->after('duration')->comment('greater_cairo or governorates; null = delivers everywhere');
        });

        $currentMethod = DB::table('shipping_methods')->where(['creator_type' => 'admin', 'status' => 1])->orderBy('id')->first();
        if (!$currentMethod) {
            return;
        }

        DB::table('shipping_methods')->where('id', $currentMethod->id)->update(['delivery_zone' => DeliveryZone::GreaterCairo->value]);
        DB::table('shipping_methods')->insert([
            'creator_id' => $currentMethod->creator_id,
            'creator_type' => 'admin',
            'title' => 'توصيل باقي المحافظات',
            'cost' => self::GOVERNORATES_COST,
            'duration' => $currentMethod->duration,
            'delivery_zone' => DeliveryZone::Governorates->value,
            'status' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('shipping_methods')->where('delivery_zone', DeliveryZone::Governorates->value)->delete();
        Schema::table('shipping_methods', function (Blueprint $table) {
            $table->dropColumn('delivery_zone');
        });
    }
};
