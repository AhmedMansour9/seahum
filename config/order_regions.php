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

    /*
    | Warehouses orders are packed in, each with the governorates it serves. The first one, with none listed,
    | packs every other order, those with no governorate yet included.
    */
    'packing_warehouses' => [
        'cairo' => [],
        'alexandria' => ['الإسكندرية'],
    ],

    // Latitude and longitude of the warehouse delivery men leave from: their route starts here until their place is known.
    'route_start' => [30.1333, 31.32253],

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

    /*
    | Cities that place an order in their governorate when only the city is written ("طنطا").
    | Left out on purpose: names shared with Greater Cairo (بدر، المطرية، الحسينية) and everyday
    | words or people's names (رشيد، القصير، الشهداء، الحمام), unless written with "مدينة".
    */
    'governorate_cities' => [
        'الإسكندرية' => ['برج العرب', 'Borg El Arab'],
        'القليوبية' => ['بنها', 'قليوب', 'طوخ', 'قها', 'الخانكة', 'القناطر الخيرية', 'شبين القناطر', 'كفر شكر', 'Banha', 'Benha', 'Qalyub'],
        'الشرقية' => [
            'الزقازيق', 'زقازيق', 'العاشر من رمضان', 'بلبيس', 'منيا القمح', 'فاقوس', 'أبو كبير', 'أبو حماد', 'ههيا', 'ديرب نجم',
            'كفر صقر', 'مشتول السوق', 'الصالحية الجديدة', 'Zagazig', '10th of Ramadan', 'Tenth of Ramadan', 'Belbeis', 'Bilbeis',
        ],
        'الدقهلية' => [
            'المنصورة', 'ميت غمر', 'طلخا', 'دكرنس', 'بلقاس', 'شربين', 'السنبلاوين', 'المنزلة', 'منية النصر', 'نبروه', 'جمصة', 'أجا',
            'Mansoura', 'El Mansoura', 'Al Mansurah', 'Mit Ghamr', 'Talkha',
        ],
        'الغربية' => [
            'طنطا', 'المحلة', 'المحلة الكبرى', 'كفر الزيات', 'زفتى', 'السنطة', 'بسيون', 'سمنود', 'قطور',
            'Tanta', 'El Mahalla El Kubra', 'Al Mahallah Al Kubra', 'Mahalla', 'Kafr El Zayat',
        ],
        'المنوفية' => [
            'شبين الكوم', 'منوف', 'أشمون', 'قويسنا', 'تلا', 'الباجور', 'بركة السبع', 'مدينة السادات', 'سرس الليان',
            'Shebin El Kom', 'Shibin El Kom', 'Shibin Al Kawm', 'Sadat City', 'Quesna',
        ],
        'البحيرة' => [
            'دمنهور', 'كفر الدوار', 'إدكو', 'إيتاي البارود', 'أبو حمص', 'حوش عيسى', 'كوم حمادة', 'وادي النطرون', 'الدلنجات',
            'شبراخيت', 'أبو المطامير', 'النوبارية', 'مدينة رشيد', 'Damanhur', 'Damanhour', 'Kafr El Dawwar',
        ],
        'كفر الشيخ' => ['دسوق', 'بلطيم', 'سيدي سالم', 'فوه', 'مطوبس', 'الحامول', 'قلين', 'مدينة بيلا', 'Desouk', 'Baltim'],
        'دمياط' => ['رأس البر', 'راس البر', 'فارسكور', 'Ras El Bar'],
        'بورسعيد' => ['بورفؤاد', 'بور فؤاد', 'Port Fouad'],
        'الإسماعيلية' => ['القنطرة شرق', 'القنطرة غرب', 'التل الكبير', 'أبو صوير', 'مدينة فايد'],
        'السويس' => ['العين السخنة', 'عين السخنة', 'Ain Sokhna', 'El Ain El Sokhna'],
        'شمال سيناء' => ['العريش', 'الشيخ زويد', 'بئر العبد', 'Arish', 'El Arish'],
        'جنوب سيناء' => ['شرم الشيخ', 'نويبع', 'سانت كاترين', 'مدينة دهب', 'مدينة الطور', 'Sharm El Sheikh', 'Sharm El-Sheikh', 'Dahab', 'Nuweiba'],
        'الفيوم' => ['سنورس', 'إطسا', 'إبشواي', 'طامية'],
        'بني سويف' => ['الواسطى', 'الفشن', 'إهناسيا', 'ببا'],
        'المنيا' => ['ملوي', 'مغاغة', 'سمالوط', 'بني مزار', 'أبو قرقاص', 'دير مواس', 'Mallawi'],
        'أسيوط' => ['ديروط', 'منفلوط', 'أبو تيج', 'أبنوب', 'القوصية'],
        'سوهاج' => ['أخميم', 'جرجا', 'طهطا', 'طما', 'البلينا', 'Girga', 'Tahta'],
        'قنا' => ['نجع حمادي', 'قوص', 'دشنا', 'أبو تشت', 'Nag Hammadi'],
        'الأقصر' => ['إسنا', 'أرمنت', 'Esna'],
        'أسوان' => ['إدفو', 'كوم أمبو', 'أبو سمبل', 'Edfu', 'Kom Ombo'],
        'البحر الأحمر' => ['الغردقة', 'سفاجا', 'مرسى علم', 'رأس غارب', 'راس غارب', 'الجونة', 'Hurghada', 'Safaga', 'Marsa Alam', 'El Gouna'],
        'الوادي الجديد' => ['الواحات الداخلة', 'الواحات الخارجة', 'الفرافرة', 'Kharga'],
        'مطروح' => ['العلمين', 'العلمين الجديدة', 'الضبعة', 'سيوة', 'El Alamein', 'New Alamein', 'Siwa'],
    ],

    'greater_cairo_names' => ['القاهرة', 'الجيزة', 'Cairo', 'Al Qahirah', 'Giza', 'Al Jizah'],

    // Cities of other governorates listed above as areas of Greater Cairo.
    'cities_delivered_with_cairo' => [
        'القليوبية' => ['العبور', 'شبرا الخيمة', 'El Obour', 'Obour', 'Shubra El Kheima', 'Shubra Al Khaymah'],
    ],

    /*
    | Delivery price zones (DeliveryZoneService): whatever is next to Cairo and Giza pays their price.
    | These towns belong to another governorate, and their orders stay listed under it.
    */
    'towns_with_cairo_delivery_price' => ['الخصوص', 'El Khosous', 'Al Khusus', 'El Khusus', 'باسوس', 'بهتيم', 'مسطرد', 'Mostorod', 'Musturad'],

    // An address in these governorates still pays the Cairo price when its map location is inside the outline below.
    'governorates_reaching_greater_cairo' => ['القليوبية'],

    /*
    | Outline of Cairo, Giza and the towns next to them, as [latitude, longitude] points. It leaves out
    | Qalyub, El Qanater, El Khanka, 10th of Ramadan, Sadat City, Fayoum and El Wasta.
    */
    'greater_cairo_outline' => [
        [30.200, 30.980], [30.145, 31.140], [30.150, 31.230], [30.190, 31.300], [30.195, 31.390], [30.280, 31.440],
        [30.280, 31.530], [30.200, 31.700], [30.190, 31.820], [29.900, 31.950], [29.750, 31.600], [29.390, 31.350],
        [29.390, 31.220], [29.470, 31.160], [29.600, 31.050], [29.650, 30.900], [29.800, 30.700], [30.100, 30.700],
        [30.200, 30.850],
    ],

    // Right before a governorate name they make it the name of a street or place: "شارع بورسعيد" is in Cairo.
    'place_words_before_governorate_names' => [
        'شارع', 'ش', 'طريق', 'محور', 'ميدان', 'كوبري', 'نفق', 'محطة', 'موقف', 'مساكن', 'عمارة', 'عمارات', 'برج',
        'أبراج', 'فيلا', 'مسجد', 'مدرسة', 'مستشفى', 'صيدلية', 'بنك', 'شركة', 'مطعم', 'كافيه', 'حارة', 'عطفة', 'قناة',
        'البوابة', 'بوابة', 'الناحية', 'ناحية', 'الجهة', 'المنطقة', 'الواجهة', 'street', 'st', 'road', 'rd',
    ],
];
