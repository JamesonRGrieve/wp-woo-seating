<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Tests\Unit\Wp;

use SeatMap\Event;
use SeatMap\State;
use SeatMap\Wp\Cart;
use SeatMap\Wp\Claims;
use SeatMap\Wp\Events;
use SeatMap\Wp\Map;
use SeatMap\Wp\Rebooking;

/** Ann had B1 at the last fair with order 11, Bob had B2 with order 12. The next one isn't on sale for everybody yet. */
final class RebookingTest extends ShopTestCase
{
    private int $before = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->before = $this->event;
        Claims::sell($this->before, 'b1', 'ann', 11);
        Claims::sell($this->before, 'b2', 'bob', 12);
        $this->next('2999-01-31 18:00:00');
    }

    protected function tearDown(): void
    {
        $_GET = [];
    }

    public function testNobodyBuysBeforeTheSaleStarts(): void
    {
        $this->choose('b1');

        self::assertSame([], self::chosen());
        self::assertStringContainsString('B1 is not on sale yet', self::said());
        self::assertSame(State::Free, $this->state('b1'));
        $html = $this->map('');
        self::assertStringContainsString('On sale from January 31, 2999 6:00 pm.</p>', $html);
        self::assertStringContainsString('aria-label="B1, Booth, $10.00, Not on sale yet" disabled>', $html);
        self::assertStringContainsString('<li class="seatmap-reserved">', $html);
    }

    public function testALinkOpensThePlacesOfItsOrderOnly(): void
    {
        $code = Rebooking::code($this->event, 11);
        $html = $this->map($code);
        self::assertStringContainsString('these are kept for you: B1.</p>', $html);
        self::assertStringContainsString('aria-label="B1, Booth, $10.00, Available">', $html);
        self::assertStringContainsString('aria-label="B2, Booth, $10.00, Not on sale yet" disabled>', $html);
        self::assertStringContainsString('name="' . Rebooking::CODE . '" value="' . $code . '"', $html);

        $this->with($code, 'b1', 'b2');
        self::assertSame(['b1'], self::chosen());
        self::assertStringContainsString('B2 is not on sale yet', self::said());
    }

    public function testWhatIsInTheCartStaysThereWhenItsTimeRanOut(): void
    {
        $this->with(Rebooking::code($this->event, 11), 'b1');
        self::wait();
        do_action('woocommerce_check_cart_items');

        self::assertSame(['b1'], self::chosen());
        self::assertSame(State::Yours, $this->state('b1'));
    }

    public function testALinkIsForOneEventAndCannotBeMadeUp(): void
    {
        $own = Rebooking::code($this->event, 11);
        foreach (['11', '0-', 'x', '12' . substr($own, 2), Rebooking::code($this->before, 11), $own . '0'] as $code) {
            self::assertSame([], Rebooking::places($this->shown(), $code), $code);
        }
        self::assertStringContainsString('No place is kept for the link you used.', $this->map('x"y'));
        self::assertStringContainsString('value="x&quot;y"', $this->map('x"y'));
    }

    public function testARefundedPlaceIsNobodysAnyMore(): void
    {
        $code = Rebooking::code($this->event, 11);
        Claims::giveBack(11);

        self::assertSame([], Rebooking::places($this->shown(), $code));
        $this->with($code, 'b1');
        self::assertSame([], self::chosen());
    }

    public function testAfterTheSaleStartedAnybodyBuysAnything(): void
    {
        $this->next('2020-01-31 18:00:00');
        $html = $this->map('');
        self::assertStringNotContainsString('On sale from', $html);
        self::assertStringNotContainsString('seatmap-reserved', $html);
        $this->choose('b1', 'b2');

        self::assertSame(['b1', 'b2'], self::chosen());
    }

    public function testWithoutAnEventBeforeNobodyHasALink(): void
    {
        Events::save($this->event, 'Next Fair', $this->plan(['opens' => '2999-01-31 18:00:00']));

        self::assertSame([], Rebooking::buyers($this->shown()));
    }

    private function next(string $opens): void
    {
        $this->event = Events::save(0, 'Next Fair', $this->plan(['opens' => $opens, 'before' => $this->before]));
    }

    private function shown(): Event
    {
        $event = Events::find($this->event);
        self::assertNotNull($event);

        return $event;
    }

    private function with(string $code, string ...$places): void
    {
        $_POST = [Cart::EVENT => (string) $this->event, Cart::CHOSEN => $places, Rebooking::CODE => $code];
        do_action('wp_loaded');
        $_POST = [];
    }

    private function map(string $code): string
    {
        $_GET = [Rebooking::CODE => addslashes($code)];

        return Map::show(['id' => $this->event]);
    }
}
