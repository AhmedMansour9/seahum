<?php

namespace Tests\Feature;

use App\Http\Controllers\RestAPI\v1\MapApiController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The customer app fills the address field from these Google lookups, so they answer in Arabic by default.
 */
class MapApiArabicAddressTest extends TestCase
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

        Http::fake(['*' => Http::response(['status' => 'OK', 'results' => []])]);
    }

    public function test_geocode_returns_arabic_address_by_default(): void
    {
        app(MapApiController::class)->geocode_api(request: new Request(['lat' => '30.0444', 'lng' => '31.2357']));

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'geocode/json')
            && $request['language'] === 'ar'
            && $request['latlng'] === '30.0444,31.2357');
    }

    public function test_geocode_returns_english_when_asked(): void
    {
        app(MapApiController::class)->geocode_api(request: new Request(['lat' => '30.0444', 'lng' => '31.2357', 'language' => 'en']));

        Http::assertSent(fn (ClientRequest $request): bool => $request['language'] === 'en');
    }

    public function test_place_search_returns_arabic_results(): void
    {
        app(MapApiController::class)->placeApiAutocomplete(request: new Request(['search_text' => 'Nasr City']));

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'places:autocomplete')
            && $request['languageCode'] === 'ar');
    }
}
