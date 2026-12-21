<?php

namespace Tests\Feature;

use App\Contracts\Repositories\OrderRepositoryInterface;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Admin;
use App\Services\OrderInvoicePdfService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
