<?php

namespace App\Services;

use App\Exceptions\MetaAdsException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Read-only access to the Meta ad account.
 */
class MetaAdsApiClient
{
    private const TIMEOUT_IN_SECONDS = 10;
    private const ROWS_LIMIT = 500;

    public function isConfigured(): bool
    {
        return config('meta_ads.access_token') && $this->getAccountId() !== '';
    }

    /**
     * @return array{amount_spent: float, currency: string|null, balance: float|null}
     *
     * @throws MetaAdsException
     */
    public function getAccountFunds(): array
    {
        $account = $this->getAccountFields(fields: 'amount_spent,currency');
        if (!is_numeric($account['amount_spent'] ?? null)) {
            throw new MetaAdsException('Meta did not return the amount spent');
        }

        return [
            'amount_spent' => $account['amount_spent'] / 100,
            'currency' => $account['currency'] ?? null,
            'balance' => $this->getPrepaidBalance(),
        ];
    }

    /**
     * Meta shares the prepaid balance only with some tokens and accounts, so a refusal is not a failure.
     */
    private function getPrepaidBalance(): ?float
    {
        try {
            $account = $this->getAccountFields(fields: 'funding_source_details');
        } catch (MetaAdsException) {
            return null;
        }

        $displayText = $account['funding_source_details']['display_string'] ?? '';
        $isBalance = stripos($displayText, 'balance') !== false;
        if (!$isBalance || !preg_match('/(-?)[^\d-]*(\d[\d,]*(?:\.\d+)?)/', $displayText, $matches)) {
            return null;
        }

        return (float)($matches[1] . str_replace(',', '', $matches[2]));
    }

    /**
     * Results of the ads between two days, as Meta attributes them.
     *
     * @param array{level: string, time_increment?: int} $breakdown
     * @return array<int, array<string, mixed>>
     *
     * @throws MetaAdsException
     */
    public function getInsights(string $fields, string $dateFrom, string $dateTo, array $breakdown = ['level' => 'account']): array
    {
        return $this->getRows(edge: 'insights', query: [
            'fields' => $fields,
            'time_range' => json_encode(['since' => $dateFrom, 'until' => $dateTo]),
            ...$breakdown,
        ]);
    }

    /**
     * @return array<int, array{id: string, name: string}>
     *
     * @throws MetaAdsException
     */
    public function getActiveCampaigns(): array
    {
        return $this->getRows(edge: 'campaigns', query: ['fields' => 'id,name', 'effective_status' => json_encode(['ACTIVE'])]);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<int, array<string, mixed>>
     *
     * @throws MetaAdsException
     */
    private function getRows(string $edge, array $query): array
    {
        return $this->get(path: '/' . $edge, query: [...$query, 'limit' => self::ROWS_LIMIT])['data'] ?? [];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws MetaAdsException
     */
    private function getAccountFields(string $fields): array
    {
        return $this->get(path: '', query: ['fields' => $fields, 'locale' => 'en_US']);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     *
     * @throws MetaAdsException
     */
    private function get(string $path, array $query): array
    {
        try {
            $response = Http::withToken(config('meta_ads.access_token'))
                ->acceptJson()
                ->timeout(self::TIMEOUT_IN_SECONDS)
                ->get(config('meta_ads.api_base_url') . '/act_' . $this->getAccountId() . $path, $query);
        } catch (ConnectionException) {
            throw new MetaAdsException('Could not reach Meta');
        }

        if ($response->failed() || !is_array($response->json())) {
            throw new MetaAdsException($response->json('error.message') ?? 'Meta answered with HTTP ' . $response->status());
        }

        return $response->json();
    }

    private function getAccountId(): string
    {
        return preg_replace('/\D/', '', (string)config('meta_ads.account_id'));
    }
}
