<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Exceptions\MetaAdsException;
use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * What the Meta ads cost and brought in a period, beside the orders the shop received in it.
 */
class AdsStatisticsService
{
    private const CACHE_SECONDS = 120;
    private const SHORTEST_CHART_IN_DAYS = 7;
    private const LONGEST_CHART_IN_DAYS = 31;
    private const TOTALS_FIELDS = 'spend,impressions,reach,frequency,cpm,inline_link_clicks,inline_link_click_ctr,cost_per_inline_link_click,actions,action_values';
    private const LOST_ORDER_STATUSES = ['canceled', 'returned', 'failed'];

    /**
     * Meta repeats one result under several names, so only the first name it reports is counted.
     */
    private const ACTION_TYPES = [
        'purchases' => ['omni_purchase', 'purchase', 'offsite_conversion.fb_pixel_purchase'],
        'conversations' => ['onsite_conversion.messaging_conversation_started_7d'],
        'landing_page_views' => ['omni_landing_page_view', 'landing_page_view'],
        'add_to_cart' => ['omni_add_to_cart', 'add_to_cart', 'offsite_conversion.fb_pixel_add_to_cart'],
        'checkouts' => ['omni_initiated_checkout', 'initiate_checkout', 'offsite_conversion.fb_pixel_initiate_checkout'],
    ];

    public function __construct(
        private readonly MetaAdsApiClient $metaAdsApiClient,
    )
    {
    }

    /**
     * @return array{ads: array<string, int|float|null>, daily: array<int, array<string, mixed>>, campaigns: array<int, array<string, mixed>>, orders: array<string, mixed>}
     *
     * @throws MetaAdsException
     */
    public function getStatistics(Carbon $dateFrom, Carbon $dateTo): array
    {
        $adsResults = Cache::remember(
            'ads_statistics_' . $dateFrom->toDateString() . '_' . $dateTo->toDateString(),
            self::CACHE_SECONDS,
            fn (): array => $this->getAdsResults(dateFrom: $dateFrom, dateTo: $dateTo),
        );

        return [...$adsResults, 'orders' => $this->getOrders(dateFrom: $dateFrom, dateTo: $dateTo, spend: $adsResults['ads']['spend'])];
    }

    /**
     * @throws MetaAdsException
     */
    public function getSpend(Carbon $dateFrom, Carbon $dateTo): float
    {
        return Cache::remember(
            'ads_spend_' . $dateFrom->toDateString() . '_' . $dateTo->toDateString(),
            self::CACHE_SECONDS,
            function () use ($dateFrom, $dateTo): float {
                $totals = $this->metaAdsApiClient->getInsights(fields: 'spend', dateFrom: $dateFrom->toDateString(), dateTo: $dateTo->toDateString());

                return (float)($totals[0]['spend'] ?? 0);
            },
        );
    }

    /**
     * @return array{ads: array<string, int|float|null>, daily: array<int, array<string, mixed>>, campaigns: array<int, array<string, mixed>>}
     *
     * @throws MetaAdsException
     */
    private function getAdsResults(Carbon $dateFrom, Carbon $dateTo): array
    {
        $totals = $this->metaAdsApiClient->getInsights(
            fields: self::TOTALS_FIELDS,
            dateFrom: $dateFrom->toDateString(),
            dateTo: $dateTo->toDateString(),
        );

        return [
            'ads' => $this->formatTotals(row: $totals[0] ?? []),
            'daily' => $this->getDailyResults(dateFrom: $dateFrom, dateTo: $dateTo),
            'campaigns' => $this->getCampaigns(dateFrom: $dateFrom, dateTo: $dateTo),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, int|float|null>
     */
    private function formatTotals(array $row): array
    {
        $results = $this->formatResults(row: $row);
        $purchaseValue = $this->getActionTotal(actions: $row['action_values'] ?? [], types: self::ACTION_TYPES['purchases']);

        return [
            ...$results,
            'purchase_value' => $purchaseValue,
            'return_on_spend' => $results['spend'] > 0 ? round($purchaseValue / $results['spend'], 2) : null,
            'impressions' => (int)($row['impressions'] ?? 0),
            'reach' => (int)($row['reach'] ?? 0),
            'frequency' => round((float)($row['frequency'] ?? 0), 2),
            'link_clicks' => (int)($row['inline_link_clicks'] ?? 0),
            'click_rate' => round((float)($row['inline_link_click_ctr'] ?? 0), 2),
            'cost_per_click' => isset($row['cost_per_inline_link_click']) ? round((float)$row['cost_per_inline_link_click'], 2) : null,
            'cost_per_thousand_impressions' => isset($row['cpm']) ? round((float)$row['cpm'], 2) : null,
            'landing_page_views' => $this->getActionCount(row: $row, action: 'landing_page_views'),
            'add_to_cart' => $this->getActionCount(row: $row, action: 'add_to_cart'),
            'checkouts' => $this->getActionCount(row: $row, action: 'checkouts'),
        ];
    }

    /**
     * Every day of the chart, also the ones with no spending, which Meta leaves out.
     *
     * @return array<int, array{date: string, spend: float, purchases: int}>
     *
     * @throws MetaAdsException
     */
    private function getDailyResults(Carbon $dateFrom, Carbon $dateTo): array
    {
        $daysCount = min(self::LONGEST_CHART_IN_DAYS, max(self::SHORTEST_CHART_IN_DAYS, (int)$dateFrom->diffInDays($dateTo) + 1));
        $firstDay = $dateTo->copy()->subDays($daysCount - 1);
        $rows = collect($this->metaAdsApiClient->getInsights(
            fields: 'spend,actions',
            dateFrom: $firstDay->toDateString(),
            dateTo: $dateTo->toDateString(),
            breakdown: ['level' => 'account', 'time_increment' => 1],
        ))->keyBy('date_start');

        return collect(range(0, $daysCount - 1))->map(function (int $dayIndex) use ($firstDay, $rows): array {
            $date = $firstDay->copy()->addDays($dayIndex)->toDateString();
            $row = $rows->get($date, []);

            return [
                'date' => $date,
                'spend' => (float)($row['spend'] ?? 0),
                'purchases' => $this->getActionCount(row: $row, action: 'purchases'),
            ];
        })->all();
    }

    /**
     * Campaigns that spent in the period and the ones running now, highest spending first.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws MetaAdsException
     */
    private function getCampaigns(Carbon $dateFrom, Carbon $dateTo): array
    {
        $activeCampaigns = collect($this->metaAdsApiClient->getActiveCampaigns())->keyBy('id');
        $spendingCampaigns = collect($this->metaAdsApiClient->getInsights(
            fields: 'campaign_id,campaign_name,spend,actions',
            dateFrom: $dateFrom->toDateString(),
            dateTo: $dateTo->toDateString(),
            breakdown: ['level' => 'campaign'],
        ))->keyBy('campaign_id');

        return $activeCampaigns->keys()->merge($spendingCampaigns->keys())->unique()
            ->map(fn (int|string $campaignId): array => [
                'id' => (string)$campaignId,
                'name' => $spendingCampaigns->get($campaignId)['campaign_name'] ?? $activeCampaigns->get($campaignId)['name'] ?? '',
                'is_active' => $activeCampaigns->has($campaignId),
                ...$this->formatResults(row: $spendingCampaigns->get($campaignId, [])),
            ])
            ->sortByDesc('spend')
            ->values()
            ->all();
    }

    /**
     * @param array<string, mixed> $row
     * @return array{spend: float, purchases: int, cost_per_purchase: float|null, conversations: int, cost_per_conversation: float|null}
     */
    private function formatResults(array $row): array
    {
        $spend = (float)($row['spend'] ?? 0);
        $purchases = $this->getActionCount(row: $row, action: 'purchases');
        $conversations = $this->getActionCount(row: $row, action: 'conversations');

        return [
            'spend' => $spend,
            'purchases' => $purchases,
            'cost_per_purchase' => $this->getCostPer(spend: $spend, count: $purchases),
            'conversations' => $conversations,
            'cost_per_conversation' => $this->getCostPer(spend: $spend, count: $conversations),
        ];
    }

    /**
     * Orders placed in the period from every source: which of them an ad brought is not recorded.
     *
     * @return array<string, mixed>
     */
    private function getOrders(Carbon $dateFrom, Carbon $dateTo, float $spend): array
    {
        $placedOrders = Order::where('order_type', 'default_type')
            ->where('created_at', '>=', $dateFrom->copy()->startOfDay())
            ->where('created_at', '<=', $dateTo->copy()->endOfDay());
        $keptOrders = (clone $placedOrders)->whereNotIn('order_status', self::LOST_ORDER_STATUSES);
        $placedCount = (clone $placedOrders)->count();
        $keptCount = (clone $keptOrders)->count();
        $sourceCounts = (clone $placedOrders)->toBase()
            ->selectRaw('order_source, count(*) as total')
            ->groupBy('order_source')
            ->pluck('total', 'order_source');

        return [
            'placed' => $placedCount,
            'lost' => $placedCount - $keptCount,
            'delivered' => (clone $placedOrders)->where('order_status', 'delivered')->count(),
            'amount' => (float)(clone $keptOrders)->toBase()
                ->selectRaw('sum(' . DeliveryAppStaffService::ORDER_TOTAL_EXPRESSION . ') as amount', [OrderSource::EasyOrders->value])
                ->value('amount'),
            'cost_per_order' => $this->getCostPer(spend: $spend, count: $keptCount),
            'sources' => collect(OrderSource::cases())
                ->map(fn (OrderSource $source): array => ['source' => $source->value, 'count' => (int)($sourceCounts[$source->value] ?? 0)])
                ->sortByDesc('count')
                ->values()
                ->all(),
        ];
    }

    private function getCostPer(float $spend, int $count): ?float
    {
        return $count > 0 ? round($spend / $count, 2) : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function getActionCount(array $row, string $action): int
    {
        return (int)$this->getActionTotal(actions: $row['actions'] ?? [], types: self::ACTION_TYPES[$action]);
    }

    /**
     * @param array<int, array{action_type: string, value: string}> $actions
     * @param array<int, string> $types
     */
    private function getActionTotal(array $actions, array $types): float
    {
        $totals = array_column($actions, 'value', 'action_type');
        foreach ($types as $type) {
            if (isset($totals[$type])) {
                return (float)$totals[$type];
            }
        }

        return 0;
    }
}
