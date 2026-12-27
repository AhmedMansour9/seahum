<?php

return [
    // Orders placed before this day are not followed.
    'starts_on' => '2026-12-27',

    // Reminders wait for these hours of the Cairo day.
    'first_hour' => 11,
    'last_hour' => 21,

    // Hours after the order was placed, or after the last contact, until customer service is reminded.
    'hours_until' => [
        'first_contact' => 2,
        'second_call' => 4,
        'third_call' => 20,
        'last_message' => 1,
        'no_reply' => 24,
        'no_result' => 4,
        'wrong_number' => 0,
    ],

    // A reminder nobody acted on is repeated after these hours.
    'repeat_after_hours' => 24,

    // Unpaid orders fail this many days after the last message to a customer who never answered.
    'days_after_last_message' => 2,
];
