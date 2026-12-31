<?php

return [
    /*
     * What happened when staff reached out to the customer about an order. Sending WhatsApp and calling are
     * logged on their own; the others are picked by customer service when the customer answers or not.
     */
    'results' => ['whatsapp_sent', 'called', 'confirmed', 'no_answer', 'postponed', 'cancel_requested', 'wrong_number'],

    /*
     * Reasons staff pick when canceling an order. The label is what gets saved on the order, next to the
     * reasons delivery men already type, so the stats can count them together.
     */
    'cancel_reasons' => [
        'العميل غيّر رأيه',
        'السعر أو مصاريف الشحن غالية',
        'طلب بالغلط أو مكرر',
        'مردش خالص أو الرقم غلط',
        'التوصيل اتأخر عليه',
        'المنتج مش متوفر',
        'المنطقة خارج التوصيل',
        'اشترى من مكان تاني',
        'رفض الاستلام مع المندوب',
    ],

    /*
     * Times of day the customer can be promised when the order is confirmed. The label is what gets saved on
     * the order, and staff can pick a specific hour instead. The value is only the icon shown next to it.
     */
    'delivery_periods' => [
        'أي وقت' => '👌',
        'يتكلم قبلها' => '📞',
        'قبل 2' => '☀️',
        'من 1 لـ 2' => '☀️',
        'من 1 لـ 3' => '☀️',
        'من 1 لـ 4' => '☀️',
        'من 1 لـ 5' => '☀️',
        'من 1 لـ 6' => '☀️',
        'من 1 لـ 7' => '☀️',
        'من 1 لـ 8' => '☀️',
        'من 1 لـ 9' => '☀️',
        'من 1 لـ 10' => '☀️',
        'من 1 لـ 11' => '☀️',
        'من 2 لـ 6' => '🌤️',
        'من 3 لـ 4' => '🌤️',
        'من 3 لـ 5' => '🌤️',
        'من 3 لـ 6' => '🌤️',
        'من 3 لـ 7' => '🌤️',
        'من 3 لـ 8' => '🌤️',
        'من 3 لـ 9' => '🌤️',
        'من 3 لـ 10' => '🌤️',
        'من 3 لـ 11' => '🌤️',
        'من 4 لـ 5' => '🌇',
        'من 4 لـ 6' => '🌇',
        'من 4 لـ 7' => '🌇',
        'من 4 لـ 8' => '🌇',
        'من 4 لـ 9' => '🌇',
        'من 4 لـ 10' => '🌇',
        'من 4 لـ 11' => '🌇',
        'من 6 لـ 10' => '🌙',
        'بعد 8' => '🌙',
        'بعد 10 بالليل' => '🌃',
    ],

    /*
     * Ready answers of the delivery man on his own orders. The cancel reasons are the ones above that he can
     * meet at the door, so the stats count them together.
     */
    'delivery_man' => [
        // What he may do himself: add 'postpone' and 'cancel' to give them back, no app version needed.
        'actions' => ['note'],
        'postpone_reasons' => [
            'مش في البيت',
            'مردش عليا',
            'طلب ميعاد تاني',
            'الفلوس مش جاهزة',
        ],
        'cancel_reasons' => [
            'رفض الاستلام مع المندوب',
            'العميل غيّر رأيه',
            'التوصيل اتأخر عليه',
            'مردش خالص أو الرقم غلط',
        ],
        'note_phrases' => [
            'العنوان محتاج توضيح',
            'كلّمه قبل ما توصل',
            'سيبه مع البواب',
        ],
    ],
];
