<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SeatMap\Place;
use SeatMap\Plan;

final class PlanTest extends TestCase
{
    private const BOOTH = ['id' => 'b12', 'name' => 'B12', 'x' => 100, 'y' => 40, 'width' => 30, 'height' => 20];

    public function testAPlan(): void
    {
        $plan = Plan::read(['width' => 800, 'height' => 600, 'picture' => 7, 'places' => [self::BOOTH + ['round' => true, 'turned' => 405, 'product' => 9, 'section' => 'Hall A']]]);

        self::assertSame([800, 600, 7], [$plan->width, $plan->height, $plan->picture]);
        self::assertEquals(['b12' => new Place('b12', 'B12', 100, 40, 30, 20, true, 45, 9, 'Hall A')], $plan->places);
    }

    public function testOfTwoPlacesWithOneIdTheFirstCounts(): void
    {
        $plan = Plan::read(['places' => [self::BOOTH, ['name' => 'Another'] + self::BOOTH]]);

        self::assertSame(['b12' => 'B12'], array_map(static fn(Place $place): string => $place->name, $plan->places));
    }

    #[TestWith(['damaged'])]
    #[TestWith([['places' => 'none']])]
    #[TestWith([['places' => ['b12', ['id' => ''] + self::BOOTH, ['id' => 'B 12'] + self::BOOTH, ['width' => 0] + self::BOOTH, ['height' => []] + self::BOOTH]]])]
    public function testWhatIsDamagedIsLeftOut(mixed $stored): void
    {
        $plan = Plan::read($stored);

        self::assertSame([1, 1, []], [$plan->width, $plan->height, $plan->places]);
    }

    public function testWhatIsWrittenReadsTheSame(): void
    {
        $plan = Plan::read(['width' => 800, 'height' => 600, 'picture' => 7, 'places' => [self::BOOTH + ['round' => true, 'turned' => 45, 'product' => 9, 'section' => 'Hall A']]]);

        self::assertEquals($plan, Plan::read(json_decode((string) json_encode($plan->stored()), true)));
    }

    public function testPlacesThatMustStay(): void
    {
        $plan = Plan::read(['places' => [['name' => 'New name'] + self::BOOTH]]);
        $kept = $plan->keeping(['b12' => new Place('b12', 'B12', 1, 1, 1, 1), 'b13' => new Place('b13', 'B13', 1, 1, 1, 1)]);

        self::assertSame(['b12' => 'New name', 'b13' => 'B13'], array_map(static fn(Place $place): string => $place->name, $kept->places));
    }
}
