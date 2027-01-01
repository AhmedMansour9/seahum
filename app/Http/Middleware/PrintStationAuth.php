<?php

namespace App\Http\Middleware;

use App\Services\ReceiptPrintService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets in the computer of the receipt printer by the key it got when an admin connected it.
 */
class PrintStationAuth
{
    public function __construct(
        private readonly ReceiptPrintService $receiptPrintService,
    )
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $station = $this->receiptPrintService->findStationByToken(token: $request->bearerToken());
        if (!$station) {
            return response()->json(['message' => 'This computer is not connected.'], 401);
        }
        $request->attributes->set('print_station', $station);

        return $next($request);
    }
}
