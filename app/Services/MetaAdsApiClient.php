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
        if (!$isBalance || !preg_match('/\d[\d,]*(\.\d+)?/', $displayText, $matches)) {
            return null;
        }

        return (float)str_replace(',', '', $matches[0]);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws MetaAdsException
     */
    private function getAccountFields(string $fields): array
    {
        try {
            $response = Http::withToken(config('meta_ads.access_token'))
                ->acceptJson()
                ->timeout(self::TIMEOUT_IN_SECONDS)
                ->get(config('meta_ads.api_base_url') . '/act_' . $this->getAccountId(), ['fields' => $fields, 'locale' => 'en_US']);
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
