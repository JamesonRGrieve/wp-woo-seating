<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Tests\Unit\Wp;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use SeatMap\State;
use SeatMap\Wp\Claims;
use SeatMap\Wp\Orders;

final class OrdersTest extends ShopTestCase
{
    public function testFromTheCartToASale(): void
    {
        $order = $this->order('b1', 'b2');
        self::assertSame([State::Yours, State::Held], [$this->state('b1'), $this->state('b1', 'bob')]);
        self::assertSame('Booth: B1', self::line($order));
        self::cart()->empty_cart();
        self::assertSame(State::Held, $this->state('b1', 'bob'), 'some payments take a while after the cart is empty');

        $order->payment_complete();
        self::assertSame('processing', $order->get_status());
        self::assertSame([State::Sold, State::Sold], [$this->state('b1'), $this->state('b2')]);
        self::assertFalse(Claims::hold($this->event, 'b1', 'ann', 900));
    }

    public function testTheShopOwnerDoesNotSeeTheIds(): void
    {
        self::assertSame(['_qty', '_seatmap_event', '_seatmap_place'], apply_filters('woocommerce_hidden_order_itemmeta', ['_qty']));
    }

    public function testOtherProductsAreLeftAlone(): void
    {
        self::cart()->add_to_cart(self::product('Mug'));
        $order = self::placed();
        $order->payment_complete();

        self::assertSame([], Claims::of($this->event));
        self::assertSame('', $order->get_meta('_seatmap_cart'));
    }

    public function testNothingIsPaidWhenAPlaceIsGone(): void
    {
        $this->choose('b1', 'b2');
        self::wait();
        Claims::hold($this->event, 'b1', 'bob', 900);
        $refused = WC()->checkout()->create_order(['payment_method' => '']);

        self::assertInstanceOf(\WP_Error::class, $refused);
        self::assertStringContainsString('B1', $refused->get_error_message());
        self::assertSame([State::Held, State::Yours], [$this->state('b1'), $this->state('b2')]);
        self::assertSame([0, 0], array_values(array_map(static fn(\SeatMap\Claim $claim): int => $claim->order, Claims::of($this->event))));
    }

    public function testTheCheckoutBlock(): void
    {
        $order = $this->order('b1');
        do_action('woocommerce_store_api_checkout_order_processed', $order);
        self::wait();
        Claims::hold($this->event, 'b1', 'bob', 900);

        $this->expectException(RouteException::class);
        do_action('woocommerce_store_api_checkout_order_processed', $order);
    }

    public function testAfterAFailedPaymentTheSameVisitorTriesAgain(): void
    {
        $order = $this->order('b1');
        $order->update_status('failed');
        do_action('woocommerce_check_cart_items');
        self::assertSame(['b1'], self::chosen());

        $again = self::placed();
        $again->payment_complete();
        self::assertSame(State::Sold, $this->state('b1'));
    }

    public function testPayingFromTheLink(): void
    {
        $order = $this->order('b1');
        do_action('woocommerce_before_pay_action', $order);
        self::assertSame('', self::said());
        self::wait();
        Claims::hold($this->event, 'b1', 'bob', 900);
        do_action('woocommerce_before_pay_action', $order);

        self::assertStringContainsString('B1', self::said());
    }

    public function testAnOrderThatWaitsForATransferKeepsItsPlaces(): void
    {
        $order = $this->order('b1');
        $order->update_status('on-hold');
        self::assertSame(State::Sold, $this->state('b1'));

        $order->update_status('pending');
        do_action('woocommerce_before_pay_action', $order);
        self::assertSame('', self::said());
        self::assertSame(State::Sold, $this->state('b1'));
    }

    public function testAnOrderNobodyPays(): void
    {
        $order = $this->order('b1');
        self::assertNotFalse(as_next_scheduled_action(Orders::LATE, [$order->get_id()]));
        do_action(Orders::LATE, $order->get_id());
        self::assertSame('pending', self::fresh($order)->get_status(), 'they tried again meanwhile');

        self::wait();
        do_action(Orders::LATE, $order->get_id());
        self::assertSame('cancelled', self::fresh($order)->get_status());
        self::assertSame([], Claims::of($this->event));
        do_action(Orders::LATE, 0);
    }

    public function testCancelledDeletedAndBack(): void
    {
        $order = $this->order('b1');
        $order->payment_complete();
        $order->update_status('cancelled');
        self::assertSame(State::Free, $this->state('b1'));
        $order->update_status('processing');
        self::assertSame(State::Sold, $this->state('b1'));

        do_action('woocommerce_trash_order', $order->get_id());
        self::assertSame(State::Free, $this->state('b1'));
        do_action('woocommerce_untrash_order', $order->get_id());
        self::assertSame(State::Sold, $this->state('b1'));

        $order->delete(true);
        self::assertSame(State::Free, $this->state('b1'));
        do_action('woocommerce_untrash_order', 0);
        do_action('woocommerce_order_status_changed', 0, 'pending', 'processing', null);
    }

    public function testOneOfTwoPlacesRefunded(): void
    {
        $order = $this->order('b1', 'b2');
        $order->payment_complete();
        $refund = wc_create_refund(['order_id' => $order->get_id(), 'amount' => '10', 'line_items' => [array_key_first($order->get_items()) => ['qty' => 1, 'refund_total' => 10]]]);
        self::assertInstanceOf(\WC_Order_Refund::class, $refund);
        self::assertSame([State::Free, State::Sold], [$this->state('b1'), $this->state('b2')]);

        $order = self::fresh($order);
        $order->update_status('completed');
        self::assertSame(State::Free, $this->state('b1'), 'the rest of the order moves on without it');
    }

    public function testPaidTooLate(): void
    {
        $order = $this->order('b1');
        self::wait();
        Claims::sell($this->event, 'b1', 'bob', 987654);
        $mail = [];
        $catch = static function (mixed $sent, mixed $letter) use (&$mail): bool {
            $mail[] = is_array($letter) ? $letter['subject'] ?? '' : '';

            return true;
        };
        add_filter('pre_wp_mail', $catch, 5, 2);
        $order->payment_complete();
        remove_filter('pre_wp_mail', $catch, 5);

        self::assertSame(987654, Claims::of($this->event)['b1']->order ?? 0);
        self::assertContains('A paid order without its place', $mail);
        $notes = array_map(static fn(\stdClass $note): mixed => $note->content, wc_get_order_notes(['order_id' => $order->get_id()]));
        self::assertCount(1, array_filter($notes, static fn(mixed $note): bool => is_string($note) && str_contains($note, 'B1 went to somebody else')));
    }

    private function order(string ...$places): \WC_Order
    {
        $this->choose(...$places);

        return self::placed();
    }

    private static function placed(): \WC_Order
    {
        $id = WC()->checkout()->create_order(['payment_method' => '']);
        self::assertIsInt($id);
        self::session()->set('order_awaiting_payment', $id);
        $order = wc_get_order($id);
        self::assertInstanceOf(\WC_Order::class, $order);

        return $order;
    }

    private static function fresh(\WC_Order $order): \WC_Order
    {
        $order = wc_get_order($order->get_id());
        self::assertInstanceOf(\WC_Order::class, $order);

        return $order;
    }

    /** What the first line of an order says about its place. */
    private static function line(\WC_Order $order): string
    {
        foreach ($order->get_items() as $item) {
            foreach ($item->get_formatted_meta_data('_', true) as $meta) {
                return $meta->key . ': ' . $meta->value;
            }
        }

        return '';
    }
}
