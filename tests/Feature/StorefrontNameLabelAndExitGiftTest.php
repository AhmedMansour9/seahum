<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Website address forms say "Name" (الاسم), and the lucky wheel popup also opens when a customer
 * leaves a page, checkout included, where it opens only on leaving.
 */
class StorefrontNameLabelAndExitGiftTest extends TestCase
{
    public function test_website_address_forms_label_the_name_field_name(): void
    {
        foreach ([
            'seafood/partials/_checkout-address-fields.blade.php',
            'checkout/shipping.blade.php',
            'users-profile/account-address-edit.blade.php',
            'users-profile/account-address.blade.php',
        ] as $view) {
            $content = file_get_contents(resource_path("themes/default/web-views/{$view}"));
            $this->assertStringNotContainsString("translate('contact_person_name')", $content, $view);
            $this->assertStringContainsString("translate('Name')", $content, $view);
        }

        $this->assertSame('الاسم', (include base_path('resources/lang/eg/new-messages.php'))['Name']);
    }

    public function test_buy_now_uses_the_first_shipping_method_when_none_was_picked(): void
    {
        $cartManager = file_get_contents(app_path('Utils/CartManager.php'));

        $this->assertStringContainsString("\$buyNowShippingMethodId = \$request['shipping_method_id'] ?: \$sellerShippingList?->first()?->id;", $cartManager);
        $this->assertStringContainsString("\$shipping['shipping_method_id'] = \$buyNowShippingMethodId;", $cartManager);
    }

    public function test_lucky_wheel_popup_opens_on_leaving_including_checkout(): void
    {
        $popup = file_get_contents(resource_path('themes/default/web-views/seafood/partials/_lucky-wheel-popup.blade.php'));

        $this->assertStringContainsString("\$isLuckyWheelCheckoutPage = Request::routeIs('checkout-details', 'checkout-payment', 'checkout-review');", $popup);
        $this->assertStringNotContainsString("'checkout-details', 'checkout-payment', 'checkout-review', 'checkout-complete'", $popup, 'Checkout pages are no longer excluded.');
        $this->assertStringContainsString('data-auto-open="{{ $isLuckyWheelCheckoutPage ? 0 : 1 }}"', $popup, 'Checkout never opens it on arrival.');
        $this->assertStringContainsString("document.addEventListener('mouseout'", $popup);
        $this->assertStringContainsString("window.addEventListener('popstate'", $popup);
    }
}
