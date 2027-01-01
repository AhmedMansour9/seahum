<?php

namespace App\Http\Controllers\RestAPI\v2;

use App\Http\Controllers\Controller;
use App\Services\ReceiptPrintService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the print program on the computer of the receipt printer calls.
 */
class PrintStationController extends Controller
{
    public function __construct(
        private readonly ReceiptPrintService $receiptPrintService,
    )
    {
    }

    public function pair(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'digits:8'],
            'name' => ['required', 'string', 'max:100'],
        ]);
        $connection = $this->receiptPrintService->pairStation(code: $validated['code'], name: $validated['name']);

        return $connection ? response()->json($connection) : response()->json(['message' => 'Wrong or expired code.'], 404);
    }

    public function claimNextJob(Request $request): JsonResponse
    {
        return response()->json([
            'job' => $this->receiptPrintService->claimNextJob(station: $request->attributes->get('print_station')),
        ]);
    }

    public function recordResult(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'printed' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:50'],
        ]);
        $isRecorded = $this->receiptPrintService->recordResult(
            station: $request->attributes->get('print_station'),
            jobId: $id,
            failureReason: $validated['printed'] ? null : ($validated['reason'] ?? 'printer_error'),
        );

        return response()->json(['recorded' => $isRecorded], $isRecorded ? 200 : 404);
    }
}
