<?php

/*
| Receipts printed from the delivery app on the computer the printer is plugged into.
| That computer watches a small static file, so waiting for a receipt costs the server no PHP request.
*/
return [
    'pairing_code_minutes' => 10,

    // The computer calls in every two minutes; missing two calls means it is off or asleep.
    'online_within_seconds' => 270,

    // A receipt that waited longer for the computer is dropped instead of printing late.
    'pending_hours' => 12,

    // A receipt taken by the computer with no answer after this is reported as not confirmed, never printed again on its own.
    'printing_minutes' => 5,

    'max_orders_per_request' => 50,

    'receipt_language' => 'eg',
];
