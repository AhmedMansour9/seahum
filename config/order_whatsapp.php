<?php

/*
 * Message pre-filled when an admin or the delivery app opens WhatsApp from an order.
 * Placeholders: {customer_name}, {items}, {total}, {delivery_to}, {app_offer}.
 * WhatsApp bold text uses single asterisks: *text*.
 */
return [
    'confirmation_message' => <<<'MESSAGE'
مرحبًا {customer_name} ✨
طلبك من SEA HUM جاهز للتأكيد 🤍

🧾 *تفاصيل الطلب:*
{items}

💰 *الإجمالي:* {total}
📍 *التوصيل إلى:* {delivery_to}

📦 *تابع طلبك بسهولة!*
تقدر تتابع حالة الأوردر وتعرف آخر تحديثاته من خلال تطبيق SEA HUM، باستخدام نفس رقم الموبايل المسجل بيه طلبك 📲
https://app.sea-hum.store{app_offer}

✅ لو المنتج ما وصلش بالحالة اللي ترضيك، حقك الاستبدال أو الاسترجاع.

🚚 بنوصّلك لحد عندك.. وبالهنا مقدماً ❤️
SEA HUM 🌊
MESSAGE,

    // Takes the place of {app_offer} for customers who can get free delivery on their next order by using the app.
    'app_offer' => <<<'MESSAGE'


🎁 *المرة الجاية وفّر {saving} جنيه!*
بعد الأوردر ده، أي أوردر جديد تطلبه من تطبيق SEA HUM توصيله مجاني لحد باب البيت 🚚
(للقاهرة والجيزة)
MESSAGE,

    'item_line' => '• {name} × {qty}',

    'currency_label' => 'ج.م',
];
