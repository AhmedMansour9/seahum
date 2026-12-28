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

🎁 التوصيل دلوقتي مجاني للقاهرة والجيزة لما تطلب من تطبيق SEA HUM، يعني هتوفر {saving} جنيه في كل أوردر 🚚

وهتلاقي عندنا:
🐟 أسماك طازجة
🍣 سالمون
🦐 جمبري
🦑 مأكولات بحرية
⚫ كافيار
🥢 أدوات السوشي
📦 بوكسات وعروض

نزّل التطبيق من هنا 👇
https://app.sea-hum.store
MESSAGE,
];
