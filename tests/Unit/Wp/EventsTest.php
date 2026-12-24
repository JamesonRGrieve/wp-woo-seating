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
