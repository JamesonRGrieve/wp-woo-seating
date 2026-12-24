<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Wp;

use SeatMap\Event;
use SeatMap\Place;
use SeatMap\Stored;

/** Events are posts of a type of their own, with the plan as JSON for their content. */
final class Events
{
    public const TYPE = 'seatmap_event';

    /** One row for each product that is sold on the plan, so that a product can be asked for its events. */
    private const PRODUCT = '_seatmap_product';

    public static function register(): void
    {
        register_post_type(self::TYPE, ['public' => false, 'show_in_rest' => false, 'rewrite' => false, 'query_var' => false, 'can_export' => true, 'supports' => ['title', 'revisions']]);
    }

    /** Only a published event sells anything. */
    public static function find(int $id): ?Event
    {
        return get_post_status($id) === 'publish' ? self::any($id) : null;
    }

    /** Also one that isn't published. */
    public static function any(int $id): ?Event
    {
        $post = $id > 0 ? get_post($id) : null;

        return $post instanceof \WP_Post && $post->post_type === self::TYPE ? Event::read($id, $post->post_title, json_decode($post->post_content, true)) : null;
    }

    /** @return list<Event> the newest first */
    public static function all(): array
    {
        return array_values(array_filter(array_map(static fn(\WP_Post $post): ?Event => self::any($post->ID), get_posts(['post_type' => self::TYPE, 'post_status' => ['publish', 'draft'], 'numberposts' => -1, 'orderby' => 'ID']))));
    }

    /**
     * @param array<array-key, mixed> $stored
     *
     * @return int its id, 0 when WordPress couldn't store it
     */
    public static function save(int $id, string $title, array $stored): int
    {
        $status = $id > 0 ? get_post_status($id) : 'publish';
        // WordPress takes a level of backslashes away, and JSON needs them. It also cleans HTML for people who may not
        // write all of it, which would break the JSON, so there are no < and & in it.
        $id = wp_insert_post(['ID' => $id, 'post_type' => self::TYPE, 'post_status' => $status === false ? 'publish' : $status, 'post_title' => addslashes($title), 'post_content' => addslashes((string) wp_json_encode($stored, JSON_HEX_TAG | JSON_HEX_AMP))]);
        if ($id > 0) {
            delete_post_meta($id, self::PRODUCT);
            foreach (array_unique(array_map(static fn(Place $place): int => $place->product, Event::read($id, $title, $stored)->plan->places)) as $product) {
                add_post_meta($id, self::PRODUCT, $product);
            }
        }

        return $id;
    }

    /** Whether a product or variation is sold on the plan of an event, and so never without a place. */
    public static function sells(int $product): bool
    {
        return $product > 0 && get_posts(['post_type' => self::TYPE, 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => self::PRODUCT, 'meta_value' => (string) $product]) !== [];
    }

    /** What a place is called at an event. */
    public static function word(Event $event): string
    {
        return $event->word === '' ? __('Place', 'wp-woo-seating') : $event->word;
    }

    /** How long a place stays in a cart, and with an order that isn't paid, in seconds. */
    public static function patience(bool $ordered): int
    {
        return $ordered
            ? max(60, Stored::number(apply_filters('seatmap_order_seconds', 3600)))
            : max(60, Stored::number(apply_filters('seatmap_cart_seconds', 900)));
    }
}
