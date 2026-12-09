<?php

/*
 * Message pre-filled when an admin or the delivery app opens WhatsApp from an order.
 * Placeholders: {customer_name}, {items}, {total}, {delivery_to}.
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
https://app.sea-hum.store

🎁 هدية ليك لما تطلب من التطبيق: *خصم 100 ج* على الطلبات من 1000 ج بكود *WELCOME100*

✅ لو المنتج ما وصلش بالحالة اللي ترضيك، حقك الاستبدال أو الاسترجاع.

🚚 بنوصّلك لحد عندك.. وبالهنا مقدماً ❤️
SEA HUM 🌊
MESSAGE,

    'item_line' => '• {name} × {qty}',

    'currency_label' => 'ج.م',
];
