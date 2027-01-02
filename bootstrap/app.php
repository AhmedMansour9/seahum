<?php

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\APIGuestMiddleware;
use App\Http\Middleware\APILocalizationMiddleware;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\CustomerMiddleware;
use App\Http\Middleware\DatabaseRefreshMiddleware;
use App\Http\Middleware\DeliveryManAppRoleMiddleware;
use App\Http\Middleware\DeliveryManAuth;
use App\Http\Middleware\DetectMobile;
use App\Http\Middleware\EncryptCookies;
use App\Http\Middleware\GuestMiddleware;
use App\Http\Middleware\InstallationMiddleware;
use App\Http\Middleware\Localization;
use App\Http\Middleware\LogUserBrowsingNavigationMiddleware;
use App\Http\Middleware\MaintenanceModeMiddleware;
use App\Http\Middleware\ModulePermissionMiddleware;
use App\Http\Middleware\PrintStationAuth;
use App\Http\Middleware\RedirectIfAuthenticated;
use App\Http\Middleware\RedirectLegacyStorefrontHost;
use App\Http\Middleware\SellerApiAuthMiddleware;
use App\Http\Middleware\SellerMiddleware;
use App\Http\Middleware\VerifyCsrfToken;
use Illuminate\Auth\Middleware\AuthenticateWithBasicAuth;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\CheckForMaintenanceMode;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\SetCacheHeaders;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
| Asset-path mode for CLI / queue context.
|
| The web entry scripts (public/index.php, index.php) define DOMAIN_POINTED_DIRECTORY
| per deployment *before* requiring this file. Console processes (queue:work,
| schedule:run) never load those entry scripts, so the constant was undefined in
| CLI — and any asset-URL generation off the queue (e.g. a queued notification
| building a product thumbnail URL via dynamicStorage()) fatally errored. Define
| the conventional default here when a web entry hasn't already set it, so CLI
| matches web. Deployments that point the domain at the project root can override
| this by exporting DOMAIN_POINTED_DIRECTORY in the worker environment.
*/
if (! defined('DOMAIN_POINTED_DIRECTORY')) {
    define('DOMAIN_POINTED_DIRECTORY', env('DOMAIN_POINTED_DIRECTORY', 'public'));
}

return Application::configure(basePath: dirname(__DIR__))
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->use([
            TrustProxies::class,
            CheckForMaintenanceMode::class,
            ValidatePostSize::class,
            TrimStrings::class,
            ConvertEmptyStringsToNull::class,
            DatabaseRefreshMiddleware::class,
            HandleCors::class,
        ]);
        $middleware->group('web', [
            RedirectLegacyStorefrontHost::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            VerifyCsrfToken::class,
            SubstituteBindings::class,
            Localization::class,
            DetectMobile::class,
        ]);
        $middleware->group('api', [
            'throttle:3000,1',
            SubstituteBindings::class,
        ]);
        /*
        |--------------------------------------------------------------------------
        | Route Middleware (Aliases)
        |--------------------------------------------------------------------------
        */
        $middleware->alias([
            'auth' => Authenticate::class,
            'auth.basic' => AuthenticateWithBasicAuth::class,
            'bindings' => SubstituteBindings::class,
            'cache.headers' => SetCacheHeaders::class,
            'can' => Authorize::class,
            'guest' => RedirectIfAuthenticated::class,
            'password.confirm' => RequirePassword::class,
            'signed' => ValidateSignature::class,
            'throttle' => ThrottleRequests::class,
            'verified' => EnsureEmailIsVerified::class,
            'admin' => AdminMiddleware::class,
            'seller' => SellerMiddleware::class,
            'customer' => CustomerMiddleware::class,
            'module' => ModulePermissionMiddleware::class,
            'installation-check' => InstallationMiddleware::class,
            'actch' => ActivationCheckMiddleware::class,
            'api_lang' => APILocalizationMiddleware::class,
            'maintenance_mode' => MaintenanceModeMiddleware::class,
            'delivery_man_auth' => DeliveryManAuth::class,
            'delivery_man_role' => DeliveryManAppRoleMiddleware::class,
            'print_station_auth' => PrintStationAuth::class,
            'seller_api_auth' => SellerApiAuthMiddleware::class,
            'guestCheck' => GuestMiddleware::class,
            'apiGuestCheck' => APIGuestMiddleware::class,
            'logUserBrowsingNavigation' => LogUserBrowsingNavigationMiddleware::class,
            'detectMobile' => DetectMobile::class,
        ]);
    })
    ->withSchedule(function (Schedule $schedule) {
        $schedule->command('orders:start-postponed')->dailyAt('00:00')->timezone('Africa/Cairo')->onOneServer();
        $schedule->command('orders:fail-abandoned')->dailyAt('03:00')->timezone('Africa/Cairo')->onOneServer();
        $schedule->command('orders:notify-postponed-due-today')->dailyAt('00:00')->timezone('Africa/Cairo')->onOneServer();
        $schedule->command('orders:notify-admins-open-orders')->cron('0 0,12,18 * * *')->timezone('Africa/Cairo')->onOneServer();
        $schedule->command('orders:remind-to-pack')->cron('0 13-18 * * *')->timezone('Africa/Cairo')->onOneServer();
        $schedule->command('finance:record-recurring-expenses')->dailyAt('00:05')->timezone('Africa/Cairo')->onOneServer();
        $schedule->command('finance:remind-courier-cash')->cron('0 0,20-23 * * *')->timezone('Africa/Cairo')->onOneServer();
        $schedule->command('finance:ask-about-expenses')->dailyAt('21:30')->timezone('Africa/Cairo')->onOneServer();
        $schedule->command('finance:remind-supplier-payments')->dailyAt('11:00')->timezone('Africa/Cairo')->onOneServer();
        $schedule->command('ads:check-balance')->everyFiveMinutes()->withoutOverlapping(expiresAt: 10)->onOneServer();
        $schedule->command('delivery-man-locations:purge')->dailyAt('04:00')->timezone('Africa/Cairo')->onOneServer();
        $schedule->command('orders:return-without-delivery-man-to-packing')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command('orders:notify-admins-late-orders')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command('orders:notify-admins-late-orders --summary')->dailyAt('23:30')->timezone('Africa/Cairo')->onOneServer();
        $schedule->command('orders:resolve-map-links')->everyTwoMinutes()->withoutOverlapping(expiresAt: 10)->onOneServer();
        $schedule->command('orders:send-follow-up-reminders')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command('orders:send-follow-up-reminders --summary')->dailyAt('22:00')->timezone('Africa/Cairo')->onOneServer();
        $schedule->command('app-promotion:refresh-customers')->hourly()->withoutOverlapping()->onOneServer();
        $schedule->command('warehouse:pack-orders-in-stock')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // You can customize exception handling here if needed
    })
    ->create();
