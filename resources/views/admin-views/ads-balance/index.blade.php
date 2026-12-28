@php
    use App\Enums\AdsBalanceLevel;

    $remainingBalance = $monitor->getRemainingBalance();
    $hoursLeft = $monitor->getHoursLeft();
    $currency = $monitor->currency === 'EGP' || !$monitor->currency ? config('order_whatsapp.currency_label') : $monitor->currency;
    $isCheckLate = $isConfigured && (!$monitor->checked_at || $monitor->checked_at->lt(now()->subMinutes(30)));
    $balanceColor = match ($monitor->getCurrentLevel()) {
        AdsBalanceLevel::Urgent => 'text-danger',
        AdsBalanceLevel::Warning => 'text-warning-dark',
        AdsBalanceLevel::Normal => 'text-dark',
    };
@endphp
@extends('layouts.admin.app')

@section('title', translate('ads_balance'))

@section('content')
    <div class="content container-fluid">
        <div class="mb-3 mb-sm-20">
            <h2 class="h1 mb-0 text-capitalize">{{ translate('ads_balance') }}</h2>
        </div>

        @if(!$isConfigured)
            <div class="alert alert-warning">{{ translate('meta_ads_is_not_connected_add_the_token_and_the_ad_account_id_on_the_server') }}</div>
        @elseif($monitor->last_error)
            <div class="alert alert-danger text-break">
                {{ translate('the_balance_is_not_being_updated') }}: <span dir="auto">{{ $monitor->last_error }}</span>
            </div>
        @elseif($isCheckLate)
            <div class="alert alert-warning">{{ translate('the_balance_was_not_checked_in_the_last_30_minutes_make_sure_the_server_scheduler_is_running') }}</div>
        @endif
        @if($adminDevicesCount === 0)
            <div class="alert alert-warning">{{ translate('no_admin_phone_will_receive_the_alerts_log_in_to_the_delivery_app_with_an_admin_account') }}</div>
        @endif

        <div class="row g-3">
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-body d-flex flex-column gap-3">
                        <div>
                            <div class="fs-12 text-body-light">{{ translate('remaining_balance_estimate') }}</div>
                            @if($remainingBalance === null)
                                <div class="h2 mb-0">{{ translate('not_recorded_yet') }}</div>
                            @else
                                <div class="h1 mb-0 text-break {{ $balanceColor }}">
                                    <bdi>{{ number_format($remainingBalance, 2) }}</bdi> {{ $currency }}
                                </div>
                            @endif
                            @if($hoursLeft !== null)
                                <div>
                                    {{ translate('lasts_about') }}
                                    @if($hoursLeft < 1)
                                        {{ max(1, (int)round($hoursLeft * 60)) }} {{ translate('minutes') }}
                                    @else
                                        {{ number_format($hoursLeft, 1) }} {{ translate('hours') }}
                                    @endif
                                </div>
                            @endif
                        </div>
                        <div class="fs-12 text-body-light">
                            @if($monitor->isReadFromMeta())
                                <div>{{ translate('the_balance_is_read_from_meta') }}</div>
                            @elseif($monitor->recorded_at)
                                <div>
                                    {{ translate('last_recorded_balance') }}:
                                    <bdi>{{ number_format($monitor->recorded_balance, 2) }}</bdi> {{ $currency }},
                                    <bdi>{{ $monitor->recorded_at->timezone(config('order_regions.timezone'))->format('d/m/Y h:i A') }}</bdi>
                                </div>
                            @endif
                            @if($monitor->checked_at)
                                <div>
                                    {{ translate('last_check') }}:
                                    <bdi>{{ $monitor->checked_at->timezone(config('order_regions.timezone'))->format('d/m/Y h:i A') }}</bdi>
                                </div>
                            @endif
                        </div>
                        <form action="{{ route('admin.ads-balance.check') }}" method="post" class="mt-auto">
                            @csrf
                            <button type="submit" class="btn btn-outline-primary" {{ $isConfigured ? '' : 'disabled' }}>{{ translate('update_now') }}</button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card h-100">
                    <form action="{{ route('admin.ads-balance.record') }}" method="post" class="card-body d-flex flex-column gap-3">
                        @csrf
                        <div>
                            <h3 class="mb-1">{{ translate('after_a_top_up') }}</h3>
                            <p class="mb-0 fs-12">
                                {{ $monitor->isReadFromMeta() ? translate('no_need_to_record_it_the_balance_is_read_from_meta') : translate('write_the_whole_balance_shown_in_meta_not_the_top_up_amount') }}
                            </p>
                        </div>
                        <div class="form-group mb-0">
                            <label class="form-label" for="ads-balance-amount">{{ translate('balance_shown_in_meta') }} ({{ $currency }})</label>
                            <input type="number" class="form-control" name="balance" id="ads-balance-amount"
                                   min="1" step="0.01" required value="{{ old('balance') }}">
                            @error('balance')<div class="text-danger fs-12 mt-1">{{ $message }}</div>@enderror
                        </div>
                        <div class="d-flex justify-content-end mt-auto">
                            <button type="submit" class="btn btn-primary" {{ $isConfigured ? '' : 'disabled' }}>{{ translate('record_the_balance') }}</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="col-12">
                <div class="card">
                    <div class="card-body d-flex flex-column gap-3">
                        <div>
                            <h3 class="mb-1">{{ translate('phone_alerts') }}</h3>
                            <p class="mb-0 fs-12">
                                {{ translate('sent_to_admin_accounts_of_the_delivery_app_only') }}
                                ({{ translate('phones') }}: {{ $adminDevicesCount }})
                            </p>
                        </div>
                        <form action="{{ route('admin.ads-balance.settings') }}" method="post" id="ads-balance-settings" class="row g-3">
                            @csrf
                            <div class="col-md-6">
                                <label class="form-label" for="ads-balance-warning">{{ translate('first_alert_when_the_balance_reaches') }} ({{ $currency }})</label>
                                <input type="number" class="form-control" name="warning_threshold" id="ads-balance-warning"
                                       min="1" step="0.01" required value="{{ old('warning_threshold', $monitor->warning_threshold) }}">
                                @error('warning_threshold')<div class="text-danger fs-12 mt-1">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="ads-balance-urgent">{{ translate('urgent_alert_when_the_balance_reaches') }} ({{ $currency }})</label>
                                <input type="number" class="form-control" name="urgent_threshold" id="ads-balance-urgent"
                                       min="0" step="0.01" required value="{{ old('urgent_threshold', $monitor->urgent_threshold) }}">
                                @error('urgent_threshold')<div class="text-danger fs-12 mt-1">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-12">
                                <label class="d-flex gap-2 align-items-center" for="ads-balance-uses-meta">
                                    <input class="form-check-input flex-shrink-0 m-0" type="checkbox" name="uses_meta_balance" value="1"
                                           id="ads-balance-uses-meta" {{ $monitor->uses_meta_balance ? 'checked' : '' }}>
                                    {{ translate('read_the_balance_from_meta_when_available') }}
                                </label>
                            </div>
                        </form>
                        <div class="d-flex flex-wrap justify-content-end gap-3">
                            <form action="{{ route('admin.ads-balance.test') }}" method="post">
                                @csrf
                                <button type="submit" class="btn btn-outline-primary">{{ translate('send_test_notification') }}</button>
                            </form>
                            <button type="submit" form="ads-balance-settings" class="btn btn-primary">{{ translate('save') }}</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
