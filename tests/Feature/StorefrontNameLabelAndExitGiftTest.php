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

    public function test_lucky_wheel_popup_opens_on_leaving_but_never_on_cart_or_checkout(): void
    {
        $popup = file_get_contents(resource_path('themes/default/web-views/seafood/partials/_lucky-wheel-popup.blade.php'));

        $this->assertStringContainsString("!Request::routeIs('lucky-wheel', 'shop-cart', 'checkout-details', 'checkout-payment', 'checkout-review',", $popup, 'Spinning would take the customer away from finishing the order.');
        $this->assertStringContainsString('window.seafoodOnExitIntent(openPopup', $popup);
        $this->assertStringNotContainsString(':exit', $popup, 'Leaving is not limited to once a day any more.');
    }

    public function test_both_popups_open_every_time_the_customer_leaves_the_site_or_checkout(): void
    {
        $exitIntent = file_get_contents(resource_path('themes/default/web-views/seafood/partials/_exit-intent-script.blade.php'));
        $giftPopup = file_get_contents(resource_path('themes/default/web-views/seafood/partials/_mobile-first-order-gift-popup.blade.php'));
        $layout = file_get_contents(resource_path('themes/default/layouts/front-end/seafood.blade.php'));

        $this->assertStringContainsString("document.addEventListener('mouseout'", $exitIntent);
        $this->assertStringContainsString("window.addEventListener('popstate'", $exitIntent);
        $this->assertStringContainsString('const backLeavesThePage = isCheckoutPage || !cameFromThisSite;', $exitIntent, 'Back between site pages does not open it.');
        $this->assertStringNotContainsString('localStorage', $exitIntent, 'No daily limit when leaving.');

        $this->assertStringContainsString('window.seafoodOnExitIntent(openPopup, { isCheckoutPage: isOrderPage })', $giftPopup);
        $this->assertStringContainsString("\$isOrderPage = Request::routeIs('shop-cart', 'checkout-details', 'checkout-payment', 'checkout-review');", $giftPopup);
        $this->assertStringContainsString("translate('wait_your_order_is_not_complete_yet')", $giftPopup, 'Cart and checkout ask the customer to finish the order.');
        $this->assertStringContainsString("translate('complete_the_order')", $giftPopup);
        $this->assertStringContainsString("popup.querySelector('[data-gift-popup-stay]').addEventListener('click', () => closePopup(true));", $giftPopup, 'Shop now keeps the customer on the page.');

        $this->assertLessThan(
            strpos($layout, "@include('web-views.seafood.partials._lucky-wheel-popup')"),
            strpos($layout, "@include('web-views.seafood.partials._exit-intent-script')"),
            'The helper is defined before the popups use it.',
        );
    }
}
