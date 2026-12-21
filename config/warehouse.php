<?php

return [
    /*
     * Confirmed orders whose goods are all in their branch move to packaging (processing) by themselves,
     * every five minutes (warehouse:pack-orders-in-stock). Off until the store turns it on.
     */
    'auto_packing' => (bool)env('WAREHOUSE_AUTO_PACKING', false),
];
