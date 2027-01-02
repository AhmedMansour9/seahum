<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\MapLinkLocation;
use App\Services\DeliveryManRouteService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DeliveryManRouteTest extends TestCase
{
    private const ROUTE_ENDPOINT = '/api/v2/delivery-man/route';
    private const STAFF_ENDPOINT = '/api/v2/delivery-man/staff/delivery-man-route';
    private const PLACES_ENDPOINT = '/api/v2/delivery-man/staff/places';
    private const LOCATION_LINK_ENDPOINT = '/api/v2/delivery-man/staff/update-location-link';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();
        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        Http::preventStrayRequests();
        Sleep::fake();
        config(['order_regions.route_start' => null]);
    }

    public function test_the_route_starts_near_the_delivery_man_and_ends_with_orders_that_have_no_location(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $this->saveCurrentLocation(deliveryManId: $deliveryManId, latitude: 30.00);
        $withoutLocation = $this->createOrder(deliveryManId: $deliveryManId);
        $far = $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.03);
        $near = $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.01);

        $response = $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertOk();

        $this->assertSame([$near, $far, $withoutLocation], $response->json('stops.*.order_id'));
        $this->assertSame(['ready', 'ready', 'missing'], $response->json('stops.*.location_status'));
        $response->assertJsonPath('stops.0.distance_from_previous_km', 1.1)
            ->assertJsonPath('stops.2.distance_from_previous_km', null)
            ->assertJsonPath('missing_location_count', 1)
            ->assertJsonPath('starts_from_current_location', true)
            ->assertJsonPath('is_arranged', false);
    }

    public function test_only_the_open_orders_of_today_are_stops_and_todays_deliveries_come_as_completed(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        [$otherDeliveryManId] = $this->createAccount();
        $open = $this->createOrder(deliveryManId: $deliveryManId);
        $this->createOrder(deliveryManId: $otherDeliveryManId);
        $this->createOrder(deliveryManId: $deliveryManId, status: 'canceled');
        $postponed = $this->createOrder(deliveryManId: $deliveryManId);
        DB::table('orders')->where('id', $postponed)->update(['scheduled_for' => now(config('order_regions.timezone'))->addDays(2)->toDateString()]);
        $delivered = $this->createOrder(deliveryManId: $deliveryManId, status: 'delivered');
        $deliveredBefore = $this->createOrder(deliveryManId: $deliveryManId, status: 'delivered');
        $today = now(config('order_regions.timezone'))->startOfDay()->setTime(12, 0);
        foreach ([$delivered => $today->toDateTimeString(), $deliveredBefore => $today->copy()->subDays(3)->toDateTimeString()] as $orderId => $deliveredAt) {
            DB::table('order_status_histories')->insert(['order_id' => $orderId, 'user_id' => 1, 'user_type' => 'delivery_man', 'status' => 'delivered', 'created_at' => $deliveredAt]);
        }

        $response = $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertOk();

        $this->assertSame([$open], $response->json('stops.*.order_id'));
        $this->assertSame([$delivered], $response->json('completed.*.order_id'));
        $response->assertJsonPath('completed.0.customer_name', 'Mona Adel');
    }

    public function test_each_stop_says_how_much_to_collect_and_delivered_ones_keep_their_place_on_the_map(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $unpaid = $this->createOrder(deliveryManId: $deliveryManId);
        $paid = $this->createOrder(deliveryManId: $deliveryManId);
        $paidThenEdited = $this->createOrder(deliveryManId: $deliveryManId);
        DB::table('order_details')->insert(['order_id' => $unpaid, 'qty' => 1, 'price' => 450]);
        DB::table('orders')->whereIn('id', [$paid, $paidThenEdited])->update(['payment_status' => 'paid']);
        DB::table('orders')->where('id', $paidThenEdited)->update(['edit_due_amount' => 75]);
        $this->createOrder(deliveryManId: $deliveryManId, status: 'delivered', latitude: 30.05);

        $response = $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertOk();

        $this->assertEquals([$unpaid => 450, $paid => 0, $paidThenEdited => 75], array_column($response->json('stops'), 'amount_to_collect', 'order_id'));
        $response->assertJsonPath('completed.0.latitude', 30.05)->assertJsonPath('stops.0.is_paused', false);
    }

    public function test_until_his_place_is_known_the_route_starts_at_the_warehouse_then_at_his_last_delivery(): void
    {
        config(['order_regions.route_start' => [30.10, 31.2]]);
        [$deliveryManId, $token] = $this->createAccount();
        [$far, $middle, $near] = array_map(fn (float $latitude): int => $this->createOrder(deliveryManId: $deliveryManId, latitude: $latitude), [30.01, 30.05, 30.09]);
        $getStopIds = fn (): array => $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertOk()->json('stops.*.order_id');

        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))
            ->assertJsonPath('starts_from_current_location', false)
            ->assertJsonPath('stops.0.distance_from_previous_km', 1.1);
        $this->assertSame([$near, $middle, $far], $getStopIds());

        DB::table('orders')->where('id', $far)->update(['order_status' => 'delivered', 'updated_at' => now()]);
        $added = $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.02);
        $this->assertSame([$added, $middle, $near], $getStopIds());

        $this->saveCurrentLocation(deliveryManId: $deliveryManId, latitude: 30.10);
        $this->assertSame([$near, $middle, $added], $getStopIds());
    }

    public function test_the_staff_see_the_way_from_the_warehouse_and_it_is_replaced_once_he_is_located(): void
    {
        config(['order_regions.route_start' => [30.00, 31.2]]);
        [$deliveryManId] = $this->createAccount();
        [, $staffToken] = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $this->turnStreetsOn();
        $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.01);
        $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.02);
        $this->fakeStreets(legs: [[1000, 60], [1000, 60]]);
        $getPaths = fn (): array => $this->getJson(self::STAFF_ENDPOINT . "?delivery_man_id={$deliveryManId}", $this->authHeader(token: $staffToken))->assertOk()->json('stops.*.path_from_previous');

        $this->assertSame(['path-0', 'path-1'], $getPaths());
        $this->saveCurrentLocation(deliveryManId: $deliveryManId, latitude: 30.00);
        $this->assertSame([null, 'path-1'], $getPaths());
        Http::assertSentCount(2);
    }

    public function test_each_stop_carries_the_note_of_its_order(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $orderId = $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.01);
        DB::table('orders')->where('id', $orderId)->update(['order_note' => 'Call before you come']);

        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertOk()->assertJsonPath('stops.0.order_note', 'Call before you come');
    }

    public function test_the_stops_are_arranged_including_those_without_a_location(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $near = $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.01);
        $far = $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.03);
        $withoutLocation = $this->createOrder(deliveryManId: $deliveryManId);
        $this->saveCurrentLocation(deliveryManId: $deliveryManId, latitude: 30.00);

        $this->arrange(deliveryManId: $deliveryManId, orderIds: [$withoutLocation, $far, $near])->assertOk();

        $arranged = $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertJsonPath('is_arranged', true);
        $suggested = $this->getJson(self::ROUTE_ENDPOINT . '?ignore_arrangement=1', $this->authHeader(token: $token));
        $this->assertSame([$withoutLocation, $far, $near], $arranged->json('stops.*.order_id'));
        $this->assertSame([$near, $far, $withoutLocation], $suggested->json('stops.*.order_id'));
        $this->assertSame(1, DB::table('orders')->where('id', $withoutLocation)->value('manual_rank'));

        $this->arrange(deliveryManId: $deliveryManId, orderIds: [])->assertOk();

        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertJsonPath('is_arranged', false)->assertJsonPath('stops.0.order_id', $near);
    }

    public function test_an_order_assigned_later_comes_after_the_arranged_ones(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $first = $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.04);
        $last = $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.01);
        $this->saveCurrentLocation(deliveryManId: $deliveryManId, latitude: 30.05);
        $this->arrange(deliveryManId: $deliveryManId, orderIds: [$first, $last])->assertOk();
        $added = $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.02);

        $response = $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token));

        $this->assertSame([$first, $last, $added], $response->json('stops.*.order_id'));
        $this->assertSame([true, true, false], $response->json('stops.*.is_arranged'));
    }

    public function test_orders_of_someone_else_or_already_delivered_cannot_be_arranged(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        [$otherDeliveryManId] = $this->createAccount();
        $own = $this->createOrder(deliveryManId: $deliveryManId);
        $ofAnother = $this->createOrder(deliveryManId: $otherDeliveryManId);
        $delivered = $this->createOrder(deliveryManId: $deliveryManId, status: 'delivered');

        $this->arrange(deliveryManId: $deliveryManId, orderIds: [$own, $ofAnother])->assertForbidden();
        $this->arrange(deliveryManId: $deliveryManId, orderIds: [$own, $delivered])->assertForbidden();

        $this->assertSame(0, DB::table('orders')->whereNotNull('manual_rank')->count());
    }

    public function test_arranging_one_delivery_man_keeps_the_arrangement_of_another(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        [$otherDeliveryManId, $otherToken] = $this->createAccount();
        $otherIds = [$this->createOrder(deliveryManId: $otherDeliveryManId), $this->createOrder(deliveryManId: $otherDeliveryManId)];
        $this->arrange(deliveryManId: $otherDeliveryManId, orderIds: array_reverse($otherIds))->assertOk();

        $this->arrange(deliveryManId: $deliveryManId, orderIds: [$this->createOrder(deliveryManId: $deliveryManId)])->assertOk();

        $this->assertSame(array_reverse($otherIds), $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $otherToken))->json('stops.*.order_id'));
    }

    #[DataProvider('staffRoles')]
    public function test_staff_see_and_arrange_the_route_of_any_delivery_man(DeliveryManAppRole $role): void
    {
        [$deliveryManId] = $this->createAccount();
        [, $staffToken] = $this->createAccount(role: $role);
        $orderIds = [$this->createOrder(deliveryManId: $deliveryManId), $this->createOrder(deliveryManId: $deliveryManId)];

        $this->putJson(self::STAFF_ENDPOINT, ['delivery_man_id' => $deliveryManId, 'order_ids' => array_reverse($orderIds)], $this->authHeader(token: $staffToken))->assertOk();

        $response = $this->getJson(self::STAFF_ENDPOINT . "?delivery_man_id={$deliveryManId}", $this->authHeader(token: $staffToken))
            ->assertOk()
            ->assertJsonPath('delivery_man.id', $deliveryManId);
        $this->assertSame(array_reverse($orderIds), $response->json('stops.*.order_id'));
    }

    public static function staffRoles(): array
    {
        return [
            'admin' => [DeliveryManAppRole::Admin],
            'customer service' => [DeliveryManAppRole::CustomerService],
            'warehouse supervisor' => [DeliveryManAppRole::WarehouseSupervisor],
        ];
    }

    public function test_a_delivery_man_cannot_change_the_order_of_his_stops(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $orderIds = [$this->createOrder(deliveryManId: $deliveryManId), $this->createOrder(deliveryManId: $deliveryManId)];

        $this->putJson(self::ROUTE_ENDPOINT, ['order_ids' => $orderIds], $this->authHeader(token: $token))->assertMethodNotAllowed();
        $this->putJson(self::STAFF_ENDPOINT, ['delivery_man_id' => $deliveryManId, 'order_ids' => $orderIds], $this->authHeader(token: $token))->assertForbidden();

        $this->assertSame(0, DB::table('orders')->whereNotNull('manual_rank')->count());
    }

    public function test_a_delivery_man_sees_only_his_own_route(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        [$otherDeliveryManId] = $this->createAccount();
        $this->createOrder(deliveryManId: $otherDeliveryManId);

        $this->getJson(self::STAFF_ENDPOINT . "?delivery_man_id={$otherDeliveryManId}", $this->authHeader(token: $token))->assertForbidden();
        $this->getJson(self::ROUTE_ENDPOINT . "?delivery_man_id={$otherDeliveryManId}", $this->authHeader(token: $token))
            ->assertOk()
            ->assertJsonPath('delivery_man.id', $deliveryManId)
            ->assertJsonCount(0, 'stops');
    }

    public function test_the_scheduled_lookup_gives_an_order_the_location_of_its_link_and_leaves_the_order_as_it_was(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $orderId = $this->createOrder(deliveryManId: $deliveryManId, link: 'https://maps.app.goo.gl/tower');
        $orderBefore = DB::table('orders')->find($orderId);
        Http::fake(['maps.app.goo.gl/*' => Http::response('', 302, ['Location' => 'https://www.google.com/maps/place/Cairo+Tower/data=!8m2!3d30.0459!4d31.2243'])]);
        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertJsonPath('stops.0.location_status', 'pending');

        $this->artisan('orders:resolve-map-links')->assertSuccessful();
        $this->artisan('orders:resolve-map-links')->assertSuccessful();

        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))
            ->assertJsonPath('stops.0.location_status', 'ready')
            ->assertJsonPath('stops.0.latitude', 30.0459)
            ->assertJsonPath('stops.0.longitude', 31.2243);
        $this->assertEquals($orderBefore, DB::table('orders')->find($orderId));
        Http::assertSentCount(1);
    }

    public function test_staff_give_an_order_its_location_by_link_and_the_rest_of_its_address_stays(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        [, $staffToken] = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $orderId = $this->createOrder(deliveryManId: $deliveryManId);
        Http::fake([
            'maps.app.goo.gl/tower' => Http::response('', 302, ['Location' => 'https://www.google.com/maps/place/Cairo+Tower/data=!8m2!3d30.0459!4d31.2243']),
            'maps.app.goo.gl/gone' => Http::response('', 404),
        ]);
        $save = fn (string $link, string $accountToken) => $this->putJson(self::LOCATION_LINK_ENDPOINT, ['order_id' => $orderId, 'location_link' => $link], $this->authHeader(token: $accountToken));

        $save('https://maps.app.goo.gl/tower', $token)->assertForbidden();
        $save('https://maps.app.goo.gl/gone', $staffToken)->assertForbidden()->assertJsonPath('errors.0.code', 'location_link');
        $this->assertNull(json_decode(DB::table('orders')->value('shipping_address_data'))->location_link);

        $save('https://maps.app.goo.gl/tower', $staffToken)->assertOk();
        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))
            ->assertJsonPath('stops.0.location_status', 'ready')
            ->assertJsonPath('stops.0.latitude', 30.0459)
            ->assertJsonPath('stops.0.customer.name', 'Mona Adel')
            ->assertJsonPath('stops.0.customer.address', 'Nasr City');
    }

    public function test_staff_search_for_a_place_and_give_an_order_its_point(): void
    {
        config(['order_regions.route_start' => [30.10, 31.2]]);
        [$deliveryManId, $token] = $this->createAccount();
        [, $staffToken] = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $orderId = $this->createOrder(deliveryManId: $deliveryManId);
        Http::fake([
            'places.googleapis.com/v1/places:autocomplete' => Http::response(['suggestions' => [['placePrediction' => ['placeId' => 'abc', 'structuredFormat' => ['mainText' => ['text' => 'Cairo Tower']]]]]]),
            'places.googleapis.com/v1/places/abc' => Http::response(['location' => ['latitude' => 30.0459, 'longitude' => 31.2243]]),
        ]);

        $this->getJson(self::PLACES_ENDPOINT . '?search=tower', $this->authHeader(token: $token))->assertForbidden();
        $this->getJson(self::PLACES_ENDPOINT . '?search=tower', $this->authHeader(token: $staffToken))
            ->assertOk()
            ->assertExactJson(['places' => [['id' => 'abc', 'name' => 'Cairo Tower', 'address' => null]]]);
        $this->getJson(self::PLACES_ENDPOINT . '/point?place_id=abc', $this->authHeader(token: $staffToken))
            ->assertOk()
            ->assertExactJson(['latitude' => 30.0459, 'longitude' => 31.2243]);
        Http::assertSent(fn (Request $request): bool => ($request->data()['includedRegionCodes'] ?? null) === ['eg']);

        $this->putJson(self::LOCATION_LINK_ENDPOINT, ['order_id' => $orderId, 'location_link' => 'https://www.google.com/maps?q=30.045900,31.224300'], $this->authHeader(token: $staffToken))->assertOk();
        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))
            ->assertJsonPath('stops.0.location_status', 'ready')
            ->assertJsonPath('stops.0.latitude', 30.0459);
        Http::assertSentCount(2);
    }

    public function test_a_place_search_google_does_not_answer_says_so(): void
    {
        [, $staffToken] = $this->createAccount(role: DeliveryManAppRole::Admin);
        Http::fake(['places.googleapis.com/*' => Http::response([], 500)]);

        $this->getJson(self::PLACES_ENDPOINT . '?search=tower', $this->authHeader(token: $staffToken))
            ->assertForbidden()
            ->assertJsonPath('errors.0.code', 'place');
    }

    public function test_a_link_google_did_not_answer_for_is_kept_and_a_closed_order_is_left_alone(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        [, $staffToken] = $this->createAccount(role: DeliveryManAppRole::Admin);
        $open = $this->createOrder(deliveryManId: $deliveryManId);
        $delivered = $this->createOrder(deliveryManId: $deliveryManId, status: 'delivered');
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $save = fn (int $orderId) => $this->putJson(self::LOCATION_LINK_ENDPOINT, ['order_id' => $orderId, 'location_link' => 'https://maps.app.goo.gl/slow'], $this->authHeader(token: $staffToken));

        $save($open)->assertOk();
        $save($delivered)->assertNotFound();
        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertJsonPath('stops.0.location_status', 'pending');
    }

    public function test_closed_orders_are_not_looked_up_and_each_run_has_a_limit(): void
    {
        $this->createOrder(deliveryManId: null, status: 'delivered', link: 'https://maps.app.goo.gl/old');
        foreach (range(1, 3) as $number) {
            $this->createOrder(deliveryManId: null, link: "https://maps.app.goo.gl/{$number}");
        }
        Http::fake(['*' => Http::response('', 404)]);

        $this->artisan('orders:resolve-map-links --limit=2')->assertSuccessful();

        $this->assertSame(
            [MapLinkLocation::hashLink('https://maps.app.goo.gl/2'), MapLinkLocation::hashLink('https://maps.app.goo.gl/3')],
            MapLinkLocation::pluck('link_hash')->sortBy(fn (string $hash): bool => $hash === MapLinkLocation::hashLink('https://maps.app.goo.gl/3'))->values()->all(),
        );
    }

    public function test_a_failed_lookup_waits_before_the_next_try_and_gives_up_after_five(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $this->createOrder(deliveryManId: $deliveryManId, link: 'https://maps.app.goo.gl/slow');
        Http::fake(['*' => Http::response('', 503)]);

        $this->artisan('orders:resolve-map-links');
        $this->artisan('orders:resolve-map-links');
        Http::assertSentCount(1);

        foreach (range(1, 6) as $ignored) {
            $this->travel(1)->hours();
            $this->artisan('orders:resolve-map-links');
        }

        Http::assertSentCount(5);
        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertJsonPath('stops.0.location_status', 'missing');
    }

    public function test_the_saved_location_wins_over_a_link_far_from_it_and_the_stop_is_marked(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.01, link: 'https://maps.google.com/?q=30.11,31.2');
        $this->artisan('orders:resolve-map-links');

        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))
            ->assertJsonPath('stops.0.latitude', 30.01)
            ->assertJsonPath('stops.0.has_location_conflict', true);
    }

    public function test_streets_and_traffic_decide_the_order_and_later_deliveries_need_no_new_request(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $this->turnStreetsOn();
        $this->saveCurrentLocation(deliveryManId: $deliveryManId, latitude: 30.00);
        $first = $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.01);
        $second = $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.02);
        $last = $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.03);
        $withoutLocation = $this->createOrder(deliveryManId: $deliveryManId);
        $this->fakeStreets(legs: [[4200, 610], [1500, 240], [900, 60]], order: [1, 0]);

        $response = $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertOk();

        $this->assertSame([$second, $first, $last, $withoutLocation], $response->json('stops.*.order_id'));
        $this->assertSame([4.2, 1.5, 0.9, null], $response->json('stops.*.distance_from_previous_km'));
        $this->assertSame([11, 4, 1, null], $response->json('stops.*.minutes_from_previous'));
        $response->assertJsonPath('uses_streets', true)->assertJsonPath('remaining_minutes', 16)->assertJsonPath('stops.0.path_from_previous', 'path-0');

        DB::table('orders')->where('id', $second)->update(['order_status' => 'delivered']);
        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))
            ->assertJsonPath('stops.0.order_id', $first)
            ->assertJsonPath('stops.0.minutes_from_previous', 4);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['routingPreference'] === 'TRAFFIC_AWARE' && $request['optimizeWaypointOrder'] === true && count($request['intermediates']) === 2);
    }

    public function test_a_new_order_or_old_traffic_asks_again(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $this->turnStreetsOn();
        $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.01);
        $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.02);
        $this->fakeStreets(legs: [[1000, 60]]);

        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertJsonPath('stops.0.minutes_from_previous', null);
        $this->travel(31)->minutes();
        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token));
        Http::assertSentCount(2);

        $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.03);
        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token));
        Http::assertSentCount(3);
    }

    public function test_an_arranged_route_keeps_its_order_and_is_measured_by_streets(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $this->turnStreetsOn();
        $this->saveCurrentLocation(deliveryManId: $deliveryManId, latitude: 30.00);
        $ids = array_map(fn (float $latitude): int => $this->createOrder(deliveryManId: $deliveryManId, latitude: $latitude), [30.03, 30.01, 30.02]);
        $this->fakeStreets(legs: [[3000, 300], [2000, 200], [1000, 100]]);
        $this->arrange(deliveryManId: $deliveryManId, orderIds: $ids)->assertOk();

        $response = $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token));

        $this->assertSame($ids, $response->json('stops.*.order_id'));
        $this->assertEquals([3, 2, 1], $response->json('stops.*.distance_from_previous_km'));
        Http::assertSent(fn (Request $request): bool => $request['optimizeWaypointOrder'] === false);
    }

    public function test_an_order_put_first_stays_first_and_the_others_are_suggested_from_it(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $this->turnStreetsOn();
        $this->saveCurrentLocation(deliveryManId: $deliveryManId, latitude: 30.00);
        [$near, $middle, $next, $urgent] = array_map(fn (float $latitude): int => $this->createOrder(deliveryManId: $deliveryManId, latitude: $latitude), [30.01, 30.02, 30.03, 30.04]);
        Http::fake(['routes.googleapis.com/*' => fn (Request $request) => Http::response(['routes' => [[
            'optimizedIntermediateWaypointIndex' => array_keys($request['intermediates']),
            'legs' => array_fill(0, count($request['intermediates']) + 1, ['distanceMeters' => 1000, 'duration' => '120s']),
        ]]])]);
        $this->arrange(deliveryManId: $deliveryManId, orderIds: [$urgent])->assertOk();

        $response = $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token));

        $this->assertSame([$urgent, $next, $middle, $near], $response->json('stops.*.order_id'));
        $this->assertSame([true, false, false, false], $response->json('stops.*.is_arranged'));
        $response->assertJsonPath('uses_streets', true)->assertJsonPath('remaining_minutes', 8);
        Http::assertSent(fn (Request $request): bool => $request['optimizeWaypointOrder'] === true && $request['origin']['location']['latLng']['latitude'] === 30.04);

        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token));
        Http::assertSentCount(2);

        config(['services.google_routes.is_enabled' => false]);
        $response = $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertJsonPath('uses_streets', false);
        $this->assertSame([$urgent, $next, $middle, $near], $response->json('stops.*.order_id'));
    }

    public function test_a_list_follows_the_known_streets_but_never_asks_for_them(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $this->turnStreetsOn();
        $this->saveCurrentLocation(deliveryManId: $deliveryManId, latitude: 30.00);
        [$first, $second, $last] = array_map(fn (float $latitude): int => $this->createOrder(deliveryManId: $deliveryManId, latitude: $latitude), [30.01, 30.02, 30.03]);
        $this->fakeStreets(legs: [[1000, 60], [1000, 60], [1000, 60]], order: [1, 0]);
        $routeService = app(DeliveryManRouteService::class);

        $this->assertSame([$first, $second, $last], $routeService->getStopIds(deliveryManId: $deliveryManId));
        Http::assertNothingSent();

        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertOk();
        $this->assertSame([$second, $first, $last], $routeService->getStopIds(deliveryManId: $deliveryManId));
        Http::assertSentCount(1);
    }

    public function test_when_google_fails_the_straight_line_order_stays_and_it_is_not_asked_again_at_once(): void
    {
        [$deliveryManId, $token] = $this->createAccount();
        $this->turnStreetsOn();
        $far = $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.03);
        $near = $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.01);
        $this->saveCurrentLocation(deliveryManId: $deliveryManId, latitude: 30.00);
        $isReachable = true;
        Http::fake(['routes.googleapis.com/*' => function () use (&$isReachable) {
            return $isReachable ? Http::response(['error' => []], 403) : throw new ConnectionException('timed out');
        }]);

        foreach (range(1, 2) as $ignored) {
            $response = $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertOk()->assertJsonPath('uses_streets', false)->assertJsonPath('remaining_minutes', null);
            $this->assertSame([$near, $far], $response->json('stops.*.order_id'));
        }
        Http::assertSentCount(1);

        $isReachable = false;
        $this->travel(6)->minutes();
        $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertOk()->assertJsonPath('uses_streets', false);
    }

    public function test_the_daily_limit_stops_the_requests(): void
    {
        $this->turnStreetsOn();
        config(['services.google_routes.daily_limit' => 1]);
        $this->fakeStreets(legs: [[1000, 60]]);

        foreach ([true, false] as $usesStreets) {
            [$deliveryManId, $token] = $this->createAccount();
            $this->saveCurrentLocation(deliveryManId: $deliveryManId, latitude: 30.00);
            $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.01);
            $this->getJson(self::ROUTE_ENDPOINT, $this->authHeader(token: $token))->assertJsonPath('uses_streets', $usesStreets);
        }

        Http::assertSentCount(1);
    }

    public function test_the_way_from_where_the_delivery_man_is_stays_hidden_from_the_staff(): void
    {
        [$deliveryManId] = $this->createAccount();
        [, $staffToken] = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $this->turnStreetsOn();
        $this->saveCurrentLocation(deliveryManId: $deliveryManId, latitude: 30.00);
        $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.01);
        $this->createOrder(deliveryManId: $deliveryManId, latitude: 30.02);
        $this->fakeStreets(legs: [[1000, 60], [1000, 60]]);

        $response = $this->getJson(self::STAFF_ENDPOINT . "?delivery_man_id={$deliveryManId}", $this->authHeader(token: $staffToken))->assertOk();

        $this->assertSame([null, 'path-1'], $response->json('stops.*.path_from_previous'));
    }

    private function turnStreetsOn(): void
    {
        config(['services.google_routes.is_enabled' => true]);
        DB::table('business_settings')->insert(['type' => 'map_api_key_server', 'value' => 'test-key']);
    }

    /**
     * @param array<int, array{0: int, 1: int}> $legs meters and seconds
     * @param array<int, int>|null $order
     */
    private function fakeStreets(array $legs, ?array $order = null): void
    {
        Http::fake(['routes.googleapis.com/*' => Http::response(['routes' => [array_filter([
            'optimizedIntermediateWaypointIndex' => $order,
            'legs' => array_map(fn (array $leg, int $index): array => ['distanceMeters' => $leg[0], 'duration' => "{$leg[1]}s", 'polyline' => ['encodedPolyline' => "path-{$index}"]], $legs, array_keys($legs)),
        ])]])]);
    }

    private function authHeader(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function createAccount(DeliveryManAppRole $role = DeliveryManAppRole::DeliveryMan): array
    {
        $accountId = DB::table('delivery_men')->insertGetId(['f_name' => 'Omar', 'l_name' => 'Hassan', 'country_code' => '+20', 'phone' => fake()->unique()->numerify('5########'), 'is_active' => 1, 'app_role' => $role->value]);
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return [$accountId, $token];
    }

    private function createOrder(?int $deliveryManId, string $status = 'out_for_delivery', ?float $latitude = null, ?string $link = null): int
    {
        return DB::table('orders')->insertGetId([
            'is_guest' => 1,
            'order_status' => $status,
            'order_amount' => 450,
            'delivery_man_id' => $deliveryManId,
            'order_source' => 'easy_orders',
            'shipping_address_data' => json_encode(['contact_person_name' => 'Mona Adel', 'phone' => '01000000000', 'address' => 'Nasr City', 'location_link' => $link, 'latitude' => $latitude, 'longitude' => $latitude === null ? null : 31.2]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function arrange(int $deliveryManId, array $orderIds): TestResponse
    {
        [, $staffToken] = $this->createAccount(role: DeliveryManAppRole::Admin);

        return $this->putJson(self::STAFF_ENDPOINT, ['delivery_man_id' => $deliveryManId, 'order_ids' => $orderIds], $this->authHeader(token: $staffToken));
    }

    private function saveCurrentLocation(int $deliveryManId, float $latitude): void
    {
        DB::table('delivery_man_locations')->insert(['delivery_man_id' => $deliveryManId, 'latitude' => $latitude, 'longitude' => 31.2, 'recorded_at' => now()->subMinutes(5)]);
    }

    private function createTables(): void
    {
        Schema::create('business_settings', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->longText('value')->nullable();
            $table->timestamps();
        });
        Schema::create('storages', function (Blueprint $table) {
            $table->id();
            $table->string('data_type');
            $table->string('data_id', 100)->index();
            $table->string('key')->nullable();
            $table->string('value')->nullable();
            $table->timestamps();
        });
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->string('f_name')->nullable();
            $table->string('l_name')->nullable();
            $table->string('country_code')->nullable();
            $table->string('phone')->nullable();
            $table->boolean('is_active')->default(1);
            $table->string('app_role')->nullable();
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('customer_id')->nullable();
            $table->boolean('is_guest')->default(0);
            $table->string('order_status')->default('pending');
            $table->string('payment_status')->default('unpaid');
            $table->string('payment_method')->nullable();
            $table->string('order_source')->default('app');
            $table->string('external_order_id')->nullable();
            $table->decimal('order_amount', 40, 20)->default(0);
            $table->decimal('shipping_cost', 40, 20)->default(0);
            $table->decimal('edit_due_amount', 40, 20)->default(0);
            $table->boolean('is_shipping_free')->default(false);
            $table->decimal('extra_discount', 40, 20)->default(0);
            $table->string('extra_discount_type')->nullable();
            $table->decimal('discount_amount', 40, 20)->default(0);
            $table->decimal('refer_and_earn_discount', 40, 20)->default(0);
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->string('governorate', 100)->nullable();
            $table->string('area', 100)->nullable();
            $table->date('scheduled_for')->nullable();
            $table->string('delivery_period', 50)->nullable();
            $table->unsignedInteger('manual_rank')->nullable();
            $table->unsignedBigInteger('shipping_address')->nullable();
            $table->text('shipping_address_data')->nullable();
            $table->text('order_note')->nullable();
            $table->string('order_type')->default('default_type');
            $table->timestamps();
        });
        Schema::create('order_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->integer('qty')->default(0);
            $table->decimal('price', 40, 20)->default(0);
            $table->decimal('discount', 40, 20)->default(0);
            $table->decimal('tax', 40, 20)->default(0);
            $table->string('tax_model')->nullable();
            $table->timestamps();
        });
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('order_id');
            $table->bigInteger('user_id');
            $table->string('user_type');
            $table->string('status');
            $table->string('cause')->nullable();
            $table->timestamps();
        });

        foreach ([
            '2026_10_29_002728_create_delivery_man_devices_table.php',
            '2026_12_16_002853_create_delivery_man_locations_table.php',
            '2027_01_02_120000_create_map_link_locations_table.php',
        ] as $migration) {
            (require base_path('database/migrations/' . $migration))->up();
        }
    }
}
