<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap;

/** What a customer sees of a place. Each has a colour of its own: a place in another cart isn't sold. */
enum State: string
{
    case Free = 'free';
    case Yours = 'yours';
    case Held = 'held';
    case Sold = 'sold';

    /** Nobody has it, but the event isn't on sale yet. */
    case Reserved = 'reserved';
}
