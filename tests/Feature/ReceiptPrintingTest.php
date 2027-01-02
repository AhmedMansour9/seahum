<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Category;
use App\Models\Order;
use App\Models\PrintStation;
use App\Services\OrderReceiptService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

/**
 * Staff print order receipts from the delivery app on the printer of the office computer, each receipt at most once.
 */
class ReceiptPrintingTest extends TestCase
{
    private const STAFF_URL = '/api/v2/delivery-man/staff/receipt-printing';
    private const STATION_URL = '/api/v2/print-station';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        Storage::fake('public');
        $this->createTables();
    }

    public function test_an_order_printed_from_the_app_reaches_the_computer_once_as_an_arabic_receipt(): void
    {
        $orderId = $this->createOrder();
        DB::table('lucky_wheel_won_gifts')->insert(['name' => 'سلمون مدخن', 'order_id' => $orderId]);
        $categoryId = DB::table('categories')->insertGetId(['name' => 'Caviar']);
        DB::table('products')->insert(['category_id' => $categoryId]);
        DB::table('translations')->insert(['translationable_type' => Category::class, 'translationable_id' => $categoryId, 'locale' => 'eg', 'key' => 'name', 'value' => 'الكافيار']);
        $stationHeader = $this->connectStation();
        $staffHeader = $this->authHeader(DeliveryManAppRole::CustomerService);

        $jobId = $this->postJson(self::STAFF_URL, ['order_ids' => [$orderId]], [...$staffHeader, 'lang' => 'en'])
            ->assertOk()
            ->assertJsonPath('is_online', true)
            ->assertJsonPath('jobs.0.status', 'pending')
            ->json('jobs.0.id');

        $html = $this->claim($stationHeader)->assertJsonPath('job.order_id', $orderId)->json('job.html');
        foreach (['dir="rtl"', 'منى علي', 'جمبري جامبو', 'سلمون مدخن', 'المجموع', 'الشحن', 'الإجمالي', '450', '<svg', 'حمّل تطبيقنا', 'الكافيار'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('window.print', $html);
        $this->claim($stationHeader)->assertJsonPath('job', null);

        $this->postJson(self::STATION_URL . "/jobs/$jobId/result", ['printed' => true], $stationHeader)->assertOk();
        $this->getJson(self::STAFF_URL . "/jobs?ids=$jobId", $staffHeader)->assertJsonPath('jobs.0.status', 'printed');
    }

    public function test_pressing_print_twice_keeps_one_waiting_receipt_but_a_printed_one_can_be_printed_again(): void
    {
        $orderId = $this->createOrder();
        $stationHeader = $this->connectStation();
        $staffHeader = $this->authHeader(DeliveryManAppRole::Admin);
        $print = fn (): int => $this->postJson(self::STAFF_URL, ['order_ids' => [$orderId]], $staffHeader)->assertOk()->json('jobs.0.id');

        $firstJobId = $print();
        $this->assertSame($firstJobId, $print());

        $this->claim($stationHeader);
        $this->assertSame($firstJobId, $print());
        $this->postJson(self::STATION_URL . "/jobs/$firstJobId/result", ['printed' => true], $stationHeader);
        $this->assertNotSame($firstJobId, $print());
    }

    public function test_the_signal_file_changes_when_a_receipt_waits(): void
    {
        $this->connectStation();
        $path = Storage::disk('public')->allFiles('print-signal')[0];
        $before = Storage::disk('public')->get($path);

        $this->postJson(self::STAFF_URL, ['order_ids' => [$this->createOrder()]], $this->authHeader(DeliveryManAppRole::Admin))->assertOk();

        $this->assertNotSame($before, Storage::disk('public')->get($path));
    }

    public function test_a_receipt_with_no_answer_is_reported_and_never_printed_again_by_itself(): void
    {
        $stationHeader = $this->connectStation();
        $staffHeader = $this->authHeader(DeliveryManAppRole::Admin);
        $jobId = $this->postJson(self::STAFF_URL, ['order_ids' => [$this->createOrder()]], $staffHeader)->json('jobs.0.id');
        $this->claim($stationHeader);

        $this->travel(config('receipt_printing.printing_minutes') + 1)->minutes();

        $this->claim($stationHeader)->assertJsonPath('job', null);
        $this->getJson(self::STAFF_URL . "/jobs?ids=$jobId", $staffHeader)
            ->assertJsonPath('jobs.0.status', 'failed')
            ->assertJsonPath('jobs.0.failure_reason', 'not_confirmed');
    }

    public function test_a_receipt_that_waited_too_long_for_the_computer_is_dropped(): void
    {
        $stationHeader = $this->connectStation();
        $staffHeader = $this->authHeader(DeliveryManAppRole::Admin);
        $jobId = $this->postJson(self::STAFF_URL, ['order_ids' => [$this->createOrder()]], $staffHeader)->json('jobs.0.id');

        $this->travel(config('receipt_printing.pending_hours') + 1)->hours();

        $this->getJson(self::STAFF_URL . '/station', $staffHeader)->assertJsonPath('station.is_online', false);
        $this->claim($stationHeader)->assertJsonPath('job', null);
        $this->getJson(self::STAFF_URL . "/jobs?ids=$jobId", $staffHeader)->assertJsonPath('jobs.0.failure_reason', 'expired');
    }

    public function test_the_app_shows_why_the_printer_failed(): void
    {
        $stationHeader = $this->connectStation();
        $staffHeader = $this->authHeader(DeliveryManAppRole::WarehouseSupervisor);
        $jobId = $this->postJson(self::STAFF_URL, ['order_ids' => [$this->createOrder()]], $staffHeader)->json('jobs.0.id');
        $this->claim($stationHeader);

        $this->postJson(self::STATION_URL . "/jobs/$jobId/result", ['printed' => false, 'reason' => 'printer_not_ready'], $stationHeader)->assertOk();

        $this->getJson(self::STAFF_URL . "/jobs?ids=$jobId", $staffHeader)
            ->assertJsonPath('jobs.0.status', 'failed')
            ->assertJsonPath('jobs.0.failure_reason', 'printer_not_ready');
    }

    public function test_an_order_that_cannot_be_prepared_does_not_hold_back_the_next_one(): void
    {
        $stationHeader = $this->connectStation();
        [$brokenId, $goodId] = [$this->createOrder(), $this->createOrder()];
        $this->partialMock(OrderReceiptService::class, function ($mock) use ($brokenId) {
            $mock->shouldReceive('renderReceipt')->andReturnUsing(
                fn (Order $order): string => $order->id === $brokenId ? throw new RuntimeException('broken') : '<html></html>'
            );
        });
        $this->postJson(self::STAFF_URL, ['order_ids' => [$brokenId, $goodId]], $this->authHeader(DeliveryManAppRole::Admin))->assertOk();

        $this->claim($stationHeader)->assertJsonPath('job.order_id', $goodId);
        $this->assertDatabaseHas('print_jobs', ['order_id' => $brokenId, 'status' => 'failed', 'failure_reason' => 'receipt_not_prepared']);
    }

    public function test_printing_needs_a_connected_computer(): void
    {
        $this->postJson(self::STAFF_URL, ['order_ids' => [$this->createOrder()]], $this->authHeader(DeliveryManAppRole::Admin))
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'print_station');
        $this->assertDatabaseCount('print_jobs', 0);
    }

    public function test_a_pairing_code_works_once_and_a_new_computer_replaces_the_old_one(): void
    {
        $oldHeader = $this->connectStation();
        $code = $this->postJson(self::STAFF_URL . '/pairing-code', [], $this->authHeader(DeliveryManAppRole::Admin))->assertOk()->json('code');

        $this->postJson(self::STATION_URL . '/pair', ['code' => $code, 'name' => 'NEW'])->assertOk();
        $this->postJson(self::STATION_URL . '/pair', ['code' => $code, 'name' => 'AGAIN'])->assertNotFound();

        $this->postJson(self::STATION_URL . '/jobs/next', [], $oldHeader)->assertUnauthorized();
        $this->assertSame(['NEW'], PrintStation::pluck('name')->all());
        $this->assertCount(1, Storage::disk('public')->allFiles('print-signal'));
    }

    public function test_an_old_pairing_code_is_refused(): void
    {
        $code = $this->postJson(self::STAFF_URL . '/pairing-code', [], $this->authHeader(DeliveryManAppRole::Admin))->json('code');
        $this->travel(config('receipt_printing.pairing_code_minutes') + 1)->minutes();

        $this->postJson(self::STATION_URL . '/pair', ['code' => $code, 'name' => 'LATE'])->assertNotFound();
    }

    public function test_the_computer_calls_are_closed_without_its_key(): void
    {
        $this->postJson(self::STATION_URL . '/jobs/next')->assertUnauthorized();
        $this->postJson(self::STATION_URL . '/jobs/next', [], ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
    }

    #[TestWith([DeliveryManAppRole::CustomerService])]
    #[TestWith([DeliveryManAppRole::WarehouseSupervisor])]
    public function test_only_an_admin_connects_or_disconnects_the_computer(DeliveryManAppRole $role): void
    {
        $header = $this->authHeader($role);

        $this->postJson(self::STAFF_URL . '/pairing-code', [], $header)->assertForbidden();
        $this->deleteJson(self::STAFF_URL . '/station', [], $header)->assertForbidden();
    }

    public function test_a_delivery_man_cannot_print(): void
    {
        $this->postJson(self::STAFF_URL, ['order_ids' => [$this->createOrder()]], $this->authHeader(DeliveryManAppRole::DeliveryMan))->assertForbidden();
    }

    /**
     * @return array{Authorization: string}
     */
    private function connectStation(): array
    {
        $code = $this->postJson(self::STAFF_URL . '/pairing-code', [], $this->authHeader(DeliveryManAppRole::Admin))->assertOk()->json('code');

        return ['Authorization' => 'Bearer ' . $this->postJson(self::STATION_URL . '/pair', ['code' => $code, 'name' => 'OFFICE'])->assertOk()->json('token')];
    }

    /**
     * @param array{Authorization: string} $stationHeader
     */
    private function claim(array $stationHeader): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::STATION_URL . '/jobs/next', [], $stationHeader)->assertOk();
    }

    /**
     * @return array{Authorization: string}
     */
    private function authHeader(DeliveryManAppRole $role): array
    {
        $accountId = DB::table('delivery_men')->insertGetId(['f_name' => 'Staff', 'app_role' => $role->value]);
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return ['Authorization' => 'Bearer ' . $token];
    }

    private function createOrder(): int
    {
        $orderId = DB::table('orders')->insertGetId([
            'shipping_cost' => 50,
            'payment_method' => 'cash_on_delivery',
            'shipping_address_data' => json_encode(['contact_person_name' => 'منى علي', 'phone' => '01111111111', 'city' => 'القاهرة', 'address' => '12 شارع النصر']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('order_details')->insert(['order_id' => $orderId, 'qty' => 2, 'price' => 200, 'product_details' => json_encode(['name' => 'جمبري جامبو'])]);

        return $orderId;
    }

    private function createTables(): void
    {
        Schema::create('business_settings', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->longText('value')->nullable();
            $table->timestamps();
        });
        Schema::create('currencies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('symbol');
            $table->string('code');
            $table->decimal('exchange_rate')->default(1);
            $table->boolean('status')->default(1);
            $table->timestamps();
        });
        $currencyId = DB::table('currencies')->insertGetId(['name' => 'Egyptian Pound', 'symbol' => 'EGP', 'code' => 'EGP']);
        DB::table('business_settings')->insert(['type' => 'system_default_currency', 'value' => $currencyId]);
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_type')->default('default_type');
            $table->string('order_status')->default('pending');
            $table->string('payment_status')->default('unpaid');
            foreach (['delivery_man_id', 'customer_id'] as $column) {
                $table->unsignedBigInteger($column)->nullable();
            }
            foreach (['order_source', 'external_order_id', 'payment_method', 'order_note', 'shipping_address_data', 'extra_discount_type', 'tax_model'] as $column) {
                $table->text($column)->nullable();
            }
            foreach (['shipping_cost', 'extra_discount', 'discount_amount', 'refer_and_earn_discount', 'is_shipping_free', 'total_tax_amount', 'edit_due_amount', 'edit_return_amount', 'paid_amount'] as $column) {
                $table->decimal($column)->default(0);
            }
            $table->timestamps();
        });
        Schema::create('order_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->integer('qty')->default(1);
            $table->decimal('price')->default(0);
            $table->decimal('discount')->default(0);
            $table->string('variant')->nullable();
            $table->text('product_details')->nullable();
            $table->timestamps();
        });
        Schema::create('storages', function (Blueprint $table) {
            $table->id();
            $table->string('data_type');
            $table->unsignedBigInteger('data_id');
            $table->string('key')->nullable();
            $table->string('value')->nullable();
            $table->timestamps();
        });
        Schema::create('translations', function (Blueprint $table) {
            $table->id();
            $table->string('translationable_type');
            $table->unsignedBigInteger('translationable_id');
            $table->string('locale');
            $table->string('key');
            $table->text('value')->nullable();
        });
        Schema::create('lucky_wheel_won_gifts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->json('name_translations')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
        });
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedTinyInteger('position')->default(0);
            $table->boolean('home_status')->default(1);
            $table->integer('priority')->default(0);
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('category_id');
            $table->boolean('status')->default(1);
        });
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->string('f_name')->nullable();
            $table->string('l_name')->nullable();
            $table->string('auth_token')->nullable();
            $table->string('fcm_token')->nullable();
            $table->string('app_role')->default('delivery_man');
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_10_29_002728_create_delivery_man_devices_table.php'))->up();
        (require base_path('database/migrations/2027_01_02_100000_create_receipt_printing_tables.php'))->up();
    }
}
