<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * An active flash deal shows on the home page as "Today's offers" in the best sellers spot, with all
 * its products and three-line titles; best sellers come back when no deal is running.
 */
class StorefrontFlashDealHomeTest extends TestCase
{
    public function test_home_shows_all_flash_deal_products_as_todays_offers(): void
    {
        $home = file_get_contents(resource_path('themes/default/web-views/seafood/home.blade.php'));

        $flashDealPosition = strpos($home, '@if($activeFlashDealProducts->count() > 0)');
        $bestSellersPosition = strpos($home, '@elseif($customersPicksProducts->count() > 0)');
        $this->assertNotFalse($flashDealPosition);
        $this->assertNotFalse($bestSellersPosition, 'Best sellers stay as the fallback.');
        $this->assertLessThan($bestSellersPosition, $flashDealPosition);

        $section = substr($home, $flashDealPosition, $bestSellersPosition - $flashDealPosition);
        $this->assertStringContainsString("translate('todays_offers')", $section);
        $this->assertStringContainsString('@foreach($activeFlashDealProducts as $product)', $section, 'Every deal product is shown.');
        $this->assertStringContainsString("'titleLines' => 3", $section);
        $this->assertStringNotContainsString("\$activeFlashDeal['title']", $section);
        $this->assertStringNotContainsString('countdown', $section);

        $this->assertStringContainsString(
            "getPriorityWiseFlashDealsProductsQuery(userId: \$userId, dataLimit: 'all')",
            file_get_contents(app_path('Http/Controllers/Web/HomeController.php')),
        );
        $this->assertStringContainsString('.sf-product-title-3 { min-height: 4.5em; -webkit-line-clamp: 3; }', file_get_contents(resource_path('themes/default/web-views/seafood/partials/_styles.blade.php')));

        foreach (['en', 'eg'] as $locale) {
            $this->assertArrayHasKey('todays_offers', include base_path("resources/lang/{$locale}/new-messages.php"));
        }
    }

    public function test_flash_deal_page_shows_three_line_titles_on_load_and_when_filtering(): void
    {
        $grid = file_get_contents(resource_path('themes/default/web-views/seafood/partials/_product-grid.blade.php'));

        $this->assertStringContainsString("@php(\$titleLines = \$titleLines ?? (Request::routeIs('flash-deals') ? 3 : 2))", $grid);
        $this->assertStringContainsString("'titleLines' => \$titleLines,", $grid);
    }
}