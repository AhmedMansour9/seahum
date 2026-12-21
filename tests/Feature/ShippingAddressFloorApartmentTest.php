<?php

namespace Tests\Feature;

use App\Http\Controllers\RestAPI\v1\CustomerController;
use App\Models\ShippingAddress;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Addresses keep floor and apartment in their own fields; everything that prints only the address
 * line (delivery app, invoices, customer pages) shows them through getShippingAddressLine().
 */
class ShippingAddressFloorApartmentTest extends TestCase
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
        Schema::create('shipping_addresses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->boolean('is_guest')->default(0);
            $table->string('contact_person_name')->nullable();
            $table->string('email')->nullable();
            $table->string('address_type')->nullable();
            $table->text('address')->nullable();
            $table->string('city')->nullable();
            $table->string('zip')->nullable();
            $table->string('phone')->nullable();
            $table->string('state')->nullable();
            $table->string('country')->nullable();
            $table->string('latitude')->nullable();
            $table->string('longitude')->nullable();
            $table->boolean('is_billing')->default(0);
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_12_08_083237_add_floor_and_apartment_to_shipping_addresses_table.php'))->up();
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function addAddress(array $fields): \Illuminate\Http\JsonResponse
    {
        $request = Request::create('/api/v1/customer/address/add', 'POST', array_merge([
            'guest_id' => 77,
            'contact_person_name' => 'Mona',
            'address_type' => 'home',
            'address' => '12 شارع عباس العقاد',
            'phone' => '+201011112222',
            'latitude' => '30.05',
            'longitude' => '31.33',
            'is_billing' => 0,
        ], $fields));

        return app(CustomerController::class)->add_new_address($request);
    }

    public function test_the_new_app_saves_floor_and_apartment_without_city_zip_or_country(): void
    {
        $response = $this->addAddress(['floor' => '3', 'apartment' => '12']);

        $this->assertSame(200, $response->getStatusCode());
        $address = ShippingAddress::sole();
        $this->assertSame(['3', '12'], [$address->floor, $address->apartment]);
        $this->assertNull($address->city);
    }

    public function test_older_app_versions_without_floor_still_save_addresses(): void
    {
        $response = $this->addAddress(['city' => 'Cairo', 'zip' => '00000', 'country' => 'Egypt']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull(ShippingAddress::sole()->floor);
    }

    public function test_updating_from_an_older_app_keeps_the_floor_and_apartment(): void
    {
        $addressId = DB::table('shipping_addresses')->insertGetId([
            'customer_id' => 77, 'is_guest' => 1, 'contact_person_name' => 'Mona', 'address_type' => 'home',
            'address' => 'Old street', 'floor' => '3', 'apartment' => '12', 'city' => 'Cairo', 'country' => 'Egypt', 'phone' => '+201011112222',
        ]);

        app(CustomerController::class)->update_address(Request::create('/api/v1/customer/address/update', 'POST', [
            'guest_id' => 77, 'id' => $addressId, 'contact_person_name' => 'Mona', 'address_type' => 'home',
            'address' => 'New street', 'phone' => '+201011112222', 'latitude' => '30', 'longitude' => '31', 'is_billing' => 0,
        ]));

        $address = ShippingAddress::findOrFail($addressId);
        $this->assertSame(['New street', '3', '12', 'Cairo'], [$address->address, $address->floor, $address->apartment, $address->city]);
    }

    public function test_the_address_line_shows_floor_and_apartment_once(): void
    {
        $this->assertSame('12 شارع عباس العقاد، الدور 3، شقة 12', getShippingAddressLine(['address' => '12 شارع عباس العقاد', 'floor' => '3', 'apartment' => '12']));
        $this->assertSame('Old street', getShippingAddressLine((object)['address' => 'Old street']));
        $this->assertSame('شارع 9، الدور 2', getShippingAddressLine(['address' => 'شارع 9، الدور 2', 'floor' => '2']), 'An address that already carries them is not repeated.');
        $this->assertSame('', getShippingAddressLine(null));
    }

    public function test_every_screen_that_prints_the_address_uses_the_full_line(): void
    {
        foreach ([
            'app/Services/DeliveryManOrderDisplayService.php',
            'app/Services/DeliveryAppStaffService.php',
            'resources/views/admin-views/order/invoice.blade.php',
            'resources/views/admin-views/order/partials/_receipt.blade.php',
            'resources/themes/default/web-views/seafood/partials/_order-address.blade.php',
            'resources/themes/default/web-views/seafood/partials/_checkout-address-fields.blade.php',
        ] as $file) {
            $this->assertStringContainsString('getShippingAddressLine(', file_get_contents(base_path($file)), $file);
        }

        $checkoutFields = file_get_contents(resource_path('themes/default/web-views/seafood/partials/_checkout-address-fields.blade.php'));
        $this->assertStringContainsString('name="floor" id="floor" maxlength="50"', $checkoutFields);
        $this->assertStringContainsString('blank($shipping[\'floor\'] ?? null)', file_get_contents(app_path('Http/Controllers/Customer/SystemController.php')), 'The website asks for the floor.');
    }
}
