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
];
