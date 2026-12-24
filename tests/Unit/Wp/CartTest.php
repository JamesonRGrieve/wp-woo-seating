<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Tests\Unit\Wp;

use SeatMap\State;
use SeatMap\Wp\Cart;
use SeatMap\Wp\Claims;
use SeatMap\Wp\Events;
use SeatMap\Wp\Map;

final class CartTest extends ShopTestCase
{
    public function testPlacesGoFromThePlanIntoTheCart(): void
    {
        $this->choose('b1', 'b2', 'b1');

        self::assertSame(['b1', 'b2'], self::chosen());
        self::assertSame(20.0, (float) self::cart()->get_total('edit'));
        self::assertSame([State::Yours, State::Held], [$this->state('b1'), $this->state('b1', 'bob')]);
        $this->choose('b1');
        self::assertSame(['b1', 'b2'], self::chosen(), 'what is there already stays as it is');
        self::assertSame('', self::said());
    }

    public function testNothingChosen(): void
    {
        do_action('wp_loaded');

        self::assertSame([], self::chosen());
    }

    public function testWhatIsNotForSale(): void
    {
        $this->choose('stage', 'b9');
        self::assertSame(2, substr_count(self::said(), 'not for sale'));

        wp_update_post(['ID' => $this->event, 'post_status' => 'draft']);
        $this->choose('b1');
        self::assertStringContainsString('not for sale', self::said());
        self::assertSame([], self::chosen());
    }

    public function testSomebodyElseWasFaster(): void
    {
        Claims::hold($this->event, 'b1', 'bob', 900);
        $this->choose('b1', 'b2');

        self::assertSame(['b2'], self::chosen());
        self::assertStringContainsString('B1 is taken', self::said());
    }

    public function testANewVisitorIsToldWhyOnThePageOfThePlan(): void
    {
        $session = self::session();
        self::assertInstanceOf(\WC_Session_Handler::class, $session);
        (new \ReflectionProperty($session, '_has_cookie'))->setValue($session, false);
        self::assertFalse($session->has_session());
        $to = [];
        $follow = static function (mixed $address) use (&$to): string {
            $to[] = $address;

            return '';
        };
        add_filter('wp_redirect', $follow, 5);
        $_SERVER['HTTP_REFERER'] = home_url('/fair/');
        Claims::hold($this->event, 'b1', 'bob', 900);
        $this->choose('b1');
        $page = Map::show(['id' => $this->event]);
        $this->choose('b1', 'b2');
        unset($_SERVER['HTTP_REFERER']);
        remove_filter('wp_redirect', $follow, 5);

        self::assertSame([home_url('/fair/'), wc_get_cart_url()], $to);
        self::assertTrue($session->has_session(), 'or the reason is lost on the way');
        self::assertStringContainsString('B1 is taken', $page);
        self::assertStringContainsString('B1 is taken', Cart::messages(), 'the cart says it too');
        self::assertSame('', Cart::messages(), 'it is said once');
    }

    public function testNotMoreThanAllowed(): void
    {
        Events::save($this->event, 'Spring Fair', $this->plan(['most' => 1]));
        $this->choose('b1', 'b2');

        self::assertSame(['b1'], self::chosen());
        self::assertStringContainsString('You can have 1 place', self::said());
        self::assertSame(State::Free, $this->state('b2'));
    }

    public function testAPlaceThatWooCommerceRefusesIsFreeAgain(): void
    {
        $product = wc_get_product($this->product);
        self::assertInstanceOf(\WC_Product::class, $product);
        $product->set_stock_status('outofstock');
        $product->save();
        $this->choose('b1');

        self::assertSame([], self::chosen());
        self::assertNotSame('', self::said());
        self::assertSame(State::Free, $this->state('b1'));
    }

    public function testAVariation(): void
    {
        $size = new \WC_Product_Attribute();
        $size->set_name('Size');
        $size->set_options(['Small', 'Large']);
        $size->set_variation(true);
        $booth = new \WC_Product_Variable();
        $booth->set_name('Booth');
        $booth->set_attributes([$size]);
        $large = new \WC_Product_Variation();
        $large->set_parent_id($booth->save());
        $large->set_attributes(['size' => 'Large']);
        $large->set_regular_price('25');
        $this->product = $large->save();
        Events::save($this->event, 'Spring Fair', $this->plan());
        $this->choose('b1');

        self::assertSame('', self::said());
        self::assertSame(25.0, (float) self::cart()->get_total('edit'));
        do_action('woocommerce_check_cart_items');
        self::assertSame(['b1'], self::chosen());
    }

    public function testAProductOfAPlanIsNotSoldWithoutAPlace(): void
    {
        self::assertFalse(apply_filters('woocommerce_add_to_cart_validation', true, $this->product, 1));
        self::assertStringContainsString('choose your place', self::said());
        self::assertFalse(apply_filters('woocommerce_add_to_cart_validation', true, 987654, 1, $this->product));
        self::assertTrue(apply_filters('woocommerce_add_to_cart_validation', true, self::product('Mug'), 1));
        self::assertFalse(apply_filters('woocommerce_add_to_cart_validation', false, self::product('Mug'), 1));
    }

    public function testAPlaceIsOnePiece(): void
    {
        $this->choose('b1');
        $mug = self::product('Mug');
        $other = self::cart()->add_to_cart($mug);
        self::assertIsString($other);
        $lines = self::cart()->get_cart();
        $key = array_key_first($lines);
        self::assertIsString($key);
        self::cart()->set_quantity($key, 3);
        self::cart()->set_quantity($other, 3);

        self::assertSame([1, 3], array_column(self::cart()->get_cart(), 'quantity'));
        self::assertSame('1', apply_filters('woocommerce_cart_item_quantity', '<input>', $key, $lines[$key]));
        self::assertSame('<input>', apply_filters('woocommerce_cart_item_quantity', '<input>', $other, $lines[$other]));
        self::assertFalse(apply_filters('woocommerce_store_api_product_quantity_editable', true, null, $lines[$key]));
        self::assertTrue(apply_filters('woocommerce_store_api_product_quantity_editable', true, null, $lines[$other]));
    }

    public function testOutOfTheCartAndBack(): void
    {
        $this->choose('b1', 'b2');
        $key = (string) array_key_first(self::cart()->get_cart());
        self::cart()->remove_cart_item($key);
        self::assertSame([State::Free, State::Yours], [$this->state('b1'), $this->state('b2')]);

        self::cart()->restore_cart_item($key);
        self::assertSame(State::Yours, $this->state('b1'));

        self::cart()->remove_cart_item($key);
        Claims::hold($this->event, 'b1', 'bob', 900);
        self::cart()->restore_cart_item($key);
        self::assertSame(['b2'], self::chosen());
        self::assertStringContainsString('B1 is no longer available', self::said());

        self::cart()->empty_cart();
        self::assertSame([State::Held, State::Free], [$this->state('b1'), $this->state('b2')]);
    }

    public function testAfterALongTime(): void
    {
        $this->choose('b1', 'b2');
        self::wait();
        Claims::hold($this->event, 'b1', 'bob', 900);
        do_action('woocommerce_check_cart_items');

        self::assertSame(['b2'], self::chosen());
        self::assertSame(State::Yours, $this->state('b2'), 'nobody else wanted it');
        self::assertSame(State::Held, $this->state('b1'), 'what bob has stays his');
        self::assertStringContainsString('B1 is no longer available', self::said());
    }

    public function testThePlanChangedMeanwhile(): void
    {
        $this->choose('b1');
        $this->product = self::product('Corner booth');
        Events::save($this->event, 'Spring Fair', $this->plan());
        do_action('woocommerce_check_cart_items');
        self::assertSame([], self::chosen(), 'not for the price of another product');

        $this->choose('b1');
        self::said();
        wp_delete_post($this->event, true);
        do_action('woocommerce_check_cart_items');
        self::assertSame([], self::chosen());
        self::assertStringContainsString('b1 is no longer available', self::said());
    }

    public function testWhatTheCartSays(): void
    {
        $this->choose('b1');
        $line = array_values(self::cart()->get_cart())[0] ?? [];

        self::assertSame([['key' => 'Old', 'value' => 'x'], ['key' => 'Booth', 'value' => 'B1'], ['key' => 'Event', 'value' => 'Spring Fair']], apply_filters('woocommerce_get_item_data', [['key' => 'Old', 'value' => 'x']], $line));
        self::assertSame([], apply_filters('woocommerce_get_item_data', [], []));
        Events::save($this->event, 'Spring Fair', $this->plan(['word' => '']));
        self::assertSame([['key' => 'Place', 'value' => 'B1'], ['key' => 'Event', 'value' => 'Spring Fair']], apply_filters('woocommerce_get_item_data', [], $line));
    }

    public function testEachVisitorHasATokenAndABackgroundTaskHasNone(): void
    {
        self::session()->set('seatmap_cart', null);
        $token = Cart::token();
        self::assertSame(32, strlen($token));
        self::assertSame($token, Cart::token());

        $kept = ['session' => WC()->session, 'cart' => WC()->cart];
        foreach (array_keys($kept) as $part) {
            (new \ReflectionProperty(\WooCommerce::class, $part))->setValue(WC(), null);
        }
        try {
            self::assertSame('', Cart::token());
            Cart::check();
            Cart::removeAll();
        } finally {
            foreach ($kept as $part => $value) {
                (new \ReflectionProperty(\WooCommerce::class, $part))->setValue(WC(), $value);
            }
        }
    }
}
