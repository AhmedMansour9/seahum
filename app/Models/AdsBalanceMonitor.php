<?php

namespace App\Models;

use App\Enums\AdsBalanceLevel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The single row that follows the prepaid balance of the Meta ad account.
 *
 * @property int $id
 * @property float|null $recorded_balance Balance typed by the admin after a top-up.
 * @property float|null $recorded_spent Lifetime spend of the account at that moment.
 * @property Carbon|null $recorded_at
 * @property float|null $amount_spent Lifetime spend at the last successful check.
 * @property float|null $meta_balance Balance reported by Meta, null when Meta does not report it.
 * @property bool $uses_meta_balance
 * @property string|null $currency
 * @property array<int, array{0: int, 1: float}>|null $spend_samples Unix time and lifetime spend of the recent checks.
 * @property array<int, float> $alert_thresholds Balances that push an alert, highest first.
 * @property int $alert_level How many of the thresholds were already pushed for the current balance.
 * @property Carbon|null $checked_at
 * @property int $consecutive_failures
 * @property string|null $last_error
 * @property Carbon|null $failure_notified_at
 */
class AdsBalanceMonitor extends Model
{
    private const MINIMUM_RATE_WINDOW_IN_SECONDS = 900;

    protected $attributes = [
        'alert_thresholds' => '[300,200,100,0]',
    ];

    protected $fillable = [
        'recorded_balance',
        'recorded_spent',
        'recorded_at',
        'amount_spent',
        'meta_balance',
        'uses_meta_balance',
        'currency',
        'spend_samples',
        'alert_thresholds',
        'alert_level',
        'checked_at',
        'consecutive_failures',
        'last_error',
        'failure_notified_at',
    ];

    protected $casts = [
        'recorded_balance' => 'float',
        'recorded_spent' => 'float',
        'recorded_at' => 'datetime',
        'amount_spent' => 'float',
        'meta_balance' => 'float',
        'uses_meta_balance' => 'boolean',
        'spend_samples' => 'array',
        'alert_thresholds' => 'array',
        'alert_level' => 'integer',
        'checked_at' => 'datetime',
        'consecutive_failures' => 'integer',
        'failure_notified_at' => 'datetime',
    ];

    public static function current(): self
    {
        return self::query()->first() ?? self::create()->refresh();
    }

    public function isReadFromMeta(): bool
    {
        return $this->uses_meta_balance && $this->meta_balance !== null;
    }

    public function getRemainingBalance(): ?float
    {
        if ($this->isReadFromMeta()) {
            return max(0, $this->meta_balance);
        }
        if ($this->recorded_balance === null) {
            return null;
        }

        return round(max(0, $this->recorded_balance - max(0, $this->amount_spent - $this->recorded_spent)), 2);
    }

    /**
     * Hours the remaining balance lasts at the pace of the recent checks; null while the pace is unknown.
     */
    public function getHoursLeft(): ?float
    {
        $remainingBalance = $this->getRemainingBalance();
        $samples = $this->spend_samples ?? [];
        if ($remainingBalance === null || count($samples) < 2) {
            return null;
        }

        [$firstTime, $firstSpent] = $samples[0];
        [$lastTime, $lastSpent] = $samples[count($samples) - 1];
        if ($lastTime - $firstTime < self::MINIMUM_RATE_WINDOW_IN_SECONDS || $lastSpent <= $firstSpent) {
            return null;
        }

        return $remainingBalance / (($lastSpent - $firstSpent) / (($lastTime - $firstTime) / 3600));
    }

    /**
     * How many alert thresholds the balance reached; the piasters are ignored, as the ads stop before the very last one.
     */
    public function getReachedThresholdsCount(): int
    {
        $remainingBalance = $this->getRemainingBalance();
        if ($remainingBalance === null) {
            return 0;
        }

        return count(array_filter($this->alert_thresholds, fn (int|float $threshold): bool => floor($remainingBalance) <= $threshold));
    }

    public function getCurrentLevel(): AdsBalanceLevel
    {
        return match ($this->getReachedThresholdsCount()) {
            0 => AdsBalanceLevel::Normal,
            1 => AdsBalanceLevel::Warning,
            default => AdsBalanceLevel::Urgent,
        };
    }
}
