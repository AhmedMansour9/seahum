<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\CashMovement;
use App\Models\DeliveryMan;
use App\Models\Expense;
use App\Models\ExpenseReceipt;
use App\Services\StaffNotificationService;
use ArrayObject;
use Illuminate\Http\UploadedFile;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Quick expenses of the delivery app: the custody of each admin, waiting receipts and the evening question.
 */
class QuickExpenseTest extends TestCase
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
            $table->unsignedBigInteger('delivery_man_id')->nullable();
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

    public function test_a_custody_is_given_spent_and_returned_without_changing_the_total(): void
    {
        $holder = $this->createAdmin('Moursy');
        $this->sendAs($holder, 'POST', 'cash-box/movements', ['kind' => 'deposit', 'place' => 'cash', 'amount' => 5000, 'moved_on' => self::TODAY])->assertOk();

        $this->moveCustody($holder, 'give', 2000)->assertOk();
        $this->assertEquals([5000, 3000, 2000], $this->getMoney($holder));

        $this->spend($holder, ['amount' => 450]);
        $this->assertEquals([4550, 3000, 1550], $this->getMoney($holder));

        $this->moveCustody($holder, 'return', 1550.5)->assertForbidden();
        $this->moveCustody($holder, 'return', 1550)->assertOk();
        $this->assertEquals([4550, 4550, 0], $this->getMoney($holder));
    }

    public function test_an_expense_leaves_the_custody_of_whoever_recorded_it(): void
    {
        [$moursy, $ahmed] = [$this->createAdmin('Moursy'), $this->createAdmin('Ahmed')];
        $this->moveCustody($moursy, 'give', 1000);
        $this->moveCustody($ahmed, 'give', 500);

        $this->spend($ahmed, ['amount' => 600]);

        $cashBox = $this->getCashBox($moursy);
        $this->assertEquals([['id' => $moursy, 'name' => 'Moursy', 'amount' => 1000], ['id' => $ahmed, 'name' => 'Ahmed', 'amount' => -100]], $cashBox['custodies']);
        $this->assertSame('Ahmed', collect($cashBox['movements'])->firstWhere('kind', 'expense')['custody_of']);
    }

    public function test_the_cash_of_a_delivery_man_can_go_to_the_custody_of_whoever_receives_it(): void
    {
        $holder = $this->createAdmin('Moursy');
        $courier = DB::table('delivery_men')->insertGetId(['f_name' => 'Karim']);
        $order = DB::table('orders')->insertGetId(['delivery_man_id' => $courier, 'order_amount' => 900, 'updated_at' => self::TODAY . ' 10:00:00']);
        DB::table('order_status_histories')->insert(['order_id' => $order, 'status' => 'delivered', 'created_at' => self::TODAY . ' 10:00:00']);

        $this->sendAs($holder, 'POST', 'cash-box/handovers', ['delivery_man_id' => $courier, 'day' => self::TODAY, 'amount' => 900, 'place' => 'custody'])->assertOk();

        $this->assertEquals([900, 0, 900], $this->getMoney($holder));
    }

    public function test_a_custody_is_for_admins_and_not_a_place_for_other_money(): void
    {
        $holder = $this->createAdmin('Moursy');
        $courier = DB::table('delivery_men')->insertGetId(['f_name' => 'Karim']);

        $this->moveCustody($courier, 'give', 100, sender: $holder)->assertForbidden();
        $this->sendAs($holder, 'POST', 'cash-box/movements', ['kind' => 'deposit', 'place' => 'custody', 'amount' => 100, 'moved_on' => self::TODAY])->assertForbidden();
        $this->sendAs($holder, 'POST', 'expenses', ['category' => 'rent', 'amount' => 10, 'spent_on' => self::TODAY, 'paid_from' => 'custody', 'repeats_monthly' => true])->assertForbidden();
        $this->assertSame([0, 0], [CashMovement::count(), Expense::count()]);
    }

    public function test_the_quick_sheet_offers_the_usual_expenses_and_what_was_spent_today(): void
    {
        [$moursy, $ahmed] = [$this->createAdmin('Moursy'), $this->createAdmin('Ahmed')];
        $this->moveCustody($moursy, 'give', 1000);
        $this->spend($moursy, ['note' => 'Ice', 'amount' => 50, 'spent_on' => '2026-12-29']);
        $this->spend($moursy, ['note' => 'Bags', 'amount' => 300]);
        $this->spend($ahmed, ['note' => 'ice ', 'amount' => 70, 'paid_from' => 'cash']);
        $this->spend($moursy, ['note' => 'Old', 'amount' => 5, 'spent_on' => '2026-10-01', 'paid_from' => 'cash']);

        $overview = $this->sendAs($moursy, 'GET', 'quick-expense')->assertOk()->json();

        $this->assertEquals([['category' => 'transport', 'note' => 'ice', 'amount' => 70], ['category' => 'transport', 'note' => 'Bags', 'amount' => 300]], $overview['shortcuts']);
        $this->assertEquals([650, ['count' => 1, 'total' => 300]], [$overview['custody'], $overview['today']]);
    }

    #[RequiresPhpExtension('gd')]
    public function test_a_receipt_waits_for_its_expense_and_is_seen_only_by_who_took_it(): void
    {
        Storage::fake('public');
        [$moursy, $ahmed] = [$this->createAdmin('Moursy'), $this->createAdmin('Ahmed')];
        $this->sendAs($moursy, 'POST', 'expense-receipts', ['image' => UploadedFile::fake()->image('receipt.jpg')])->assertOk();
        $receipt = $this->sendAs($moursy, 'GET', 'quick-expense')->json('receipts.0');
        $this->assertStringContainsString('expense-receipt/', $receipt['url']);
        $this->sendAs($ahmed, 'GET', 'quick-expense')->assertJsonPath('receipts', []);
        $this->sendAs($ahmed, 'DELETE', "expense-receipts/{$receipt['id']}")->assertNotFound();
        $this->sendAs($ahmed, 'POST', 'expenses', ['category' => 'transport', 'amount' => 5, 'spent_on' => self::TODAY, 'receipt_id' => $receipt['id']])->assertForbidden();

        $this->spend($moursy, ['receipt_id' => $receipt['id']]);

        $this->sendAs($moursy, 'GET', 'quick-expense')->assertJsonPath('receipts', []);
        $expense = $this->sendAs($moursy, 'GET', 'expenses?date_from=' . self::TODAY . '&date_to=' . self::TODAY)->json('expenses.0');
        $this->assertSame($receipt['url'], $expense['receipt_url']);
        $image = ExpenseReceipt::sole()->image;
        $this->sendAs($moursy, 'DELETE', "expenses/{$expense['id']}")->assertOk();
        Storage::disk('public')->assertMissing("expense-receipt/$image");
        $this->assertSame(0, ExpenseReceipt::count());
    }

    public function test_only_the_admins_who_spend_are_asked_in_the_evening(): void
    {
        $pushes = $this->recordPushes();
        [$moursy, $ahmed, $mohamed] = [$this->createAdmin('Moursy'), $this->createAdmin('Ahmed'), $this->createAdmin('Mohamed')];
        $this->moveCustody($moursy, 'give', 1000);
        $this->spend($moursy, ['amount' => 450]);
        DB::table('expense_receipts')->insert(['image' => 'a.webp', 'created_by' => $moursy]);
        DB::table('expenses')->insert(['category' => 'other', 'amount' => 5, 'spent_on' => '2026-12-25', 'created_by' => $ahmed, 'created_at' => '2026-12-25 10:00:00']);
        DB::table('expenses')->insert(['category' => 'other', 'amount' => 5, 'spent_on' => '2026-12-01', 'created_by' => $mohamed, 'created_at' => '2026-12-01 10:00:00']);

        $this->artisan('finance:ask-about-expenses')->assertSuccessful();

        $this->assertSame([$moursy, $ahmed], array_column($pushes->getArrayCopy(), 'account_id'));
        $this->assertSame(['🧾 سجّلت النهارده مصاريف بـ 450 ج.م (عددها 1)، فيه حاجة ناقصة؟', 'staff_expenses_question'], [$pushes[0]['title'], $pushes[0]['type']]);
        $this->assertSame("إيصالات مستنية تكمّلها: 1\nالمفروض فاضل معاك من العهدة 550 ج.م\nاضغط وسجّل اللي ناقص", $pushes[0]['description']);
        $this->assertSame('🧾 ما سجّلتش مصاريف النهارده، صرفت حاجة؟', $pushes[1]['title']);
    }

    #[TestWith([DeliveryManAppRole::DeliveryMan])]
    #[TestWith([DeliveryManAppRole::CustomerService])]
    #[TestWith([DeliveryManAppRole::WarehouseSupervisor])]
    public function test_quick_expenses_are_closed_to_other_accounts(DeliveryManAppRole $role): void
    {
        $account = $this->createAdmin('Other', role: $role);
        foreach ([['GET', 'quick-expense'], ['POST', 'expense-receipts'], ['DELETE', 'expense-receipts/1'], ['POST', 'cash-box/custody']] as [$method, $path]) {
            $this->sendAs($account, $method, $path)->assertForbidden()->assertJsonMissingPath('shortcuts');
        }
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

    private function createAdmin(string $name, DeliveryManAppRole $role = DeliveryManAppRole::Admin): int
    {
        return DB::table('delivery_men')->insertGetId(['f_name' => $name, 'app_role' => $role->value]);
    }

    private function moveCustody(int $accountId, string $direction, float $amount, ?int $sender = null): TestResponse
    {
        return $this->sendAs($sender ?? $accountId, 'POST', 'cash-box/custody', ['account_id' => $accountId, 'direction' => $direction, 'place' => 'cash', 'amount' => $amount]);
    }

    private function spend(int $accountId, array $data): void
    {
        $this->sendAs($accountId, 'POST', 'expenses', ['category' => 'transport', 'amount' => 100, 'spent_on' => self::TODAY, 'paid_from' => 'custody', ...$data])->assertOk();
    }

    private function getCashBox(int $accountId): array
    {
        return $this->sendAs($accountId, 'GET', 'cash-box?date_from=' . self::TODAY . '&date_to=' . self::TODAY)->assertOk()->json();
    }

    /**
     * @return array<int, float> The total, the cash and the custody of the account.
     */
    private function getMoney(int $accountId): array
    {
        $cashBox = $this->getCashBox($accountId);

        return [$cashBox['total'], $cashBox['balances'][0]['amount'], collect($cashBox['custodies'])->firstWhere('id', $accountId)['amount']];
    }

    private function sendAs(int $accountId, string $method, string $path, array $data = []): TestResponse
    {
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return $this->json($method, self::URL . $path, $data, ['Authorization' => 'Bearer ' . $token]);
    }
}
