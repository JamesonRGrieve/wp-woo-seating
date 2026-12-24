<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Tests\Unit\Wp;

use PHPUnit\Framework\TestCase;
use SeatMap\Claim;
use SeatMap\State;
use SeatMap\Wp\Claims;

final class ClaimsTest extends TestCase
{
    protected function setUp(): void
    {
        /** @var \wpdb $wpdb */
        global $wpdb;
        Claims::install();
        $wpdb->query("DELETE FROM {$wpdb->prefix}seatmap_claims");
    }

    public function testOnlyOneCartHasAPlace(): void
    {
        self::assertTrue(Claims::hold(1, 'b1', 'ann', 900));
        self::assertFalse(Claims::hold(1, 'b1', 'bob', 900));
        self::assertTrue(Claims::hold(1, 'b1', 'ann', 900), 'in the same second nothing changes, and it is still theirs');
        self::assertTrue(Claims::hold(2, 'b1', 'bob', 900), 'another event has places of its own');
        self::assertFalse(Claims::hold(1, 'b2', '', 900), 'nobody is nobody');
        self::assertEqualsWithDelta(time() + 900, strtotime((Claims::of(1)['b1']->until ?? '') . ' UTC'), 5.0);
        self::assertSame([State::Yours, State::Held, State::Free], [Claims::state(1, 'b1', 'ann'), Claims::state(1, 'b1', 'bob'), Claims::state(1, 'b2', 'ann')]);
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
        self::assertFalse(Claims::sell(1, 'b1', '', 14), 'a sold place has no cart, and that is not a cart of its own');
        self::assertFalse(Claims::hold(1, 'b1', 'ann', 900));
        self::assertTrue(Claims::sell(1, 'b1', 'ann', 11), 'asking twice for one order is fine');
        self::assertTrue(Claims::hold(1, 'b1', 'ann', 900, 11), 'an order never holds less than it bought');
        Claims::release(1, 'b1', 'ann');
        Claims::release(1, 'b1', '');
        self::assertSame(State::Sold, Claims::state(1, 'b1', 'ann'));
    }

    public function testAnUnpaidOrderHoldsItsPlacesForAWhile(): void
    {
        self::assertTrue(Claims::hold(1, 'b1', 'ann', 900, 11));
        self::assertTrue(Claims::waits(11));
        Claims::release(1, 'b1', 'ann');
        self::assertSame(State::Held, Claims::state(1, 'b1', 'bob'), 'the cart is emptied before some payments arrive');

        self::assertTrue(Claims::hold(1, 'b1', 'ann', -1, 11));
        self::assertFalse(Claims::waits(11));
        self::assertTrue(Claims::hold(1, 'b1', 'bob', 900));
        self::assertSame(0, Claims::of(1)['b1']->order ?? null);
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

        foreach (['b1' => 11, 'b2' => 11, 'b3' => 11, 'b4' => 12] as $place => $order) {
            Claims::sell(1, $place, 'ann', $order);
        }
        Claims::giveBack(11, 1, 'b2');
        self::assertSame(['b1' => 11, 'b3' => 11, 'b4' => 12], array_map(static fn(Claim $claim): int => $claim->order, Claims::of(1)));
        Claims::giveBack(11);
        self::assertSame(['b4'], array_keys(Claims::of(1)));
    }
}
