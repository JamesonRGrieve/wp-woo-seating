<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap;

/** Who has a place: a cart or an unpaid order until a certain moment, or a sale for good. */
final readonly class Claim
{
    /** In place of a moment: sold. The database compares it like any other. */
    public const FOREVER = '9999-12-31 00:00:00';

    /**
     * @param string $cart empty once it's sold: from then on it is no cart's to change
     * @param string $until in UTC, such as 2027-01-31 18:00:00
     * @param int $order 0 while it is only in a cart
     */
    public function __construct(public string $cart, public string $until, public int $order = 0) {}

    /** A hold that has run out counts as free, whether or not its row is still there. */
    public function state(string $now, string $cart): State
    {
        return match (true) {
            $this->until === self::FOREVER => State::Sold,
            $this->until <= $now => State::Free,
            $this->cart === $cart => State::Yours,
            default => State::Held,
        };
    }
}
