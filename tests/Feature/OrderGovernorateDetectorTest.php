<?php

namespace Tests\Feature;

use App\Services\OrderGovernorateDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderGovernorateDetectorTest extends TestCase
{
    #[DataProvider('addressesOutsideGreaterCairo')]
    public function test_governorate_written_in_the_address_is_found(?string $city, ?string $address, string $governorate): void
    {
        $this->assertSame($governorate, $this->detect(city: $city, address: $address));
    }

    public static function addressesOutsideGreaterCairo(): array
    {
        return [
            'city field' => ['الدقهلية', 'المنصورة شارع الجيش', 'الدقهلية'],
            'city field without hamza' => ['الاسكندريه', null, 'الإسكندرية'],
            'english map name' => ['Al Sharqia Governorate', 'Zagazig', 'الشرقية'],
            'address only' => [null, 'سموحة، شارع فوزي معاذ، الإسكندرية', 'الإسكندرية'],
            'address only without commas' => ['', 'طنطا شارع البحر الغربية', 'الغربية'],
            'attached preposition' => [null, 'سيدي بشر باسكندرية', 'الإسكندرية'],
            'city is a town, governorate in address' => ['المنصورة', 'حي الجامعة - الدقهلية', 'الدقهلية'],
            'governorate word beats a map pin left on Cairo' => ['القاهرة', 'محافظة المنوفية، شبين الكوم', 'المنوفية'],
            'two word name' => [null, 'دسوق، كفر الشيخ', 'كفر الشيخ'],
            'road of another governorate' => ['بني سويف', 'طريق الفيوم', 'بني سويف'],
            'other city of Qalyubia' => ['القليوبية', 'بنها، شارع فريد ندا', 'القليوبية'],
            'city only' => [null, 'طنطا، شارع البحر', 'الغربية'],
            'city from the map' => ['El Mansoura', 'شارع الجمهورية', 'الدقهلية'],
            'arabic city field' => ['الزقازيق', null, 'الشرقية'],
            'city and governorate together' => [null, 'المحلة الكبرى الغربية', 'الغربية'],
            'Minya El Qamh is not Minya' => [null, 'منيا القمح', 'الشرقية'],
            'sea side city' => ['الغردقة', 'الممشى السياحي', 'البحر الأحمر'],
            'city next to the station of another one' => [null, 'طنطا بجوار موقف المنصورة', 'الغربية'],
        ];
    }

    #[DataProvider('addressesLeftToStaff')]
    public function test_greater_cairo_and_doubtful_addresses_are_left_without_a_governorate(?string $city, ?string $address): void
    {
        $this->assertNull($this->detect(city: $city, address: $address));
    }

    public static function addressesLeftToStaff(): array
    {
        return [
            'Cairo' => ['القاهرة', 'المعادي شارع 9'],
            'Giza' => ['محافظة الجيزة', 'الهرم'],
            'Port Said street in Cairo' => [null, 'السيدة زينب، شارع بورسعيد'],
            'abbreviated street' => [null, 'باب الشعرية ش. بورسعيد'],
            'Suez road' => [null, 'التجمع الأول، طريق السويس'],
            'Cairo Suez road' => [null, 'مدينتي، طريق مصر السويس'],
            'desert road' => [null, 'الكيلو 28 مصر اسكندرية الصحراوي'],
            'english desert road' => [null, 'Km 28 Alexandria Desert Road'],
            'Cairo area with a governorate name in the address' => ['مدينة نصر', 'برج دمياط بجوار السويس'],
            'Cairo named in the address' => [null, 'القاهرة، مدينة نصر، مساكن أول السويس'],
            'Obour belongs to Qalyubia but is delivered with Cairo' => ['القليوبية', 'مدينة العبور الحي الخامس'],
            'Shubra El Kheima' => [null, 'شبرا الخيمة، القليوبية'],
            'two governorates' => [null, 'الشرقية او الدقهلية'],
            'name inside another word' => [null, 'عمارة القنال شارع مكرم'],
            'street named after a city' => [null, 'المهندسين، شارع المنصورة'],
            'Ain Sokhna road' => [null, 'التجمع، طريق القطامية العين السخنة'],
            'cities of two governorates' => [null, 'طنطا المنصورة'],
            'city shared with Cairo' => [null, 'المطرية، شارع التروللي'],
            'Mansouriya in Giza' => ['المنصورية', 'شارع المدارس'],
            'map pin on Cairo with only a city typed' => ['القاهرة', 'طنطا'],
            'empty' => [null, null],
        ];
    }

    public function test_address_is_read_from_json_and_missing_address_gives_nothing(): void
    {
        $detector = app(OrderGovernorateDetector::class);

        $this->assertSame('أسوان', $detector->detect(shippingAddress: json_encode(['city' => 'أسوان'])));
        $this->assertNull($detector->detect(shippingAddress: null));
    }

    public function test_every_city_belongs_to_one_known_governorate_and_is_not_an_area_of_greater_cairo(): void
    {
        $cities = config('order_regions.governorate_cities');
        $allCities = array_merge(...array_values($cities));

        $this->assertSame([], array_diff(array_keys($cities), config('order_regions.governorates')));
        $this->assertSame([], array_diff_assoc($allCities, array_unique($allCities)));
        $this->assertSame([], array_intersect($allCities, array_merge(...array_values(config('order_regions.greater_cairo')))));
        foreach ($cities as $governorate => $names) {
            foreach ($names as $name) {
                $this->assertSame($governorate, $this->detect(city: $name, address: null), $name);
            }
        }
    }

    #[DataProvider('addressEdits')]
    public function test_edited_address_changes_the_governorate_only_when_it_should(array $old, array $new, ?string $current, array $expected): void
    {
        $toAddress = fn (array $parts) => ['city' => $parts[0], 'address' => $parts[1]];

        $this->assertSame($expected, app(OrderGovernorateDetector::class)->getChangesForEditedAddress(
            oldAddress: (object)$toAddress($old),
            newAddress: $toAddress($new),
            currentGovernorate: $current,
        ));
    }

    public static function addressEdits(): array
    {
        $to = fn (?string $governorate) => ['governorate' => $governorate, 'area' => null];

        return [
            'address not touched' => [['طنطا', 'شارع البحر'], ['طنطا', 'شارع البحر'], null, []],
            'governorate added' => [[null, 'سموحة'], [null, 'سموحة، الإسكندرية'], null, $to('الإسكندرية')],
            'moved to another one while the old city stayed' => [['طنطا', 'شارع البحر'], ['طنطا', 'المنصورة شارع الجيش'], 'الغربية', $to('الدقهلية')],
            'moved to Cairo' => [['طنطا', 'شارع البحر'], ['القاهرة', 'المعادي'], 'الغربية', $to(null)],
            'more details, same governorate' => [['طنطا', 'شارع البحر'], ['طنطا', 'شارع البحر عمارة 5'], 'الغربية', []],
            'details added to an old order without a governorate' => [['طنطا', 'شارع البحر'], ['طنطا', 'شارع البحر عمارة 5'], null, $to('الغربية')],
            'hand picked one kept on details' => [['طنطا', 'شارع البحر'], ['طنطا', 'شارع البحر عمارة 5'], 'المنوفية', []],
            'hand picked one kept when the address names none' => [[null, 'شارع 5'], [null, 'شارع 6'], 'أسوان', []],
            'hand picked one replaced by a named one' => [[null, 'شارع 5'], [null, 'شارع 5، دمياط'], 'أسوان', $to('دمياط')],
            'street name in Cairo' => [['القاهرة', 'السيدة زينب'], ['القاهرة', 'السيدة زينب، شارع بورسعيد'], 'القاهرة', []],
        ];
    }

    private function detect(?string $city, ?string $address): ?string
    {
        return app(OrderGovernorateDetector::class)->detect(shippingAddress: ['city' => $city, 'address' => $address]);
    }
}
