<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SeatMap\Claim;
use SeatMap\State;

final class ClaimTest extends TestCase
{
    #[TestWith([State::Yours, new Claim('me', '2027-01-31 18:00:01')])]
    #[TestWith([State::Held, new Claim('you', '2027-01-31 18:00:01')])]
    #[TestWith([State::Free, new Claim('me', '2027-01-31 18:00:00')])]
    #[TestWith([State::Free, new Claim('you', '2027-01-31 18:00:00')])]
    #[TestWith([State::Sold, new Claim('me', '2027-01-31 17:00:00', 5)])]
    public function testWhatACustomerSees(State $state, Claim $claim): void
    {
        self::assertSame($state, $claim->state('2027-01-31 18:00:00', 'me'));
    }
}
