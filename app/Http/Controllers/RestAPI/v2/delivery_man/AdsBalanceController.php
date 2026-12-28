<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Exceptions\MetaAdsException;
use App\Http\Controllers\Controller;
use App\Models\AdsBalanceMonitor;
use App\Services\AdsBalanceService;
use App\Services\AdsStatisticsService;
use App\Services\MetaAdsApiClient;
use App\Services\StaffNotificationService;
use App\Utils\Helpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * Admin screen of the delivery man app: what is left of the prepaid Meta ads balance and what the ads brought.
 */
class AdsBalanceController extends Controller
{
    public function __construct(
        private readonly AdsBalanceService        $adsBalanceService,
        private readonly AdsStatisticsService     $adsStatisticsService,
        private readonly MetaAdsApiClient         $metaAdsApiClient,
        private readonly StaffNotificationService $staffNotificationService,
    )
    {
    }

    public function getBalance(): JsonResponse
    {
        return $this->respondWithBalance(monitor: AdsBalanceMonitor::current());
    }

    public function getStatistics(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'date_from' => 'required|date_format:Y-m-d',
            'date_to' => 'required|date_format:Y-m-d|after_or_equal:date_from',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }
        if (!$this->metaAdsApiClient->isConfigured()) {
            return $this->respondWithError(message: translate('meta_ads_is_not_connected'));
        }

        try {
            return response()->json($this->adsStatisticsService->getStatistics(
                dateFrom: Carbon::parse($request['date_from']),
                dateTo: Carbon::parse($request['date_to']),
            ));
        } catch (MetaAdsException $exception) {
            return $this->respondWithError(message: $exception->getMessage());
        }
    }

    public function check(): JsonResponse
    {
        if (!$this->metaAdsApiClient->isConfigured()) {
            return $this->respondWithError(message: translate('meta_ads_is_not_connected'));
        }

        return $this->respondWithBalance(monitor: $this->adsBalanceService->check());
    }

    public function record(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['balance' => 'required|numeric|min:1|max:99999999']);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        try {
            return $this->respondWithBalance(monitor: $this->adsBalanceService->recordBalance(balance: (float)$request['balance']));
        } catch (MetaAdsException $exception) {
            return $this->respondWithError(message: translate('the_balance_was_not_recorded') . ': ' . $exception->getMessage());
        }
    }

    public function sendTestNotification(): JsonResponse
    {
        if ($this->staffNotificationService->sendAdsBalanceTest() === 0) {
            return $this->respondWithError(message: translate('test_notification_was_not_delivered_to_any_admin_phone'));
        }

        return response()->json(['message' => translate('test_notification_sent_check_your_phone')]);
    }

    private function respondWithError(string $message): JsonResponse
    {
        return response()->json(['errors' => [['code' => 'ads_balance', 'message' => $message]]], 409);
    }

    private function respondWithBalance(AdsBalanceMonitor $monitor): JsonResponse
    {
        return response()->json([
            'is_connected' => $this->metaAdsApiClient->isConfigured(),
            'remaining' => $monitor->getRemainingBalance(),
            'currency' => $monitor->currency === null || $monitor->currency === 'EGP' ? config('order_whatsapp.currency_label') : $monitor->currency,
            'hours_left' => $monitor->getHoursLeft(),
            'level' => strtolower($monitor->getCurrentLevel()->name),
            'is_read_from_meta' => $monitor->isReadFromMeta(),
            'alert_thresholds' => $monitor->alert_thresholds,
            'recorded_balance' => $monitor->recorded_balance,
            'recorded_at' => $monitor->recorded_at?->toIso8601ZuluString(),
            'checked_at' => $monitor->checked_at?->toIso8601ZuluString(),
            'error' => $monitor->last_error,
        ]);
    }
}
