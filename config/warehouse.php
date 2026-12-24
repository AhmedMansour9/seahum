<?php

return [
    /*
     * Confirmed Cairo and Giza orders whose goods are all in their branch move to packaging (processing) by themselves,
     * every five minutes (warehouse:pack-orders-in-stock). WAREHOUSE_AUTO_PACKING=false turns it off.
     */
    'auto_packing' => (bool)env('WAREHOUSE_AUTO_PACKING', true),
];
