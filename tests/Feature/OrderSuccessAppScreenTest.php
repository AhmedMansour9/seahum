<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * After an order the customer gets one screen that invites them to follow the order in the app.
 * These checks run without the database the storefront needs.
 */
class OrderSuccessAppScreenTest extends TestCase
{
    private const THEME_PATH = 'resources/themes/default/web-views/';

    public function test_every_page_that_confirms_an_order_shows_the_screen(): void
    {
        $pages = [
            'seafood/home' => "['orderSuccessIds' => \$orderSuccessIds]",
            'seafood/checkout-complete' => "['orderSuccessIds' => \$order_ids ?? []]",
            'users-profile/account-orders' => "['orderSuccessIds' => \$orderSuccessIds]",
        ];

        foreach ($pages as $page => $orderIdsArgument) {
            $this->assertStringContainsString(
                "@include('web-views.seafood.partials._order-success-app-screen', {$orderIdsArgument})",
                $this->template($page),
                "{$page} does not show the order screen."
            );
        }
        $this->assertStringNotContainsString('id="order_successfully"', $this->template('users-profile/account-orders'), 'The old popup would open on top of the new screen.');
    }

    public function test_phone_is_only_shown_to_the_visitor_who_placed_the_order(): void
    {
        $screen = $this->template('seafood/partials/_order-success-app-screen');

        $this->assertStringContainsString("->where(['is_guest' => 1, 'customer_id' => session('guest_id')])", $screen);
        $this->assertStringContainsString("auth('customer')->user()->phone", $screen);
    }

    public function test_gift_and_lucky_wheel_popups_stay_closed_on_top_of_the_screen(): void
    {
        foreach (['_mobile-first-order-gift-popup', '_lucky-wheel-popup'] as $popup) {
            $this->assertStringContainsString(
                "if (!popup.hidden || document.getElementById('sf-order-app-screen')) {",
                $this->template("seafood/partials/{$popup}")
            );
        }
    }

    public function test_screen_copy_is_translated(): void
    {
        $keys = [
            'follow_your_order_step_by_step_from_the_app', 'download_the_sea_hum_app', 'sign_up_with_the_same_phone_number_you_ordered_with',
            'log_in_with_the_same_phone_number', 'you_will_find_your_order_waiting_in_my_orders', 'or_track_it_from_the_website',
        ];
        foreach (['en', 'eg'] as $locale) {
            $messages = include base_path("resources/lang/{$locale}/new-messages.php");
            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $messages, "{$key} is missing in {$locale}.");
            }
        }
    }

    private function template(string $view): string
    {
        return file_get_contents(base_path(self::THEME_PATH.$view.'.blade.php'));
    }
}
