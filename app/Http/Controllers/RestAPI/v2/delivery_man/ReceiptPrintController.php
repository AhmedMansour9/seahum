<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Http\Controllers\Controller;
use App\Models\PrintJob;
use App\Services\ReceiptPrintService;
use App\Utils\Helpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

/**
 * Staff of the delivery app print order receipts on the office printer, and admins connect its computer.
 */
class ReceiptPrintController extends Controller
{
    public function __construct(
        private readonly ReceiptPrintService $receiptPrintService,
    )
    {
    }

    public function getStation(): JsonResponse
    {
        $station = $this->receiptPrintService->getStation();

        return response()->json(['station' => $station ? [
            'name' => $station->name,
            'is_online' => $station->isOnline(),
            'last_seen_at' => $station->last_seen_at?->toDateTimeString(),
        ] : null]);
    }

    public function createPairingCode(Request $request): JsonResponse
    {
        return response()->json([
            'code' => $this->receiptPrintService->createPairingCode(accountId: $request['delivery_man']->id),
            'valid_minutes' => config('receipt_printing.pairing_code_minutes'),
        ]);
    }

    public function disconnectStation(): JsonResponse
    {
        $this->receiptPrintService->disconnectStations();

        return response()->json(['station' => null]);
    }

    public function printReceipts(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_ids' => 'required|array|min:1|max:' . config('receipt_printing.max_orders_per_request'),
            'order_ids.*' => 'integer|distinct',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $station = $this->receiptPrintService->getStation();
        if (!$station) {
            return response()->json(['errors' => [['code' => 'print_station', 'message' => translate('no_computer_is_connected_for_printing')]]], 409);
        }
        $jobs = $this->receiptPrintService->requestReceipts(station: $station, orderIds: $request['order_ids'], accountId: $request['delivery_man']->id);
        if ($jobs->isEmpty()) {
            return response()->json(['errors' => [['code' => 'order', 'message' => translate('not_found')]]], 404);
        }

        return response()->json(['is_online' => $station->isOnline(), 'jobs' => $this->formatJobs(jobs: $jobs)]);
    }

    public function getJobs(Request $request): JsonResponse
    {
        $jobIds = array_slice(array_map('intval', explode(',', (string) $request['ids'])), 0, config('receipt_printing.max_orders_per_request'));

        return response()->json(['jobs' => $this->formatJobs(jobs: $this->receiptPrintService->getJobs(jobIds: $jobIds))]);
    }

    /**
     * @param Collection<int, PrintJob> $jobs
     * @return array<int, array{id: int, order_id: int, status: string, failure_reason: string|null}>
     */
    private function formatJobs(Collection $jobs): array
    {
        return $jobs->map(fn (PrintJob $job): array => [
            'id' => $job->id,
            'order_id' => $job->order_id,
            'status' => $job->status->value,
            'failure_reason' => $job->failure_reason,
        ])->values()->all();
    }
}
