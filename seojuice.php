<?php
/*
Plugin Name: SEOJuice
Description: SEOJuice is a simple, GDPR-compliant, privacy-focused automated on-page SEO optimization tool.
Author: Vadim Kravcenko
Version: 1.0.0
Author URI: https://seojuice.io
License: GPLv2
Requires at least: 5.0
Requires PHP: 7.2
*/

if (!defined('ABSPATH')) exit;

const SEOJUICE_PLUGIN_VERSION = '1.0.0';

/**
 * Enqueue the SEOJuice script in the footer
 */
function seojuice_enqueue_script() {
    wp_enqueue_script(
        'seojuice-script', 
        'https://cdn.seojuice.io/suggestions.v1.js', 
        array(), 
        SEOJUICE_PLUGIN_VERSION,
        array('strategy' => 'defer')
    );
}

add_action('wp_enqueue_scripts', 'seojuice_enqueue_script'); 

/**
 * Exclude SEOJuice from WP Rocket minification.
 *
 * @param array $excluded The excluded hostnames.
 * @return array
 */
function seojuice_exclude_from_wp_rocket_minify($excluded) {
    $excluded[] = 'cdn.seojuice.io';
    return $excluded;
}

add_filter('rocket_minify_excluded_external_js', 'seojuice_exclude_from_wp_rocket_minify');

/**
 * Exclude SEOJuice from SG Optimizer minification.
 *
 * @param array $excluded The excluded hostnames.
 * @return array
 */
function seojuice_exclude_from_sg_optimizer_minify($excluded) {
    $excluded[] = 'cdn.seojuice.io';
    return $excluded;
}

add_filter('sgo_javascript_combine_excluded_external_paths', 'seojuice_exclude_from_sg_optimizer_minify');

/**
 * Exclude SEOJuice from Hummingbird.
 *
 * @param bool   $minify Whether to minify the resource.
 * @param string $handle The resource handle.
 * @param string $type   The resource type.
 * @param string $url    The resource URL.
 * @return bool
 */
function seojuice_exclude_from_wphb($minify, $handle, $type, $url) {
    if ('seojuice-script' === $handle) {
        $minify = false;
    }
    return $minify;
}

add_filter('wphb_minify_resource', 'seojuice_exclude_from_wphb', 10, 4);
add_filter('wphb_combine_resource', 'seojuice_exclude_from_wphb', 10, 4);

/**
 * Exclude SEOJuice from LiteSpeed.
 *
 * @param array $excluded Excluded scripts.
 * @return array
 */
function seojuice_exclude_from_litespeed($excluded) {
    $excluded[] = 'cdn.seojuice.io';
    return $excluded;
}

add_filter('litespeed_optimize_js_excludes', 'seojuice_exclude_from_litespeed');

/**
 * Whitelist SEOJuice script for OptimizePress.
 *
 * @param bool   $allowed Whether the script is allowed.
 * @param string $handle  The resource handle.
 * @return bool
 */
function seojuice_allow_script($allowed, $handle) {
    if ($handle === 'seojuice-script') {
        return true;
    }
    return $allowed;
}

add_filter('op3_script_is_allowed_in_blank_template', 'seojuice_allow_script', 10, 2);
