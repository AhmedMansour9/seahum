<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The store has one shop, so its shop page is not shown: every visit lands on the home page.
 */
class VendorShopRedirectTest extends TestCase
{
    public function test_shop_page_moves_permanently_to_the_home_page(): void
    {
        $response = $this->withoutMiddleware()->get('/vendor-shop/mahmoud-ahmed-9277?page=8');

        $response->assertStatus(301);
        $this->assertSame('/', $response->headers->get('Location'));
    }

    public function test_links_to_the_shop_page_still_build(): void
    {
        $this->assertStringEndsWith('/vendor-shop/sea-hum', route('vendor-shop', ['slug' => 'sea-hum']));
    }
}
