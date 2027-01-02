<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Finds places in Egypt by name through Google, for staff who set where an order goes.
 */
class PlaceSearchService
{
    private const ADDRESS = 'https://places.googleapis.com/v1/';
    private const NEAR_METERS = 50000;

    /**
     * @return array<int, array{id: string, name: string, address: string|null}>|null null when Google did not answer
     */
    public function search(string $text): ?array
    {
        $start = config('order_regions.route_start');

        try {
            $response = $this->request(fields: 'suggestions.placePrediction.placeId,suggestions.placePrediction.structuredFormat')
                ->post(self::ADDRESS . 'places:autocomplete', [
                    'input' => $text,
                    'languageCode' => 'ar',
                    'includedRegionCodes' => ['eg'],
                    ...$start ? ['locationBias' => ['circle' => ['center' => ['latitude' => $start[0], 'longitude' => $start[1]], 'radius' => self::NEAR_METERS]]] : [],
                ]);
        } catch (ConnectionException) {
            return null;
        }

        return $response->successful()
            ? collect($response->json('suggestions'))->pluck('placePrediction')->filter()->map(fn (array $place): array => [
                'id' => $place['placeId'],
                'name' => $place['structuredFormat']['mainText']['text'],
                'address' => $place['structuredFormat']['secondaryText']['text'] ?? null,
            ])->values()->all()
            : null;
    }

    /**
     * @return array{latitude: float, longitude: float}|null null when Google did not answer
     */
    public function getPoint(string $placeId): ?array
    {
        try {
            $response = $this->request(fields: 'location')->get(self::ADDRESS . 'places/' . rawurlencode($placeId));
        } catch (ConnectionException) {
            return null;
        }

        return $response->successful() ? $response->json('location') : null;
    }

    private function request(string $fields): PendingRequest
    {
        return Http::connectTimeout(3)->timeout(6)->withHeaders([
            'X-Goog-Api-Key' => getWebConfig(name: 'map_api_key_server'),
            'X-Goog-FieldMask' => $fields,
        ]);
    }
}
