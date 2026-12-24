<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Wp;

use SeatMap\Claim;
use SeatMap\Stored;

/**
 * Who has which place. The table has at most one row for each place of an event: its key. So of two people who want the
 * same place at the same moment, the database itself turns one away, whichever checkout or server they are on. Nothing
 * here first looks whether a place is free and then takes it: each change says in one statement when it may happen, and
 * looking comes after it.
 */
final class Claims
{
    private const VERSION = '1';
    private const OPTION = 'seatmap_claims_version';

    /** Also runs after an update, when nothing activates the plugin again. */
    public static function install(): void
    {
        if (get_option(self::OPTION) === self::VERSION) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta('CREATE TABLE ' . self::table() . ' (
            event bigint(20) unsigned NOT NULL,
            place varchar(40) NOT NULL,
            cart varchar(64) NOT NULL,
            until datetime NOT NULL,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (event, place),
            KEY order_id (order_id)
        ) ' . self::database()->get_charset_collate() . ';');
        update_option(self::OPTION, self::VERSION);
    }

    /** Puts a place in a cart, or keeps it there longer. False when somebody else has it. */
    public static function hold(int $event, string $place, string $cart, int $seconds): bool
    {
        $wpdb = self::database();
        $until = gmdate('Y-m-d H:i:s', time() + $seconds);
        $wpdb->query(Stored::text($wpdb->prepare('UPDATE %i SET cart = %s, until = %s WHERE event = %d AND place = %s AND order_id = 0 AND (cart = %s OR until <= %s)', self::table(), $cart, $until, $event, $place, $cart, self::now())));
        $wpdb->query(Stored::text($wpdb->prepare('INSERT IGNORE INTO %i (event, place, cart, until) VALUES (%d, %s, %s, %s)', self::table(), $event, $place, $cart, $until)));
        $claim = self::find($event, $place);

        return $claim !== null && $claim->order === 0 && $claim->cart === $cart;
    }

    /**
     * Gives a place to an order, before it is paid. It may have run out in the cart, as long as nobody else took it.
     * False when somebody did: then the order must not be paid.
     */
    public static function sell(int $event, string $place, string $cart, int $order): bool
    {
        $wpdb = self::database();
        $wpdb->query(Stored::text($wpdb->prepare('UPDATE %i SET cart = %s, order_id = %d WHERE event = %d AND place = %s AND order_id = 0 AND (cart = %s OR until <= %s)', self::table(), $cart, $order, $event, $place, $cart, self::now())));
        $wpdb->query(Stored::text($wpdb->prepare('INSERT IGNORE INTO %i (event, place, cart, until, order_id) VALUES (%d, %s, %s, %s, %d)', self::table(), $event, $place, $cart, self::now(), $order)));

        return self::find($event, $place)?->order === $order;
    }

    /** Out of a cart. What was sold meanwhile stays sold. */
    public static function release(int $event, string $place, string $cart): void
    {
        self::database()->delete(self::table(), ['event' => $event, 'place' => $place, 'cart' => $cart, 'order_id' => 0], ['%d', '%s', '%s', '%d']);
    }

    /** All places of an order that was cancelled or refunded. */
    public static function giveBack(int $order): void
    {
        // An order without a number would be every cart.
        if ($order > 0) {
            self::database()->delete(self::table(), ['order_id' => $order], ['%d']);
        }
    }

    /** @return array<string, Claim> by the id of the place, those that have run out included */
    public static function of(int $event): array
    {
        $wpdb = self::database();
        $claims = [];
        foreach (array_map(Stored::list(...), Stored::list($wpdb->get_results(Stored::text($wpdb->prepare('SELECT * FROM %i WHERE event = %d', self::table(), $event)), 'ARRAY_A'))) as $row) {
            $claims[Stored::text($row['place'] ?? '')] = self::read($row);
        }

        return $claims;
    }

    private static function find(int $event, string $place): ?Claim
    {
        $wpdb = self::database();
        $row = Stored::list($wpdb->get_row(Stored::text($wpdb->prepare('SELECT * FROM %i WHERE event = %d AND place = %s', self::table(), $event, $place)), 'ARRAY_A'));

        return $row === [] ? null : self::read($row);
    }

    /** @param array<array-key, mixed> $row */
    private static function read(array $row): Claim
    {
        return new Claim(Stored::text($row['cart'] ?? ''), Stored::text($row['until'] ?? ''), Stored::number($row['order_id'] ?? 0));
    }

    private static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private static function table(): string
    {
        return self::database()->prefix . 'seatmap_claims';
    }

    private static function database(): \wpdb
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        return $wpdb;
    }
}
