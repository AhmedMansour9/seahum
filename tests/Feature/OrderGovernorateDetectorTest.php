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
            'empty' => [null, null],
        ];
    }

    public function test_address_is_read_from_json_and_missing_address_gives_nothing(): void
    {
        $detector = app(OrderGovernorateDetector::class);

        $this->assertSame('أسوان', $detector->detect(shippingAddress: json_encode(['city' => 'أسوان'])));
        $this->assertNull($detector->detect(shippingAddress: null));
    }

    private function detect(?string $city, ?string $address): ?string
    {
        return app(OrderGovernorateDetector::class)->detect(shippingAddress: ['city' => $city, 'address' => $address]);
    }
}
