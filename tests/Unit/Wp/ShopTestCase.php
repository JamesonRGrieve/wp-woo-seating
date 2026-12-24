<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Tests\Unit\Wp;

use PHPUnit\Framework\TestCase;
use SeatMap\State;
use SeatMap\Stored;
use SeatMap\Wp\Cart;
use SeatMap\Wp\Claims;
use SeatMap\Wp\Events;
use SeatMap\Wp\Orders;

/** Each test starts with an empty cart, and an event with two booths for 10 and one that isn't for sale. */
abstract class ShopTestCase extends TestCase
{
    private static bool $started = false;

    protected int $product = 0;
    protected int $event = 0;

    protected function setUp(): void
    {
        if (!self::$started) {
            self::$started = true;
            Claims::install();
            Events::register();
            Cart::register();
            Orders::register();
            add_filter('wp_redirect', '__return_false');
            add_filter('woocommerce_set_cookie_enabled', '__return_false');
        }
        $_POST = [];
        self::cart()->empty_cart();
        self::session()->set('seatmap_cart', 'ann');
        self::session()->set('order_awaiting_payment', null);
        wc_clear_notices();
        self::database()->query('DELETE FROM ' . self::database()->prefix . 'seatmap_claims');
        $this->product = self::product('Booth');
        $this->event = Events::save(0, 'Spring Fair', $this->plan());
    }

    /**
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    protected function plan(array $more = []): array
    {
        $place = ['x' => 10, 'y' => 10, 'width' => 5, 'height' => 5, 'product' => $this->product];

        return $more + ['word' => 'Booth', 'plan' => ['width' => 100, 'height' => 100, 'places' => [
            ['id' => 'b1', 'name' => 'B1'] + $place,
            ['id' => 'b2', 'name' => 'B2'] + $place,
            ['id' => 'stage', 'name' => 'Stage', 'product' => 0] + $place,
        ]]];
    }

    protected function choose(string ...$places): void
    {
        $_POST = [Cart::EVENT => (string) $this->event, Cart::CHOSEN => $places];
        do_action('wp_loaded');
        $_POST = [];
    }

    /** @return list<string> the places in the cart */
    protected static function chosen(): array
    {
        return array_values(array_map(static fn(mixed $line): string => Stored::text(Stored::list($line)[Cart::PLACE] ?? ''), self::cart()->get_cart()));
    }

    protected function state(string $place, string $cart = 'ann'): State
    {
        return Claims::state($this->event, $place, $cart);
    }

    /** As if the time of every claim had run out. */
    protected static function wait(): void
    {
        self::database()->query('UPDATE ' . self::database()->prefix . "seatmap_claims SET until = '2020-01-01 00:00:00' WHERE cart <> ''");
    }

    /** What WooCommerce tells the visitor. */
    protected static function said(): string
    {
        $said = '';
        foreach (wc_get_notices('error') as $notice) {
            $said .= Stored::text(Stored::list($notice)['notice'] ?? '') . "\n";
        }
        wc_clear_notices();

        return $said;
    }

    protected static function product(string $name): int
    {
        $product = new \WC_Product_Simple();
        $product->set_name($name);
        $product->set_regular_price('10');

        return $product->save();
    }

    protected static function cart(): \WC_Cart
    {
        $cart = WC()->cart;
        self::assertInstanceOf(\WC_Cart::class, $cart);

        return $cart;
    }

    protected static function session(): \WC_Session
    {
        $session = WC()->session;
        self::assertInstanceOf(\WC_Session::class, $session);

        return $session;
    }

    private static function database(): \wpdb
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        return $wpdb;
    }
}
