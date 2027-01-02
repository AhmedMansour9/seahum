<?php

namespace Tests\Feature;

use App\Enums\MapLinkStatus;
use App\Services\MapLinkResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MapLinkResolverTest extends TestCase
{
    private const SHORT_LINK = 'https://maps.app.goo.gl/pyramid?g_st=ac';
    private const PLACE_URL = 'https://www.google.com/maps/place/Great+Pyramid/data=!4m2!3m1!1s0x14584587ac8f291b:0x810c2f3fa2a52424!18m1!1e1';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    #[DataProvider('linksWithTheirPoint')]
    public function test_a_link_carrying_the_point_needs_no_request(string $link): void
    {
        $this->assertSame(['status' => MapLinkStatus::Found, 'latitude' => 29.9792, 'longitude' => 31.1342], app(MapLinkResolver::class)->resolve(link: $link));
    }

    public static function linksWithTheirPoint(): array
    {
        return [
            'pin' => ['https://www.google.com/maps/place/Great+Pyramid/@30.5,31.9,17z/data=!3m1!4b1!4m6!3m5!1s0x1:0x2!8m2!3d29.9792!4d31.1342!16zL20'],
            'whatsapp location' => ['https://maps.google.com/?q=29.9792,31.1342'],
            'encoded comma' => ['https://www.google.com/maps/search/?api=1&query=29.9792%2C31.1342'],
            'searched point' => ['https://www.google.com/maps/search/29.9792,+31.1342?entry=tts'],
            'degrees and minutes' => ['https://www.google.com/maps/place/29%C2%B058%2745.12%22N+31%C2%B008%2703.12%22E/'],
            'plain http' => [' http://maps.google.com/maps?q=loc:29.9792,31.1342 '],
            'cookies page' => ['https://consent.google.com/m?continue=https%3A%2F%2Fwww.google.com%2Fmaps%3Fq%3D29.9792%2C31.1342&gl=DE'],
        ];
    }

    public function test_a_short_link_is_followed_to_its_point(): void
    {
        Http::fake(['maps.app.goo.gl/*' => Http::response('', 302, ['Location' => 'https://www.google.com/maps/place/Great+Pyramid/data=!8m2!3d29.9792!4d31.1342'])]);

        $result = app(MapLinkResolver::class)->resolve(link: self::SHORT_LINK);

        $this->assertSame([29.9792, 31.1342], [$result['latitude'], $result['longitude']]);
        Http::assertSentCount(1);
    }

    public function test_a_link_naming_only_the_place_takes_the_point_from_googles_answer_not_the_map_centre(): void
    {
        Http::fake([
            'maps.app.goo.gl/*' => Http::response('', 302, ['Location' => self::PLACE_URL]),
            'www.google.com/maps/place/*' => Http::response('<meta content="https://maps.google.com/maps/api/staticmap?center=30.081024%2C31.326208"><link href="/maps/preview/place?authuser=0&amp;q=Great+Pyramid&amp;pb=abc" as="fetch">'),
            'www.google.com/maps/preview/place*' => Http::response(")]}'\n[[[3450.6,31.326208,30.081024]],[null,null,29.9792,31.1342],\"0x14584587ac8f291b\"]"),
        ]);

        $result = app(MapLinkResolver::class)->resolve(link: self::SHORT_LINK);

        $this->assertSame([29.9792, 31.1342], [$result['latitude'], $result['longitude']]);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/maps/preview/place?authuser=0&q=Great'));
    }

    public function test_the_map_centre_is_never_taken_for_the_place_and_it_is_asked_for_again_later(): void
    {
        Http::fake([
            'www.google.com/maps/preview/place*' => Http::response("[[[55239.3,31.326208,30.081024]],null]"),
            'www.google.com/*' => Http::response('<meta content="staticmap?center=30.081024%2C31.326208"><link href="/maps/preview/place?q=Great">'),
        ]);

        $this->assertSame(MapLinkStatus::Failed, app(MapLinkResolver::class)->resolve(link: self::PLACE_URL)['status']);
    }

    public function test_an_answer_that_cannot_be_read_is_asked_for_again(): void
    {
        Http::fake([
            'www.google.com/maps/preview/place*' => Http::sequence()->push("\x01\x9d@(")->push('[null,null,29.9792,31.1342]'),
            'www.google.com/*' => Http::response('<link href="/maps/preview/place?q=Great">'),
        ]);

        $this->assertSame(MapLinkStatus::Found, app(MapLinkResolver::class)->resolve(link: self::PLACE_URL)['status']);
    }

    public function test_a_place_behind_the_cookies_page_is_reached_by_the_way_that_page_gives(): void
    {
        Http::fake([
            'maps.app.goo.gl/*' => Http::response('', 302, ['Location' => self::PLACE_URL]),
            'consent.google.com/*' => Http::response('', 303, ['Location' => self::PLACE_URL . '?ucbcb=1']),
            'www.google.com/maps/place/*ucbcb=1' => Http::response('<link href="/maps/preview/place?q=Great">'),
            'www.google.com/maps/place/*' => Http::response('', 302, ['Location' => 'https://consent.google.com/ml?continue=' . urlencode(self::PLACE_URL)]),
            'www.google.com/maps/preview/place*' => Http::response('[null,null,29.9792,31.1342]'),
        ]);

        $result = app(MapLinkResolver::class)->resolve(link: self::SHORT_LINK);

        $this->assertSame([29.9792, 31.1342], [$result['latitude'], $result['longitude']]);
    }

    #[DataProvider('linksOutsideGoogleMaps')]
    public function test_addresses_outside_google_maps_are_never_requested(string $link): void
    {
        $this->assertSame(MapLinkStatus::NoLocation, app(MapLinkResolver::class)->resolve(link: $link)['status']);
        Http::assertNothingSent();
    }

    public static function linksOutsideGoogleMaps(): array
    {
        return [
            'another site' => ['https://example.com/maps?q=29.9792,31.1342'],
            'look-alike host' => ['https://www.google.com.example.com/maps?q=29.9792,31.1342'],
            'user before host' => ['https://www.google.com@127.0.0.1/maps'],
            'another port' => ['https://www.google.com:8080/maps'],
            'local file' => ['file:///etc/passwd'],
            'google share link' => ['https://share.google/abc'],
            'cookies page to another site' => ['https://consent.google.com/m?continue=http%3A%2F%2F127.0.0.1%2Fadmin'],
            'not a link' => ['Nasr City'],
        ];
    }

    public function test_a_short_link_leading_outside_google_maps_is_not_followed(): void
    {
        Http::fake(['goo.gl/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data'])]);

        $this->assertSame(MapLinkStatus::NoLocation, app(MapLinkResolver::class)->resolve(link: 'https://goo.gl/abc')['status']);
        Http::assertSentCount(1);
    }

    public function test_endless_redirects_stop(): void
    {
        Http::fake(['maps.app.goo.gl/*' => Http::response('', 302, ['Location' => '/again'])]);

        $this->assertSame(MapLinkStatus::NoLocation, app(MapLinkResolver::class)->resolve(link: self::SHORT_LINK)['status']);
        Http::assertSentCount(7);
    }

    public function test_a_point_outside_egypt_is_not_used(): void
    {
        $this->assertSame(
            ['status' => MapLinkStatus::NoLocation, 'latitude' => null, 'longitude' => null],
            app(MapLinkResolver::class)->resolve(link: 'https://maps.google.com/?q=48.8584,2.2945'),
        );
    }

    public function test_a_link_google_did_not_answer_can_be_tried_again_but_a_deleted_one_cannot(): void
    {
        Http::fakeSequence()
            ->push('', 503)
            ->pushResponse(fn () => throw new ConnectionException('timeout'))
            ->push('', 404);
        $resolver = app(MapLinkResolver::class);

        $this->assertSame(MapLinkStatus::Failed, $resolver->resolve(link: self::SHORT_LINK)['status']);
        $this->assertSame(MapLinkStatus::Failed, $resolver->resolve(link: self::SHORT_LINK)['status']);
        $this->assertSame(MapLinkStatus::NoLocation, $resolver->resolve(link: self::SHORT_LINK)['status']);
    }
}
