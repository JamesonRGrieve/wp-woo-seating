<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Wp;

use SeatMap\Claim;
use SeatMap\Event;
use SeatMap\Stored;

/**
 * Before an event is on sale, whoever had a place at the one before it may take the same place again, with a link of
 * their own. The link names their order and is signed; the places come from that order each time, so a place that was
 * refunded since is no longer theirs.
 */
final class Rebooking
{
    /** In the address of the plan, and in its form. */
    public const CODE = 'seatmap_code';

    public static function code(int $event, int $order): string
    {
        return "{$order}-" . substr(hash_hmac('sha256', "seatmap {$event} {$order}", wp_salt()), 0, 32);
    }

    /** @return list<string> the ids of the places that a link opens; none for a link that isn't ours */
    public static function places(Event $event, string $code): array
    {
        $order = (int) $code;

        return $order > 0 && hash_equals(self::code($event->id, $order), $code) ? self::buyers($event)[$order] ?? [] : [];
    }

    /** @return ?list<string> the only places that a visitor may take now; null for any */
    public static function only(Event $event, string $code): ?array
    {
        return self::early($event) ? self::places($event, $code) : null;
    }

    public static function early(Event $event): bool
    {
        return $event->early(gmdate('Y-m-d H:i:s'));
    }

    /** @return array<int, list<string>> the places at the event before, by the number of the order */
    public static function buyers(Event $event): array
    {
        $sold = $event->before > 0 ? Claims::sold($event->before) : [];
        $buyers = [];
        foreach (array_unique(array_map(static fn(Claim $claim): int => $claim->order, $sold)) as $order) {
            $buyers[$order] = array_map(strval(...), array_keys(array_filter($sold, static fn(Claim $claim): bool => $claim->order === $order)));
        }

        return $buyers;
    }

    /** What a visitor has to know above the plan: when it goes on sale, and what their link is good for. */
    public static function message(Event $event, string $code): string
    {
        if (!self::early($event)) {
            return '';
        }
        /* translators: %s: a date and time */
        $text = sprintf(__('On sale from %s.', 'wp-woo-seating'), (string) wp_date(Stored::text(get_option('date_format')) . ' ' . Stored::text(get_option('time_format')), (int) strtotime($event->opens . ' UTC')));
        $names = array_map(static fn(string $place): string => $event->plan->places[$place]->name, array_filter(self::places($event, $code), static fn(string $place): bool => isset($event->plan->places[$place])));
        if ($names !== []) {
            /* translators: %s: names of places, such as B12, B13 */
            $text .= ' ' . sprintf(__('Until then, these are kept for you: %s.', 'wp-woo-seating'), implode(', ', $names));
        } elseif ($code !== '') {
            $text .= ' ' . __('No place is kept for the link you used.', 'wp-woo-seating');
        }

        return '<p class="seatmap-opens">' . esc_html($text) . '</p>';
    }
}
