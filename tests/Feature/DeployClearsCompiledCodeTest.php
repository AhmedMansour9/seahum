<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class DeployClearsCompiledCodeTest extends TestCase
{
    public function test_the_old_code_is_cleared_after_the_caches_are_rebuilt_and_before_visitors_return(): void
    {
        $deployScript = file_get_contents(base_path('deploy/deploy.sh'));

        $rebuildCaches = strpos($deployScript, 'artisan view:cache');
        $clearOldCode = strpos($deployScript, 'deploy/reset-opcache.php');
        $letVisitorsIn = strpos($deployScript, 'log "Disabling maintenance mode"');

        $this->assertNotFalse($clearOldCode);
        $this->assertGreaterThan($rebuildCaches, $clearOldCode);
        $this->assertLessThan($letVisitorsIn, $clearOldCode);
    }

    public function test_web_visitors_cannot_clear_the_compiled_code(): void
    {
        $runScript = fn (array $environment): string => Process::env($environment)
            ->run([PHP_BINARY, '-d', 'variables_order=EGPCS', base_path('deploy/reset-opcache.php')])->throw()->output();

        $this->assertSame('', $runScript(['REMOTE_ADDR' => '203.0.113.5']));
        $this->assertStringStartsWith('opcache-', $runScript(['REMOTE_ADDR' => false]));
    }
}
