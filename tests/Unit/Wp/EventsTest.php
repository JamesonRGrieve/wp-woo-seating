<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Tests\Unit\Wp;

use SeatMap\Wp\Events;

final class EventsTest extends ShopTestCase
{
    public function testAnEventComesBackAsItWasStored(): void
    {
        $id = Events::save(0, 'Say "hello" \\ é', $this->plan(['word' => ' C:\\new "stall" <b>&', 'most' => 3]));
        $event = Events::find($id);

        self::assertSame([$id, 'Say "hello" \\ é', 'C:\\new "stall" <b>&', 3], [$event?->id, $event?->title, $event?->word, $event?->most]);
        self::assertSame(['b1', 'b2', 'stage'], array_keys($event->plan->places ?? []));
        self::assertSame([null, null], [Events::find(0), Events::find($this->product)]);
    }

    public function testWhenTheSaleStarts(): void
    {
        $id = Events::save(0, 'Next Fair', $this->plan(['opens' => '2027-01-31 18:00:00', 'before' => $this->event, 'page' => 7]));
        $event = Events::find($id);
        self::assertNotNull($event);
        self::assertSame(['2027-01-31 18:00:00', $this->event, 7], [$event->opens, $event->before, $event->page]);
        self::assertSame([true, false], [$event->early('2027-01-31 17:59:59'), $event->early('2027-01-31 18:00:00')]);

        $any = Events::find(Events::save(0, 'Fair', $this->plan(['opens' => 'soon'])));
        self::assertFalse($any?->early('2020-01-01 00:00:00'), 'at once');

        $again = $event->again();
        self::assertSame([0, 'Next Fair', '', $id, 0], [$again->id, $again->title, $again->opens, $again->before, $again->page]);
        self::assertSame(['b1', 'b2', 'stage'], array_keys($again->plan->places));
    }

    public function testWhichProductsNeedAPlace(): void
    {
        $before = $this->product;
        self::assertSame([true, false], [Events::sells($before), Events::sells(0)]);
        $this->product = self::product('Another');
        self::assertFalse(Events::sells($this->product));
        Events::save($this->event, 'Spring Fair', $this->plan());

        self::assertSame([false, true], [Events::sells($before), Events::sells($this->product)]);
    }

    public function testHowLongAPlaceStays(): void
    {
        self::assertSame([900, 3600], [Events::patience(false), Events::patience(true)]);
        add_filter('seatmap_cart_seconds', '__return_zero');
        self::assertSame(60, Events::patience(false));
        remove_filter('seatmap_cart_seconds', '__return_zero');
    }
}
