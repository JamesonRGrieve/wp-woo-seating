<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Tests\Unit\Wp;

use PHPUnit\Framework\TestCase;
use SeatMap\Wp\Plugin;

final class PluginTest extends TestCase
{
    public function testTheShopIsThereAndThePluginStarts(): void
    {
        self::assertSame('11.4.1', WC()->version);
        Plugin::boot();
        self::assertNotFalse(has_action('init'));
    }
}
