<?php

/*
 * WhatsApp messages the admins send from the delivery app to customers who never ordered from the customer app.
 */
return [
    // New customers messaged a day, by all the admins together. WhatsApp may block a number that messages many strangers.
    'daily_limit' => 15,

    // Placeholders: {greeting}, {saving}.
    'message' => <<<'MESSAGE'
{greeting} 🌊
يا رب يكون أوردرك من SEA HUM عجبك!

🎁 التوصيل دلوقتي مجاني للقاهرة والجيزة لما تطلب من تطبيق SEA HUM، يعني هتوفر {saving} جنيه في كل أوردر 🚚

نزّل التطبيق من هنا 👇
https://app.sea-hum.store
MESSAGE,
];
