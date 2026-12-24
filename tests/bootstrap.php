<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/* A real WordPress on a temporary SQLite database: stand-ins for its functions would only repeat what we believe about them. */

// PHPUnit loads this file inside a function, and WordPress expects these to be global.
global $wpdb, $wp_rewrite, $wp, $wp_query, $wp_the_query, $wp_locale, $table_prefix, $wp_version, $shortcode_tags, $wp_theme_directories;

require __DIR__ . '/../vendor/autoload.php';

$content = sys_get_temp_dir() . '/wp-woo-seating-' . getmypid();
$sqlite = realpath(__DIR__ . '/../vendor/wordpress/sqlite-database-integration');
mkdir($content . '/themes', recursive: true);
file_put_contents($content . '/db.php', "<?php const DB_ENGINE = 'sqlite'; require '{$sqlite}/wp-includes/sqlite/db.php';");
register_shutdown_function(static function () use ($content): void {
    require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
    (new WP_Filesystem_Direct(null))->rmdir($content, true);
});

define('ABSPATH', dirname(__DIR__) . '/vendor/wordpress/core/');
define('DB_PATH', $content . '/wp.sqlite'); // not in memory: the plugin's installer opens a connection of its own
const DB_NAME = 'wp';
const DB_USER = '';
const DB_PASSWORD = '';
const DB_HOST = '';
const DISABLE_WP_CRON = true;
const WP_HTTP_BLOCK_EXTERNAL = true;
const WP_INSTALLING = true;
define('WP_CONTENT_DIR', $content);
const WP_CONTENT_URL = 'https://example.com/wp-content';
$table_prefix = 'wp_';
$_SERVER += ['HTTP_HOST' => 'example.com', 'SERVER_NAME' => 'example.com', 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'REMOTE_ADDR' => '127.0.0.1'];

require ABSPATH . 'wp-settings.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';

add_filter('pre_wp_mail', '__return_true');
wp_install('Sample Roastery', 'morgan', 'morgan@example.com', true, user_password: 'only-in-memory');
update_option('siteurl', 'https://example.com');
update_option('home', 'https://example.com');
wp_installing(false);
