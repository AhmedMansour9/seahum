<?php

namespace App\Services;

use App\Utils\CartManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps the rendered home page for a few minutes for guests with an empty cart, who all see the same page.
 * Rendering it (100+ product cards) costs about a second of CPU on the one-core server, so serving it
 * from cache keeps the site up when ads or link previews send many visitors at once.
 */
class HomePageCacheService
{
    public const TTL_SECONDS = 180;

    private const CSRF_PLACEHOLDER = '__SEAFOOD_HOME_CSRF_TOKEN__';

    /** Session data that changes what a guest sees on the home page. */
    private const PERSONAL_SESSION_KEYS = ['order_success_ids', 'isNewCustomerInSession', 'toastr::messages', 'wish_list'];

    /** Query parameters that ads and links add without changing the page. */
    private const IGNORED_QUERY_PARAMETERS = ['fbclid', 'gclid', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];

    public function __construct(private readonly MobileFirstOrderGiftService $mobileFirstOrderGiftService)
    {
    }

    public function canServeFromCache(Request $request): bool
    {
        if (!$request->isMethod('GET') || auth('customer')->check()) {
            return false;
        }
        if (array_diff(array_keys($request->query()), self::IGNORED_QUERY_PARAMETERS) !== []) {
            return false;
        }
        foreach (self::PERSONAL_SESSION_KEYS as $sessionKey) {
            if (session()->has($sessionKey)) {
                return false;
            }
        }

        return CartManager::getCartListQuery()->isEmpty();
    }

    /**
     * @param callable(): string $renderPage
     */
    public function remember(Request $request, callable $renderPage): string
    {
        $cachedPage = Cache::remember($this->getCacheKey(request: $request), self::TTL_SECONDS, function () use ($renderPage): string {
            return str_replace(csrf_token(), self::CSRF_PLACEHOLDER, $renderPage());
        });

        return str_replace(self::CSRF_PLACEHOLDER, csrf_token(), $cachedPage);
    }

    private function getCacheKey(Request $request): string
    {
        return implode(':', [
            'home_page_html',
            app()->getLocale(),
            session('currency_code', 'default'),
            session('direction', 'default'),
            $this->mobileFirstOrderGiftService->isPhoneVisitor(request: $request) ? 'phone' : 'desktop',
        ]);
    }
}
