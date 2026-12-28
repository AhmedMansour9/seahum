<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdsStatisticsTest extends TestCase
{
    private const ENDPOINT = '/api/v2/delivery-man/staff/ads-balance/statistics';

    private ?string $metaError = null;
    private array $accountRows = [];
    private array $dailyRows = [];
    private array $campaignRows = [];
    private array $activeCampaigns = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        config(['meta_ads' => ['access_token' => 'read-token', 'account_id' => '123', 'api_base_url' => 'https://graph.facebook.com/v25.0']]);
        $this->createTables();
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => fn (Request $request) => $this->answerAsMeta($request)]);
    }

    public function test_a_result_meta_reports_under_several_names_is_counted_once(): void
    {
        $this->accountRows = [[
            'spend' => '1000.50', 'impressions' => '50000', 'reach' => '40000', 'frequency' => '1.25', 'cpm' => '20.01',
            'inline_link_clicks' => '500', 'inline_link_click_ctr' => '1.0', 'cost_per_inline_link_click' => '2.001',
            'actions' => [
                ['action_type' => 'purchase', 'value' => '10'],
                ['action_type' => 'omni_purchase', 'value' => '10'],
                ['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '10'],
                ['action_type' => 'landing_page_view', 'value' => '300'],
                ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '20'],
            ],
            'action_values' => [['action_type' => 'purchase', 'value' => '5002.5']],
        ]];

        $this->getStatistics()->assertOk()
            ->assertJsonPath('ads.spend', 1000.5)
            ->assertJsonPath('ads.purchases', 10)
            ->assertJsonPath('ads.cost_per_purchase', 100.05)
            ->assertJsonPath('ads.return_on_spend', 5)
            ->assertJsonPath('ads.conversations', 20)
            ->assertJsonPath('ads.landing_page_views', 300)
            ->assertJsonPath('ads.link_clicks', 500);
    }

    public function test_a_period_without_ads_has_no_costs_instead_of_failing(): void
    {
        $this->getStatistics()->assertOk()
            ->assertJsonPath('ads.spend', 0)
            ->assertJsonPath('ads.cost_per_purchase', null)
            ->assertJsonPath('ads.return_on_spend', null)
            ->assertJsonPath('campaigns', [])
            ->assertJsonPath('orders.cost_per_order', null);
    }

    public function test_the_chart_has_every_day_even_the_ones_meta_leaves_out(): void
    {
        $this->dailyRows = [['date_start' => '2026-12-28', 'spend' => '700', 'actions' => [['action_type' => 'purchase', 'value' => '4']]]];

        $daily = $this->getStatistics(dateFrom: '2026-12-29', dateTo: '2026-12-29')->assertOk()->json('daily');

        $this->assertSame(['2026-12-23', '2026-12-29'], [$daily[0]['date'], last($daily)['date']]);
        $this->assertCount(7, $daily);
        $this->assertEquals(['date' => '2026-12-28', 'spend' => 700, 'purchases' => 4], $daily[5]);
        $this->assertEquals(0, $daily[6]['spend']);
        $this->assertCount(31, $this->getStatistics(dateFrom: '2026-10-01', dateTo: '2026-12-29')->json('daily'));
    }

    public function test_campaigns_are_ordered_by_spending_and_running_ones_with_no_spending_are_listed(): void
    {
        $this->campaignRows = [
            ['campaign_id' => '1', 'campaign_name' => 'Stopped', 'spend' => '50'],
            ['campaign_id' => '2', 'campaign_name' => 'Best', 'spend' => '300', 'actions' => [['action_type' => 'purchase', 'value' => '3']]],
        ];
        $this->activeCampaigns = [['id' => '2', 'name' => 'Best'], ['id' => '3', 'name' => 'Running without spending']];

        $campaigns = collect($this->getStatistics()->assertOk()->json('campaigns'));

        $this->assertSame(['Best', 'Stopped', 'Running without spending'], $campaigns->pluck('name')->all());
        $this->assertSame([true, false, true], $campaigns->pluck('is_active')->all());
        $this->assertEquals(100, $campaigns[0]['cost_per_purchase']);
    }

    public function test_orders_of_the_period_are_counted_by_source_and_lost_ones_bring_no_money(): void
    {
        $this->accountRows = [['spend' => '300']];
        $this->createOrder(['order_source' => 'easy_orders', 'order_amount' => 200, 'shipping_cost' => 50, 'order_status' => 'delivered']);
        $this->createOrder(['order_source' => 'app', 'order_amount' => 400, 'shipping_cost' => 50]);
        $this->createOrder(['order_source' => 'app', 'order_status' => 'canceled']);
        $this->createOrder(['created_at' => '2026-12-27 23:59:59']);
        $this->createOrder(['order_type' => 'POS']);

        $orders = $this->getStatistics()->assertOk()->json('orders');

        $this->assertEquals([3, 1, 1, 650, 150], [$orders['placed'], $orders['lost'], $orders['delivered'], $orders['amount'], $orders['cost_per_order']]);
        $this->assertSame(['app' => 2, 'easy_orders' => 1, 'website' => 0, 'manual' => 0], collect($orders['sources'])->pluck('count', 'source')->all());
    }

    public function test_the_app_is_told_why_the_statistics_are_missing(): void
    {
        $this->metaError = 'Error validating access token';
        $this->getStatistics()->assertConflict()->assertJsonPath('errors.0.message', 'Error validating access token');

        $this->metaError = null;
        $this->getStatistics()->assertOk();
    }

    public function test_an_end_before_the_start_is_rejected(): void
    {
        $this->getStatistics(dateFrom: '2026-12-29', dateTo: '2026-12-28')->assertForbidden();
        Http::assertNothingSent();
    }

    #[TestWith([DeliveryManAppRole::CustomerService])]
    #[TestWith([DeliveryManAppRole::DeliveryMan])]
    public function test_the_statistics_are_closed_to_other_accounts(DeliveryManAppRole $role): void
    {
        $this->getStatistics(role: $role)->assertForbidden()->assertJsonMissingPath('ads');
        Http::assertNothingSent();
    }

    private function getStatistics(string $dateFrom = '2026-12-28', string $dateTo = '2026-12-29', DeliveryManAppRole $role = DeliveryManAppRole::Admin): TestResponse
    {
        $token = Str::random(50);
        $accountId = DB::table('delivery_men')->insertGetId(['is_active' => 1, 'app_role' => $role->value]);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return $this->getJson(self::ENDPOINT . "?date_from=$dateFrom&date_to=$dateTo", ['Authorization' => 'Bearer ' . $token]);
    }

    private function answerAsMeta(Request $request): mixed
    {
        if ($this->metaError) {
            return Http::response(['error' => ['message' => $this->metaError]], 400);
        }

        return Http::response(['data' => match (true) {
            str_contains($request->url(), '/act_123/campaigns') => $this->activeCampaigns,
            $request['level'] === 'campaign' => $this->campaignRows,
            isset($request['time_increment']) => $this->dailyRows,
            default => $this->accountRows,
        }]);
    }

    private function createOrder(array $order): void
    {
        DB::table('orders')->insert([
            'order_type' => 'default_type', 'order_status' => 'pending', 'order_source' => 'app',
            'order_amount' => 100, 'shipping_cost' => 0, 'created_at' => '2026-12-28 12:00:00', ...$order,
        ]);
    }

    private function createTables(): void
    {
        Schema::create('business_settings', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->longText('value')->nullable();
            $table->timestamps();
        });
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->boolean('is_active')->default(1);
            $table->string('app_role');
            $table->timestamps();
        });
        Schema::create('delivery_man_devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('delivery_man_id');
            $table->string('auth_token');
            $table->string('fcm_token')->nullable();
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_type');
            $table->string('order_status');
            $table->string('order_source');
            $table->decimal('order_amount', 40, 20);
            $table->decimal('shipping_cost', 40, 20);
            $table->timestamps();
        });
    }
}
