<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Http\Controllers\Controller;
use App\Services\DeliveryManWeeklyBonusService;
use Illuminate\Http\JsonResponse;

/**
 * Weekly bonus leaderboard shown to delivery men (and admins) in the delivery man app.
 */
class WeeklyBonusController extends Controller
{
    public function __construct(private readonly DeliveryManWeeklyBonusService $deliveryManWeeklyBonusService)
    {
    }

    public function getLeaderboard(): JsonResponse
    {
        return response()->json($this->deliveryManWeeklyBonusService->getLeaderboardPayload());
    }
}
