<?php

namespace Tests\Feature;

use App\Models\BusinessSetting;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Website orders must carry the customer's own location: empty, 0,0 and foreign points (the old
 * default location, or a desktop browser guessing from the internet connection) are refused.
 */
class WebCheckoutDeliveryLocationTest extends TestCase
{
    public function test_only_points_inside_egypt_count_as_a_delivery_location(): void
    {
        $this->assertTrue(isDeliveryLocationInEgypt(latitude: '30.0444', longitude: '31.2357'), 'Cairo');
        $this->assertTrue(isDeliveryLocationInEgypt(latitude: 31.2001, longitude: 29.9187), 'Alexandria');
        $this->assertTrue(isDeliveryLocationInEgypt(latitude: 24.0889, longitude: 32.8998), 'Aswan');

        $this->assertFalse(isDeliveryLocationInEgypt(latitude: 0, longitude: 0));
        $this->assertFalse(isDeliveryLocationInEgypt(latitude: '', longitude: ''));
        $this->assertFalse(isDeliveryLocationInEgypt(latitude: null, longitude: null));
        $this->assertFalse(isDeliveryLocationInEgypt(latitude: 23.8103, longitude: 90.4125), 'Dhaka');
        $this->assertFalse(isDeliveryLocationInEgypt(latitude: 24.7136, longitude: 46.6753), 'Riyadh');
    }

    public function test_the_checkout_no_longer_prefills_a_default_location(): void
    {
        $checkoutFields = file_get_contents(resource_path('themes/default/web-views/seafood/partials/_checkout-address-fields.blade.php'));

        $this->assertStringNotContainsString('default_location', $checkoutFields);
        $this->assertStringContainsString('id="{{ $fieldIds[\'latitude\'] }}" value=""', $checkoutFields);
    }

    public function test_the_website_refuses_an_order_without_a_real_location(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/Customer/SystemController.php'));

        $this->assertStringContainsString("!isDeliveryLocationInEgypt(latitude: \$shipping['latitude'] ?? null, longitude: \$shipping['longitude'] ?? null)", $controller);
    }

    public function test_delivery_maps_start_in_cairo_while_the_default_location_is_outside_egypt(): void
    {
        $this->useDefaultLocation(latitude: '-33.8688', longitude: '151.2195');

        $this->assertSame(['lat' => '30.0444', 'lng' => '31.2357'], getDeliveryMapDefaultLocation());
    }

    public function test_delivery_maps_start_at_the_default_location_when_it_is_in_egypt(): void
    {
        $this->useDefaultLocation(latitude: '31.2001', longitude: '29.9187');

        $this->assertSame(['lat' => '31.2001', 'lng' => '29.9187'], getDeliveryMapDefaultLocation());
    }

    public function test_the_app_and_website_maps_use_the_egypt_safe_default_location(): void
    {
        $this->assertStringContainsString("'default_location' => getDeliveryMapDefaultLocation()", file_get_contents(app_path('Http/Controllers/RestAPI/v1/ConfigController.php')));
        $this->assertStringContainsString('$defaultLocation = getDeliveryMapDefaultLocation();', file_get_contents(app_path('Http/Controllers/Web/WebController.php')));
        $this->assertStringNotContainsString('151.2195', file_get_contents(resource_path('themes/default/web-views/seafood/partials/_address-map-scripts.blade.php')));
    }

    public function test_the_customer_app_needs_an_account_to_buy_while_the_website_keeps_its_guest_setting(): void
    {
        $this->assertStringContainsString("'guest_checkout' => 0,", file_get_contents(app_path('Http/Controllers/RestAPI/v1/ConfigController.php')));
        $this->assertStringContainsString("'guest_checkout_status' => getWebConfig(name: 'guest_checkout')", file_get_contents(app_path('Providers/AppServiceProvider.php')));
    }

    private function useDefaultLocation(string $latitude, string $longitude): void
    {
        $setting = new BusinessSetting();
        $setting->type = 'default_location';
        $setting->value = json_encode(['lat' => $latitude, 'lng' => $longitude]);
        Cache::forget('default_location');
        Cache::put(CACHE_BUSINESS_SETTINGS_TABLE, collect([$setting]));
    }
}
