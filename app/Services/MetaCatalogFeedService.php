<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The product feed Meta Commerce Manager downloads on a schedule, so the ad catalog follows the
 * store's prices and stock by itself. Item ids are the product ids the pixel sends as content_ids,
 * which is what lets Meta match ViewContent / AddToCart / Purchase events to catalog items.
 */
class MetaCatalogFeedService
{
    private const CACHE_KEY = 'meta_catalog_feed_csv';

    private const CACHE_SECONDS = 10 * 60;

    public const COLUMNS = ['id', 'title', 'description', 'availability', 'condition', 'price', 'sale_price', 'link', 'image_link', 'brand'];

    public function __construct(private readonly MetaPixelService $metaPixelService) {}

    public function getFeedCsv(): string
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): string => $this->toCsv(rows: $this->buildRows()));
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function buildRows(): array
    {
        $brand = getWebConfig(name: 'company_name') ?: config('app.name');
        $currencyCode = $this->metaPixelService->getCurrencyCode();

        return Product::active()
            ->with(['clearanceSale' => fn ($query) => $query->active()])
            ->whereNotNull('slug')
            ->get()
            ->map(fn (Product $product): array => $this->buildRow(product: $product, brand: $brand, currencyCode: $currencyCode))
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function buildRow(Product $product, string $brand, string $currencyCode): array
    {
        $price = (float) webCurrencyConverterOnlyDigit(amount: $product['unit_price']);
        $salePrice = (float) webCurrencyConverterOnlyDigit(amount: getProductPriceByType(product: $product, type: 'discounted_unit_price', result: 'value'));
        $isInStock = $product['product_type'] === 'digital' || $product['current_stock'] > 0;

        return [
            'id' => (string) $product['id'],
            'title' => Str::limit($this->toPlainText(text: $product['name']), 150, ''),
            'description' => Str::limit($this->toPlainText(text: $product['details']) ?: $this->toPlainText(text: $product['name']), 5000, ''),
            'availability' => $isInStock ? 'in stock' : 'out of stock',
            'condition' => 'new',
            'price' => $this->formatPrice(amount: $price, currencyCode: $currencyCode),
            'sale_price' => $salePrice > 0 && $salePrice < $price ? $this->formatPrice(amount: $salePrice, currencyCode: $currencyCode) : '',
            'link' => rtrim(config('app.url'), '/').route('product', ['slug' => $product['slug']], false),
            'image_link' => getStorageImages(path: $product->thumbnail_full_url, type: 'product'),
            'brand' => $brand,
        ];
    }

    public function formatPrice(float $amount, string $currencyCode): string
    {
        return number_format($amount, 2, '.', '').' '.$currencyCode;
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     */
    public function toCsv(array $rows): string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, self::COLUMNS, escape: '');
        foreach ($rows as $row) {
            fputcsv($stream, array_map(fn (string $column): string => $row[$column] ?? '', self::COLUMNS), escape: '');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    private function toPlainText(?string $text): string
    {
        $textWithoutTags = preg_replace('/<[^>]*>/', ' ', (string) $text);

        return trim(preg_replace('/\s+/u', ' ', html_entity_decode($textWithoutTags, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
}
