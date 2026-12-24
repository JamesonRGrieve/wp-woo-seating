<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Wp;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use SeatMap\Stored;

/** From the cart to a sale: an order holds its places before anybody pays, and has them for good once it is paid. */
final class Orders
{
    /** Cancels an order that nobody paid, so that its places are for sale again. */
    public const LATE = 'seatmap_order_late';

    private const EVENT = '_seatmap_event';
    private const PLACE = '_seatmap_place';
    private const CART = '_seatmap_cart';

    /** In these an order has no places: it isn't placed yet, or it is over. */
    private const WITHOUT = ['checkout-draft', 'cancelled', 'refunded', 'trash'];

    /** In these somebody may still pay. */
    private const UNPAID = ['pending', 'failed'];

    public static function register(): void
    {
        add_action('woocommerce_checkout_create_order_line_item', self::write(...), 10, 3);
        add_filter('woocommerce_hidden_order_itemmeta', self::hide(...));
        // After WooCommerce has reserved its stock, so that nothing is held for an order it refuses.
        add_action('woocommerce_checkout_order_created', self::take(...), 20);
        add_action('woocommerce_store_api_checkout_order_processed', self::take(...), 20);
        add_action('woocommerce_before_pay_action', self::payAgain(...));
        add_action('woocommerce_order_status_changed', self::changed(...), 10, 4);
        add_action('woocommerce_order_refunded', self::refunded(...));
        add_action('woocommerce_trash_order', self::gone(...));
        add_action('woocommerce_before_delete_order', self::gone(...));
        add_action('woocommerce_untrash_order', self::back(...));
        add_action(self::LATE, self::late(...));
    }

    /** What the line of the cart knows goes to the line of the order. Whoever reads the order sees the names of that moment. */
    public static function write(mixed $item, mixed $key, mixed $line): void
    {
        $found = Cart::place($line);
        $event = $found === null ? null : Events::find($found[0]);
        $place = $found === null ? null : $event?->plan->places[$found[1]] ?? null;
        if (!$item instanceof \WC_Order_Item_Product || $event === null || $place === null) {
            return;
        }
        $item->add_meta_data(self::EVENT, (string) $event->id, true);
        $item->add_meta_data(self::PLACE, $place->id, true);
        $item->add_meta_data(Events::word($event), $place->name, true);
        $item->add_meta_data(__('Event', 'wp-woo-seating'), $event->title, true);
    }

    /**
     * The ids are for this plugin; the shop owner sees the names.
     *
     * @return array<array-key, mixed>
     */
    public static function hide(mixed $keys): array
    {
        return [...Stored::list($keys), self::EVENT, self::PLACE];
    }

    /**
     * The last moment before the payment.
     *
     * @throws RouteException when a place is gone; both checkouts show its text, and nothing is paid
     */
    public static function take(mixed $order): void
    {
        if ($order instanceof \WC_Order && self::places($order) !== []) {
            $order->update_meta_data(self::CART, Cart::token());
            $order->save_meta_data();
            $gone = self::hold($order);
            if ($gone !== []) {
                throw new RouteException('seatmap_place_gone', esc_html(self::sorry($gone)), 409);
            }
        }
    }

    /** From the link to pay for an order that failed or was made earlier. */
    public static function payAgain(mixed $order): void
    {
        $gone = $order instanceof \WC_Order ? self::hold($order) : [];
        if ($gone !== []) {
            wc_add_notice(esc_html(self::sorry($gone)), 'error');
        }
    }

    public static function changed(mixed $id, mixed $from, mixed $to, mixed $order): void
    {
        if (!$order instanceof \WC_Order) {
            return;
        }
        if (in_array($to, self::WITHOUT, true)) {
            Claims::giveBack($order->get_id());
        } elseif (!in_array($to, self::UNPAID, true)) {
            self::sell($order);
        }
    }

    /** A place whose line was refunded is for sale again, also when the rest of the order stays. */
    public static function refunded(mixed $id): void
    {
        $order = wc_get_order(Stored::number($id));
        if ($order instanceof \WC_Order) {
            foreach (self::places($order) as $item => [$event, $place]) {
                if ($order->get_qty_refunded_for_item($item) !== 0) {
                    Claims::giveBack($order->get_id(), $event, $place);
                }
            }
        }
    }

    public static function gone(mixed $id): void
    {
        Claims::giveBack(Stored::number($id));
    }

    public static function back(mixed $id): void
    {
        $order = wc_get_order(Stored::number($id));
        if ($order instanceof \WC_Order) {
            self::changed($id, 'trash', $order->get_status(), $order);
        }
    }

    public static function late(mixed $id): void
    {
        $order = wc_get_order(Stored::number($id));
        // Whoever tried again has a later task.
        if ($order instanceof \WC_Order && $order->has_status('pending') && !Claims::waits($order->get_id())) {
            $order->update_status('cancelled', __('Not paid in time, so its places are for sale again.', 'wp-woo-seating'));
        }
    }

    /**
     * Holds all places of an order that is about to be paid, or none.
     *
     * @return list<string> the names of those that somebody else has
     */
    private static function hold(\WC_Order $order): array
    {
        $cart = Stored::text($order->get_meta(self::CART));
        $gone = [];
        foreach (self::places($order) as [$event, $place, $name]) {
            if (!Claims::hold($event, $place, $cart, Events::patience(true), $order->get_id())) {
                $gone[] = $name;
            }
        }
        if ($gone === [] && self::places($order) !== []) {
            as_schedule_single_action(time() + Events::patience(true) + 1, self::LATE, [$order->get_id()], 'seatmap');
        }
        foreach ($gone === [] ? [] : self::places($order) as [$event, $place]) {
            Claims::hold($event, $place, $cart, Events::patience(false)); // back to the cart, with the time of a cart
        }

        return $gone;
    }

    /** The money is there. If a place is sold already, a person has to sort it out. */
    private static function sell(\WC_Order $order): void
    {
        $gone = [];
        foreach (self::places($order) as $item => [$event, $place, $name]) {
            if ($order->get_qty_refunded_for_item($item) === 0 && !Claims::sell($event, $place, Stored::text($order->get_meta(self::CART)), $order->get_id())) {
                $gone[] = $name;
            }
        }
        if ($gone === []) {
            return;
        }
        /* translators: 1: number of an order, 2: names of places, such as B12, B13 */
        $text = sprintf(__('Order %1$s was paid too late: %2$s went to somebody else. Offer the customer another place or a refund.', 'wp-woo-seating'), $order->get_order_number(), implode(', ', $gone));
        $order->add_order_note($text);
        wp_mail(Stored::text(get_option('admin_email')), __('A paid order without its place', 'wp-woo-seating'), $text . "\n\n" . $order->get_edit_order_url());
    }

    /** @return array<int, array{int, string, string}> the event, the place and its name, by the id of the line */
    private static function places(\WC_Order $order): array
    {
        $places = [];
        foreach ($order->get_items() as $id => $item) {
            $event = Stored::number($item->get_meta(self::EVENT));
            if ($event > 0) {
                $place = Stored::text($item->get_meta(self::PLACE));
                $places[(int) $id] = [$event, $place, Events::find($event)?->plan->places[$place]->name ?? $place];
            }
        }

        return $places;
    }

    /** @param list<string> $gone */
    private static function sorry(array $gone): string
    {
        /* translators: %s: names of places, such as B12, B13 */
        return sprintf(__('Somebody else was faster: %s. Please choose another place. Nothing was charged.', 'wp-woo-seating'), implode(', ', $gone));
    }
}
