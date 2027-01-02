<?php

namespace App\Console\Commands;

use App\Services\OrderMapLocationService;
use Illuminate\Console\Command;

class ResolveOrderMapLinksCommand extends Command
{
    private const PAUSE_MILLISECONDS = 500;

    protected $signature = 'orders:resolve-map-links
                            {--limit=10 : How many links to look up in one run}';

    protected $description = 'Find the map point of the location links saved on open orders';

    public function handle(OrderMapLocationService $orderMapLocationService): int
    {
        $foundCount = $orderMapLocationService->resolveOpenOrderLinks(
            limit: (int)$this->option('limit'),
            pauseMilliseconds: self::PAUSE_MILLISECONDS,
        );

        $this->info("Found the location of {$foundCount} links.");

        return self::SUCCESS;
    }
}
