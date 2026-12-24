<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Wp;

final class Plugin
{
    public static function boot(): void
    {
        add_action('init', Claims::install(...));
        add_action('init', Events::register(...));
        // WordPress lets nobody switch the plugin on without WooCommerce, but it can still be missing after a failed update.
        add_action('woocommerce_loaded', Cart::register(...));
        add_action('woocommerce_loaded', Orders::register(...));
        add_action('woocommerce_loaded', Map::register(...));
        add_action('woocommerce_loaded', EventsPage::register(...));
    }
}
