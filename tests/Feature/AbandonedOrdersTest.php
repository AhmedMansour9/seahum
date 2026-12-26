<?php

namespace Tests\Feature;

use App\Enums\OrderSource;
use App\Events\OrderStatusEvent;
use App\Models\Order;
use App\Services\OrderContactService;
use App\Services\OrderStatusUpdateService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Open orders nobody did anything with for two weeks become failed to deliver, quietly.
 */
class AbandonedOrdersTest extends TestCase
{
    private const COMMAND = 'orders:fail-abandoned';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_type')->default('default_type');
            $table->string('order_status');
            $table->string('payment_status')->default('unpaid');
            $table->string('order_source')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->string('delivery_type')->nullable();
            $table->date('scheduled_for')->nullable();
            $table->timestamps();
        });
        Schema::create('order_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('delivery_status')->nullable();
            $table->timestamps();
        });
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('user_id');
            $table->string('user_type');
            $table->string('status');
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_11_28_065306_create_order_activity_logs_table.php'))->up();
        Event::fake([OrderStatusEvent::class]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('orders')]
    public function test_only_open_unpaid_orders_untouched_for_two_weeks_fail(array $attributes, bool $isAbandoned): void
    {
        if (isset($attributes['scheduled_in_days'])) {
            $attributes['scheduled_for'] = now()->addDays($attributes['scheduled_in_days'])->toDateString();
        }
        $orderId = $this->createOrder(array_diff_key($attributes, ['scheduled_in_days' => 0, 'updated_days_ago' => 0]), updatedDaysAgo: $attributes['updated_days_ago'] ?? 15);

        $this->artisan(self::COMMAND, ['--dry-run' => true])->assertSuccessful();
        $this->assertNotSame('failed', $attributes['order_status'] ?? null);
        $this->assertDatabaseMissing('orders', ['id' => $orderId, 'order_status' => 'failed']);
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertSame($isAbandoned, Order::findOrFail($orderId)->order_status === 'failed');
        Event::assertNotDispatched(OrderStatusEvent::class);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function orders(): array
    {
        return [
            'pending' => [[], true],
            'confirmed' => [['order_status' => 'confirmed'], true],
            'packed' => [['order_status' => 'processing'], true],
            'out for delivery' => [['order_status' => 'out_for_delivery'], true],
            'its day passed long ago' => [['scheduled_in_days' => -15], true],
            'changed since' => [['updated_days_ago' => 13], false],
            'postponed to a coming day' => [['scheduled_in_days' => 3], false],
            'its day was last week' => [['scheduled_in_days' => -7], false],
            'paid' => [['payment_status' => 'paid'], false],
            'delivered' => [['order_status' => 'delivered'], false],
            'canceled' => [['order_status' => 'canceled'], false],
            'from the cashier' => [['order_type' => 'POS'], false],
        ];
    }

    public function test_an_order_whose_customer_was_contacted_lately_waits(): void
    {
        $orderId = $this->createOrder();
        app(OrderContactService::class)->record(orderId: $orderId, result: 'no_answer', note: null);

        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertSame('pending', Order::findOrFail($orderId)->order_status);
    }

    public function test_store_orders_fail_through_the_store_status_flow_and_one_error_does_not_stop_the_rest(): void
    {
        $brokenOrderId = $this->createOrder(['order_source' => OrderSource::App->value]);
        $nextOrderId = $this->createOrder(['order_source' => OrderSource::Website->value]);
        $this->mock(OrderStatusUpdateService::class, function (MockInterface $mock) use ($brokenOrderId, $nextOrderId) {
            $mock->shouldReceive('updateStatus')->once()->with($brokenOrderId, 'failed', 0, 'admin', false)->andThrow(new \RuntimeException('broken'));
            $mock->shouldReceive('updateStatus')->once()->with($nextOrderId, 'failed', 0, 'admin', false)->andReturn(['status' => 1, 'message' => 'ok']);
        });

        $this->artisan(self::COMMAND)->expectsOutput('1 abandoned orders moved to failed.')->assertSuccessful();
    }

    public function test_the_check_runs_every_night(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command, self::COMMAND));

        $this->assertSame(['0 3 * * *', 'Africa/Cairo'], [$event?->expression, $event?->timezone]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createOrder(array $attributes = [], int $updatedDaysAgo = 15): int
    {
        return DB::table('orders')->insertGetId($attributes + [
            'order_status' => 'pending',
            'order_source' => OrderSource::EasyOrders->value,
            'customer_id' => 9,
            'created_at' => now()->subDays(30),
            'updated_at' => now()->subDays($updatedDaysAgo),
        ]);
    }
}
