<?php

namespace Tests\Feature;

use App\Services\HomePageCacheService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Guests with an empty cart share a cached home page; everyone still gets their own CSRF token.
 */
class HomePageCacheServiceTest extends TestCase
{
    private const PHONE_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148';

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        $this->app['session']->start();
    }

    private function homeRequest(string $query = '', string $userAgent = 'Mozilla/5.0 (Windows NT 10.0)'): Request
    {
        return Request::create('/' . $query, 'GET', server: ['HTTP_USER_AGENT' => $userAgent]);
    }

    public function test_the_page_is_rendered_once_and_each_visitor_gets_their_own_token(): void
    {
        $service = app(HomePageCacheService::class);
        $renderCount = 0;
        $renderPage = function () use (&$renderCount): string {
            $renderCount++;

            return '<meta name="_token" content="' . csrf_token() . '"><p>products</p>';
        };

        $firstVisitorToken = csrf_token();
        $firstPage = $service->remember(request: $this->homeRequest(), renderPage: $renderPage);

        session()->regenerateToken();
        $secondVisitorToken = csrf_token();
        $secondPage = $service->remember(request: $this->homeRequest(), renderPage: $renderPage);

        $this->assertSame(1, $renderCount);
        $this->assertStringContainsString($firstVisitorToken, $firstPage);
        $this->assertStringContainsString($secondVisitorToken, $secondPage);
        $this->assertStringNotContainsString($firstVisitorToken, $secondPage);
        $this->assertStringNotContainsString('__SEAFOOD_HOME_CSRF_TOKEN__', $secondPage);
    }

    public function test_phones_and_computers_get_separate_pages(): void
    {
        $service = app(HomePageCacheService::class);

        $service->remember(request: $this->homeRequest(), renderPage: fn (): string => 'desktop page');
        $phonePage = $service->remember(request: $this->homeRequest(userAgent: self::PHONE_USER_AGENT), renderPage: fn (): string => 'phone page');

        $this->assertSame('phone page', $phonePage);
    }

    public function test_personal_pages_are_never_served_from_cache(): void
    {
        $service = app(HomePageCacheService::class);

        $this->assertFalse($service->canServeFromCache(request: $this->homeRequest(query: '?page=2')));
        $this->assertFalse($service->canServeFromCache(request: Request::create('/', 'POST')));

        session()->put('order_success_ids', [100]);
        $this->assertFalse($service->canServeFromCache(request: $this->homeRequest(query: '?fbclid=abc')), 'The purchase pixel and thank-you message are personal.');
    }

    public function test_home_uses_the_cache_only_when_allowed(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/Web/HomeController.php'));

        $this->assertStringContainsString('if ($this->homePageCacheService->canServeFromCache(request: request())) {', $controller);
        $this->assertStringContainsString('return $this->renderDefaultThemeHomePage();', $controller);
        $this->assertStringContainsString("auth('customer')->check()", file_get_contents(app_path('Services/HomePageCacheService.php')), 'Logged-in customers always get a fresh page.');
        $this->assertSame(180, HomePageCacheService::TTL_SECONDS);
    }

    protected function tearDown(): void
    {
        Cache::flush();

        parent::tearDown();
    }
}
