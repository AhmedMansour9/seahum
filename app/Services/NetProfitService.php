<?php

namespace App\Services;

use App\Exceptions\MetaAdsException;
use Illuminate\Support\Carbon;

/**
 * What is left of the orders delivered in a period after the goods, the losses, the ads and the expenses.
 */
class NetProfitService
{
    public function __construct(
        private readonly WarehouseProfitReportService $warehouseProfitReportService,
        private readonly AdsStatisticsService         $adsStatisticsService,
        private readonly MetaAdsApiClient             $metaAdsApiClient,
        private readonly ExpenseService               $expenseService,
    )
    {
    }

    /**
     * The profit counts no ads when their spending is unknown; `ads_error` then says why.
     *
     * @return array<string, mixed>
     */
    public function getNetProfit(Carbon $dateFrom, Carbon $dateTo): array
    {
        $delivered = $this->warehouseProfitReportService->getDeliveredTotals(fromDate: $dateFrom, toDate: $dateTo);
        $expenses = $this->expenseService->getTotals(dateFrom: $dateFrom, dateTo: $dateTo);
        [$adsSpend, $adsError] = $this->getAdsSpend(dateFrom: $dateFrom, dateTo: $dateTo);

        $income = round($delivered['sales'] + $delivered['shipping'], 2);
        $losses = round($delivered['waste'] + $delivered['lost_returns'] + $delivered['count_shortage'], 2);
        $netProfit = round($income - $delivered['cost'] - $losses - ($adsSpend ?? 0) - $expenses['total'], 2);

        return [
            ...$delivered,
            'income' => $income,
            'losses' => $losses,
            'ads_spend' => $adsSpend,
            'ads_error' => $adsError,
            'expenses' => $expenses['total'],
            'expense_categories' => $expenses['categories'],
            'net_profit' => $netProfit,
            'margin' => $income > 0 ? round($netProfit / $income * 100, 1) : null,
            'currency' => config('order_whatsapp.currency_label'),
        ];
    }

    /**
     * @return array{0: float|null, 1: string|null}
     */
    private function getAdsSpend(Carbon $dateFrom, Carbon $dateTo): array
    {
        if (!$this->metaAdsApiClient->isConfigured()) {
            return [null, translate('meta_ads_is_not_connected')];
        }

        try {
            return [$this->adsStatisticsService->getSpend(dateFrom: $dateFrom, dateTo: $dateTo), null];
        } catch (MetaAdsException $exception) {
            return [null, $exception->getMessage()];
        }
    }
}
