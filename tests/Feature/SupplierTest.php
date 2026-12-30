<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\CashMovement;
use App\Models\DeliveryMan;
use App\Services\StaffNotificationService;
use ArrayObject;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Suppliers in the delivery app: purchase invoices, what is paid and owed, and the payment day reminders.
 */
class SupplierTest extends TestCase
{
    private const URL = '/api/v2/delivery-man/staff/finance/';

    private const TODAY = '2026-12-30';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->travelTo(self::TODAY . ' 12:00:00');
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
            $table->string('app_role')->default('delivery_man');
            $table->boolean('is_active')->default(1);
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_type')->default('default_type');
            $table->string('order_status')->default('delivered');
            $table->string('payment_status')->default('unpaid');
            $table->string('payment_method')->nullable();
            $table->string('order_source')->nullable();
            $table->decimal('order_amount', 12, 2)->default(0);
            $table->decimal('shipping_cost', 12, 2)->default(0);
            $table->timestamps();
        });
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('status');
            $table->timestamps();
        });
        foreach (['2026_10_29_002728_create_delivery_man_devices_table', '2026_12_29_110000_create_expenses_tables', '2026_12_30_120000_create_cash_movements_table', '2026_12_30_180000_create_suppliers_tables', '2026_12_30_210000_add_custody_and_expense_receipts'] as $migration) {
            (require base_path("database/migrations/$migration.php"))->up();
        }
    }

    public function test_payments_settle_the_invoices_due_first_and_leave_the_cash_box(): void
    {
        $supplier = $this->addSupplier('Fish market');
        $this->addInvoice($supplier, 1000, dueOn: '2027-01-10');
        $this->addInvoice($supplier, 600, dueOn: '2027-01-02');
        $this->pay($supplier, 700.5, place: 'bank');

        $details = $this->sendAs('GET', "suppliers/$supplier")->assertOk()->json();

        $this->assertEquals([1600, 700.5, 899.5, '2027-01-10'], [$details['invoiced'], $details['paid'], $details['balance'], $details['next_due_on']]);
        $this->assertEquals([600 => 0, 1000 => 899.5], array_column($details['invoices'], 'remaining', 'total'));
        $this->assertEquals([700.5, 'bank', 'Staff'], [$details['payments'][0]['amount'], $details['payments'][0]['place'], $details['payments'][0]['recorded_by']]);
        $cashBox = $this->sendAs('GET', 'cash-box?date_from=' . self::TODAY . '&date_to=' . self::TODAY)->json();
        $this->assertEquals([-700.5, 'supplier_payment', 'Fish market'], [$cashBox['total'], $cashBox['movements'][0]['kind'], $cashBox['movements'][0]['person']]);

        $this->sendAs('DELETE', 'cash-box/movements/' . $details['payments'][0]['id'])->assertOk();
        $this->assertEquals(1600, $this->sendAs('GET', 'suppliers')->json('total_owed'));
    }

    public function test_an_invoice_can_be_paid_partly_on_the_spot(): void
    {
        $supplier = $this->addSupplier('Fish market');
        $this->addInvoice($supplier, 1000, extra: ['paid_amount' => 400, 'place' => 'cash']);

        $this->assertEquals(600, $this->sendAs('GET', 'suppliers')->json('suppliers.0.balance'));
        $this->sendAs('POST', "suppliers/$supplier/invoices", ['total' => 100, 'invoiced_on' => self::TODAY, 'paid_amount' => 50])->assertForbidden();
        $this->sendAs('POST', "suppliers/$supplier/invoices", ['total' => 100, 'invoiced_on' => self::TODAY, 'paid_amount' => 150, 'place' => 'cash'])->assertForbidden();
        $this->assertSame(1, CashMovement::count());
    }

    public function test_the_nearest_payment_day_comes_first_and_an_advance_is_not_owed(): void
    {
        [$noDay, $later, $overdue, $advance] = array_map($this->addSupplier(...), ['No day', 'Later', 'Overdue', 'Advance']);
        $this->addInvoice($noDay, 5000);
        $this->addInvoice($later, 100, dueOn: '2027-01-05');
        $this->addInvoice($overdue, 200, dueOn: '2026-12-29');
        $this->pay($advance, 50);

        $response = $this->sendAs('GET', 'suppliers')->json();

        $this->assertSame(['Overdue', 'Later', 'No day', 'Advance'], array_column($response['suppliers'], 'name'));
        $this->assertSame([true, false, false, false], array_column($response['suppliers'], 'is_overdue'));
        $this->assertEquals([5300, -50], [$response['total_owed'], $response['suppliers'][3]['balance']]);
    }

    public function test_a_supplier_is_edited_and_deleted_only_once_settled(): void
    {
        $supplier = $this->addSupplier('Fish market');
        $this->sendAs('PUT', "suppliers/$supplier", ['name' => 'New name', 'phone' => '0100'])->assertOk();
        $this->addInvoice($supplier, 100);
        $this->sendAs('DELETE', "suppliers/$supplier")->assertForbidden();
        $this->assertSame(['New name', '0100'], [$this->sendAs('GET', 'suppliers')->json('suppliers.0.name'), $this->sendAs('GET', 'suppliers')->json('suppliers.0.phone')]);

        $this->sendAs('DELETE', 'supplier-invoices/' . $this->sendAs('GET', "suppliers/$supplier")->json('invoices.0.id'))->assertOk();
        $this->sendAs('DELETE', "suppliers/$supplier")->assertOk();

        $this->sendAs('GET', 'suppliers')->assertJsonPath('suppliers', []);
    }

    public function test_the_admins_are_reminded_of_late_payments_and_those_of_today_and_tomorrow(): void
    {
        $pushes = $this->recordPushes();
        $admin = DB::table('delivery_men')->insertGetId(['f_name' => 'Admin', 'app_role' => 'admin']);
        DB::table('delivery_men')->insert(['f_name' => 'Service', 'app_role' => 'customer_service']);
        foreach (['Late' => '2026-12-28', 'Today' => self::TODAY, 'Tomorrow' => '2026-12-31', 'Later' => '2027-01-01'] as $name => $dueOn) {
            $suppliers[$name] = DB::table('suppliers')->insertGetId(['name' => $name]);
            DB::table('supplier_invoices')->insert(['supplier_id' => $suppliers[$name], 'total' => 1000, 'invoiced_on' => '2026-12-20', 'due_on' => $dueOn]);
        }

        $this->artisan('finance:remind-supplier-payments')->assertSuccessful();

        $this->assertSame([$admin], array_column($pushes->getArrayCopy(), 'account_id'));
        $this->assertSame(['🧾 ميعاد دفع 3,000 ج.م لـ 3 موردين', 'staff_supplier_payments'], [$pushes[0]['title'], $pushes[0]['type']]);
        $this->assertSame("Late: 1,000 ج.م (متأخر من 28/12)\nToday: 1,000 ج.م (النهارده)\nTomorrow: 1,000 ج.م (بكرة)", $pushes[0]['description']);

        DB::table('cash_movements')->insert(array_map(fn (int $supplierId): array => ['kind' => 'supplier_payment', 'place' => 'cash', 'amount' => -1000, 'moved_on' => self::TODAY, 'supplier_id' => $supplierId], array_values($suppliers)));
        $this->artisan('finance:remind-supplier-payments');
        $this->assertCount(1, $pushes);
    }

    public function test_the_reminder_runs_every_day_at_11_in_cairo(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();
        $event = collect(app(Schedule::class)->events())->sole(fn ($event): bool => str_contains($event->command, 'finance:remind-supplier-payments'));

        $this->assertSame(['0 11 * * *', 'Africa/Cairo'], [$event->expression, $event->timezone]);
    }

    #[TestWith([DeliveryManAppRole::DeliveryMan])]
    #[TestWith([DeliveryManAppRole::CustomerService])]
    #[TestWith([DeliveryManAppRole::WarehouseSupervisor])]
    public function test_suppliers_are_closed_to_other_accounts(DeliveryManAppRole $role): void
    {
        foreach ([['GET', 'suppliers'], ['POST', 'suppliers'], ['GET', 'suppliers/1'], ['PUT', 'suppliers/1'], ['DELETE', 'suppliers/1'], ['POST', 'suppliers/1/invoices'], ['POST', 'suppliers/1/payments'], ['DELETE', 'supplier-invoices/1']] as [$method, $path]) {
            $this->sendAs($method, $path, role: $role)->assertForbidden();
        }
        $this->assertSame(0, DB::table('suppliers')->count());
    }

    private function recordPushes(): ArrayObject
    {
        $pushes = new ArrayObject();
        $service = Mockery::mock(StaffNotificationService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('sendPushNotificationToDeliveryManDevices')
            ->andReturnUsing(function (DeliveryMan $deliveryMan, array $data) use ($pushes): void {
                $pushes[] = ['account_id' => $deliveryMan->id] + $data;
            });
        $this->app->instance(StaffNotificationService::class, $service);

        return $pushes;
    }

    private function addSupplier(string $name): int
    {
        return $this->sendAs('POST', 'suppliers', ['name' => $name])->assertOk()->json('id');
    }

    private function addInvoice(int $supplierId, float $total, ?string $dueOn = null, array $extra = []): void
    {
        $this->sendAs('POST', "suppliers/$supplierId/invoices", ['total' => $total, 'invoiced_on' => '2026-12-20', 'due_on' => $dueOn, ...$extra])->assertOk();
    }

    private function pay(int $supplierId, float $amount, string $place = 'cash'): void
    {
        $this->sendAs('POST', "suppliers/$supplierId/payments", ['amount' => $amount, 'place' => $place, 'paid_on' => self::TODAY])->assertOk();
    }

    private function sendAs(string $method, string $path, array $data = [], DeliveryManAppRole $role = DeliveryManAppRole::Admin): TestResponse
    {
        $accountId = DB::table('delivery_men')->insertGetId(['f_name' => 'Staff', 'app_role' => $role->value]);
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return $this->json($method, self::URL . $path, $data, ['Authorization' => 'Bearer ' . $token]);
    }
}
