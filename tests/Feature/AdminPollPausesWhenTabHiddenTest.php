<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The admin/vendor dashboards poll `real-time-activities` on an interval. Left open in a background tab
 * they used to keep hitting it every 15s, a constant drain on the single-core server, so the interval must
 * fire the request only while the tab is visible.
 */
class AdminPollPausesWhenTabHiddenTest extends TestCase
{
    public static function pollScriptProvider(): array
    {
        return [
            'admin' => ['resources/views/layouts/admin/partials/_script-partials.blade.php'],
            'vendor' => ['resources/views/layouts/vendor/partials/_script-partials.blade.php'],
        ];
    }

    /**
     * @dataProvider pollScriptProvider
     */
    public function test_the_real_time_poll_only_runs_while_the_tab_is_visible(string $bladePath): void
    {
        $script = file_get_contents(base_path($bladePath));

        $intervalStart = strpos($script, 'setInterval(');
        $this->assertNotFalse($intervalStart, 'The real-time poll interval moved.');

        $guard = strpos($script, "document.visibilityState === 'visible'", $intervalStart);
        $call = strpos($script, 'getInitialDataForPanel();', $intervalStart);

        $this->assertNotFalse($guard, 'The poll no longer checks the tab is visible.');
        $this->assertNotFalse($call);
        $this->assertLessThan($call, $guard, 'The visibility check must gate the poll call.');
    }
}
