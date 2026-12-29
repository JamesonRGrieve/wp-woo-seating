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

/**
 * The plan that visitors choose from: `[seatmap id=…]`. Each place is a checkbox at its spot, so that it works with a
 * keyboard, a screen reader and without any script. What it shows can be out of date a moment later; `Cart` decides.
 */
final class Map
{
    private const SHORTCODE = 'seatmap';
    private const STYLE = 'seatmap';

    public static function register(): void
    {
        add_shortcode(self::SHORTCODE, self::show(...));
        add_action('wp_enqueue_scripts', self::early(...));
    }

    /** In the head where the page is known to have a plan, so that it is never seen without its style. */
    public static function early(): void
    {
        $post = get_post();
        if (is_singular() && $post instanceof \WP_Post && has_shortcode($post->post_content, self::SHORTCODE)) {
            self::style();
        }
    }

    public static function show(mixed $attributes): string
    {
        $event = Events::find(Stored::number(Stored::list($attributes)['id'] ?? 0));
        if ($event === null) {
            return '';
        }
        self::style();
        $products = self::products($event->plan);
        $claims = Claims::of($event->id);
        $code = Stored::text(wp_unslash($_GET[Rebooking::CODE] ?? ''));
        $only = Rebooking::only($event, $code);
        $places = '';
        foreach ($event->plan->places as $place) {
            $places .= self::place($event->plan, $place, $products[$place->product] ?? null, self::state($place, $claims[$place->id] ?? null, $only));
        }

        return Cart::messages() . '<form class="seatmap" method="post" action="' . esc_url(home_url('/')) . '">'
            . '<input type="hidden" name="' . Cart::EVENT . '" value="' . $event->id . '"><input type="hidden" name="' . Rebooking::CODE . '" value="' . esc_attr($code) . '">'
            . Rebooking::message($event, $code) . self::legend($only !== null) . self::prices($products)
            . '<div class="seatmap-scroll"><div class="seatmap-plan" role="group" aria-label="' . esc_attr($event->title) . '" style="aspect-ratio:' . $event->plan->width . '/' . $event->plan->height . '">'
            . self::picture($event->plan) . $places . '</div></div>'
            . self::button($event) . '</form>';
    }

    /** What a state is called, in the legend and for people who can't see the colour. */
    private static function name(State $state): string
    {
        return match ($state) {
            State::Free => __('Available', 'wp-woo-seating'),
            State::Yours => __('In your cart', 'wp-woo-seating'),
            State::Held => __('In another cart', 'wp-woo-seating'),
            State::Sold => __('Sold', 'wp-woo-seating'),
            State::Reserved => __('Not on sale yet', 'wp-woo-seating'),
        };
    }

    public static function style(): void
    {
        $plugin = dirname(__DIR__, 2);
        wp_enqueue_style(self::STYLE, plugins_url('assets/css/seatmap.css', "{$plugin}/wp-woo-seating.php"), [], (string) filemtime("{$plugin}/assets/css/seatmap.css"));
    }

    /** @return array<int, \WC_Product> what can be bought now, by its id */
    private static function products(Plan $plan): array
    {
        $products = [];
        foreach (array_unique(array_map(static fn(Place $place): int => $place->product, $plan->places)) as $id) {
            $product = $id > 0 ? wc_get_product($id) : null;
            if ($product instanceof \WC_Product && $product->is_purchasable() && $product->is_in_stock()) {
                $products[$id] = $product;
            }
        }

        return $products;
    }

    private static function legend(bool $early): string
    {
        $states = '<li class="seatmap-chosen">' . esc_html__('Your choice', 'wp-woo-seating') . '</li>';
        foreach (array_filter(State::cases(), static fn(State $state): bool => $early || $state !== State::Reserved) as $state) {
            $states .= '<li class="seatmap-' . $state->value . '">' . esc_html(self::name($state)) . '</li>';
        }

        return '<ul class="seatmap-legend">' . $states . '</ul>';
    }

    /** @param array<int, \WC_Product> $products */
    private static function prices(array $products): string
    {
        $prices = '';
        foreach ($products as $product) {
            $prices .= '<li>' . esc_html($product->get_name()) . ': ' . wp_kses_post($product->get_price_html()) . '</li>';
        }

        return $prices === '' ? '' : '<ul class="seatmap-prices">' . $prices . '</ul>';
    }

    private static function picture(Plan $plan): string
    {
        return $plan->picture === 0 ? '' : wp_get_attachment_image($plan->picture, 'full', false, ['class' => 'seatmap-picture']);
    }

    /** @param ?list<string> $only what this visitor may take before the sale starts; null when everything is on sale */
    private static function state(Place $place, ?Claim $claim, ?array $only): State
    {
        $state = $claim?->state(gmdate('Y-m-d H:i:s'), Cart::token()) ?? State::Free;

        return $state === State::Free && $only !== null && !in_array($place->id, $only, true) ? State::Reserved : $state;
    }

    private static function place(Plan $plan, Place $place, ?\WC_Product $product, State $state): string
    {
        $style = self::spot($plan, $place);
        $round = $place->round ? ' seatmap-round' : '';
        $name = '<span>' . esc_html($place->name) . '</span>';
        // A stage, a door, or a booth whose product is gone: part of the plan, but nothing to choose. What is sold stays sold.
        if ($product === null && $state !== State::Sold) {
            return "<div class=\"seatmap-place seatmap-other{$round}\" style=\"{$style}\">{$name}</div>";
        }
        $price = $product === null ? '' : html_entity_decode(wp_strip_all_tags($product->get_price_html()), ENT_QUOTES);
        $label = implode(', ', array_filter([$place->name, $place->section, $product?->get_name() ?? '', $price, self::name($state)], static fn(string $part): bool => $part !== ''));

        return "<label class=\"seatmap-place seatmap-{$state->value}{$round}\" style=\"{$style}\" title=\"" . esc_attr($label) . '">'
            . '<input type="checkbox" name="' . Cart::CHOSEN . '[]" value="' . esc_attr($place->id) . '" aria-label="' . esc_attr($label) . '"' . ($state === State::Free ? '' : ' disabled') . ">{$name}</label>";
    }

    /** In parts of the plan, so that it fits any screen. The letters are as large as the place allows. */
    private static function spot(Plan $plan, Place $place): string
    {
        $letters = min((float) $place->height * 0.5, (float) $place->width * 1.5 / (float) max(1, mb_strlen($place->name)));

        return 'left:' . self::part((float) $place->x - (float) $place->width / 2.0, $plan->width) . '%;top:' . self::part((float) $place->y - (float) $place->height / 2.0, $plan->height)
            . '%;width:' . self::part($place->width, $plan->width) . '%;height:' . self::part($place->height, $plan->height)
            . '%;font-size:' . self::part($letters, $plan->width) . 'cqw' . ($place->turned === 0 ? '' : ";transform:rotate({$place->turned}deg)");
    }

    private static function part(float $length, int $whole): string
    {
        return (string) round($length / (float) $whole * 100.0, 3);
    }

    private static function button(Event $event): string
    {
        /* translators: %d: a number of places */
        $most = $event->most === 0 ? '' : '<p>' . esc_html(sprintf(_n('You can have %d place at this event.', 'You can have %d places at this event.', $event->most, 'wp-woo-seating'), $event->most)) . '</p>';

        return $most . '<button type="submit" class="button wp-element-button">' . esc_html__('Add to cart', 'wp-woo-seating') . '</button>';
    }
}
