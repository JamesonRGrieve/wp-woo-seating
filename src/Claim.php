<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap;

/** Who has a place: a cart until a certain moment, or an order for good. */
final readonly class Claim
{
    /**
     * @param string $until in UTC, such as 2027-01-31 18:00:00
     * @param int $order 0 while it is only in a cart
     */
    public function __construct(public string $cart, public string $until, public int $order = 0) {}

    /** A hold that has run out counts as free, whether or not its row is still there. */
    public function state(string $now, string $cart): State
    {
        return match (true) {
            $this->order > 0 => State::Sold,
            $this->until <= $now => State::Free,
            $this->cart === $cart => State::Yours,
            default => State::Held,
        };
    }
}
