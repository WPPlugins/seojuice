<?php
/**
 * SEOJuice Uninstall
 *
 * Cleans up all plugin data when the plugin is deleted via the WordPress admin.
 */

if (!defined('ABSPATH')) { exit; }

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/includes/footprint.php';
seojuice_remove_all_footprint(); // created posts kept; restores originals; clears options/transients/metas
