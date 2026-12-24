<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap;

/** Where the places of an event are. */
final readonly class Plan
{
    /**
     * @param int $picture the attachment drawn under the places; 0 for none
     * @param array<string, Place> $places by their id, in the order in which they are read out
     */
    private function __construct(public int $width, public int $height, public int $picture, public array $places) {}

    public static function read(mixed $stored): self
    {
        $stored = Stored::list($stored);
        $places = [];
        foreach (array_map(Place::read(...), Stored::list($stored['places'] ?? [])) as $place) {
            if ($place !== null) {
                $places[$place->id] ??= $place; // of two places with one id, a sale could belong to either
            }
        }

        return new self(max(1, Stored::number($stored['width'] ?? 0)), max(1, Stored::number($stored['height'] ?? 0)), Stored::number($stored['picture'] ?? 0), $places);
    }
}
