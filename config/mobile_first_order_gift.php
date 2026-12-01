<?php

return [
    /*
     * A free gift packed with a customer's first order when it is placed on the website from a phone,
     * guests included. "First" means no earlier order with the same account or phone number.
     */
    'enabled' => env('MOBILE_FIRST_ORDER_GIFT_ENABLED', true),

    /* Saved on the order and shown to admin for packing. */
    'gift_name' => env('MOBILE_FIRST_ORDER_GIFT_NAME', 'باكت سلمون 50 جم'),
];
