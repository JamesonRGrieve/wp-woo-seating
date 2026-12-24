<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap\Wp;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

final class Plugin
{
    public static function boot(): void
    {
        add_action('before_woocommerce_init', self::declare(...));
        add_action('init', Claims::install(...));
        add_action('init', Events::register(...));
        // WordPress lets nobody switch the plugin on without WooCommerce, but it can still be missing after a failed update.
        add_action('woocommerce_loaded', Cart::register(...));
        add_action('woocommerce_loaded', Orders::register(...));
        add_action('woocommerce_loaded', Map::register(...));
        add_action('woocommerce_loaded', EventsPage::register(...));
    }

    /** Without this, WooCommerce keeps a shop on its old way to store orders. */
    private static function declare(): void
    {
        FeaturesUtil::declare_compatibility('custom_order_tables', dirname(__DIR__, 2) . '/wp-woo-seating.php');
    }
}
