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
     * @param string $opens when everybody may buy, in UTC, such as 2027-01-31 18:00:00; empty for at once
     * @param int $before the event whose buyers may take their places again until then; 0 for none
     * @param int $page the page that shows the plan, for their links; 0 when it isn't known
     */
    private function __construct(public int $id, public string $title, public string $word, public int $most, public string $opens, public int $before, public int $page, public Plan $plan) {}

    public static function read(int $id, string $title, mixed $stored): self
    {
        $stored = Stored::list($stored);

        $opens = Stored::text($stored['opens'] ?? '');

        return new self(
            $id,
            $title,
            trim(Stored::text($stored['word'] ?? '')),
            Stored::number($stored['most'] ?? 0),
            preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $opens) === 1 ? $opens : '',
            Stored::number($stored['before'] ?? 0),
            Stored::number($stored['page'] ?? 0),
            Plan::read($stored['plan'] ?? []),
        );
    }

    /** A new event with the same places, so that whoever had one can be offered it again. */
    public function again(): self
    {
        return new self(0, $this->title, $this->word, $this->most, '', $this->id, 0, $this->plan);
    }

    public function early(string $now): bool
    {
        return $now < $this->opens;
    }
}
