<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Tests\Unit\Wp;

use SeatMap\Event;
use SeatMap\Wp\Claims;
use SeatMap\Wp\Events;
use SeatMap\Wp\EventsPage;
use SeatMap\Wp\Rebooking;

final class EventsPageTest extends ShopTestCase
{
    private string $target = '';

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        get_role('administrator')?->add_cap('manage_woocommerce');
        wp_set_current_user(0);
        wp_set_current_user(1);
        add_filter('wp_redirect', $this->follow(...), 5);
        remove_all_actions('admin_menu'); // WooCommerce's own expect a whole admin page
        EventsPage::register();
        do_action('admin_menu');
    }

    protected function tearDown(): void
    {
        remove_all_filters('wp_redirect');
        add_filter('wp_redirect', '__return_false');
        array_map(remove_all_actions(...), ['admin_menu', 'admin_post_' . EventsPage::SAVE, 'toplevel_page_seatmap']);
        wp_set_current_user(0);
        $_GET = [];
    }

    public function testTheListOfEvents(): void
    {
        Claims::sell($this->event, 'b1', 'ann', 11);
        Claims::hold($this->event, 'b2', 'ann', 900);
        $html = self::page([]);

        self::assertStringContainsString("event={$this->event}\">Spring Fair</a></td><td>1 / 2</td><td><code>[seatmap id={$this->event}]</code>", $html);
        self::assertStringContainsString('Add an event', $html);
    }

    public function testANewEvent(): void
    {
        $html = self::page(['event' => '0']);
        self::assertStringContainsString('Add an event</h1>', $html);
        self::assertStringContainsString('&quot;width&quot;:1000', $html);
        self::assertStringNotContainsString('put this on a page', $html);

        $this->save(0, '{"width":500,"places":[]}', ['title' => 'O\\\'Brien <b>Fair</b>', 'word' => 'Stall', 'most' => '4']);
        self::assertSame(1, preg_match('/event=(\d+)&result=saved$/D', $this->target, $found));
        $event = Events::find((int) ($found[1] ?? 0));
        self::assertSame(["O'Brien Fair", 'Stall', 4, 500], [$event?->title, $event?->word, $event?->most, $event?->plan->width]);

        $this->save(0, '{"width":1}', ['title' => ' ']);
        self::assertSame('Event', Events::all()[0]->title ?? '');
    }

    public function testTheEditorShowsWhatIsStored(): void
    {
        $picture = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'Hall'], 'hall.png');
        $plan = ['width' => 200, 'height' => 100, 'picture' => $picture, 'places' => [
            ['id' => 'b1', 'name' => 'C:\\new "<B1>"', 'x' => 50, 'y' => 50, 'width' => 20, 'height' => 10, 'product' => $this->product],
        ]];
        Events::save($this->event, 'Spring Fair', ['plan' => $plan]);
        $html = self::page(['event' => (string) $this->event]);

        self::assertStringContainsString('Edit an event</h1>', $html);
        self::assertStringContainsString('data-seatmap-editor="{&quot;' . $this->product . '&quot;:&quot;Booth&quot;}"', $html);
        self::assertStringContainsString('hall.png', $html);
        self::assertSame(1, preg_match('#<textarea name="plan" hidden>(.*)</textarea>#', $html, $found));
        $this->save($this->event, html_entity_decode($found[1] ?? '', ENT_QUOTES), ['title' => 'Spring Fair']);
        self::assertStringEndsWith('result=saved', $this->target);
        self::assertEquals(Event::read($this->event, 'Spring Fair', ['plan' => $plan]), Events::find($this->event));
        self::assertTrue(wp_script_is('seatmap-editor'));
    }

    public function testSoldPlacesCannotBeDrawnAway(): void
    {
        Claims::sell($this->event, 'b1', 'ann', 11);
        Claims::hold($this->event, 'b2', 'ann', 900);
        $this->save($this->event, '{"places":[]}');

        self::assertStringEndsWith('result=kept', $this->target);
        self::assertSame(['b1'], array_keys(Events::find($this->event)->plan->places ?? []), 'a cart is told instead');
    }

    public function testWhoBought(): void
    {
        $this->choose('b1', 'b2');
        $id = WC()->checkout()->create_order(['payment_method' => '', 'billing_first_name' => 'Ann', 'billing_last_name' => 'Lee', 'billing_email' => 'ann@example.com']);
        self::assertIsInt($id);
        $order = wc_get_order($id);
        self::assertInstanceOf(\WC_Order::class, $order);
        $order->payment_complete();
        self::assertStringContainsString('<td>B1</td><td>Ann Lee</td><td>ann@example.com</td>', self::page(['event' => (string) $this->event]));

        $order->set_billing_company('Lee & Co');
        $order->save();
        self::assertStringContainsString('<td>B2</td><td>Lee &amp; Co</td>', self::page(['event' => (string) $this->event]));
    }

    public function testTheNextEventFromThisOne(): void
    {
        self::assertStringContainsString("event=0&#038;again={$this->event}\"", self::page(['event' => (string) $this->event]));
        $html = self::page(['event' => '0', 'again' => (string) $this->event]);

        self::assertStringContainsString('Add an event</h1>', $html);
        self::assertStringContainsString('name="title" value="Spring Fair"', $html);
        self::assertStringContainsString('&quot;id&quot;:&quot;b1&quot;', $html, 'the same places');
        self::assertStringContainsString("<option value=\"{$this->event}\" selected='selected'>Spring Fair (#{$this->event})</option>", $html);
        self::assertStringNotContainsString('Links for the buyers', $html, 'they need the number of the event');
    }

    public function testWhenTheSaleStarts(): void
    {
        update_option('timezone_string', 'America/Regina');
        $this->save($this->event, '{"width":1}', ['opens' => '2027-01-31T10:00', 'before' => '5', 'seatmap_page' => '7']);
        $event = Events::find($this->event);
        self::assertSame(['2027-01-31 16:00:00', 5, 7], [$event?->opens, $event?->before, $event?->page]);
        $html = self::page(['event' => (string) $this->event]);
        self::assertStringContainsString('name="opens" value="2027-01-31T10:00"', $html);
        self::assertStringNotContainsString("<option value=\"{$this->event}\"", $html, 'never the event itself');

        $this->save($this->event, '{"width":1}', ['opens' => 'soon']);
        self::assertSame('', Events::find($this->event)?->opens);
        delete_option('timezone_string');
    }

    public function testTheLinksOfTheBuyers(): void
    {
        $this->choose('b1', 'b2');
        $id = WC()->checkout()->create_order(['payment_method' => '', 'billing_first_name' => 'Ann', 'billing_last_name' => 'Lee', 'billing_email' => 'ann@example.com']);
        self::assertIsInt($id);
        $order = wc_get_order($id);
        self::assertInstanceOf(\WC_Order::class, $order);
        $order->payment_complete();
        $plan = $this->plan(['before' => $this->event]);
        $next = Events::save(0, 'Next Fair', $plan);
        $html = self::page(['event' => (string) $next]);
        self::assertStringContainsString('<td>Ann Lee</td><td>ann@example.com</td><td>B1, B2</td><td></td>', $html);
        self::assertStringContainsString('Choose the page with the plan above', $html);

        $page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Fair']);
        Events::save($next, 'Next Fair', ['page' => $page, 'plan' => ['places' => [['id' => 'b1', 'name' => 'C1', 'width' => 1, 'height' => 1]]]] + $plan);
        $html = self::page(['event' => (string) $next]);
        self::assertStringContainsString('<td>C1, one that is not on this plan</td>', $html);
        self::assertStringContainsString(esc_url(add_query_arg(Rebooking::CODE, Rebooking::code($next, $id), (string) get_permalink($page))), $html);
        self::assertStringContainsString('Send each buyer their own link', $html);
    }

    public function testNothingIsSavedWithoutTheRightOrTheWholePlan(): void
    {
        $this->save($this->event, '{"places":');
        self::assertStringEndsWith('result=failed', $this->target);
        $this->save(987654, '{"width":1}');
        self::assertStringEndsWith('result=failed', $this->target);
        $this->save($this->event, '{"width":1}', ['_wpnonce' => 'wrong']);
        self::assertStringEndsWith('result=failed', $this->target);
        wp_set_current_user(0);
        $this->save($this->event, '{"width":1}');
        self::assertStringEndsWith('result=failed', $this->target);
        self::assertCount(3, Events::find($this->event)->plan->places ?? []);
    }

    public function testWhatCameOfSaving(): void
    {
        foreach (['saved' => 'Saved.', 'kept' => 'still there', 'failed' => 'Nothing was saved'] as $result => $text) {
            self::assertStringContainsString($text, self::page(['event' => (string) $this->event, 'result' => $result]));
        }
    }

    /** @param array<string, string> $more */
    private function save(int $event, string $plan, array $more = []): void
    {
        $_POST = $more + ['event' => (string) $event, 'plan' => addslashes($plan), '_wpnonce' => wp_create_nonce(EventsPage::SAVE . $event)];
        do_action('admin_post_' . EventsPage::SAVE);
        $_POST = [];
    }

    /** @param array<string, string> $query */
    private static function page(array $query): string
    {
        $_GET = $query;
        ob_start();
        do_action('toplevel_page_seatmap');

        return (string) ob_get_clean();
    }

    private function follow(mixed $address): false
    {
        $this->target = is_string($address) ? $address : '';

        return false;
    }
}
