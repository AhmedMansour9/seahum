<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Services\DeliveryManWeeklyBonusService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeliveryManWeeklyBonusTest extends TestCase
{
    private const ENDPOINT = '/api/v2/delivery-man/weekly-bonus';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();
        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'Africa/Cairo'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_week_runs_saturday_to_friday_in_egypt_time(): void
    {
        $token = $this->createDeliveryMan(name: 'Ali', withToken: true);

        $this->getJson(self::ENDPOINT, $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('week_start', '2026-12-05')
            ->assertJsonPath('week_end', '2026-12-11')
            ->assertJsonPath('days_left', 2)
            ->assertJsonPath('bonus_amount', 500)
            ->assertJsonPath('minimum_orders', 30)
            ->assertJsonPath('last_week.week_start', '2026-11-28');
    }

    public function test_standings_rank_qualified_delivery_men_by_points(): void
    {
        $token = $this->createDeliveryMan(name: 'Ali', withToken: true, deliveryManId: $aliId);
        $bassemId = $this->createDeliveryMan(name: 'Bassem');
        $karimId = $this->createDeliveryMan(name: 'Karim');
        $this->createDeliveryMan(name: 'Customer Service', role: DeliveryManAppRole::CustomerService);

        $this->createOrders(count: 34, deliveryManId: $aliId, status: 'delivered', finishedAt: '2026-12-06 10:00:00');
        $this->createOrders(count: 6, deliveryManId: $aliId, status: 'canceled', finishedAt: '2026-12-07 10:00:00');
        $this->createOrders(count: 30, deliveryManId: $bassemId, status: 'delivered', finishedAt: '2026-12-08 10:00:00');
        $this->createOrders(count: 25, deliveryManId: $karimId, status: 'delivered', finishedAt: '2026-12-08 10:00:00');
        $this->createOrders(count: 10, deliveryManId: $aliId, status: 'delivered', finishedAt: '2026-12-04 21:59:00');
        $this->createOrders(count: 3, deliveryManId: $aliId, status: 'out_for_delivery', finishedAt: '2026-12-08 10:00:00');

        $response = $this->getJson(self::ENDPOINT, $this->authHeader($token))->assertOk();

        $response->assertJsonCount(3, 'standings');
        $response->assertJsonPath('standings.0.name', 'Bassem Hassan');
        $response->assertJsonPath('standings.0.rank', 1);
        $response->assertJsonPath('standings.0.points', 30);
        $response->assertJsonPath('standings.1.name', 'Ali Hassan');
        $response->assertJsonPath('standings.1.points', 28);
        $response->assertJsonPath('standings.1.delivered_count', 34);
        $response->assertJsonPath('standings.1.unsuccessful_count', 6);
        $response->assertJsonPath('standings.1.cancellation_rate', 15);
        $response->assertJsonPath('standings.2.name', 'Karim Hassan');
        $response->assertJsonPath('standings.2.rank', null);
        $response->assertJsonPath('standings.2.is_qualified', false);
        $response->assertJsonPath('leader.delivery_man_id', $bassemId);
    }

    public function test_status_history_decides_the_week_an_order_finished_in(): void
    {
        $token = $this->createDeliveryMan(name: 'Ali', withToken: true, deliveryManId: $aliId);
        $orderIds = $this->createOrders(count: 30, deliveryManId: $aliId, status: 'delivered', finishedAt: '2026-12-01 10:00:00');
        DB::table('orders')->whereIn('id', $orderIds)->update(['updated_at' => '2026-12-08 10:00:00']);

        $response = $this->getJson(self::ENDPOINT, $this->authHeader($token))->assertOk();

        $response->assertJsonPath('standings.0.delivered_count', 0);
        $response->assertJsonPath('leader', null);
        $response->assertJsonPath('last_week.winner.delivery_man_id', $aliId);
        $response->assertJsonPath('last_week.winner.points', 30);
    }

    public function test_equal_points_go_to_more_delivered_orders(): void
    {
        $token = $this->createDeliveryMan(name: 'Ali', withToken: true, deliveryManId: $aliId);
        $bassemId = $this->createDeliveryMan(name: 'Bassem');
        $this->createOrders(count: 32, deliveryManId: $aliId, status: 'delivered', finishedAt: '2026-12-06 10:00:00');
        $this->createOrders(count: 2, deliveryManId: $aliId, status: 'returned', finishedAt: '2026-12-06 10:00:00');
        $this->createOrders(count: 30, deliveryManId: $bassemId, status: 'delivered', finishedAt: '2026-12-06 10:00:00');

        $this->getJson(self::ENDPOINT, $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('standings.0.delivery_man_id', $aliId)
            ->assertJsonPath('standings.0.points', 30)
            ->assertJsonPath('standings.1.delivery_man_id', $bassemId)
            ->assertJsonPath('standings.1.rank', 2);
    }

    public function test_admin_can_open_the_leaderboard_but_customer_service_cannot(): void
    {
        $adminToken = $this->createDeliveryMan(name: 'Admin', role: DeliveryManAppRole::Admin, withToken: true);
        $customerServiceToken = $this->createDeliveryMan(name: 'Support', role: DeliveryManAppRole::CustomerService, withToken: true);

        $this->getJson(self::ENDPOINT, $this->authHeader($adminToken))->assertOk();
        $this->getJson(self::ENDPOINT, $this->authHeader($customerServiceToken))->assertForbidden();
    }

    public function test_bonus_amount_and_minimum_orders_follow_the_admin_settings(): void
    {
        DB::table('business_settings')->insert([
            ['type' => DeliveryManWeeklyBonusService::BONUS_AMOUNT_SETTING, 'value' => '750'],
            ['type' => DeliveryManWeeklyBonusService::MINIMUM_ORDERS_SETTING, 'value' => '5'],
        ]);
        $token = $this->createDeliveryMan(name: 'Ali', withToken: true, deliveryManId: $aliId);
        $this->createOrders(count: 5, deliveryManId: $aliId, status: 'delivered', finishedAt: '2026-12-06 10:00:00');

        $this->getJson(self::ENDPOINT, $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('bonus_amount', 750)
            ->assertJsonPath('minimum_orders', 5)
            ->assertJsonPath('leader.delivery_man_id', $aliId);
    }

    /**
     * @return array<string, string>
     */
    private function authHeader(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    private function createDeliveryMan(string $name, DeliveryManAppRole $role = DeliveryManAppRole::DeliveryMan, bool $withToken = false, ?int &$deliveryManId = null): int|string
    {
        $deliveryManId = DB::table('delivery_men')->insertGetId([
            'f_name' => $name,
            'l_name' => 'Hassan',
            'phone' => (string)random_int(100000000, 999999999),
            'is_active' => 1,
            'app_role' => $role->value,
        ]);
        if (!$withToken) {
            return $deliveryManId;
        }

        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $deliveryManId, 'auth_token' => $token]);

        return $token;
    }

    /**
     * Creates finished orders with a status history row at the given Egypt time.
     *
     * @return array<int, int>
     */
    private function createOrders(int $count, int $deliveryManId, string $status, string $finishedAt): array
    {
        $finishedAtAppTime = Carbon::parse($finishedAt, 'Africa/Cairo')->setTimezone(config('app.timezone'));

        return collect(range(1, $count))->map(function () use ($deliveryManId, $status, $finishedAtAppTime) {
            $orderId = DB::table('orders')->insertGetId([
                'order_status' => $status,
                'delivery_man_id' => $deliveryManId,
                'order_type' => 'default_type',
                'created_at' => $finishedAtAppTime,
                'updated_at' => $finishedAtAppTime,
            ]);
            DB::table('order_status_histories')->insert([
                'order_id' => $orderId,
                'user_id' => $deliveryManId,
                'user_type' => 'delivery_man',
                'status' => $status,
                'created_at' => $finishedAtAppTime,
                'updated_at' => $finishedAtAppTime,
            ]);

            return $orderId;
        })->all();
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
            $table->string('f_name')->nullable();
            $table->string('l_name')->nullable();
            $table->string('phone')->nullable();
            $table->string('image')->nullable();
            $table->boolean('is_active')->default(1);
            $table->boolean('is_online')->default(0);
            $table->string('auth_token')->nullable();
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_status')->default('pending');
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->string('order_type')->default('default_type');
            $table->timestamps();
        });
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('order_id');
            $table->bigInteger('user_id');
            $table->string('user_type');
            $table->string('status');
            $table->timestamps();
        });

        foreach ([
            '2026_10_29_002728_create_delivery_man_devices_table.php',
            '2026_11_08_100000_add_app_role_to_delivery_men_table.php',
        ] as $migration) {
            (require base_path('database/migrations/' . $migration))->up();
        }
    }
}
