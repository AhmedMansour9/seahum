<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\DeliveryManLocation;
use App\Services\DeliveryManLocationService;
use App\Utils\BusinessDay;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeliveryManDayLocationTest extends TestCase
{
    private const RECORD_ENDPOINT = '/api/v2/delivery-man/record-day-location';

    private const ADMIN_ENDPOINT = '/api/v2/delivery-man/staff/delivery-man-location';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();
        $this->withoutMiddleware(ActivationCheckMiddleware::class);
    }

    public function test_today_track_sums_distance_orders_the_path_and_reports_the_last_point(): void
    {
        $deliveryManId = $this->createDeliveryMan('500000010');
        [$startOfDay] = BusinessDay::todayRange();

        // Yesterday must not bleed into today.
        $this->insertPoint($deliveryManId, 30.5, 31.0, $startOfDay->copy()->subHours(2));
        // Three today points a kilometre apart each (0.01 deg latitude ~ 1.112 km).
        $this->insertPoint($deliveryManId, 30.00, 31.0, $startOfDay->copy()->addHours(1));
        $this->insertPoint($deliveryManId, 30.01, 31.0, $startOfDay->copy()->addHours(2));
        $this->insertPoint($deliveryManId, 30.02, 31.0, $startOfDay->copy()->addHours(3));

        $track = app(DeliveryManLocationService::class)->getTodayTrack($deliveryManId);

        $this->assertSame(3, $track['points_count']);
        $this->assertEqualsWithDelta(2.22, $track['distance_km'], 0.05);
        $this->assertCount(3, $track['path']);
        $this->assertSame(30.0, $track['path'][0]['latitude']);
        $this->assertSame(30.02, $track['last_location']['latitude']);
    }

    public function test_track_times_read_in_the_business_timezone(): void
    {
        $deliveryManId = $this->createDeliveryMan('500000011');
        $recordedAt = Carbon::now(config('order_regions.timezone'))->setTime(2, 30);
        $this->insertPoint($deliveryManId, 30.0, 31.0, $recordedAt->copy()->setTimezone(config('app.timezone')));

        $track = app(DeliveryManLocationService::class)->getTodayTrack($deliveryManId);

        $this->assertSame($recordedAt->toDateTimeString(), $track['last_location']['recorded_at']);
        $this->assertSame($recordedAt->toDateTimeString(), $track['path'][0]['recorded_at']);
    }

    public function test_gps_jitter_below_the_threshold_adds_no_distance(): void
    {
        $deliveryManId = $this->createDeliveryMan('500000011');
        [$startOfDay] = BusinessDay::todayRange();

        $this->insertPoint($deliveryManId, 30.000000, 31.0, $startOfDay->copy()->addHour());
        // ~1 metre away: GPS noise, not real movement.
        $this->insertPoint($deliveryManId, 30.000009, 31.0, $startOfDay->copy()->addHours(2));

        $track = app(DeliveryManLocationService::class)->getTodayTrack($deliveryManId);

        $this->assertSame(2, $track['points_count']);
        $this->assertSame(0.0, $track['distance_km']);
    }

    public function test_a_point_with_poor_accuracy_is_ignored_in_the_distance(): void
    {
        $deliveryManId = $this->createDeliveryMan('500000012');
        [$startOfDay] = BusinessDay::todayRange();

        $this->insertPoint($deliveryManId, 30.00, 31.0, $startOfDay->copy()->addHour(), accuracy: 10);
        // A wild spike reported with 300 m accuracy must not inflate the distance.
        $this->insertPoint($deliveryManId, 31.00, 31.0, $startOfDay->copy()->addHours(2), accuracy: 300);
        $this->insertPoint($deliveryManId, 30.02, 31.0, $startOfDay->copy()->addHours(3), accuracy: 10);

        $track = app(DeliveryManLocationService::class)->getTodayTrack($deliveryManId);

        // Distance bridges the two reliable points (~2.22 km), ignoring the spike.
        $this->assertEqualsWithDelta(2.22, $track['distance_km'], 0.05);
    }

    public function test_purge_deletes_points_older_than_the_retention_window(): void
    {
        $deliveryManId = $this->createDeliveryMan('500000013');
        $this->insertPoint($deliveryManId, 30.0, 31.0, now()->subDays(10));
        $this->insertPoint($deliveryManId, 30.0, 31.0, now()->subDay());

        $deleted = app(DeliveryManLocationService::class)->purgeOld(7);

        $this->assertSame(1, $deleted);
        $this->assertSame(1, DeliveryManLocation::query()->count());
    }

    public function test_delivery_man_can_record_a_batch_of_points(): void
    {
        $token = $this->authTokenFor($this->createDeliveryMan('500000014'));
        $now = now();

        $this->postJson(self::RECORD_ENDPOINT, [
            'points' => [
                ['latitude' => 30.0, 'longitude' => 31.0, 'accuracy' => 12.5, 'recorded_at' => $now->copy()->subMinutes(2)->valueOf()],
                ['latitude' => 30.001, 'longitude' => 31.0, 'recorded_at' => $now->copy()->subMinute()->valueOf()],
            ],
        ], $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('stored', 2);

        $this->assertSame(2, DeliveryManLocation::query()->count());
    }

    public function test_recording_requires_at_least_one_point(): void
    {
        $token = $this->authTokenFor($this->createDeliveryMan('500000015'));

        $this->postJson(self::RECORD_ENDPOINT, ['points' => []], $this->authHeader($token))
            ->assertStatus(403)
            ->assertJsonStructure(['errors']);
    }

    public function test_a_future_timestamp_is_clamped_to_now(): void
    {
        $deliveryManId = $this->createDeliveryMan('500000016');
        $token = $this->authTokenFor($deliveryManId);

        $this->postJson(self::RECORD_ENDPOINT, [
            'points' => [['latitude' => 30.0, 'longitude' => 31.0, 'recorded_at' => now()->addYears(5)->valueOf()]],
        ], $this->authHeader($token))->assertOk();

        $this->assertTrue(DeliveryManLocation::query()->first()->recorded_at->lessThanOrEqualTo(now()->addMinute()));
    }

    public function test_admin_reads_a_delivery_mans_today_track(): void
    {
        $adminToken = $this->authTokenFor($this->createDeliveryMan('500000017', DeliveryManAppRole::Admin));
        $deliveryManId = $this->createDeliveryMan('500000018', isOnline: true);
        [$startOfDay] = BusinessDay::todayRange();
        $this->insertPoint($deliveryManId, 30.00, 31.0, $startOfDay->copy()->addHour());
        $this->insertPoint($deliveryManId, 30.01, 31.0, $startOfDay->copy()->addHours(2));

        $this->getJson(self::ADMIN_ENDPOINT."?delivery_man_id={$deliveryManId}", $this->authHeader($adminToken))
            ->assertOk()
            ->assertJsonPath('points_count', 2)
            ->assertJsonPath('delivery_man.id', $deliveryManId)
            ->assertJsonPath('delivery_man.is_online', true)
            ->assertJsonPath('last_location.latitude', 30.01);
    }

    public function test_non_admin_staff_and_delivery_men_cannot_read_the_track(): void
    {
        $deliveryManId = $this->createDeliveryMan('500000019');

        $deliveryManToken = $this->authTokenFor($this->createDeliveryMan('500000020'));
        $this->getJson(self::ADMIN_ENDPOINT."?delivery_man_id={$deliveryManId}", $this->authHeader($deliveryManToken))
            ->assertForbidden();

        $customerServiceToken = $this->authTokenFor($this->createDeliveryMan('500000021', DeliveryManAppRole::CustomerService));
        $this->getJson(self::ADMIN_ENDPOINT."?delivery_man_id={$deliveryManId}", $this->authHeader($customerServiceToken))
            ->assertForbidden();
    }

    private function authHeader(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    private function authTokenFor(int $deliveryManId): string
    {
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $deliveryManId, 'auth_token' => $token]);

        return $token;
    }

    private function createDeliveryMan(string $phone, DeliveryManAppRole $role = DeliveryManAppRole::DeliveryMan, bool $isOnline = false): int
    {
        return DB::table('delivery_men')->insertGetId([
            'f_name' => 'Omar',
            'l_name' => 'Hassan',
            'country_code' => '+20',
            'phone' => $phone,
            'is_active' => 1,
            'is_online' => $isOnline ? 1 : 0,
            'app_role' => $role->value,
        ]);
    }

    private function insertPoint(int $deliveryManId, float $lat, float $lng, Carbon $recordedAt, ?float $accuracy = 10.0): void
    {
        DB::table('delivery_man_locations')->insert([
            'delivery_man_id' => $deliveryManId,
            'latitude' => $lat,
            'longitude' => $lng,
            'accuracy' => $accuracy,
            'recorded_at' => $recordedAt,
            'created_at' => now(),
            'updated_at' => now(),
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
        Schema::create('storages', function (Blueprint $table) {
            $table->id();
            $table->string('data_type');
            $table->string('data_id', 100)->index();
            $table->string('key')->nullable();
            $table->string('value')->nullable();
            $table->timestamps();
        });
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->string('f_name')->nullable();
            $table->string('l_name')->nullable();
            $table->string('country_code')->nullable();
            $table->string('phone')->nullable();
            $table->boolean('is_active')->default(1);
            $table->boolean('is_online')->default(0);
            $table->string('app_role')->nullable();
            $table->timestamps();
        });
        Schema::create('delivery_man_devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('delivery_man_id');
            $table->string('auth_token')->nullable();
            $table->timestamps();
        });
        Schema::create('delivery_man_locations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('delivery_man_id');
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->float('accuracy')->nullable();
            $table->dateTime('recorded_at');
            $table->timestamps();
            $table->index(['delivery_man_id', 'recorded_at']);
        });
    }
}
