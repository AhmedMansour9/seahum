<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * An active flash deal shows on the home page in the best sellers spot; best sellers come back when it ends.
 */
class StorefrontFlashDealHomeTest extends TestCase
{
    public function test_home_shows_the_active_flash_deal_instead_of_best_sellers(): void
    {
        $home = file_get_contents(resource_path('themes/default/web-views/seafood/home.blade.php'));

        $flashDealPosition = strpos($home, '@if($activeFlashDealProducts->count() > 0)');
        $bestSellersPosition = strpos($home, '@elseif($customersPicksProducts->count() > 0)');
        $this->assertNotFalse($flashDealPosition);
        $this->assertNotFalse($bestSellersPosition, 'Best sellers stay as the fallback.');
        $this->assertLessThan($bestSellersPosition, $flashDealPosition);

        $this->assertStringContainsString("route('flash-deals', ['id' => \$activeFlashDeal['id']])", $home);
        $this->assertStringContainsString("\\Carbon\\Carbon::parse(\$activeFlashDeal['end_date'])->endOfDay()", $home, 'The countdown runs to the end of the last deal day.');

        foreach (['en', 'eg'] as $locale) {
            $this->assertArrayHasKey('flash_offers', include base_path("resources/lang/{$locale}/new-messages.php"));
        }
    }
}
