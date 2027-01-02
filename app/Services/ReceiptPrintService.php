<?php

namespace App\Services;

use App\Enums\PrintJobStatus;
use App\Models\Order;
use App\Models\PrintJob;
use App\Models\PrintStation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Hands receipts asked for in the delivery app to the computer of the printer, each at most once.
 */
class ReceiptPrintService
{
    public const SIGNAL_DIRECTORY = 'print-signal';
    public const NOT_CONFIRMED = 'not_confirmed';
    public const EXPIRED = 'expired';

    private const PAIRING_CACHE_PREFIX = 'print_station_pairing_';

    public function __construct(
        private readonly OrderReceiptService $orderReceiptService,
    )
    {
    }

    public function createPairingCode(int $accountId): string
    {
        $code = str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        Cache::put(self::PAIRING_CACHE_PREFIX . $code, $accountId, now()->addMinutes(config('receipt_printing.pairing_code_minutes')));

        return $code;
    }

    /**
     * Connects a computer with the code an admin read out. It replaces the one before, as there is one printer.
     *
     * @return array{token: string, signal_url: string}|null Null when the code is wrong or too old.
     */
    public function pairStation(string $code, string $name): ?array
    {
        $accountId = Cache::pull(self::PAIRING_CACHE_PREFIX . $code);
        if (!$accountId) {
            return null;
        }

        $token = Str::random(64);
        $station = DB::transaction(function () use ($token, $name, $accountId): PrintStation {
            $this->disconnectStations();

            return PrintStation::create([
                'name' => $name,
                'token_hash' => hash('sha256', $token),
                'signal_key' => Str::random(40),
                'last_seen_at' => now(),
                'created_by' => $accountId,
            ]);
        });
        $this->signal(station: $station);

        return [
            'token' => $token,
            'signal_url' => dynamicStorage(path: 'storage/app/public/' . $this->getSignalPath(station: $station)),
        ];
    }

    public function disconnectStations(): void
    {
        PrintStation::query()->get()->each(function (PrintStation $station): void {
            Storage::disk('public')->delete($this->getSignalPath(station: $station));
            $station->delete();
        });
    }

    public function getStation(): ?PrintStation
    {
        return PrintStation::query()->latest('id')->first();
    }

    public function findStationByToken(?string $token): ?PrintStation
    {
        return $token ? PrintStation::where('token_hash', hash('sha256', $token))->first() : null;
    }

    /**
     * Pressing print twice while the receipt still waits keeps the one receipt.
     *
     * @param array<int, int> $orderIds
     * @return Collection<int, PrintJob>
     */
    public function requestReceipts(PrintStation $station, array $orderIds, int $accountId): Collection
    {
        $this->closeStaleJobs();
        $jobs = DB::transaction(function () use ($orderIds, $accountId): Collection {
            $existingIds = Order::whereIn('id', $orderIds)->where('order_type', 'default_type')->orderBy('id')->lockForUpdate()->pluck('id');
            $openJobs = PrintJob::whereIn('order_id', $existingIds)->whereIn('status', PrintJobStatus::open())->get()->keyBy('order_id');

            return $existingIds->map(fn (int $orderId): PrintJob => $openJobs->get($orderId) ?? PrintJob::create([
                'order_id' => $orderId,
                'status' => PrintJobStatus::Pending,
                'requested_by' => $accountId,
            ]));
        });
        if ($jobs->isNotEmpty()) {
            $this->signal(station: $station);
        }

        return $jobs;
    }

    /**
     * @param array<int, int> $jobIds
     * @return Collection<int, PrintJob>
     */
    public function getJobs(array $jobIds): Collection
    {
        $this->closeStaleJobs();

        return PrintJob::whereIn('id', $jobIds)->orderBy('id')->get();
    }

    /**
     * The next receipt for the computer, marked as taken so it is never handed out twice.
     *
     * @return array{id: int, order_id: int, html: string}|null
     */
    public function claimNextJob(PrintStation $station): ?array
    {
        $station->update(['last_seen_at' => now()]);
        $this->closeStaleJobs();

        while ($job = PrintJob::where('status', PrintJobStatus::Pending)->oldest('id')->first()) {
            $isClaimed = PrintJob::whereKey($job->id)->where('status', PrintJobStatus::Pending)->update([
                'status' => PrintJobStatus::Printing,
                'print_station_id' => $station->id,
                'claimed_at' => now(),
            ]);
            if (!$isClaimed) {
                continue;
            }
            $order = Order::find($job->order_id);
            if (!$order) {
                $this->finish(job: $job, failureReason: 'order_not_found');
                continue;
            }

            try {
                $html = $this->orderReceiptService->renderReceipt(order: $order);
            } catch (Throwable $exception) {
                // One broken order must not hold back the receipts waiting behind it.
                report($exception);
                $this->finish(job: $job, failureReason: 'receipt_not_prepared');
                continue;
            }

            return ['id' => $job->id, 'order_id' => $job->order_id, 'html' => $html];
        }

        return null;
    }

    public function recordResult(PrintStation $station, int $jobId, ?string $failureReason): bool
    {
        $job = PrintJob::whereKey($jobId)->where('print_station_id', $station->id)->first();
        if (!$job) {
            return false;
        }
        $this->finish(job: $job, failureReason: $failureReason);

        return true;
    }

    private function finish(PrintJob $job, ?string $failureReason): void
    {
        $job->update([
            'status' => $failureReason ? PrintJobStatus::Failed : PrintJobStatus::Printed,
            'failure_reason' => $failureReason,
            'finished_at' => now(),
        ]);
    }

    private function closeStaleJobs(): void
    {
        PrintJob::where('status', PrintJobStatus::Pending)
            ->where('created_at', '<', now()->subHours(config('receipt_printing.pending_hours')))
            ->update(['status' => PrintJobStatus::Failed, 'failure_reason' => self::EXPIRED, 'finished_at' => now()]);
        PrintJob::where('status', PrintJobStatus::Printing)
            ->where('claimed_at', '<', now()->subMinutes(config('receipt_printing.printing_minutes')))
            ->update(['status' => PrintJobStatus::Failed, 'failure_reason' => self::NOT_CONFIRMED, 'finished_at' => now()]);
    }

    private function signal(PrintStation $station): void
    {
        Storage::disk('public')->put($this->getSignalPath(station: $station), (string) Str::uuid());
    }

    private function getSignalPath(PrintStation $station): string
    {
        return self::SIGNAL_DIRECTORY . '/' . $station->signal_key . '.txt';
    }
}
