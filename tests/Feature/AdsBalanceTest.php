<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Admin;
use App\Models\AdsBalanceMonitor;
use App\Services\AdsBalanceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdsBalanceTest extends TestCase
{
    private const APP_ENDPOINT = '/api/v2/delivery-man/staff/ads-balance';

    private float $amountSpent = 5000;
    private ?string $fundingText = null;
    private ?string $metaError = null;
    private bool $isPushAccepted = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        config(['meta_ads' => ['access_token' => 'read-token', 'account_id' => 'act_123', 'api_base_url' => 'https://graph.facebook.com/v25.0']]);
        $this->createTables();
        $this->fakeMetaAndFirebase();
    }

    public function test_each_level_is_pushed_once_as_the_balance_drops(): void
    {
        $this->createAccount(role: DeliveryManAppRole::Admin);
        $this->recordBalance(balance: 1000);

        $this->checkAfterSpending(total: 5699);
        $this->assertSame([], $this->pushedTitles());

        foreach ([5700, 5750, 5800, 5900, 5950, 5999.5, 6500] as $total) {
            $this->checkAfterSpending(total: $total);
        }

        $this->assertSame([
            'رصيد الإعلانات قرب يخلص: فاضل 300 ج.م',
            'اشحن رصيد الإعلانات دلوقتي: فاضل 200 ج.م',
            'اشحن رصيد الإعلانات دلوقتي: فاضل 100 ج.م',
            'رصيد الإعلانات خلص',
        ], $this->pushedTitles());
        $this->assertSame(0.0, AdsBalanceMonitor::sole()->getRemainingBalance());
    }

    public function test_a_drop_past_several_alerts_at_once_is_pushed_once(): void
    {
        $this->createAccount(role: DeliveryManAppRole::Admin);
        $this->recordBalance(balance: 1000);
        $this->checkAfterSpending(total: 5950);

        $this->assertSame(['اشحن رصيد الإعلانات دلوقتي: فاضل 50 ج.م'], $this->pushedTitles());
    }

    public function test_a_top_up_read_from_meta_restarts_the_alerts(): void
    {
        $this->createAccount(role: DeliveryManAppRole::Admin);
        foreach (['250.00', '-3.00', '900.00', '250.00'] as $balance) {
            $this->fundingText = "Available balance (E£$balance EGP)";
            $this->artisan('ads:check-balance')->assertSuccessful();
        }

        $this->assertSame([
            'رصيد الإعلانات قرب يخلص: فاضل 250 ج.م',
            'رصيد الإعلانات خلص',
            'رصيد الإعلانات قرب يخلص: فاضل 250 ج.م',
        ], $this->pushedTitles());
    }

    public function test_recording_a_top_up_restarts_the_count_and_the_alerts(): void
    {
        $this->createAccount(role: DeliveryManAppRole::Admin);
        $this->recordBalance(balance: 1000);
        $this->checkAfterSpending(total: 5900);

        $this->recordBalance(balance: 1100);
        $this->assertSame(1100.0, AdsBalanceMonitor::sole()->getRemainingBalance());
        $this->checkAfterSpending(total: 6750);

        $this->assertCount(2, $this->pushedTitles());
    }

    public function test_only_active_admin_accounts_receive_the_alert(): void
    {
        $this->createAccount(role: DeliveryManAppRole::Admin, fcmToken: 'admin-phone');
        $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $this->createAccount(role: DeliveryManAppRole::DeliveryMan);
        $this->createAccount(role: DeliveryManAppRole::Admin, isActive: false);
        $this->recordBalance(balance: 1000);

        $this->checkAfterSpending(total: 5700);

        $this->assertSame(['admin-phone'], $this->pushes()->map(fn (Request $request) => $request['message']['token'])->all());
        $this->assertSame(['priority' => 'high', 'notification' => ['channel_id' => 'seahum_delivery']], $this->pushes()->first()['message']['android']);
    }

    public function test_an_alert_that_reached_no_phone_is_sent_again_on_the_next_check(): void
    {
        $this->createAccount(role: DeliveryManAppRole::Admin);
        $this->recordBalance(balance: 1000);
        $this->isPushAccepted = false;
        $this->checkAfterSpending(total: 5750);

        $this->isPushAccepted = true;
        $this->checkAfterSpending(total: 5750);
        $this->checkAfterSpending(total: 5750);

        $this->assertCount(2, $this->pushedTitles());
    }

    public function test_balance_reported_by_meta_is_used_without_recording_it(): void
    {
        $this->createAccount(role: DeliveryManAppRole::Admin);
        $this->fundingText = 'Available balance (E£1,234.50 EGP)';
        $this->artisan('ads:check-balance')->assertSuccessful();
        $this->assertSame(1234.5, AdsBalanceMonitor::sole()->getRemainingBalance());

        $this->fundingText = 'Available balance (E£250.00 EGP)';
        $this->artisan('ads:check-balance')->assertSuccessful();

        $this->assertSame(['رصيد الإعلانات قرب يخلص: فاضل 250 ج.م'], $this->pushedTitles());
    }

    public function test_a_card_number_is_not_taken_for_a_balance(): void
    {
        $this->fundingText = 'VISA *1234';

        $this->artisan('ads:check-balance')->assertSuccessful();

        $this->assertNull(AdsBalanceMonitor::sole()->getRemainingBalance());
    }

    public function test_hours_left_follow_the_recent_spending_pace(): void
    {
        $this->recordBalance(balance: 1000);
        $this->travel(30)->minutes();
        $this->checkAfterSpending(total: 5200);

        $this->assertEqualsWithDelta(2.0, AdsBalanceMonitor::sole()->getHoursLeft(), 0.01);
    }

    public function test_admins_are_told_once_a_day_after_three_failed_checks(): void
    {
        $this->createAccount(role: DeliveryManAppRole::Admin);
        $this->metaError = 'Error validating access token';

        $this->artisan('ads:check-balance')->assertFailed();
        $this->artisan('ads:check-balance')->assertFailed();
        $this->assertSame([], $this->pushedTitles());

        $this->artisan('ads:check-balance')->assertFailed();
        $this->artisan('ads:check-balance')->assertFailed();
        $this->assertSame(['متابعة رصيد الإعلانات واقفة'], $this->pushedTitles());

        $this->metaError = null;
        $this->artisan('ads:check-balance')->assertSuccessful();
        $this->assertNull(AdsBalanceMonitor::sole()->last_error);
    }

    public function test_nothing_is_requested_while_the_ad_account_is_not_configured(): void
    {
        config(['meta_ads.access_token' => null]);

        $this->artisan('ads:check-balance')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_the_token_is_never_put_in_the_url(): void
    {
        $this->artisan('ads:check-balance')->assertSuccessful();

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/act_123?')
            && !str_contains($request->url(), 'read-token')
            && $request->hasHeader('Authorization', 'Bearer read-token'));
    }

    public function test_admin_records_the_balance_and_changes_the_alerts(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin, 'admin')->post(route('admin.ads-balance.record'), ['balance' => '1500.50'])
            ->assertRedirect(route('admin.ads-balance.index'));
        $this->actingAs($admin, 'admin')->post(route('admin.ads-balance.settings'), ['alert_thresholds' => [100, 700, 0, 300]])
            ->assertRedirect(route('admin.ads-balance.index'));

        $monitor = AdsBalanceMonitor::sole();
        $this->assertSame([1500.5, 5000.0], [$monitor->recorded_balance, $monitor->recorded_spent]);
        $this->assertEquals([[700, 300, 100, 0], false], [$monitor->alert_thresholds, $monitor->uses_meta_balance]);
    }

    public function test_the_balance_is_not_recorded_when_meta_does_not_answer(): void
    {
        $this->metaError = 'Error validating access token';

        $this->actingAs($this->createAdmin(), 'admin')->post(route('admin.ads-balance.record'), ['balance' => 1000])
            ->assertRedirect(route('admin.ads-balance.index'));

        $this->assertDatabaseMissing('ads_balance_monitors', ['recorded_balance' => 1000]);
    }

    #[TestWith(['record', ['balance' => 0], 'balance'])]
    #[TestWith(['record', ['balance' => 'abc'], 'balance'])]
    #[TestWith(['settings', ['alert_thresholds' => [300, 200, 200, 0]], 'alert_thresholds.1'])]
    #[TestWith(['settings', ['alert_thresholds' => [300, 200]], 'alert_thresholds'])]
    public function test_invalid_input_is_rejected(string $action, array $payload, string $invalidField): void
    {
        $this->actingAs($this->createAdmin(), 'admin')
            ->post(route('admin.ads-balance.' . $action), $payload)
            ->assertSessionHasErrors($invalidField);
    }

    public function test_the_page_is_closed_to_guests_and_to_admins_without_marketing_access(): void
    {
        $this->post(route('admin.ads-balance.record'), ['balance' => 1000])->assertNotFound();

        $this->actingAs($this->createAdmin(adminRoleId: 2, moduleAccess: ['orders']), 'admin')
            ->post(route('admin.ads-balance.record'), ['balance' => 1000])
            ->assertRedirect(route('admin.dashboard.index'));

        $this->assertDatabaseCount('ads_balance_monitors', 0);
    }

    public function test_an_admin_follows_the_balance_from_the_delivery_app(): void
    {
        $headers = $this->signInToDeliveryApp(role: DeliveryManAppRole::Admin);

        $this->getJson(self::APP_ENDPOINT, $headers)->assertOk()
            ->assertJsonPath('is_connected', true)
            ->assertJsonPath('remaining', null)
            ->assertJsonPath('alert_thresholds', [300, 200, 100, 0]);
        $this->postJson(self::APP_ENDPOINT . '/record', ['balance' => 1000], $headers)->assertOk()
            ->assertJsonPath('remaining', 1000)
            ->assertJsonPath('level', 'normal');

        $this->amountSpent = 5850;
        $this->postJson(self::APP_ENDPOINT . '/check', [], $headers)->assertOk()
            ->assertJsonPath('remaining', 150)
            ->assertJsonPath('level', 'urgent')
            ->assertJsonPath('currency', 'ج.م')
            ->assertJsonPath('error', null);
        $this->postJson(self::APP_ENDPOINT . '/test', [], $headers)->assertOk();
        $this->assertSame('تجربة تنبيه رصيد الإعلانات', last($this->pushedTitles()));
    }

    public function test_the_delivery_app_is_told_why_an_action_failed(): void
    {
        $headers = $this->signInToDeliveryApp(role: DeliveryManAppRole::Admin);
        $this->postJson(self::APP_ENDPOINT . '/record', ['balance' => 0], $headers)->assertForbidden();

        $this->isPushAccepted = false;
        $this->postJson(self::APP_ENDPOINT . '/test', [], $headers)->assertConflict();

        $this->metaError = 'Error validating access token';
        $response = $this->postJson(self::APP_ENDPOINT . '/record', ['balance' => 1000], $headers)->assertConflict();
        $this->assertStringContainsString('Error validating access token', $response->json('errors.0.message'));
        $this->assertDatabaseMissing('ads_balance_monitors', ['recorded_balance' => 1000]);

        config(['meta_ads.access_token' => null]);
        $this->postJson(self::APP_ENDPOINT . '/check', [], $headers)->assertConflict();
    }

    #[TestWith([DeliveryManAppRole::CustomerService])]
    #[TestWith([DeliveryManAppRole::DeliveryMan])]
    public function test_the_balance_is_closed_to_other_delivery_app_accounts(DeliveryManAppRole $role): void
    {
        $headers = $this->signInToDeliveryApp(role: $role);

        $this->getJson(self::APP_ENDPOINT, $headers)->assertForbidden()->assertJsonMissingPath('remaining');
        $this->postJson(self::APP_ENDPOINT . '/record', ['balance' => 1000], $headers)->assertForbidden();
        $this->assertDatabaseCount('ads_balance_monitors', 0);
    }

    /**
     * @return array<string, string>
     */
    private function signInToDeliveryApp(DeliveryManAppRole $role): array
    {
        $token = Str::random(50);
        $this->createAccount(role: $role);
        DB::table('delivery_man_devices')->update(['auth_token' => $token]);

        return ['Authorization' => 'Bearer ' . $token];
    }

    private function recordBalance(float $balance): void
    {
        app(AdsBalanceService::class)->recordBalance(balance: $balance);
    }

    private function checkAfterSpending(float $total): void
    {
        $this->amountSpent = $total;
        $this->artisan('ads:check-balance')->assertSuccessful();
    }

    private function pushes(): Collection
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), 'fcm.googleapis.com'))->map(fn (array $pair) => $pair[0])->values();
    }

    private function pushedTitles(): array
    {
        return $this->pushes()->map(fn (Request $request) => $request['message']['notification']['title'])->all();
    }

    private function fakeMetaAndFirebase(): void
    {
        DB::table('business_settings')->insert([
            'type' => 'push_notification_key',
            'value' => json_encode(['project_id' => 'sea-hum', 'client_email' => 'push@example.com', 'private_key' => 'unused']),
        ]);
        clearWebConfigCacheKeys();
        Cache::put('fcm_access_token_' . md5('push@example.com'), 'fcm-token', 3300);

        Http::preventStrayRequests();
        Http::fake([
            'graph.facebook.com/*' => function (Request $request) {
                if ($this->metaError) {
                    return Http::response(['error' => ['message' => $this->metaError]], 400);
                }
                if (str_contains($request->url(), 'funding_source_details')) {
                    return $this->fundingText
                        ? Http::response(['funding_source_details' => ['display_string' => $this->fundingText]])
                        : Http::response(['error' => ['message' => 'Missing permission']], 403);
                }

                return Http::response(['amount_spent' => (string)(int)round($this->amountSpent * 100), 'currency' => 'EGP']);
            },
            'fcm.googleapis.com/*' => fn () => $this->isPushAccepted
                ? Http::response(['name' => 'projects/sea-hum/messages/1'])
                : Http::response(['error' => ['status' => 'UNAVAILABLE']], 503),
        ]);
    }

    private function createAccount(DeliveryManAppRole $role, bool $isActive = true, ?string $fcmToken = null): void
    {
        $accountId = DB::table('delivery_men')->insertGetId(['is_active' => $isActive ? 1 : 0, 'app_role' => $role->value]);
        DB::table('delivery_man_devices')->insert([
            'delivery_man_id' => $accountId,
            'auth_token' => 'session-' . $accountId,
            'fcm_token' => $fcmToken ?? 'phone-' . $accountId,
        ]);
    }

    private function createAdmin(int $adminRoleId = 1, array $moduleAccess = []): Admin
    {
        DB::table('admin_roles')->insert(['id' => $adminRoleId, 'name' => 'Role', 'module_access' => json_encode($moduleAccess), 'status' => 1]);

        return Admin::forceCreate(['name' => 'Admin', 'email' => 'admin@example.com', 'admin_role_id' => $adminRoleId, 'status' => 1]);
    }

    private function createTables(): void
    {
        Schema::create('business_settings', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->longText('value')->nullable();
            $table->timestamps();
        });
        Schema::create('storages', function (Blueprint $table) {
            $table->id();
            $table->string('data_type');
            $table->unsignedBigInteger('data_id');
            $table->string('key')->nullable();
            $table->string('value')->nullable();
        });
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->boolean('is_active')->default(1);
            $table->string('app_role')->default(DeliveryManAppRole::DeliveryMan->value);
            $table->timestamps();
        });
        Schema::create('delivery_man_devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('delivery_man_id');
            $table->string('auth_token');
            $table->string('fcm_token')->nullable();
            $table->timestamps();
        });
        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('image')->nullable();
            $table->unsignedBigInteger('admin_role_id')->default(1);
            $table->boolean('status')->default(1);
            $table->timestamps();
        });
        Schema::create('admin_roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->text('module_access')->nullable();
            $table->boolean('status')->default(1);
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_12_28_100000_create_ads_balance_monitors_table.php'))->up();
        (require base_path('database/migrations/2026_12_29_100000_add_alert_thresholds_to_ads_balance_monitors_table.php'))->up();
    }
}
