<?php

namespace Tests\Unit;

use App\Services\DeliveryRoutePlanner;
use PHPUnit\Framework\TestCase;

class DeliveryRoutePlannerTest extends TestCase
{
    /** Stops on one street going north, numbered from the south. */
    private const STREET = [1 => [30.01, 31.2], 2 => [30.02, 31.2], 3 => [30.03, 31.2], 4 => [30.04, 31.2]];

    public function test_stops_follow_the_street_from_where_the_delivery_man_is(): void
    {
        $planner = new DeliveryRoutePlanner();

        $this->assertSame([1, 2, 3, 4], $planner->plan(stopIds: [3, 1, 4, 2], points: self::STREET, start: [30.0, 31.2]));
        $this->assertSame([4, 3, 2, 1], $planner->plan(stopIds: [3, 1, 4, 2], points: self::STREET, start: [30.05, 31.2]));
    }

    public function test_without_a_start_the_route_begins_at_one_end(): void
    {
        $route = (new DeliveryRoutePlanner())->plan(stopIds: [2, 4, 1, 3], points: self::STREET);

        $this->assertContains($route, [[1, 2, 3, 4], [4, 3, 2, 1]]);
    }

    public function test_a_crossing_route_is_untangled(): void
    {
        // Always taking the nearest stop passes the start twice: 2, back to 1, then all the way to 3.
        $points = [1 => [30.0, 31.05], 2 => [30.0, 30.96], 3 => [30.0, 30.80]];

        $this->assertSame([1, 2, 3], (new DeliveryRoutePlanner())->plan(stopIds: [1, 2, 3], points: $points, start: [30.0, 31.0]));
    }

    public function test_stops_without_a_point_come_last(): void
    {
        $this->assertSame([1, 2, 9, 8], (new DeliveryRoutePlanner())->plan(stopIds: [9, 2, 8, 1], points: self::STREET, start: [30.0, 31.2]));
    }

    public function test_arranged_stops_come_first_and_the_others_follow_from_the_last_of_them(): void
    {
        $planner = new DeliveryRoutePlanner();

        // 1 and 2 are on the way to 4, yet the one put first stays first.
        $this->assertSame([4, 3, 2, 1], $planner->plan(stopIds: [1, 2, 3, 4], points: self::STREET, arrangedIds: [4], start: [30.0, 31.2]));
        $this->assertSame([4, 1, 2, 3], $planner->plan(stopIds: [1, 2, 3, 4], points: self::STREET, arrangedIds: [4, 1], start: [30.0, 31.2]));
        $this->assertSame([4, 9, 2, 1, 8], $planner->plan(stopIds: [1, 2, 4, 8, 9], points: self::STREET, arrangedIds: [4, 9], start: [30.0, 31.2]));
    }

    public function test_a_new_stop_goes_after_arranged_stops_that_have_no_point(): void
    {
        $this->assertSame([8, 9, 1], (new DeliveryRoutePlanner())->plan(stopIds: [1, 8, 9], points: self::STREET, arrangedIds: [8, 9]));
    }

    public function test_no_stops_give_an_empty_route(): void
    {
        $this->assertSame([], (new DeliveryRoutePlanner())->plan(stopIds: [], points: []));
    }
}
