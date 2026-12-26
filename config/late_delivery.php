<?php

return [
    // An order without an agreed hour should be delivered within these hours of the first order
    // its delivery man delivers after taking it.
    'hours_after_first_delivery' => 6,

    // While he has not delivered anything yet: within these hours of the order going out with him.
    'hours_without_any_delivery' => 8,

    // The admins hear about an order this many minutes after it should have been delivered.
    'alert_after_minutes' => 60,
];
