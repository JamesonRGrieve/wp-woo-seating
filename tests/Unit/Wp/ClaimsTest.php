<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Tests\Unit\Wp;

use PHPUnit\Framework\TestCase;
use SeatMap\Claim;
use SeatMap\Wp\Claims;
use SeatMap\Wp\Plugin;

final class ClaimsTest extends TestCase
{
    protected function setUp(): void
    {
        Plugin::boot();
        Claims::install();
        self::database()->query('DELETE FROM ' . self::database()->prefix . 'seatmap_claims');
    }

    public function testOnlyOneCartHasAPlace(): void
    {
        self::assertTrue(Claims::hold(1, 'b1', 'ann', 900));
        self::assertFalse(Claims::hold(1, 'b1', 'bob', 900));
        self::assertTrue(Claims::hold(1, 'b1', 'ann', 900), 'in the same second nothing changes, and it is still theirs');
        self::assertTrue(Claims::hold(2, 'b1', 'bob', 900), 'another event has places of its own');
        self::assertEqualsWithDelta(time() + 900, strtotime((Claims::of(1)['b1']->until ?? '') . ' UTC'), 5.0);
    }

    public function testAHoldThatRanOutIsForAnybody(): void
    {
        Claims::hold(1, 'b1', 'ann', -1);

        self::assertTrue(Claims::hold(1, 'b1', 'bob', 900));
        self::assertFalse(Claims::sell(1, 'b1', 'ann', 11), 'too late');
        self::assertTrue(Claims::sell(1, 'b1', 'bob', 12));
    }

    public function testWhoeverIsLateStillGetsAPlaceNobodyTook(): void
    {
        Claims::hold(1, 'b1', 'ann', -1);

        self::assertTrue(Claims::sell(1, 'b1', 'ann', 11));
        self::assertTrue(Claims::sell(1, 'b2', 'ann', 11), 'its row can be gone too');
    }

    public function testAPlaceIsSoldOnce(): void
    {
        Claims::sell(1, 'b1', 'ann', 11);

        self::assertFalse(Claims::sell(1, 'b1', 'bob', 12));
        self::assertFalse(Claims::sell(1, 'b1', 'ann', 13), 'not to the same person either');
        self::assertFalse(Claims::hold(1, 'b1', 'ann', 900));
        self::assertTrue(Claims::sell(1, 'b1', 'ann', 11), 'asking twice for one order is fine');
        Claims::release(1, 'b1', 'ann');
        self::assertSame([11], array_map(static fn(Claim $claim): int => $claim->order, array_values(Claims::of(1))));
    }

    public function testGivingBack(): void
    {
        Claims::hold(1, 'b1', 'ann', 900);
        Claims::release(1, 'b1', 'bob');
        self::assertCount(1, Claims::of(1));
        Claims::giveBack(0);
        self::assertCount(1, Claims::of(1), 'no order is not every cart');
        Claims::release(1, 'b1', 'ann');
        self::assertSame([], Claims::of(1));

        Claims::sell(1, 'b1', 'ann', 11);
        Claims::sell(1, 'b2', 'ann', 11);
        Claims::sell(1, 'b3', 'bob', 12);
        Claims::giveBack(11);
        self::assertSame(['b3'], array_keys(Claims::of(1)));
    }

    private static function database(): \wpdb
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        return $wpdb;
    }
}
