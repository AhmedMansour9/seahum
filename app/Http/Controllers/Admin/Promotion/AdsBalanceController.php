<?php

namespace App\Http\Controllers\Admin\Promotion;

use App\Exceptions\MetaAdsException;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\AdsBalanceRecordRequest;
use App\Http\Requests\Admin\AdsBalanceSettingsRequest;
use App\Models\AdsBalanceMonitor;
use App\Services\AdsBalanceService;
use App\Services\MetaAdsApiClient;
use App\Services\StaffNotificationService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AdsBalanceController extends BaseController
{
    public function __construct(
        private readonly AdsBalanceService        $adsBalanceService,
        private readonly MetaAdsApiClient         $metaAdsApiClient,
        private readonly StaffNotificationService $staffNotificationService,
    )
    {
    }

    public function index(?Request $request, ?string $type = null): View
    {
        return view('admin-views.ads-balance.index', [
            'monitor' => AdsBalanceMonitor::current(),
            'isConfigured' => $this->metaAdsApiClient->isConfigured(),
            'adminDevicesCount' => $this->staffNotificationService->getAdminDevicesCount(),
        ]);
    }

    public function record(AdsBalanceRecordRequest $request): RedirectResponse
    {
        try {
            $this->adsBalanceService->recordBalance(balance: (float)$request['balance']);
            ToastMagic::success(translate('ads_balance_recorded_successfully'));
        } catch (MetaAdsException $exception) {
            ToastMagic::error(translate('the_balance_was_not_recorded'), $exception->getMessage());
        }

        return redirect()->route('admin.ads-balance.index');
    }

    public function updateSettings(AdsBalanceSettingsRequest $request): RedirectResponse
    {
        $this->adsBalanceService->updateSettings(
            warningThreshold: (float)$request['warning_threshold'],
            urgentThreshold: (float)$request['urgent_threshold'],
            usesMetaBalance: $request->boolean('uses_meta_balance'),
        );
        ToastMagic::success(translate('ads_balance_alerts_updated_successfully'));

        return redirect()->route('admin.ads-balance.index');
    }

    public function check(): RedirectResponse
    {
        $error = $this->metaAdsApiClient->isConfigured() ? $this->adsBalanceService->check()->last_error : translate('meta_ads_is_not_connected');
        if ($error) {
            ToastMagic::error(translate('the_balance_was_not_updated'), $error);
        } else {
            ToastMagic::success(translate('ads_balance_updated_successfully'));
        }

        return redirect()->route('admin.ads-balance.index');
    }

    public function sendTestNotification(): RedirectResponse
    {
        if ($this->staffNotificationService->sendAdsBalanceTest() > 0) {
            ToastMagic::success(translate('test_notification_sent_check_your_phone'));
        } else {
            ToastMagic::error(translate('test_notification_was_not_delivered_to_any_admin_phone'));
        }

        return redirect()->route('admin.ads-balance.index');
    }
}
