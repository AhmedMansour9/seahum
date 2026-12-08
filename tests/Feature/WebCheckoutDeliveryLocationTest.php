<?php

namespace Tests\Feature;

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
}
