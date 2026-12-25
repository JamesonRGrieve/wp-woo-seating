<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Wp;

use SeatMap\Claim;
use SeatMap\Event;
use SeatMap\Place;
use SeatMap\Plan;
use SeatMap\State;
use SeatMap\Stored;

/** Where the shop owner makes events, draws their plans and sees who has which place. */
final class EventsPage
{
    public const PAGE = 'seatmap';
    public const SAVE = 'seatmap_save';
    private const RIGHT = 'manage_woocommerce';

    public static function register(): void
    {
        add_action('admin_menu', static function (): void {
            add_menu_page(__('Seat maps', 'wp-woo-seating'), __('Seat maps', 'wp-woo-seating'), self::RIGHT, self::PAGE, self::show(...), 'dashicons-layout', 56);
        });
        add_action('admin_post_' . self::SAVE, self::save(...));
    }

    public static function address(int $event): string
    {
        return admin_url('admin.php?page=' . self::PAGE . "&event={$event}");
    }

    private static function show(): void
    {
        echo '<div class="wrap">';
        if (isset($_GET['event'])) {
            self::edit(Stored::number($_GET['event']), Stored::number($_GET['again'] ?? 0));
        } else {
            self::list();
        }
        echo '</div>';
    }

    private static function list(): void
    {
        echo '<h1 class="wp-heading-inline">' . esc_html__('Seat maps', 'wp-woo-seating') . '</h1> <a class="page-title-action" href="' . esc_url(self::address(0)) . '">' . esc_html__('Add an event', 'wp-woo-seating') . '</a>';
        echo '<table class="widefat striped" style="margin-top:1em"><thead><tr><th scope="col">' . esc_html__('Event', 'wp-woo-seating') . '</th><th scope="col">' . esc_html__('Sold', 'wp-woo-seating') . '</th><th scope="col">' . esc_html__('To show it on a page', 'wp-woo-seating') . '</th></tr></thead><tbody>';
        foreach (Events::all() as $event) {
            $sold = Claims::sold($event->id);
            // Not the stage; but what is sold counts, even when its product is gone.
            $places = array_filter($event->plan->places, static fn(Place $place): bool => $place->product > 0 || isset($sold[$place->id]));
            printf('<tr><td><a class="row-title" href="%s">%s</a></td><td>%d / %d</td><td><code>[seatmap id=%d]</code></td></tr>', esc_url(self::address($event->id)), esc_html($event->title), count($sold), count($places), $event->id);
        }
        echo '</tbody></table>';
    }

    /** @param int $again for a new event: the one whose places it starts with */
    private static function edit(int $id, int $again): void
    {
        $event = Events::any($id) ?? Events::any($again)?->again() ?? Event::read(0, '', ['plan' => ['width' => 1000, 'height' => 600]]);
        Map::style();
        wp_enqueue_media();
        wp_enqueue_script('wc-enhanced-select');
        wp_enqueue_style('woocommerce_admin_styles');
        $plugin = dirname(__DIR__, 2);
        wp_enqueue_script('seatmap-editor', plugins_url('assets/js/editor.js', "{$plugin}/wp-woo-seating.php"), ['jquery', 'wc-enhanced-select'], (string) filemtime("{$plugin}/assets/js/editor.js"), ['in_footer' => true]);
        echo '<h1>' . ($event->id === 0 ? esc_html__('Add an event', 'wp-woo-seating') : esc_html__('Edit an event', 'wp-woo-seating')) . '</h1>';
        $result = Stored::text($_GET['result'] ?? '');
        if ($result === 'saved') {
            wp_admin_notice(esc_html__('Saved.', 'wp-woo-seating'), ['type' => 'success']);
        } elseif ($result === 'kept') {
            wp_admin_notice(esc_html__('Saved. Places that are sold, or part of an order, can\'t be removed, so they are still there.', 'wp-woo-seating'), ['type' => 'warning']);
        } elseif ($result !== '') {
            wp_admin_notice(esc_html__('Nothing was saved. Please try again.', 'wp-woo-seating'), ['type' => 'error']);
        }
        if ($event->id > 0) {
            echo '<p>' . esc_html__('To show this plan, put this on a page:', 'wp-woo-seating') . " <code>[seatmap id={$event->id}]</code></p>"
                . '<p><a class="button" href="' . esc_url(self::address(0) . "&again={$event->id}") . '">' . esc_html__('Make the next event from this one', 'wp-woo-seating') . '</a></p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . self::SAVE . '"><input type="hidden" name="event" value="' . $event->id . '">' . wp_nonce_field(self::SAVE . $event->id, display: false)
            . '<table class="form-table">'
            . self::row(__('Title', 'wp-woo-seating'), '<input type="text" class="regular-text" name="title" value="' . esc_attr($event->title) . '" required>')
            . self::row(__('What a place is called', 'wp-woo-seating'), '<input type="text" name="word" value="' . esc_attr($event->word) . '" placeholder="' . esc_attr__('Place', 'wp-woo-seating') . '">')
            . self::row(__('Most places in one cart (0 for any number)', 'wp-woo-seating'), '<input type="number" min="0" class="small-text" name="most" value="' . $event->most . '">')
            . self::row(__('On sale from (empty for at once)', 'wp-woo-seating'), '<input type="datetime-local" name="opens" value="' . ($event->opens === '' ? '' : esc_attr(get_date_from_gmt($event->opens, 'Y-m-d\TH:i'))) . '">')
            . self::row(__('Until then, only the buyers of this event can have their places again', 'wp-woo-seating'), self::earlier($event))
            . self::row(__('The page with the plan, for their links', 'wp-woo-seating'), wp_dropdown_pages(['echo' => false, 'name' => 'seatmap_page', 'selected' => $event->page, 'show_option_none' => __('None', 'wp-woo-seating'), 'option_none_value' => '0']))
            . '</table>' . self::editor($event->plan) . get_submit_button() . '</form>' . self::links($event) . self::buyers($event);
    }

    /** The other events, to choose the one before. */
    private static function earlier(Event $event): string
    {
        $options = '<option value="0">' . esc_html__('None', 'wp-woo-seating') . '</option>';
        foreach (Events::all() as $other) {
            $options .= $other->id === $event->id ? '' : "<option value=\"{$other->id}\"" . selected($other->id, $event->before, false) . '>' . esc_html($other->title) . " (#{$other->id})</option>";
        }

        return "<select name=\"before\">{$options}</select>";
    }

    /** What to send to whoever had a place at the event before. */
    private static function links(Event $event): string
    {
        $address = $event->page > 0 ? get_permalink($event->page) : false;
        $rows = '';
        foreach ($event->id > 0 ? Rebooking::buyers($event) : [] as $number => $places) {
            $order = wc_get_order($number);
            if ($order instanceof \WC_Order) {
                $names = implode(', ', array_map(static fn(string $place): string => $event->plan->places[$place]->name ?? __('one that is not on this plan', 'wp-woo-seating'), $places));
                $link = $address === false ? '' : '<input type="text" class="large-text" readonly aria-label="' . esc_attr__('Link', 'wp-woo-seating') . '" value="' . esc_url(add_query_arg(Rebooking::CODE, Rebooking::code($event->id, $number), $address)) . '">';
                $rows .= '<tr><td>' . esc_html(self::buyer($order)) . '</td><td>' . esc_html($order->get_billing_email()) . '</td><td>' . esc_html($names) . "</td><td>{$link}</td></tr>";
            }
        }
        $help = $address === false ? __('Choose the page with the plan above and save, to get the links.', 'wp-woo-seating') : __('Send each buyer their own link. Whoever has it can take these places before the event is on sale.', 'wp-woo-seating');

        return $rows === '' ? '' : '<h2>' . esc_html__('Links for the buyers of the event before', 'wp-woo-seating') . '</h2><p>' . esc_html($help) . '</p><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__('Buyer', 'wp-woo-seating') . '</th><th scope="col">' . esc_html__('Email', 'wp-woo-seating') . '</th><th scope="col">' . esc_html(Events::word($event)) . '</th><th scope="col">' . esc_html__('Link', 'wp-woo-seating') . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
    }

    private static function buyer(\WC_Order $order): string
    {
        $company = $order->get_billing_company();

        return $company === '' ? $order->get_formatted_billing_full_name() : $company;
    }

    private static function row(string $label, string $field): string
    {
        return '<tr><th scope="row">' . esc_html($label) . '</th><td><label><span class="screen-reader-text">' . esc_html($label) . "</span>{$field}</label></td></tr>";
    }

    private static function editor(Plan $plan): string
    {
        $names = [];
        foreach ($plan->places as $place) {
            $product = $place->product > 0 && !isset($names[$place->product]) ? wc_get_product($place->product) : null;
            if ($product instanceof \WC_Product) {
                $names[$place->product] = $product->get_name();
            }
        }
        $picture = $plan->picture > 0 ? Stored::text(wp_get_attachment_url($plan->picture)) : '';

        return '<div class="seatmap seatmap-editor" data-seatmap-editor="' . esc_attr((string) wp_json_encode((object) $names)) . '">'
            . '<textarea name="plan" hidden>' . esc_textarea((string) wp_json_encode($plan->stored())) . '</textarea>'
            . '<fieldset><legend>' . esc_html__('The plan', 'wp-woo-seating') . '</legend>'
            . self::number('size', 'width', __('Width', 'wp-woo-seating'), $plan->width) . self::number('size', 'height', __('Height', 'wp-woo-seating'), $plan->height)
            . self::number('setting', 'grid', __('Grid', 'wp-woo-seating'), 10)
            . self::button('picture', __('Choose a picture', 'wp-woo-seating')) . self::button('bare', __('Remove the picture', 'wp-woo-seating')) . '</fieldset>'
            . '<fieldset><legend>' . esc_html__('Add places', 'wp-woo-seating') . '</legend>'
            . self::box('setting', 'first', __('First name', 'wp-woo-seating'), 'A1') . self::number('setting', 'rows', __('Rows', 'wp-woo-seating'), 1) . self::number('setting', 'columns', __('Per row', 'wp-woo-seating'), 1) . self::number('setting', 'gap', __('Gap', 'wp-woo-seating'), 10, 0)
            . self::button('add', __('Add', 'wp-woo-seating')) . '</fieldset>'
            . '<div class="seatmap-scroll"><div class="seatmap-plan" data-seatmap-canvas role="group" aria-label="' . esc_attr__('The plan', 'wp-woo-seating') . '"' . ($picture === '' ? '' : ' style="background-image:url(\'' . esc_url($picture) . '\')"') . '></div></div>'
            . '<p class="description">' . esc_html__('Click a place to change it, with Shift for several. Move them with the mouse or the arrow keys.', 'wp-woo-seating') . '</p>'
            . '<fieldset><legend>' . esc_html__('What is chosen', 'wp-woo-seating') . '</legend>'
            . self::box('field', 'name', __('Name', 'wp-woo-seating')) . self::box('field', 'section', __('Section', 'wp-woo-seating'))
            . '<label>' . esc_html__('Product', 'wp-woo-seating') . '<br><select class="wc-product-search" data-seatmap-field="product" data-action="woocommerce_json_search_products_and_variations" data-allow_clear="true" data-placeholder="' . esc_attr__('Not for sale', 'wp-woo-seating') . '" style="width:20em"></select></label>'
            . self::number('field', 'width', __('Width', 'wp-woo-seating')) . self::number('field', 'height', __('Height', 'wp-woo-seating')) . self::number('field', 'turned', __('Turned', 'wp-woo-seating'), least: 0)
            . '<label><input type="checkbox" data-seatmap-field="round"> ' . esc_html__('Round', 'wp-woo-seating') . '</label>'
            . self::button('copy', __('Copy', 'wp-woo-seating')) . self::button('remove', __('Remove', 'wp-woo-seating')) . '</fieldset></div>';
    }

    private static function box(string $kind, string $name, string $label, string $value = ''): string
    {
        return '<label>' . esc_html($label) . "<br><input type=\"text\" data-seatmap-{$kind}=\"{$name}\" value=\"" . esc_attr($value) . '"></label>';
    }

    private static function number(string $kind, string $name, string $label, int $value = 1, int $least = 1): string
    {
        return '<label>' . esc_html($label) . "<br><input type=\"number\" min=\"{$least}\" data-seatmap-{$kind}=\"{$name}\" value=\"{$value}\"></label>";
    }

    private static function button(string $what, string $label): string
    {
        return "<button type=\"button\" class=\"button\" data-seatmap-do=\"{$what}\">" . esc_html($label) . '</button>';
    }

    /** Who has a place, for the list at the door or of exhibitors. */
    private static function buyers(Event $event): string
    {
        $rows = '';
        foreach (Claims::sold($event->id) as $place => $claim) {
            $order = wc_get_order($claim->order);
            if ($order instanceof \WC_Order) {
                $rows .= '<tr><td>' . esc_html($event->plan->places[$place]->name ?? $place) . '</td><td>' . esc_html(self::buyer($order)) . '</td><td>' . esc_html($order->get_billing_email())
                    . '</td><td><a href="' . esc_url($order->get_edit_order_url()) . '">' . esc_html($order->get_order_number()) . '</a></td></tr>';
            }
        }

        return $rows === '' ? '' : '<h2>' . esc_html__('Sold', 'wp-woo-seating') . '</h2><table class="widefat striped"><thead><tr><th scope="col">' . esc_html(Events::word($event)) . '</th><th scope="col">' . esc_html__('Buyer', 'wp-woo-seating') . '</th><th scope="col">' . esc_html__('Email', 'wp-woo-seating') . '</th><th scope="col">' . esc_html__('Order', 'wp-woo-seating') . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
    }

    private static function save(): void
    {
        $id = Stored::number($_POST['event'] ?? 0);
        $before = Events::any($id);
        $plan = Stored::list(json_decode(Stored::text(wp_unslash($_POST['plan'] ?? '')), true));
        [$saved, $result] = [0, 'failed'];
        if (current_user_can(self::RIGHT) && wp_verify_nonce(Stored::text($_POST['_wpnonce'] ?? ''), self::SAVE . $id) !== false && $plan !== [] && ($id === 0 || $before !== null)) {
            $drawn = Plan::read($plan);
            $needed = array_intersect_key($before->plan->places ?? [], array_filter(Claims::of($id), static fn(Claim $claim): bool => $claim->order > 0 && $claim->state(gmdate('Y-m-d H:i:s'), '') !== State::Free));
            $kept = $drawn->keeping($needed);
            $title = sanitize_text_field(Stored::text(wp_unslash($_POST['title'] ?? '')));
            $word = sanitize_text_field(Stored::text(wp_unslash($_POST['word'] ?? '')));
            // The browser sends the shop's own time, such as 2027-01-31T10:00.
            $opens = substr(Stored::text($_POST['opens'] ?? ''), 0, 16);
            $opens = preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d$/D', $opens) === 1 ? get_gmt_from_date(str_replace('T', ' ', $opens) . ':00') : '';
            $saved = Events::save($id, $title === '' ? __('Event', 'wp-woo-seating') : $title, ['word' => $word, 'most' => Stored::number($_POST['most'] ?? 0), 'opens' => $opens, 'before' => Stored::number($_POST['before'] ?? 0), 'page' => Stored::number($_POST['seatmap_page'] ?? 0), 'plan' => $kept->stored()]);
            $result = count($kept->places) > count($drawn->places) ? 'kept' : 'saved';
        }
        wp_safe_redirect(self::address($saved > 0 ? $saved : $id) . '&result=' . $result) && exit;
    }
}
