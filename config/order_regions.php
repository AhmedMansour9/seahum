<?php

/*
| Regions an order can be assigned to by the admin or customer service.
| Greater Cairo (Cairo and Giza) is delivered directly, so its orders get an area;
| the other governorates are listed apart in the delivery app, under Governorates.
*/
return [
    // Day boundaries of postponed orders follow the business day, whatever app.timezone is.
    'timezone' => 'Africa/Cairo',

    'governorates' => [
        'الإسكندرية', 'القليوبية', 'الشرقية', 'الدقهلية', 'الغربية', 'المنوفية', 'البحيرة', 'كفر الشيخ',
        'دمياط', 'بورسعيد', 'الإسماعيلية', 'السويس', 'شمال سيناء', 'جنوب سيناء', 'الفيوم', 'بني سويف',
        'المنيا', 'أسيوط', 'سوهاج', 'قنا', 'الأقصر', 'أسوان', 'البحر الأحمر', 'الوادي الجديد', 'مطروح',
    ],

    // Areas of Greater Cairo, including the nearby cities delivered with it.
    'greater_cairo' => [
        'القاهرة' => [
            'مدينة نصر', 'مصر الجديدة', 'النزهة', 'شيراتون', 'التجمع الخامس', 'التجمع الأول', 'التجمع الثالث',
            'القاهرة الجديدة', 'الرحاب', 'مدينتي', 'الشروق', 'بدر', 'العبور', 'المستقبل', 'العاصمة الإدارية',
            'المعادي', 'زهراء المعادي', 'دجلة', 'المقطم', 'البساتين', 'دار السلام', 'طرة', 'حلوان', '15 مايو',
            'التبين', 'مصر القديمة', 'السيدة زينب', 'المنيل', 'جاردن سيتي', 'وسط البلد', 'عابدين', 'الزمالك',
            'بولاق أبو العلا', 'الأزبكية', 'الموسكي', 'الجمالية', 'الدرب الأحمر', 'الخليفة', 'منشية ناصر',
            'العباسية', 'الظاهر', 'باب الشعرية', 'الوايلي', 'حدائق القبة', 'الزيتون', 'الأميرية', 'عين شمس',
            'المطرية', 'المرج', 'السلام', 'شبرا', 'روض الفرج', 'الساحل', 'شبرا الخيمة',
        ],
        'الجيزة' => [
            'الدقي', 'المهندسين', 'العجوزة', 'الكيت كات', 'ميت عقبة', 'أرض اللواء', 'إمبابة', 'الوراق',
            'بولاق الدكرور', 'صفط اللبن', 'ساقية مكي', 'الجيزة', 'بين السرايات', 'المنيب', 'العمرانية',
            'الطالبية', 'الهرم', 'فيصل', 'المريوطية', 'نزلة السمان', 'حدائق الأهرام', 'الكونيسة', 'كرداسة',
            'أبو رواش', 'أوسيم', 'المنصورية', '6 أكتوبر', 'حدائق أكتوبر', 'الشيخ زايد', 'الحوامدية',
            'البدرشين', 'أبو النمرس', 'العياط',
        ],
    ],

    /*
    | Reading the governorate of a new order from its address (OrderGovernorateDetector).
    | Hamza, ة/ه and ى/ي differences are already ignored; only other spellings are listed.
    */
    'governorate_spellings' => [
        'الإسكندرية' => ['اسكندرية', 'اسكندريا', 'Alexandria', 'Al Iskandariyah'],
        'القليوبية' => ['قليوبية', 'Qalyubia', 'Al Qalyubia', 'Qalubia', 'Kalyoubia', 'Al Qalyubiyah'],
        'الشرقية' => ['Sharqia', 'Al Sharqia', 'Ash Sharqia', 'Sharkia', 'Ash Sharqiyah'],
        'الدقهلية' => ['دقهلية', 'Dakahlia', 'Al Dakahlia', 'Daqahlia', 'Ad Daqahliyah'],
        'الغربية' => ['Gharbia', 'Al Gharbia', 'Al Gharbiyah'],
        'المنوفية' => ['منوفية', 'Menofia', 'Monufia', 'Menoufia', 'Al Minufiyah'],
        'البحيرة' => ['Beheira', 'El Beheira', 'Al Beheira', 'Behera', 'Al Buhayrah'],
        'كفر الشيخ' => ['Kafr El Sheikh', 'Kafr El Shaikh', 'Kafr Al Sheikh', 'Kafr Ash Shaykh', 'Kafr El-Sheikh'],
        'دمياط' => ['Damietta', 'Dumyat'],
        'بورسعيد' => ['بور سعيد', 'Port Said'],
        'الإسماعيلية' => ['اسماعيلية', 'Ismailia', 'Al Ismailia', 'Ismailiyah'],
        'السويس' => ['Suez', 'As Suways'],
        'شمال سيناء' => ['شمال سينا', 'North Sinai'],
        'جنوب سيناء' => ['جنوب سينا', 'South Sinai'],
        'الفيوم' => ['فيوم', 'Faiyum', 'Fayoum', 'Al Fayoum', 'El Fayoum'],
        'بني سويف' => ['Beni Suef', 'Bani Sweif', 'Bani Suwayf'],
        'المنيا' => ['Minya', 'Al Minya', 'Menia', 'El Minya'],
        'أسيوط' => ['Asyut', 'Assiut', 'Asyout'],
        'سوهاج' => ['Sohag'],
        'قنا' => ['Qena'],
        'الأقصر' => ['Luxor'],
        'أسوان' => ['Aswan'],
        'البحر الأحمر' => ['Red Sea'],
        'الوادي الجديد' => ['New Valley', 'Al Wadi Al Gadid'],
        'مطروح' => ['Matrouh', 'Matruh', 'Marsa Matrouh', 'Marsa Matruh'],
    ],

    'greater_cairo_names' => ['القاهرة', 'الجيزة', 'Cairo', 'Al Qahirah', 'Giza', 'Al Jizah'],

    // Cities of other governorates listed above as areas of Greater Cairo.
    'cities_delivered_with_cairo' => [
        'القليوبية' => ['العبور', 'شبرا الخيمة', 'El Obour', 'Obour', 'Shubra El Kheima', 'Shubra Al Khaymah'],
    ],

    // Right before a governorate name they make it the name of a street or place: "شارع بورسعيد" is in Cairo.
    'place_words_before_governorate_names' => [
        'شارع', 'ش', 'طريق', 'محور', 'ميدان', 'كوبري', 'نفق', 'محطة', 'موقف', 'مساكن', 'عمارة', 'عمارات', 'برج',
        'أبراج', 'فيلا', 'مسجد', 'مدرسة', 'مستشفى', 'صيدلية', 'بنك', 'شركة', 'مطعم', 'كافيه', 'حارة', 'عطفة', 'قناة',
        'البوابة', 'بوابة', 'الناحية', 'ناحية', 'الجهة', 'المنطقة', 'الواجهة', 'street', 'st', 'road', 'rd',
    ],
];
