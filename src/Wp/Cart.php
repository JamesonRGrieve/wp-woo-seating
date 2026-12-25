<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Wp;

use SeatMap\Place;
use SeatMap\State;
use SeatMap\Stored;

/** Places in a cart: each is a line of its own, of one piece, that knows its event and its place. */
final class Cart
{
    public const EVENT = 'seatmap_event';
    public const PLACE = 'seatmap_place';

    /** What the plan sends: the event, and the ids of the places that were chosen. */
    public const CHOSEN = 'seatmap_places';

    /** In the session of WooCommerce, which keeps it when a visitor signs in; its own number changes then. */
    private const TOKEN = 'seatmap_cart';

    public static function register(): void
    {
        add_action('wp_loaded', self::take(...), 20);
        add_filter('woocommerce_add_to_cart_validation', self::onlyFromThePlan(...), 10, 4);
        add_action('woocommerce_after_cart_item_quantity_update', self::onlyOne(...), 10, 4);
        add_filter('woocommerce_cart_item_quantity', self::noQuantity(...), 10, 3);
        add_filter('woocommerce_store_api_product_quantity_editable', self::quantityEditable(...), 10, 3);
        add_action('woocommerce_remove_cart_item', self::remove(...), 10, 2);
        add_action('woocommerce_before_cart_emptied', self::removeAll(...), 10, 0);
        add_action('woocommerce_cart_item_restored', self::check(...), 10, 0);
        add_action('woocommerce_check_cart_items', self::check(...), 10, 0);
        add_filter('woocommerce_get_item_data', self::describe(...), 10, 2);
    }

    /** Whose places are whose. Empty when nobody is shopping, such as in a background task. */
    public static function token(): string
    {
        $session = self::session();
        if ($session === null) {
            return '';
        }
        $token = Stored::text($session->get(self::TOKEN));
        if ($token === '') {
            $token = wp_generate_password(32, false);
            $session->set(self::TOKEN, $token);
        }

        return $token;
    }

    /** Puts the places in the cart that a visitor chose on the plan, and shows the cart; or the plan again, with the reason why not. */
    public static function take(): void
    {
        $chosen = Stored::list($_POST[self::CHOSEN] ?? null);
        $cart = self::current();
        if ($chosen === [] || $cart === null) {
            return;
        }
        $event = Stored::number($_POST[self::EVENT] ?? 0);
        $code = Stored::text(wp_unslash($_POST[Rebooking::CODE] ?? ''));
        $chosen = array_unique(array_map(Stored::text(...), $chosen));
        foreach ($chosen as $place) {
            self::add($cart, $event, $place, $code);
        }
        $got = array_filter(self::places($cart), static fn(array $line): bool => $line[0] === $event && in_array($line[1], $chosen, true));
        self::remember();
        $back = wp_get_referer();
        wp_safe_redirect($got !== [] || $back === false ? wc_get_cart_url() : $back) && exit;
    }

    /** What WooCommerce has to tell, for pages where the theme doesn't show it. It doesn't have this while a page is saved. */
    public static function messages(): string
    {
        return function_exists('wc_print_notices') ? Stored::text(wc_print_notices(true)) : '';
    }

    /** Without its place, a product of a plan would be a sale of nothing in particular. */
    public static function onlyFromThePlan(mixed $allowed, mixed $product, mixed $quantity = 1, mixed $variation = 0): bool
    {
        if (!Events::sells(Stored::number($product)) && !Events::sells(Stored::number($variation))) {
            return $allowed === true;
        }
        wc_add_notice(__('Please choose your place on the plan of the event.', 'wp-woo-seating'), 'error');

        return false;
    }

    public static function onlyOne(mixed $key, mixed $quantity, mixed $before, mixed $cart): void
    {
        $key = Stored::text($key);
        if ($cart instanceof \WC_Cart && $quantity !== 1 && isset(self::places($cart)[$key])) {
            $cart->cart_contents[$key] = ['quantity' => 1] + Stored::list($cart->cart_contents[$key] ?? []);
        }
    }

    public static function noQuantity(mixed $html, mixed $key, mixed $line = []): string
    {
        return self::place($line) === null ? Stored::text($html) : '1';
    }

    public static function quantityEditable(mixed $editable, mixed $product, mixed $line = []): bool
    {
        return $editable === true && self::place($line) === null;
    }

    public static function remove(mixed $key, mixed $cart): void
    {
        $line = $cart instanceof \WC_Cart ? self::places($cart)[Stored::text($key)] ?? null : null;
        if ($line !== null) {
            Claims::release($line[0], $line[1], self::token());
        }
    }

    public static function removeAll(): void
    {
        $cart = self::current();
        foreach ($cart === null ? [] : self::places($cart) as [$event, $place]) {
            Claims::release($event, $place, self::token());
        }
    }

    /**
     * Before the cart is shown and before it is ordered: a place whose time ran out is held again, and one that somebody
     * else has by now leaves the cart. So does one that is no longer sold, or no longer as this product.
     */
    public static function check(): void
    {
        $cart = self::current();
        if ($cart === null) {
            return;
        }
        $lines = $cart->get_cart();
        foreach (self::places($cart) as $key => [$id, $name]) {
            $event = Events::find($id);
            $place = $event?->plan->places[$name] ?? null;
            $line = Stored::list($lines[$key] ?? []);
            $sold = Stored::number($line['variation_id'] ?? 0) ?: Stored::number($line['product_id'] ?? 0);
            if ($place !== null && $place->product === $sold && self::hold($id, $name)) {
                continue;
            }
            $cart->remove_cart_item($key);
            /* translators: %s: the name of a place, such as B12 */
            wc_add_notice(sprintf(__('%s is no longer available, so we took it out of your cart.', 'wp-woo-seating'), esc_html($place === null ? $name : $place->name)), 'error');
        }
    }

    /**
     * What the cart and the checkout say below the product.
     *
     * @return array<array-key, mixed>
     */
    public static function describe(mixed $data, mixed $line): array
    {
        $data = Stored::list($data);
        $found = self::place($line);
        $event = $found === null ? null : Events::find($found[0]);
        $place = $found === null ? null : $event?->plan->places[$found[1]] ?? null;

        return $event === null || $place === null ? $data : [...$data, ['key' => Events::word($event), 'value' => $place->name], ['key' => __('Event', 'wp-woo-seating'), 'value' => $event->title]];
    }

    /**
     * The event and the place of a line.
     *
     * @return ?array{int, string} null for any other product
     */
    public static function place(mixed $line): ?array
    {
        $line = Stored::list($line);
        $event = Stored::number($line[self::EVENT] ?? 0);

        return $event === 0 ? null : [$event, Stored::text($line[self::PLACE] ?? '')];
    }

    /** @return array<string, array{int, string}> by the key of the line */
    private static function places(\WC_Cart $cart): array
    {
        $places = [];
        foreach (array_map(self::place(...), $cart->get_cart()) as $key => $place) {
            if ($place !== null) {
                $places[(string) $key] = $place;
            }
        }

        return $places;
    }

    /** WooCommerce forgets what it told a new visitor on the way to the next page, unless there is something in the cart. */
    private static function remember(): void
    {
        $session = self::session();
        if ($session instanceof \WC_Session_Handler && !$session->has_session()) {
            $session->set_customer_session_cookie(true);
        }
    }

    /** WooCommerce has neither in a background task, whatever its own types say. */
    private static function current(): ?\WC_Cart
    {
        /** @var ?\WC_Cart $cart */
        $cart = WC()->cart;

        return $cart;
    }

    private static function session(): ?\WC_Session
    {
        /** @var ?\WC_Session $session */
        $session = WC()->session;

        return $session;
    }

    private static function add(\WC_Cart $cart, int $id, string $name, string $code): void
    {
        $event = Events::find($id);
        $place = $event?->plan->places[$name] ?? null;
        $product = $place === null ? null : wc_get_product($place->product);
        if ($event === null || $place === null || !$product instanceof \WC_Product) {
            wc_add_notice(__('This place is not for sale.', 'wp-woo-seating'), 'error');

            return;
        }
        $mine = array_filter(self::places($cart), static fn(array $line): bool => $line[0] === $id);
        if (in_array([$id, $name], $mine, true)) {
            return;
        }
        if ($event->most > 0 && count($mine) >= $event->most) {
            /* translators: %d: a number of places */
            wc_add_notice(sprintf(_n('You can have %d place at this event.', 'You can have %d places at this event.', $event->most, 'wp-woo-seating'), $event->most), 'error');

            return;
        }
        $only = Rebooking::only($event, $code);
        if ($only !== null && !in_array($name, $only, true)) {
            /* translators: %s: the name of a place, such as B12 */
            wc_add_notice(sprintf(__('%s is not on sale yet.', 'wp-woo-seating'), esc_html($place->name)), 'error');

            return;
        }
        if (!self::hold($id, $name)) {
            /* translators: %s: the name of a place, such as B12 */
            wc_add_notice(sprintf(__('Somebody else was faster: %s is taken.', 'wp-woo-seating'), esc_html($place->name)), 'error');

            return;
        }
        if (!self::line($cart, $product, $id, $place)) {
            Claims::release($id, $name, self::token()); // WooCommerce has said why
        }
    }

    private static function line(\WC_Cart $cart, \WC_Product $product, int $event, Place $place): bool
    {
        $data = [self::EVENT => $event, self::PLACE => $place->id];

        return $product instanceof \WC_Product_Variation
            ? $cart->add_to_cart($product->get_parent_id(), 1, $product->get_id(), $product->get_variation_attributes(), $data) !== false
            : $cart->add_to_cart($product->get_id(), 1, 0, [], $data) !== false;
    }

    /** Looking at a cart doesn't make it last longer, or one visitor could keep a place from everybody. */
    private static function hold(int $event, string $place): bool
    {
        $cart = self::token();

        return Claims::state($event, $place, $cart) === State::Yours || Claims::hold($event, $place, $cart, Events::patience(false));
    }
}
