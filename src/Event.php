<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap;

/** What is sold from one plan. */
final readonly class Event
{
    /**
     * @param string $word what a place is called there, such as Booth; empty for the usual word
     * @param int $most how many places one cart may hold; 0 for any number
     */
    private function __construct(public int $id, public string $title, public string $word, public int $most, public Plan $plan) {}

    public static function read(int $id, string $title, mixed $stored): self
    {
        $stored = Stored::list($stored);

        return new self($id, $title, trim(Stored::text($stored['word'] ?? '')), Stored::number($stored['most'] ?? 0), Plan::read($stored['plan'] ?? []));
    }
}
