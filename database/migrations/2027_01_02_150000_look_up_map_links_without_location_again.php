<?php

use App\Enums\MapLinkStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Google's cookies page hid the place of some links, which were then taken for links without a location.
     */
    public function up(): void
    {
        DB::table('map_link_locations')
            ->where('status', MapLinkStatus::NoLocation->value)
            ->update(['status' => MapLinkStatus::Failed->value, 'attempts' => 0]);
    }

    public function down(): void
    {
    }
};
