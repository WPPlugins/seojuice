<?php
/**
 * SEOJuice Uninstall
 *
 * Cleans up all plugin data when the plugin is deleted via the WordPress admin.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Remove plugin options
$options_to_delete = array(
    'seojuice_mode',
    'seojuice_js_source',
    'seojuice_version',
    'seojuice_api_key',
    'seojuice_connected',
    'seojuice_connected_date',
    'seojuice_default_category',
);

foreach ($options_to_delete as $option) {
    delete_option($option);
}

// Remove all cached transients
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options}
         WHERE option_name LIKE %s
         OR option_name LIKE %s",
        '_transient_seojuice_%',
        '_transient_timeout_seojuice_%'
    )
);

// Remove post meta from auto-published posts
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup
$wpdb->query(
    "DELETE FROM {$wpdb->postmeta}
     WHERE meta_key IN (
         '_seojuice_published',
         '_seojuice_suggestion_id',
         '_seojuice_published_date',
         '_seojuice_keywords',
         '_seojuice_website_id'
     )"
);
