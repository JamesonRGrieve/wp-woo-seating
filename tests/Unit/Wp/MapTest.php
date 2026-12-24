<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Tests\Unit\Wp;

use SeatMap\Wp\Claims;
use SeatMap\Wp\Events;
use SeatMap\Wp\Map;

final class MapTest extends ShopTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Map::register();
        wp_dequeue_style('seatmap');
    }

    public function testEachPlaceSaysWhatItIs(): void
    {
        $this->choose('b1');
        $html = $this->map();

        self::assertStringContainsString('aria-label="B1, Booth, $10.00, In your cart" disabled>', $html);
        self::assertStringContainsString('aria-label="B2, Booth, $10.00, Available">', $html);
        self::assertStringContainsString('<div class="seatmap-place seatmap-other"', $html);
        self::assertStringNotContainsString('value="stage"', $html);
        self::assertStringContainsString('<li>Booth: <span', $html);
        self::assertStringNotContainsString('You can have', $html);
        self::assertTrue(wp_style_is('seatmap'));
    }

    public function testWhatOthersHave(): void
    {
        Claims::hold($this->event, 'b1', 'bob', 900);
        Claims::sell($this->event, 'b2', 'bob', 11);
        $html = $this->map();

        self::assertStringContainsString('aria-label="B1, Booth, $10.00, In another cart" disabled>', $html);
        self::assertStringContainsString('aria-label="B2, Booth, $10.00, Sold" disabled>', $html);
    }

    public function testWithoutAProductNothingCanBeChosenButSoldStaysSold(): void
    {
        Claims::sell($this->event, 'b2', 'bob', 11);
        wp_delete_post($this->product, true);
        $html = $this->map();

        self::assertStringNotContainsString('value="b1"', $html);
        self::assertStringContainsString('aria-label="B2, Sold" disabled>', $html);
        self::assertStringNotContainsString('seatmap-prices', $html);
    }

    public function testWhereAPlaceIs(): void
    {
        $picture = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'Hall'], 'hall.png');
        Events::save($this->event, 'Spring "Fair"', ['most' => 2, 'plan' => ['width' => 200, 'height' => 100, 'picture' => $picture, 'places' => [
            ['id' => 'b1', 'name' => '<B1>', 'section' => 'Hall A', 'x' => 50, 'y' => 50, 'width' => 20, 'height' => 10, 'round' => true, 'turned' => 45, 'product' => $this->product],
        ]]]);
        $html = $this->map();

        self::assertStringContainsString('aria-label="Spring &quot;Fair&quot;" style="aspect-ratio:200/100"', $html);
        self::assertStringContainsString('seatmap-round" style="left:20%;top:45%;width:10%;height:10%;font-size:3.5cqw;transform:rotate(45deg)"', $html);
        self::assertStringContainsString('&lt;B1&gt;, Hall A, Booth', $html);
        self::assertStringContainsString('class="seatmap-picture"', $html);
        self::assertStringContainsString('You can have 2 places', $html);
    }

    public function testNoSuchEvent(): void
    {
        self::assertSame('', do_shortcode('[seatmap]'));
        self::assertFalse(wp_style_is('seatmap'));
    }

    public function testTheStyleIsInTheHeadOnlyWhereThereIsAPlan(): void
    {
        global $post, $wp_query;
        $wp_query->is_singular = true;
        $post = new \WP_Post((object) ['ID' => 0, 'post_content' => 'No plan']);
        Map::early();
        self::assertFalse(wp_style_is('seatmap'));
        $post = new \WP_Post((object) ['ID' => 0, 'post_content' => '[seatmap id="1"]']);
        Map::early();
        self::assertTrue(wp_style_is('seatmap'));
        $wp_query->is_singular = false;
        $post = null;
    }

    private function map(): string
    {
        return do_shortcode("[seatmap id=\"{$this->event}\"]");
    }
}
