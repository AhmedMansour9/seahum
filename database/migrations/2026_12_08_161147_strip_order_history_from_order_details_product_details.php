<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Order edits used to copy the product's whole order history into each order line (product_details),
 * growing with every edit until a line reached 64 MB and MySQL refused it. The snapshot only needs the
 * product itself, so the history keys are dropped from the stored lines.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::statement(<<<'SQL'
            UPDATE order_details
            SET product_details = JSON_REMOVE(product_details, '$.order_details', '$.order_delivered', '$.seo_info', '$.reviews')
            WHERE JSON_VALID(product_details)
              AND JSON_TYPE(product_details) = 'OBJECT'
              AND JSON_CONTAINS_PATH(product_details, 'one', '$.order_details', '$.order_delivered', '$.seo_info', '$.reviews')
            SQL);
    }

    public function down(): void
    {
    }
};
