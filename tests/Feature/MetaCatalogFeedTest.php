<?php

namespace Tests\Feature;

use App\Services\MetaCatalogFeedService;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The CSV feed Meta Commerce Manager downloads to keep the ad catalog in sync with the store.
 * These checks run without the database the storefront needs.
 */
class MetaCatalogFeedTest extends TestCase
{
    public function test_feed_has_a_public_url_outside_the_storefront_middleware(): void
    {
        $route = Route::getRoutes()->getByName('meta-catalog-feed');

        $this->assertNotNull($route);
        $this->assertSame('meta-catalog-feed.csv', $route->uri());
        $this->assertNotContains('guestCheck', $route->gatherMiddleware());
    }

    public function test_csv_has_meta_columns_and_escapes_commas_quotes_and_arabic_text(): void
    {
        $service = app(MetaCatalogFeedService::class);

        $csv = $service->toCsv(rows: [[
            'id' => '12',
            'title' => 'سلمون نرويجي, شرائح "طازة"',
            'availability' => 'in stock',
            'price' => $service->formatPrice(amount: 1250.5, currencyCode: 'EGP'),
        ]]);
        $lines = array_values(array_filter(preg_split('/\r?\n/', $csv)));
        $row = array_combine(MetaCatalogFeedService::COLUMNS, str_getcsv($lines[1], escape: ''));

        $this->assertSame(implode(',', MetaCatalogFeedService::COLUMNS), $lines[0]);
        $this->assertSame('12', $row['id'], 'Item ids must equal the content_ids the pixel sends.');
        $this->assertSame('سلمون نرويجي, شرائح "طازة"', $row['title']);
        $this->assertSame('1250.50 EGP', $row['price']);
        $this->assertSame('', $row['sale_price']);
    }
}
