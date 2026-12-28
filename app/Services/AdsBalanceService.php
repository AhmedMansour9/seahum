<?php

namespace App\Services;

use App\Enums\AdsBalanceLevel;
use App\Exceptions\MetaAdsException;
use App\Models\AdsBalanceMonitor;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Follows the prepaid balance of the Meta ad account and warns the admins before the ads stop.
 */
class AdsBalanceService
{
    private const LOCK_KEY = 'ads_balance_monitor';
    private const LOCK_SECONDS = 90;
    private const LOCK_WAIT_SECONDS = 25;
    private const RATE_WINDOW_IN_SECONDS = 7200;
    private const FAILURES_BEFORE_NOTIFICATION = 3;

    public function __construct(
        private readonly MetaAdsApiClient         $metaAdsApiClient,
        private readonly StaffNotificationService $staffNotificationService,
    )
    {
    }

    /**
     * Reads the account, saves its state and pushes an alert when the balance drops to a new level.
     */
    public function check(): AdsBalanceMonitor
    {
        return $this->withLock(function (): AdsBalanceMonitor {
            $monitor = AdsBalanceMonitor::current();
            try {
                $funds = $this->metaAdsApiClient->getAccountFunds();
            } catch (MetaAdsException $exception) {
                $this->recordFailure(monitor: $monitor, message: $exception->getMessage());

                return $monitor;
            }

            return $this->applyFunds(monitor: $monitor, funds: $funds);
        });
    }

    /**
     * Restarts the count from the balance Meta shows after a top-up.
     *
     * @throws MetaAdsException
     */
    public function recordBalance(float $balance): AdsBalanceMonitor
    {
        return $this->withLock(function () use ($balance): AdsBalanceMonitor {
            $funds = $this->metaAdsApiClient->getAccountFunds();
            $monitor = AdsBalanceMonitor::current();
            $monitor->fill([
                'recorded_balance' => $balance,
                'recorded_spent' => $funds['amount_spent'],
                'recorded_at' => now(),
                'alert_level' => AdsBalanceLevel::Normal,
            ]);

            return $this->applyFunds(monitor: $monitor, funds: $funds);
        });
    }

    /**
     * The next check alerts again if the balance is already under the new thresholds.
     */
    public function updateSettings(float $warningThreshold, float $urgentThreshold, bool $usesMetaBalance): void
    {
        $this->withLock(fn (): bool => AdsBalanceMonitor::current()->update([
            'warning_threshold' => $warningThreshold,
            'urgent_threshold' => $urgentThreshold,
            'uses_meta_balance' => $usesMetaBalance,
            'alert_level' => AdsBalanceLevel::Normal,
        ]));
    }

    /**
     * @param array{amount_spent: float, currency: string|null, balance: float|null} $funds
     */
    private function applyFunds(AdsBalanceMonitor $monitor, array $funds): AdsBalanceMonitor
    {
        $now = now();
        $samples = array_filter(
            $monitor->spend_samples ?? [],
            fn (array $sample): bool => $sample[0] >= $now->timestamp - self::RATE_WINDOW_IN_SECONDS,
        );
        $monitor->fill([
            'amount_spent' => $funds['amount_spent'],
            'currency' => $funds['currency'],
            'meta_balance' => $funds['balance'],
            'spend_samples' => [...array_values($samples), [$now->timestamp, $funds['amount_spent']]],
            'checked_at' => $now,
            'consecutive_failures' => 0,
            'last_error' => null,
            'failure_notified_at' => null,
        ])->save();

        $level = $monitor->getCurrentLevel();
        $isNewAlert = $level->value > $monitor->alert_level->value;
        if (!$isNewAlert || $this->staffNotificationService->notifyLowAdsBalance(monitor: $monitor) > 0) {
            $monitor->update(['alert_level' => $level]);
        }

        return $monitor;
    }

    private function recordFailure(AdsBalanceMonitor $monitor, string $message): void
    {
        $monitor->fill(['consecutive_failures' => $monitor->consecutive_failures + 1, 'last_error' => $message])->save();

        $isNotifiedToday = $monitor->failure_notified_at?->gt(now()->subDay()) ?? false;
        if ($monitor->consecutive_failures < self::FAILURES_BEFORE_NOTIFICATION || $isNotifiedToday) {
            return;
        }
        if ($this->staffNotificationService->notifyAdsBalanceCheckFailed(reason: $message) > 0) {
            $monitor->update(['failure_notified_at' => now()]);
        }
    }

    private function withLock(Closure $callback): mixed
    {
        return Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, $callback);
    }
}
