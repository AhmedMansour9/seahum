<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Http\Controllers\RestAPI\v2\delivery_man\StaffOrderController;
use App\Models\DeliveryMan;
use App\Services\OrderInvoicePdfService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Staff can download any order's invoice from the delivery app; a delivery man only his own orders'.
 */
class DeliveryAppOrderInvoiceTest extends TestCase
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
            $table->string('order_type')->default('default_type');
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->timestamps();
        });
        DB::table('orders')->insert(['id' => 100001, 'delivery_man_id' => 7]);

        $this->mock(OrderInvoicePdfService::class, function ($mock) {
            $mock->shouldReceive('renderInvoicePdf')->andReturn('%PDF-1.4 invoice');
            $mock->shouldReceive('getInvoiceFileName')->andReturn('order_invoice_100001.pdf');
        });
    }

    private function requestInvoice(int $deliveryManId, DeliveryManAppRole $role): \Symfony\Component\HttpFoundation\Response
    {
        $staff = new DeliveryMan();
        $staff->forceFill(['id' => $deliveryManId, 'app_role' => $role]);
        $request = new Request(['order_id' => 100001]);
        $request->merge(['delivery_man' => $staff]);

        return app()->call([app(StaffOrderController::class), 'getOrderInvoice'], ['request' => $request]);
    }

    public function test_staff_get_the_invoice_pdf_of_any_order(): void
    {
        $response = $this->requestInvoice(deliveryManId: 99, role: DeliveryManAppRole::CustomerService);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('order_invoice_100001.pdf', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_a_delivery_man_gets_only_his_own_orders_invoice(): void
    {
        $this->assertSame(200, $this->requestInvoice(deliveryManId: 7, role: DeliveryManAppRole::DeliveryMan)->getStatusCode());
        $this->assertSame(404, $this->requestInvoice(deliveryManId: 8, role: DeliveryManAppRole::DeliveryMan)->getStatusCode());
    }
}
