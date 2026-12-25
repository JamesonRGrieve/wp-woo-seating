<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Wp;

use SeatMap\Claim;
use SeatMap\State;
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

    /**
     * Puts a place in a cart, or keeps it there longer. False when somebody else has it.
     *
     * @param int $order the order that is about to be paid, if any
     */
    public static function hold(int $event, string $place, string $cart, int $seconds, int $order = 0): bool
    {
        if ($cart === '') {
            return false; // what is sold has no cart either
        }
        self::write($event, $place, new Claim($cart, gmdate('Y-m-d H:i:s', time() + $seconds), $order), $cart);

        $claim = self::find($event, $place);

        // What was already sold to this order stays sold, even if it has to be paid after all.
        return $claim !== null && ($claim->cart === $cart || ($order > 0 && $claim->order === $order));
    }

    /**
     * Gives a place to an order for good. Its time may have run out, as long as nobody else took it. False when somebody
     * did.
     *
     * @param string $cart the cart that the order came from
     */
    public static function sell(int $event, string $place, string $cart, int $order): bool
    {
        self::write($event, $place, new Claim('', Claim::FOREVER, $order), $cart);
        $claim = self::find($event, $place);

        return $claim !== null && $claim->order === $order && $claim->until === Claim::FOREVER;
    }

    /** Out of a cart. A place that an order waits for stays until that is paid, cancelled or too late. */
    public static function release(int $event, string $place, string $cart): void
    {
        if ($cart !== '') {
            self::database()->delete(self::table(), ['event' => $event, 'place' => $place, 'cart' => $cart, 'order_id' => 0], ['%d', '%s', '%s', '%d']);
        }
    }

    /** What an order has, or only one place of it. */
    public static function giveBack(int $order, int $event = 0, string $place = ''): void
    {
        // An order without a number would be every cart.
        if ($order > 0) {
            self::database()->delete(self::table(), ['order_id' => $order] + ($place === '' ? [] : ['event' => $event, 'place' => $place]));
        }
    }

    /** Whether an order that isn't paid still has time. */
    public static function waits(int $order): bool
    {
        $wpdb = self::database();

        return $wpdb->get_var(Stored::text($wpdb->prepare('SELECT 1 FROM %i WHERE order_id = %d AND until > %s LIMIT 1', self::table(), $order, self::now()))) !== null;
    }

    public static function state(int $event, string $place, string $cart): State
    {
        return self::find($event, $place)?->state(self::now(), $cart) ?? State::Free;
    }

    /**
     * @return array<string, Claim> by the id of the place, those that have run out included
     *
     * @phpstan-impure
     */
    public static function of(int $event): array
    {
        $wpdb = self::database();
        $claims = [];
        foreach (array_map(Stored::list(...), Stored::list($wpdb->get_results(Stored::text($wpdb->prepare('SELECT * FROM %i WHERE event = %d', self::table(), $event)), 'ARRAY_A'))) as $row) {
            $claims[Stored::text($row['place'] ?? '')] = self::read($row);
        }

        return $claims;
    }

    /** @return array<string, Claim> what is sold for good, by the id of the place */
    public static function sold(int $event): array
    {
        return array_filter(self::of($event), static fn(Claim $claim): bool => $claim->until === Claim::FOREVER);
    }

    /** Only over a claim of the same cart, one whose time has run out, or for a sale one of the same order. */
    private static function write(int $event, string $place, Claim $claim, string $cart): void
    {
        $wpdb = self::database();
        $wpdb->query(Stored::text($wpdb->prepare("UPDATE %i SET cart = %s, until = %s, order_id = %d WHERE event = %d AND place = %s AND (until <= %s OR (cart = %s AND cart <> '') OR (order_id = %d AND order_id > 0))", self::table(), $claim->cart, $claim->until, $claim->order, $event, $place, self::now(), $cart, $claim->until === Claim::FOREVER ? $claim->order : 0)));
        $wpdb->query(Stored::text($wpdb->prepare('INSERT IGNORE INTO %i (event, place, cart, until, order_id) VALUES (%d, %s, %s, %s, %d)', self::table(), $event, $place, $claim->cart, $claim->until, $claim->order)));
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
