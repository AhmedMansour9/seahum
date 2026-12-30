<?php

namespace Tests\Feature\Warehouse;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Expense;
use App\Models\Order;
use App\Models\RecurringExpense;
use App\Models\WarehouseProductCost;
use App\Services\ExpenseService;
use App\Services\WarehouseProductCostService;
use App\Services\WarehouseStockService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The money screens of the delivery app: net profit, expenses and product costs.
 */
class NetProfitTest extends TestCase
{
    use InteractsWithWarehouse;

    private const URL = '/api/v2/delivery-man/staff/finance/';

    private const TODAY = '2026-12-29';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->travelTo(self::TODAY . ' 12:00:00');
        $this->createWarehouseTables();
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('discount', 12, 2)->default(0);
            $table->string('discount_type')->default('flat');
        });
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('status');
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_10_29_002728_create_delivery_man_devices_table.php'))->up();
        (require base_path('database/migrations/2026_12_29_110000_create_expenses_tables.php'))->up();
        (require base_path('database/migrations/2026_12_30_120000_create_cash_movements_table.php'))->up();
        (require base_path('database/migrations/2026_12_30_180000_create_suppliers_tables.php'))->up();
        (require base_path('database/migrations/2026_12_30_210000_add_custody_and_expense_receipts.php'))->up();
        config(['meta_ads' => ['access_token' => 'read-token', 'account_id' => '123', 'api_base_url' => 'https://graph.facebook.com/v25.0']]);
        Http::preventStrayRequests();
    }

    public function test_net_profit_takes_goods_losses_ads_and_expenses_off_the_income(): void
    {
        $this->fakeAdsSpend('150.50');
        $shrimp = $this->createCostedProduct(unitCost: 300);
        $this->createDeliveredOrder(productId: $shrimp, quantity: 2, price: 500, shipping: 50);
        app(WarehouseStockService::class)->recordWaste(warehouse: $this->mainWarehouse(), productId: $shrimp, quantity: 0.5, note: null, adminId: null);
        $this->addExpense(['amount' => 100]);
        $this->addExpense(['amount' => 40, 'category' => 'packaging']);
        $this->addExpense(['amount' => 999, 'spent_on' => '2026-12-28']);

        $profit = $this->getProfit();

        $this->assertEquals([1000, 50, 1050, 600, 150, 150.5, 140, 9.5], [
            $profit['sales'], $profit['shipping'], $profit['income'], $profit['cost'], $profit['losses'], $profit['ads_spend'], $profit['expenses'], $profit['net_profit'],
        ]);
        $this->assertSame(['rent', 'packaging'], array_column($profit['expense_categories'], 'category'));
        $this->assertSame([1, 0, null], [$profit['orders'], $profit['orders_missing_cost'], $profit['ads_error']]);
    }

    public function test_an_order_counts_on_the_day_it_was_delivered_not_placed(): void
    {
        $this->fakeAdsSpend('0');
        $shrimp = $this->createCostedProduct(unitCost: 300);
        $order = $this->createDeliveredOrder(productId: $shrimp, quantity: 1, price: 500, createdAt: '2026-12-20 10:00:00');
        DB::table('order_status_histories')->insert(['order_id' => $order->id, 'status' => 'delivered', 'created_at' => '2026-12-28 15:00:00']);

        $this->assertSame(0, $this->getProfit()['orders']);
        $this->assertSame(1, $this->getProfit(dateFrom: '2026-12-28', dateTo: '2026-12-28')['orders']);
        $this->assertSame(0, $this->getProfit(dateFrom: '2026-12-20', dateTo: '2026-12-20')['orders']);
    }

    public function test_sales_with_no_product_cost_are_reported_until_the_cost_is_set(): void
    {
        $this->fakeAdsSpend('0');
        $sauce = $this->createProduct('Sauce');
        $this->setStock(productId: $sauce, quantity: 5);
        $this->createDeliveredOrder(productId: $sauce, quantity: 1, price: 80);

        $profit = $this->getProfit();
        $this->assertEquals([1, 80, 80], [$profit['orders_missing_cost'], $profit['sales_missing_cost'], $profit['net_profit']]);

        $this->sendAs('PUT', "product-costs/$sauce", ['unit_cost' => 30])->assertOk();
        $profit = $this->getProfit();
        $this->assertEquals([0, 0, 50], [$profit['orders_missing_cost'], $profit['sales_missing_cost'], $profit['net_profit']]);
    }

    public function test_unknown_ads_spending_is_told_instead_of_counted_as_nothing(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Token expired']], 400)]);

        $profit = $this->getProfit();

        $this->assertNull($profit['ads_spend']);
        $this->assertSame('Token expired', $profit['ads_error']);
        $this->assertNull($profit['margin']);
    }

    public function test_a_monthly_expense_records_itself_once_a_month_until_stopped(): void
    {
        $this->addExpense(['amount' => 5000, 'spent_on' => '2026-10-31', 'repeats_monthly' => true]);
        $this->assertSame(['2026-10-31', '2026-11-30'], $this->expenseDays());

        $this->travelTo('2027-03-01 12:00:00');
        $this->artisan('finance:record-recurring-expenses')->assertSuccessful();
        $this->artisan('finance:record-recurring-expenses')->assertSuccessful();
        $this->assertSame(['2026-10-31', '2026-11-30', '2026-12-31', '2027-01-31', '2027-02-28'], $this->expenseDays());

        $this->sendAs('DELETE', 'recurring-expenses/' . RecurringExpense::sole()->id)->assertOk();
        $this->travelTo('2027-04-02 12:00:00');
        $this->assertSame(0, app(ExpenseService::class)->recordDueRecurringExpenses());
        $this->assertCount(5, $this->expenseDays());
    }

    public function test_expenses_are_listed_corrected_and_deleted(): void
    {
        $this->addExpense(['amount' => 100, 'note' => 'Boxes']);
        $id = Expense::sole()->id;
        $this->sendAs('PUT', "expenses/$id", ['category' => 'transport', 'amount' => 75.5, 'spent_on' => self::TODAY, 'note' => null])->assertOk();

        $list = $this->sendAs('GET', 'expenses?date_from=' . self::TODAY . '&date_to=' . self::TODAY)->assertOk()->json();
        $this->assertEquals(75.5, $list['total']);
        $this->assertEquals(['id' => $id, 'category' => 'transport', 'amount' => 75.5, 'spent_on' => self::TODAY, 'note' => null, 'recurring_expense_id' => null, 'staff_id' => null, 'paid_from' => null, 'receipt_url' => null], $list['expenses'][0]);

        $this->sendAs('DELETE', "expenses/$id")->assertOk();
        $this->assertSame(0, Expense::count());
    }

    public function test_an_expense_belongs_to_a_person_and_an_older_app_keeps_that(): void
    {
        $courier = DB::table('delivery_men')->insertGetId(['f_name' => 'Karim', 'app_role' => 'delivery_man']);
        $this->addExpense(['amount' => 500, 'spent_on' => '2026-11-29', 'staff_id' => $courier, 'paid_from' => 'cash', 'repeats_monthly' => true]);
        $this->assertSame([[$courier, 'cash'], [$courier, 'cash']], Expense::all()->map(fn (Expense $expense): array => [$expense->staff_id, $expense->paid_from->value])->all());

        $expense = Expense::latest('id')->first();
        $this->sendAs('PUT', "expenses/$expense->id", ['category' => 'transport', 'amount' => 80, 'spent_on' => self::TODAY, 'note' => null])->assertOk();
        $this->assertSame($courier, $expense->refresh()->staff_id);

        DB::table('delivery_men')->where('id', $courier)->update(['is_active' => 0]);
        $people = $this->sendAs('GET', 'expenses?date_from=' . self::TODAY . '&date_to=' . self::TODAY)->assertJsonPath('expenses.0.staff_id', $courier)->json('people');
        $this->assertContains(['id' => $courier, 'name' => 'Karim', 'role' => 'delivery_man'], $people);
    }

    #[TestWith([['amount' => 0]])]
    #[TestWith([['staff_id' => 999]])]
    #[TestWith([['paid_from' => 'pocket']])]
    #[TestWith([['category' => 'goods']])]
    #[TestWith([['spent_on' => '2026-12-30']])]
    public function test_invalid_expenses_are_rejected(array $change): void
    {
        $this->sendAs('POST', 'expenses', ['category' => 'rent', 'amount' => 10, 'spent_on' => self::TODAY, ...$change])->assertForbidden();
        $this->assertSame(0, Expense::count());
    }

    public function test_product_costs_list_the_missing_ones_first_with_arabic_names(): void
    {
        DB::table('business_settings')->insert(['type' => 'language', 'value' => json_encode([['code' => 'eg', 'default' => true, 'status' => 1]])]);
        $this->createCostedProduct(unitCost: 300);
        $sauce = $this->createProduct('Sauce', 'صوص');
        $this->setStock(productId: $sauce, quantity: 4);

        $products = $this->sendAs('GET', 'product-costs')->assertOk()->assertJsonPath('products_without_cost', 1)->json('products');
        $this->assertEquals([['id' => $sauce, 'name' => 'صوص', 'unit' => 'kg', 'quantity' => 4, 'unit_cost' => null, 'is_estimated' => false], 300], [$products[0], $products[1]['unit_cost']]);

        $this->sendAs('GET', 'product-costs?missing=1')->assertJsonPath('total', 1);
        $this->sendAs('GET', 'product-costs?search=' . urlencode('صوص'))->assertJsonPath('products.0.id', $sauce);
    }

    public function test_missing_costs_become_70_percent_of_the_discounted_price_and_typed_ones_stay(): void
    {
        $typed = $this->createPricedProduct('Shrimp', ['unit_price' => 1000]);
        app(WarehouseProductCostService::class)->setCost(productId: $typed, unitCost: 450, adminId: null);
        $plain = $this->createPricedProduct('Salmon', ['unit_price' => 1000]);
        $percentOff = $this->createPricedProduct('Squid', ['unit_price' => 500, 'discount' => 10, 'discount_type' => 'percent']);
        $flatOff = $this->createPricedProduct('Crab', ['unit_price' => 300, 'discount' => 50]);
        $unpriced = $this->createPricedProduct('Box', []);

        $this->sendAs('GET', 'product-costs')->assertJsonPath('products_to_estimate', 3);
        $this->sendAs('POST', 'product-costs/estimate-missing')->assertOk()->assertJsonPath('estimated', 3);

        $response = $this->sendAs('GET', 'product-costs')->assertJsonPath('products_to_estimate', 0);
        $products = collect($response->json('products'))->keyBy('id');
        $this->assertEquals(
            [[450, false], [700, true], [315, true], [175, true], [null, false]],
            array_map(fn (int $id) => [$products[$id]['unit_cost'], $products[$id]['is_estimated']], [$typed, $plain, $percentOff, $flatOff, $unpriced]),
        );

        $this->sendAs('PUT', "product-costs/$plain", ['unit_cost' => 640])->assertOk();
        $this->assertFalse(WarehouseProductCost::firstWhere('product_id', $plain)->is_estimated);
        $this->sendAs('POST', 'product-costs/estimate-missing')->assertJsonPath('estimated', 0);
        $this->assertSame(640.0, app(WarehouseProductCostService::class)->getUnitCost($plain));

        $this->sendAs('GET', 'product-costs')->assertJsonPath('products_estimated', 2);
        $this->sendAs('DELETE', 'product-costs/estimated')->assertOk()->assertJsonPath('cleared', 2);
        $this->assertSame([$typed => 450.0, $plain => 640.0], WarehouseProductCost::orderBy('product_id')->pluck('unit_cost', 'product_id')->all());
        $this->sendAs('GET', 'product-costs')->assertJsonPath('products_estimated', 0)->assertJsonPath('products_to_estimate', 2);
    }

    #[TestWith([DeliveryManAppRole::DeliveryMan])]
    #[TestWith([DeliveryManAppRole::CustomerService])]
    #[TestWith([DeliveryManAppRole::WarehouseSupervisor])]
    public function test_the_money_screens_are_closed_to_other_accounts(DeliveryManAppRole $role): void
    {
        $period = '?date_from=' . self::TODAY . '&date_to=' . self::TODAY;
        foreach ([['GET', "profit$period"], ['GET', "expenses$period"], ['GET', 'product-costs'], ['PUT', 'product-costs/1'], ['POST', 'product-costs/estimate-missing'], ['DELETE', 'product-costs/estimated'], ['POST', 'expenses']] as [$method, $path]) {
            $this->sendAs($method, $path, role: $role)->assertForbidden()->assertJsonMissingPath('net_profit');
        }
        $this->assertSame(0, Expense::count());
    }

    private function fakeAdsSpend(string $spend): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['data' => [['spend' => $spend]]])]);
    }

    private function createCostedProduct(float $unitCost): int
    {
        $productId = $this->createProduct('Shrimp');
        app(WarehouseProductCostService::class)->setCost(productId: $productId, unitCost: $unitCost, adminId: null);
        $this->setStock(productId: $productId, quantity: 20);
        DB::table('warehouses')->update(['created_at' => '2026-12-01']);

        return $productId;
    }

    private function createPricedProduct(string $name, array $pricing): int
    {
        $productId = $this->createProduct($name);
        DB::table('products')->where('id', $productId)->update(['name' => $name, ...$pricing]);

        return $productId;
    }

    private function createDeliveredOrder(int $productId, int $quantity, float $price, float $shipping = 0, ?string $createdAt = null): Order
    {
        DB::table('warehouses')->update(['created_at' => '2026-12-01']);
        $order = $this->createOrder(lines: [[$productId, $quantity]], createdAt: $createdAt);
        DB::table('order_details')->where('order_id', $order->id)->update(['price' => $price]);
        DB::table('orders')->where('id', $order->id)->update(['shipping_cost' => $shipping]);
        $this->changeOrderStatus(order: $order, status: 'delivered');

        return $order;
    }

    private function addExpense(array $data): void
    {
        $this->sendAs('POST', 'expenses', ['category' => 'rent', 'spent_on' => self::TODAY, ...$data])->assertOk();
    }

    private function expenseDays(): array
    {
        return Expense::orderBy('spent_on')->get()->map(fn (Expense $expense) => $expense->spent_on->toDateString())->all();
    }

    private function getProfit(string $dateFrom = self::TODAY, string $dateTo = self::TODAY): array
    {
        return $this->sendAs('GET', "profit?date_from=$dateFrom&date_to=$dateTo")->assertOk()->json();
    }

    private function sendAs(string $method, string $path, array $data = [], DeliveryManAppRole $role = DeliveryManAppRole::Admin): TestResponse
    {
        $accountId = DB::table('delivery_men')->insertGetId(['f_name' => 'Staff', 'app_role' => $role->value]);
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return $this->json($method, self::URL . $path, $data, ['Authorization' => 'Bearer ' . $token]);
    }
}
