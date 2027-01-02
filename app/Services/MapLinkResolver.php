<?php

namespace App\Services;

use App\Enums\MapLinkStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Finds the map point of a Google Maps link by following it one step at a time, on Google Maps hosts only.
 * The map centre in a link ("@30.1,31.2") or in Google's page is never used: it is where the viewer was looking, or
 * the location of this server, not the place that was shared.
 */
class MapLinkResolver
{
    private const HOSTS = [
        'maps.app.goo.gl',
        'goo.gl',
        'google.com',
        'www.google.com',
        'maps.google.com',
        'google.com.eg',
        'www.google.com.eg',
        'maps.google.com.eg',
    ];
    private const CONSENT_HOST = 'consent.google.com';
    private const MAX_STEPS = 7;
    private const MAX_PAGE_READS = 3;
    private const TIMEOUT_SECONDS = 6;
    private const CONNECT_TIMEOUT_SECONDS = 3;
    private const DEGREES_MINUTES_SECONDS = '~/maps/(?:search|place)/(\d{1,2})°(\d{1,2})\'([\d.]+)"N[\s,]+(\d{1,3})°(\d{1,2})\'([\d.]+)"E~u';
    private const COORDINATES = '(-?\d{1,2}\.\d+)[,\s]+(-?\d{1,3}\.\d+)';

    /**
     * @return array{status: MapLinkStatus, latitude: float|null, longitude: float|null}
     */
    public function resolve(string $link): array
    {
        $url = preg_replace('~^http://~i', 'https://', trim($link));

        $pageReads = 0;

        try {
            for ($step = 0; $step < self::MAX_STEPS; $step++) {
                $address = $this->getAddressBehindConsentPage(url: $url);
                if (!$this->isGoogleAddress(url: $address, hosts: self::HOSTS) || !$this->isGoogleAddress(url: $url, hosts: [...self::HOSTS, self::CONSENT_HOST])) {
                    return $this->getResult(status: MapLinkStatus::NoLocation);
                }

                $point = $this->getPointFromUrl(url: $address);
                if ($point) {
                    return $this->getResultForPoint(point: $point);
                }

                $response = $this->request(url: $url);
                if ($response->redirect() && $response->header('Location') !== '') {
                    $url = $this->getRedirectTarget(from: $url, location: $response->header('Location'));
                    continue;
                }
                if (in_array($response->status(), [404, 410], true)) {
                    return $this->getResult(status: MapLinkStatus::NoLocation);
                }

                if (!$response->successful() || $url !== $address) {
                    return $this->getResult(status: MapLinkStatus::Failed);
                }

                $result = $this->getResultFromPage(html: $response->body());
                if ($result['status'] !== MapLinkStatus::Failed || ++$pageReads === self::MAX_PAGE_READS) {
                    return $result;
                }
            }
        } catch (ConnectionException) {
            return $this->getResult(status: MapLinkStatus::Failed);
        }

        return $this->getResult(status: MapLinkStatus::NoLocation);
    }

    private function request(string $url): Response
    {
        return Http::withoutRedirecting()
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout(self::TIMEOUT_SECONDS)
            ->get($url);
    }

    /**
     * @param array<int, string> $hosts
     */
    private function isGoogleAddress(string $url, array $hosts): bool
    {
        return strtolower((string)parse_url($url, PHP_URL_SCHEME)) === 'https'
            && in_array(strtolower((string)parse_url($url, PHP_URL_HOST)), $hosts, true)
            && in_array(parse_url($url, PHP_URL_PORT), [null, 443], true)
            && parse_url($url, PHP_URL_USER) === null;
    }

    /**
     * Google sends visitors from some countries to a cookies page first, which carries the address they asked for.
     * That page is followed like any other, since asking for the address again only leads back to it.
     */
    private function getAddressBehindConsentPage(string $url): string
    {
        if (strtolower((string)parse_url($url, PHP_URL_HOST)) !== self::CONSENT_HOST) {
            return $url;
        }

        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);

        return is_string($query['continue'] ?? null) ? preg_replace('~^http://~i', 'https://', $query['continue']) : '';
    }

    private function getRedirectTarget(string $from, string $location): string
    {
        return str_starts_with($location, '/') && !str_starts_with($location, '//')
            ? 'https://' . parse_url($from, PHP_URL_HOST) . $location
            : preg_replace('~^http://~i', 'https://', $location);
    }

    /**
     * @return array{0: float, 1: float}|null
     */
    private function getPointFromUrl(string $url): ?array
    {
        $url = urldecode($url);
        $pinsCount = preg_match_all('/!3d(-?\d+(?:\.\d+)?)!4d(-?\d+(?:\.\d+)?)/', $url, $pins, PREG_SET_ORDER);
        if ($pinsCount > 1) {
            return null;
        }

        $isFound = $pinsCount === 1
            || preg_match('/[?&](?:q|query|destination)=(?:loc:)?\s*' . self::COORDINATES . '/', $url, $pins[0])
            || preg_match('~/maps/(?:search|place)/\s*' . self::COORDINATES . '~', $url, $pins[0]);

        if ($isFound) {
            return [(float)$pins[0][1], (float)$pins[0][2]];
        }

        return preg_match(self::DEGREES_MINUTES_SECONDS, $url, $parts)
            ? [round($parts[1] + $parts[2] / 60 + $parts[3] / 3600, 7), round($parts[4] + $parts[5] / 60 + $parts[6] / 3600, 7)]
            : null;
    }

    /**
     * A link that names only the place: the page asks Google for the place at another address, whose answer has the point.
     * Some answers cannot be read, so the page is opened again for another one.
     *
     * @return array{status: MapLinkStatus, latitude: float|null, longitude: float|null}
     */
    private function getResultFromPage(string $html): array
    {
        if (!preg_match('~/maps/preview/place\?[^"\\\\]+~', $html, $matches)) {
            return $this->getResult(status: MapLinkStatus::NoLocation);
        }

        $response = $this->request(url: 'https://www.google.com' . html_entity_decode($matches[0]));
        if (!$response->successful()) {
            return $this->getResult(status: MapLinkStatus::Failed);
        }

        return preg_match('/\[null,null,(-?\d+\.\d+),(-?\d+\.\d+)\]/', $response->body(), $point)
            ? $this->getResultForPoint(point: [(float)$point[1], (float)$point[2]])
            : $this->getResult(status: MapLinkStatus::Failed);
    }

    /**
     * @param array{0: float, 1: float} $point
     * @return array{status: MapLinkStatus, latitude: float|null, longitude: float|null}
     */
    private function getResultForPoint(array $point): array
    {
        return isDeliveryLocationInEgypt(latitude: $point[0], longitude: $point[1])
            ? $this->getResult(status: MapLinkStatus::Found, latitude: $point[0], longitude: $point[1])
            : $this->getResult(status: MapLinkStatus::NoLocation);
    }

    /**
     * @return array{status: MapLinkStatus, latitude: float|null, longitude: float|null}
     */
    private function getResult(MapLinkStatus $status, ?float $latitude = null, ?float $longitude = null): array
    {
        return ['status' => $status, 'latitude' => $latitude, 'longitude' => $longitude];
    }
}
