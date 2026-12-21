<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * API requests return JSON and never render the web frontend, so AppServiceProvider must not build and
 * View::share the heavy web_config (shops, currencies, social media, payment gateways, flash deals, login
 * setup) for them — that block is the biggest per-request cost on the single-core production server.
 */
class ApiRequestsSkipWebConfigTest extends TestCase
{
    public function test_app_boot_skips_the_web_config_block_for_api_requests(): void
    {
        $boot = file_get_contents(app_path('Providers/AppServiceProvider.php'));

        $guard = strpos($boot, "!Request::is('api/*')");
        $this->assertNotFalse($guard, 'The /api/* guard that skips web_config was removed.');

        $share = strpos($boot, "View::share(['web_config'");
        $this->assertNotFalse($share, 'The web_config View::share moved.');
        $this->assertGreaterThan($guard, $share, 'The web_config share must sit inside the /api/* guard.');

        foreach (["'flash_deals'", "'shops'", "'payments_list'"] as $frontendOnlyKey) {
            $position = strpos($boot, $frontendOnlyKey);
            $this->assertNotFalse($position, "Frontend-only key {$frontendOnlyKey} not found.");
            $this->assertGreaterThan($guard, $position, "{$frontendOnlyKey} must be built only behind the /api/* guard.");
        }
    }
}
