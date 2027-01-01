<?php

namespace Tests\Feature;

use App\Contracts\Repositories\OrderRepositoryInterface;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Admin;
use App\Models\Order;
use App\Services\AppFreeDeliveryOfferService;
use App\Services\DeliveryZoneService;
use App\Services\OrderInvoicePdfService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * Admin orders list: filter orders by delivery man, and download one combined PDF of several orders' invoices.
 */
class AdminOrderBulkInvoiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('business_settings', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->longText('value')->nullable();
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_status')->default('pending');
            $table->string('payment_status')->default('unpaid');
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->unsignedBigInteger('seller_id')->nullable();
            $table->unsignedBigInteger('shipping_method_id')->nullable();
            $table->timestamps();
        });
        Schema::create('order_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('seller_id')->nullable();
            $table->timestamps();
        });
        Schema::create('sellers', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });
        Schema::create('shipping_methods', function (Blueprint $table) {
            $table->id();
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
    }

    private function createOrder(?int $deliveryManId = null): int
    {
        return DB::table('orders')->insertGetId([
            'delivery_man_id' => $deliveryManId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function prepareTablesForPrinting(): void
    {
        foreach (['customer_id', 'order_source', 'external_order_id', 'payment_method', 'order_note', 'shipping_address_data', 'extra_discount_type', 'tax_model'] as $column) {
            Schema::table('orders', fn (Blueprint $table) => $table->text($column)->nullable());
        }
        foreach (['shipping_cost', 'extra_discount', 'discount_amount', 'refer_and_earn_discount', 'is_shipping_free', 'total_tax_amount', 'edit_due_amount', 'edit_return_amount', 'paid_amount'] as $column) {
            Schema::table('orders', fn (Blueprint $table) => $table->decimal($column)->default(0));
        }
        Schema::create('delivery_men', fn (Blueprint $table) => $table->id());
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
        $this->setAppFreeDelivery(isRunning: false);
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
        Schema::create('lucky_wheel_won_gifts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->json('name_translations')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
        });
    }

    private function setAppFreeDelivery(bool $isRunning): void
    {
        $this->mock(AppFreeDeliveryOfferService::class, fn ($mock) => $mock->shouldReceive('isRunning')->andReturn($isRunning));
        $this->mock(DeliveryZoneService::class, fn ($mock) => $mock->shouldReceive('isEnabled')->andReturn(true));
    }

    private function createAdmin(): Admin
    {
        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->unsignedBigInteger('admin_role_id')->default(1);
            $table->boolean('status')->default(1);
            $table->timestamps();
        });

        return Admin::forceCreate(['name' => 'Admin', 'email' => 'admin@gmail.com', 'admin_role_id' => 1, 'status' => 1]);
    }

    public function test_the_delivery_man_filter_returns_only_that_delivery_mans_orders(): void
    {
        $this->createOrder(deliveryManId: 5);
        $this->createOrder(deliveryManId: 5);
        $this->createOrder(deliveryManId: 9);
        $this->createOrder(deliveryManId: null);

        $orderRepo = app(OrderRepositoryInterface::class);

        $filtered = $orderRepo->getListWhereIn(filters: ['delivery_man_id' => 5], dataLimit: 'all');
        $this->assertSame([5, 5], $filtered->pluck('delivery_man_id')->all());

        $all = $orderRepo->getListWhereIn(dataLimit: 'all');
        $this->assertCount(4, $all, 'No delivery man filter must leave every order in the list.');
    }

    public function test_bulk_invoice_builds_one_pdf_from_only_the_selected_orders(): void
    {
        $firstId = $this->createOrder();
        $secondId = $this->createOrder();
        $this->createOrder();

        $capturedOrderIds = [];
        $this->mock(OrderInvoicePdfService::class, function ($mock) use (&$capturedOrderIds) {
            $mock->shouldReceive('renderInvoicesPdf')->once()->andReturnUsing(function ($orders) use (&$capturedOrderIds) {
                $capturedOrderIds = collect($orders)->pluck('id')->all();
                return '%PDF-1.4 combined invoices';
            });
        });

        $response = $this->withoutMiddleware(ActivationCheckMiddleware::class)
            ->actingAs($this->createAdmin(), 'admin')
            ->post(route('admin.orders.generate-invoices'), ['ids' => [$firstId, $secondId]]);

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('order_invoices.pdf', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertSame([$firstId, $secondId], $capturedOrderIds);
    }

    public function test_bulk_print_shows_the_selected_orders_as_the_same_receipts_printed_for_one_order(): void
    {
        $this->prepareTablesForPrinting();
        $firstId = $this->createOrder();
        $secondId = $this->createOrder();
        $this->createOrder();
        DB::table('lucky_wheel_won_gifts')->insert(['name' => '50g Smoked Salmon', 'order_id' => $firstId]);
        DB::table('orders')->where('id', $firstId)->update(['shipping_address_data' => json_encode(['contact_person_name' => 'Mona Ali', 'phone' => '01111111111'])]);

        $response = $this->withoutMiddleware(ActivationCheckMiddleware::class)
            ->actingAs($this->createAdmin(), 'admin')
            ->post(route('admin.orders.print-receipts'), ['ids' => [$secondId, $firstId]]);

        $response->assertOk()->assertViewIs('admin-views.order.print-receipt')->assertSee('Mona Ali');
        $this->assertSame([$firstId, $secondId], collect($response->viewData('receipts'))->pluck('order.id')->all());
        $this->assertSame(2, substr_count($response->getContent(), 'class="receipt"'));
        $this->assertSame(2, substr_count($response->getContent(), 'assets/back-end/img/seahum-app-qr.svg'), 'Every receipt carries the code that opens the app page.');
        $this->assertFileExists(public_path('assets/back-end/img/seahum-app-qr.svg'));
        $this->assertSame(1, substr_count($response->getContent(), '50g Smoked Salmon'), 'Only the order holding the lucky wheel gift prints it.');
    }

    public function test_the_receipt_advertises_the_running_app_offer_and_the_shown_categories_with_products(): void
    {
        $this->prepareTablesForPrinting();
        $orderId = $this->createOrder();
        config(['receipt.first_category_ids' => [4], 'receipt.last_category_ids' => [1], 'receipt.hidden_category_ids' => [5]]);
        foreach ([['Caviar', 1, 1, 1], ['Shrimp', 1, 1, 3], ['Fresh fish', 1, 1, 2], ['Salmon', 1, 1, 4], ['Boxes', 1, 1, 5], ['Hidden sauces', 0, 1, 3], ['Empty wholesale', 1, null, 4], ['Stopped tools', 1, 0, 5]] as [$name, $homeStatus, $productStatus, $priority]) {
            $categoryId = DB::table('categories')->insertGetId(['name' => $name, 'home_status' => $homeStatus, 'priority' => $priority]);
            if (!is_null($productStatus)) {
                DB::table('products')->insert(['category_id' => $categoryId, 'status' => $productStatus]);
            }
        }
        $this->withoutMiddleware(ActivationCheckMiddleware::class)->actingAs($this->createAdmin(), 'admin');

        $this->get(route('admin.orders.print-receipt', [$orderId]))->assertOk()
            ->assertSeeInOrder(['Salmon', 'Fresh fish', 'Shrimp', 'Caviar'])
            ->assertDontSee(['Boxes', 'Hidden sauces', 'Empty wholesale', 'Stopped tools', translate('receipt_free_delivery_terms')]);

        $this->setAppFreeDelivery(isRunning: true);
        $this->get(route('admin.orders.print-receipt', [$orderId]))->assertOk()->assertSee(translate('receipt_free_delivery_terms'));
    }

    public function test_the_customers_invoice_lists_the_lucky_wheel_gift_of_the_order(): void
    {
        $this->prepareTablesForPrinting();
        Schema::table('orders', fn (Blueprint $table) => $table->string('order_type')->default('default_type'));
        View::addLocation(resource_path('themes/default'));
        session(['currency_code' => 'EGP', 'currency_symbol' => 'EGP', 'currency_exchange_rate' => 1]);
        $order = Order::findOrFail($this->createOrder());
        $order->setRelations(['details' => $order->newCollection(), 'offlinePayments' => null, 'latestEditHistory' => null, 'customer' => null, 'seller' => null, 'shipping' => null]);
        $renderInvoice = fn (): string => view('web-views.order.invoice', ['order' => $order->unsetRelation('luckyWheelGifts'), 'invoiceSettings' => []])->render();

        $this->assertStringNotContainsString(translate('lucky_wheel_gifts'), $renderInvoice());

        DB::table('lucky_wheel_won_gifts')->insert(['name' => '50g Smoked Salmon', 'order_id' => $order['id']]);
        $this->assertStringContainsString('50g Smoked Salmon', $renderInvoice());
    }

    public function test_bulk_invoice_needs_at_least_one_order(): void
    {
        $this->withoutMiddleware(ActivationCheckMiddleware::class)
            ->actingAs($this->createAdmin(), 'admin')
            ->post(route('admin.orders.generate-invoices'), ['ids' => []])
            ->assertSessionHasErrors('ids');
    }

    public function test_bulk_invoice_returns_not_found_when_no_selected_order_exists(): void
    {
        $this->mock(OrderInvoicePdfService::class, function ($mock) {
            $mock->shouldNotReceive('renderInvoicesPdf');
        });

        $this->withoutMiddleware(ActivationCheckMiddleware::class)
            ->actingAs($this->createAdmin(), 'admin')
            ->post(route('admin.orders.generate-invoices'), ['ids' => [999999]])
            ->assertNotFound();
    }

    public function test_bulk_invoice_route_is_closed_to_guests(): void
    {
        $this->withoutMiddleware(ActivationCheckMiddleware::class)
            ->post(route('admin.orders.generate-invoices'), ['ids' => [1]])
            ->assertNotFound();
    }
}
