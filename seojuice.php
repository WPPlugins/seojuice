<?php
/*
Plugin Name: SEOJuice
Description: SEOJuice automated on-page SEO optimization with server-side rendering for better performance and crawlability.
Author: Vadim Kravcenko
Version: 2.17.1
Author URI: https://seojuice.io
License: GPLv2
Requires at least: 6.2
Requires PHP: 7.4
*/

if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/includes/footprint.php';

// Changelog 2.4.0: add `attribute_set` delivery — apply/revert/remove-all/audit for
// allowlisted accessibility attributes (aria-label, aria-labelledby, role, lang, title)
// on post-body elements, tracked via the `_seojuice_attr_backups` map (no DOM marker).
// Changelog 2.5.0: add GET /provision — returns the delivery API key to a WP admin
// (Application Password compatible) so the one-click Authorize-App connect flow can
// obtain the delivery credential right after auto-installing the plugin.
// Changelog 2.6.0: drift-aware alt_text revert — records 'wrote_alt' at apply so
// seojuice_restore_alt_backup skips the restore when the client has changed the
// attachment alt since (their edit wins). Old backups lacking 'wrote_alt' restore
// unconditionally, preserving prior behavior.
// Changelog 2.7.0: add `url_replace` delivery — swaps a broken href/src attribute on
// a post-body element (action:'replace') or removes the element entirely
// (action:'unlink'). Tagged with data-seojuice-cs and tracked via _seojuice_url_backups
// for drift-aware revert without touching footprint.php.
// Changelog 2.7.1: unlink revert/cleanup now restores EVERY removed occurrence of a
//   repeated broken URL (was: only the first), preventing silent content loss on undo.
// Changelog 2.7.2: a SEOJuice outage no longer disconnects your site. The Connect
//   button used to delete the delivery key on any failure — including a transport
//   error or a garbled response from our servers — which permanently 403'd every
//   delivery until a manual reconnect. It now only clears the key on a
//   user-initiated disconnect; every other failure keeps the key and asks you to
//   retry. The "API not configured" error also now tells SEOJuice's servers
//   whether that happened because of a lost key (site still connected) or
//   because you disconnected on purpose, so an automatic repair never
//   silently reconnects a site you meant to leave disconnected.
// Changelog 2.7.5: cache-clear now also drops the scheme-swapped cache key, so a
//   proxied-HTTPS site's clear isn't a silent no-op against the http:// key
//   is_ssl() actually cached under. Adds GET /front-page (page_on_front lookup)
//   so meta_update changes targeting the homepage can resolve a post id.
// Changelog 2.17.1: WP Rocket "Delay JavaScript execution" no longer delays the SEOJuice
//   script (rocket_delay_js_exclusions), so its fixes are on the page before any interaction.
// Changelog 2.17.0: a customer's own alt text (including an empty alt for a decorative
// image) replaces the existing alt, whatever its length. Advertised as `alt_customer_override`.
// Changelog 2.16.0: main image loses loading=lazy and gets fetchpriority=high (lcp_image);
//   known width/height for unsized images (image_dims); twitter:card next to og:image.
// Changelog 2.15.0: lookup route requires the website id header
// Changelog 2.14.0: add GET /lookup?slug=&path= — finds the published post behind a
// slug across every public post type (also types without a REST route) and tells an
// archive slug (public term or author) from a missing post. Advertised as `lookup`.
// Text-anchor diffs (empty location_dom) apply only to an element whose whole text
// equals original_text (whitespace and case ignored), else they are not applied.
// Advertised as `text_anchor`.
const SEOJUICE_PLUGIN_VERSION = '2.17.1';
// API base defaults to production. Overridable (before the plugin loads, e.g.
// via wp-config.php or an mu-plugin) or through the SEOJUICE_API_BASE env var,
// so a self-hosted proxy or an e2e harness can point the plugin at a local
// suggestions backend without editing plugin source.
if (!defined('SEOJUICE_API_BASE')) {
    $seojuice_api_base_env = getenv('SEOJUICE_API_BASE');
    define('SEOJUICE_API_BASE', $seojuice_api_base_env ?: 'https://smart.seojuice.io');
}
const SEOJUICE_CONNECT_ENDPOINT = '/api/wordpress/connect/';
const SEOJUICE_CACHE_TTL = 21600;
const SEOJUICE_MODE_SSR = 'ssr';
const SEOJUICE_MODE_SNIPPET = 'snippet';
const SEOJUICE_JS_SOURCE_CDN = 'cdn';
const SEOJUICE_JS_SOURCE_LOCAL = 'local';

// Keep in sync with seojuice/utils/analytics.py
const SEOJUICE_AI_BOTS = array(
    'gptbot', 'claudebot', 'anthropic', 'perplexitybot', 'gemini', 'qwern',
    'llama', 'chatgpt-user', 'cohere', 'openai', 'ai2bot', 'omgilibot',
    'diffbot', 'applebot-extended', 'facebookbot', 'meta-externalagent',
    'ccbot', 'google-extended', 'bytespider', 'amazonbot', 'youbot',
    'oai-searchbot', 'timpibot', 'kangaroobot', 'quillbot', 'promptingbot',
    'imagesiftbot', 'webz.io', 'mistralai', 'duckassistbot', 'amazonadbot',
);

const SEOJUICE_SEARCH_BOTS = array(
    'googlebot', 'bingbot', 'yahoo', 'duckduckbot', 'baiduspider',
    'yandexbot', 'slurp', 'teoma', 'alexa', 'ia_archiver', 'applebot',
    'storebot-google', 'yadirectfetcher', 'yandexrenderresourcesbot',
    'baiduspider-render', 'google-read-aloud', 'google-adwords',
);

const SEOJUICE_SOCIAL_BOTS = array(
    'facebookexternalhit', 'twitterbot', 'linkedinbot', 'instagrambot',
    'pinterestbot', 'tiktok', 'snapchat', 'whatsapp', 'telegrambot',
    'slackbot', 'discordbot', 'bytedance', 'meta-externalads', 'hubspot',
);

register_activation_hook(__FILE__, 'seojuice_activate');
register_deactivation_hook(__FILE__, 'seojuice_deactivate');

function seojuice_activate(): void {
    $current_version = get_option('seojuice_version', '0.0.0');

    if (version_compare($current_version, SEOJUICE_PLUGIN_VERSION, '<')) {
        if (get_option('seojuice_mode') === false) {
            add_option('seojuice_mode', SEOJUICE_MODE_SSR);
        }
        if (get_option('seojuice_js_source') === false) {
            add_option('seojuice_js_source', SEOJUICE_JS_SOURCE_CDN);
        }
        if (get_option('seojuice_default_category') === false) {
            add_option('seojuice_default_category', 1);
        }

        update_option('seojuice_version', SEOJUICE_PLUGIN_VERSION);
    }
}

function seojuice_deactivate(): void {
}

function seojuice_get_active_cache_plugins(): array {
    $active = array();
    
    if (defined('NITROPACK_VERSION') || class_exists('NitroPack\\WordPress\\NitroPack')) {
        $active[] = 'nitropack';
    }
    if (defined('WP_ROCKET_VERSION') || function_exists('get_rocket_option')) {
        $active[] = 'wp-rocket';
    }
    if (defined('LSCWP_V') || class_exists('LiteSpeed\\Core')) {
        $active[] = 'litespeed';
    }
    if (defined('W3TC') || function_exists('w3tc_class_autoload')) {
        $active[] = 'w3-total-cache';
    }
    if (defined('WPCACHEHOME') || function_exists('wp_cache_clear_cache')) {
        $active[] = 'wp-super-cache';
    }
    if (defined('SITEGROUND_OPTIMIZER_VERSION') || class_exists('SiteGround_Optimizer\\Loader')) {
        $active[] = 'siteground-optimizer';
    }
    if (defined('AUTOPTIMIZE_PLUGIN_VERSION') || class_exists('autoptimizeCache')) {
        $active[] = 'autoptimize';
    }
    if (class_exists('Hummingbird\\WP_Hummingbird')) {
        $active[] = 'hummingbird';
    }
    if (defined('WPFC_WP_CONTENT_BASENAME') || class_exists('WpFastestCache')) {
        $active[] = 'wp-fastest-cache';
    }
    if (defined('CE_VERSION') || function_exists('cache_enabler_clear_complete_cache')) {
        $active[] = 'cache-enabler';
    }
    
    return $active;
}

function seojuice_has_cache_plugin(): bool {
    return !empty(seojuice_get_active_cache_plugins());
}

function seojuice_detect_bot(string $user_agent): array {
    $ua_lower = strtolower($user_agent);

    foreach (SEOJUICE_SEARCH_BOTS as $bot) {
        if (strpos($ua_lower, $bot) !== false) {
            return array('is_bot' => true, 'category' => 'search');
        }
    }

    foreach (SEOJUICE_AI_BOTS as $bot) {
        if (strpos($ua_lower, $bot) !== false) {
            return array('is_bot' => true, 'category' => 'ai');
        }
    }

    foreach (SEOJUICE_SOCIAL_BOTS as $bot) {
        if (strpos($ua_lower, $bot) !== false) {
            return array('is_bot' => true, 'category' => 'social');
        }
    }

    $generic_keywords = array('bot', 'crawler', 'spider', 'scraper');
    foreach ($generic_keywords as $keyword) {
        if (strpos($ua_lower, $keyword) !== false) {
            return array('is_bot' => true, 'category' => 'other');
        }
    }

    return array('is_bot' => false, 'category' => null);
}

function seojuice_track_bot_visit(): void {
    if (is_admin() || wp_doing_ajax() || defined('REST_REQUEST') || is_feed()) {
        return;
    }

    if (current_user_can('edit_posts')) {
        return;
    }

    $user_agent = isset($_SERVER['HTTP_USER_AGENT'])
        ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT']))
        : '';

    if (empty($user_agent)) {
        return;
    }

    $detection = seojuice_detect_bot($user_agent);
    if (!$detection['is_bot']) {
        return;
    }

    $current_url = seojuice_get_current_url();
    if (!seojuice_is_valid_content_url($current_url)) {
        return;
    }

    $pixel_url = SEOJUICE_API_BASE . '/pixel?' . http_build_query(array('url' => $current_url));

    $headers = array(
        'User-Agent' => $user_agent,
    );

    $referer = isset($_SERVER['HTTP_REFERER'])
        ? sanitize_url(wp_unslash($_SERVER['HTTP_REFERER']))
        : '';
    if (!empty($referer)) {
        $headers['Referer'] = $referer;
    }

    $client_ip = isset($_SERVER['REMOTE_ADDR'])
        ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']))
        : '';
    if (!empty($client_ip)) {
        $headers['X-Forwarded-For'] = $client_ip;
    }

    wp_remote_get($pixel_url, array(
        'blocking' => false,
        'timeout' => 0.01,
        'headers' => $headers,
    ));
}

function seojuice_init(): void {
    $mode = get_option('seojuice_mode', SEOJUICE_MODE_SSR);

    add_action('wp_enqueue_scripts', 'seojuice_enqueue_tracking_script');
    add_action('template_redirect', 'seojuice_track_bot_visit', 0);

    if ($mode === SEOJUICE_MODE_SSR) {
        add_action('template_redirect', 'seojuice_start_output_buffer', 1);
        add_action('admin_bar_menu', 'seojuice_admin_bar_preview_node', 100);
    }
}
add_action('init', 'seojuice_init');

function seojuice_enqueue_tracking_script(): void {
    $js_source = get_option('seojuice_js_source', SEOJUICE_JS_SOURCE_CDN);
    
    if ($js_source === SEOJUICE_JS_SOURCE_LOCAL) {
        wp_enqueue_script(
            'seojuice-script',
            plugin_dir_url(__FILE__) . 'suggestions.js',
            array(),
            SEOJUICE_PLUGIN_VERSION,
            array('strategy' => 'async')
        );
    } else {
        wp_enqueue_script(
            'seojuice-script',
            'https://cdn.seojuice.io/suggestions.v1.js',
            array(),
            SEOJUICE_PLUGIN_VERSION,
            array('strategy' => 'async')
        );
    }
    
    add_filter('rocket_minify_excluded_external_js', 'seojuice_exclude_from_optimizers');
    add_filter('rocket_delay_js_exclusions', 'seojuice_exclude_from_delay_js');
    add_filter('sgo_javascript_combine_excluded_external_paths', 'seojuice_exclude_from_optimizers');
    add_filter('litespeed_optimize_js_excludes', 'seojuice_exclude_from_optimizers');
    add_filter('wphb_minify_resource', 'seojuice_exclude_from_wphb', 10, 4);
    add_filter('wphb_combine_resource', 'seojuice_exclude_from_wphb', 10, 4);
    add_filter('op3_script_is_allowed_in_blank_template', 'seojuice_allow_script', 10, 2);
}

function seojuice_exclude_from_optimizers(array $excluded): array {
    $excluded[] = 'cdn.seojuice.io';
    return $excluded;
}

// WP Rocket "Delay JavaScript execution" runs a delayed script only after the
// first visitor interaction, so fixes the script applies are missing from the
// page until then. WP Rocket matches each pattern as a regex against the whole
// script tag; the tag id covers both the CDN and the local script source.
function seojuice_exclude_from_delay_js(array $excluded): array {
    $excluded[] = 'seojuice-script-js';
    return $excluded;
}

function seojuice_exclude_from_wphb(bool $minify, string $handle, string $type, string $url): bool {
    if ('seojuice-script' === $handle) {
        $minify = false;
    }
    return $minify;
}

function seojuice_allow_script(bool $allowed, string $handle): bool {
    if ($handle === 'seojuice-script') {
        return true;
    }
    return $allowed;
}

function seojuice_start_output_buffer(): void {
    if (is_admin() || wp_doing_ajax() || defined('REST_REQUEST') || is_feed()) {
        return;
    }
    
    if (current_user_can('edit_posts')) {
        if (!seojuice_is_editor_preview()) {
            return;
        }
        // The response now differs per user; keep page caches from storing it.
        nocache_headers();
    }
    
    if (apply_filters('seojuice_skip_transformation', false)) {
        return;
    }
    
    if (seojuice_has_cache_plugin()) {
        add_action('template_redirect', 'seojuice_delayed_buffer_start', 999999);
        return;
    }
    
    ob_start('seojuice_transform_html');
}

// True when the request carries seojuice_preview=1 and a valid `seojuice_preview`
// nonce, i.e. an editor asked to see the page as a visitor.
function seojuice_is_editor_preview(): bool {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- This is the nonce check.
    if (!isset($_GET['seojuice_preview'], $_GET['_wpnonce'])) {
        return false;
    }
    if (sanitize_text_field(wp_unslash($_GET['seojuice_preview'])) !== '1') {
        return false;
    }
    $nonce = sanitize_text_field(wp_unslash($_GET['_wpnonce']));
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    return (bool) wp_verify_nonce($nonce, 'seojuice_preview');
}

/**
 * Count the changes the front-end transform applies from one payload.
 *
 * One per item the PHP transform or the enqueued loader.js applies: each
 * non-empty meta field (title, h1, meta description, meta keywords, each og:*
 * field), the structured-data block, each image with url + alt_text, each
 * internal-link suggestion with keyword + url (one per distinct keyword, as
 * the link injector does), each content diff with id, selector and a known
 * operation (one per id), each accessibility[] entry, and each
 * broken_link_fixes[] entry with broken_url and either action 'unlink' or
 * action 'replace' with a non-empty replacement_url (loader.js ignores others).
 */
function seojuice_count_active_changes(array $api_data): int {
    $count = 0;

    $meta_keys = array('title', 'h1', 'meta_description', 'meta_keywords', 'og_title', 'og_description', 'og_url', 'og_image');
    foreach ($meta_keys as $key) {
        if (!empty($api_data[$key])) {
            $count++;
        }
    }

    if (!empty($api_data['structured_data']) && $api_data['structured_data'] !== 'null') {
        $count++;
    }

    foreach ((isset($api_data['images']) && is_array($api_data['images'])) ? $api_data['images'] : array() as $img) {
        if (is_array($img) && !empty($img['url']) && !empty($img['alt_text'])) {
            $count++;
        }
    }

    $keywords = array();
    foreach ((isset($api_data['suggestions']) && is_array($api_data['suggestions'])) ? $api_data['suggestions'] : array() as $link) {
        if (is_array($link) && !empty($link['keyword']) && !empty($link['url'])) {
            $keywords[mb_strtolower((string) $link['keyword'], 'UTF-8')] = true;
        }
    }
    $count += count($keywords);

    $diff_ids = array();
    $operations = array('replace', 'rewrite', 'insert_before', 'insert_after', 'delete');
    foreach ((isset($api_data['diffs']) && is_array($api_data['diffs'])) ? $api_data['diffs'] : array() as $diff) {
        if (!is_array($diff) || !isset($diff['id']) || empty($diff['selector']) || !in_array($diff['operation'] ?? null, $operations, true)) {
            continue;
        }
        $diff_ids[(string) $diff['id']] = true;
    }
    $count += count($diff_ids);

    foreach ((isset($api_data['accessibility']) && is_array($api_data['accessibility'])) ? $api_data['accessibility'] : array() as $element) {
        if (is_array($element) && !empty($element)) {
            $count++;
        }
    }

    foreach ((isset($api_data['broken_link_fixes']) && is_array($api_data['broken_link_fixes'])) ? $api_data['broken_link_fixes'] : array() as $fix) {
        if (!is_array($fix) || empty($fix['broken_url'])) {
            continue;
        }
        $action = $fix['action'] ?? '';
        if ($action === 'unlink' || ($action === 'replace' && !empty($fix['replacement_url']))) {
            $count++;
        }
    }

    return $count;
}

// Admin-bar entry for editors: how many SEOJuice changes the cached payload
// holds for this page, plus a nonce link that renders the page as a visitor
// sees it. Reads the cache only; never calls the API.
function seojuice_admin_bar_preview_node($wp_admin_bar): void {
    if (is_admin() || !is_singular() || !current_user_can('edit_posts')) {
        return;
    }

    $api_data = seojuice_get_cached_api_data(seojuice_get_current_url());
    if (is_array($api_data)) {
        $count = seojuice_count_active_changes($api_data);
        $noun = $count === 1 ? 'change' : 'changes';
        $label = sprintf('SEOJuice: %d %s active on this page — view as visitor', $count, $noun);
    } else {
        $label = 'SEOJuice — view as visitor';
    }

    $href = add_query_arg(
        array(
            'seojuice_preview' => '1',
            '_wpnonce' => wp_create_nonce('seojuice_preview'),
        ),
        get_permalink(get_queried_object_id())
    );

    $wp_admin_bar->add_node(array(
        'id' => 'seojuice-preview',
        'title' => esc_html($label),
        'href' => esc_url($href),
    ));
}

function seojuice_delayed_buffer_start(): void {
    ob_start('seojuice_transform_html');
}

function seojuice_transform_html(string $html): string {
    if (empty($html) || !seojuice_is_html_response()) {
        return $html;
    }
    
    $current_url = seojuice_get_current_url();
    
    if (!seojuice_is_valid_content_url($current_url)) {
        return $html;
    }
    
    $bypass_cache = false;
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public cache bypass parameter, no data modification
    if (isset($_GET['seojuice_refresh'])) {
        $refresh_value = sanitize_text_field(wp_unslash($_GET['seojuice_refresh']));
        $bypass_cache = $refresh_value === '1';
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    
    $api_data = null;
    if (!$bypass_cache) {
        $api_data = seojuice_get_cached_api_data($current_url);
    }
    
    if (!$api_data) {
        if (!$bypass_cache && seojuice_api_disabled_is_fresh($current_url)) {
            if (!headers_sent()) { header('X-SEOJuice-Cache: MISS-NO-DATA'); }
            return $html;
        }

        $api_data = seojuice_fetch_api_data($current_url);

        if (is_array($api_data) && isset($api_data['errors']) && is_array($api_data['errors']) && in_array('disabled', $api_data['errors'], true)) {
            seojuice_cache_api_disabled($current_url);
        } elseif (!$api_data || !seojuice_validate_api_response($api_data)) {
            seojuice_cache_api_disabled($current_url, 300);
        }

        if (!$api_data || !seojuice_validate_api_response($api_data)) {
            if (!headers_sent()) { header('X-SEOJuice-Cache: MISS-NO-DATA'); }
            return $html;
        }
        
        seojuice_cache_api_data($current_url, $api_data);
        if (!headers_sent()) { header('X-SEOJuice-Cache: MISS'); }
    } else {
        if (!headers_sent()) { header('X-SEOJuice-Cache: HIT'); }
    }
    
    $seojuice_pid = (int) url_to_postid($current_url);
    if ($seojuice_pid) {
        $api_data = seojuice_filter_persisted_from_api_data(
            $api_data,
            seojuice_get_persisted_ids($seojuice_pid)
        );
    }

    $html = seojuice_inject_meta_tags($html, $api_data);
    $html = seojuice_transform_images($html, $api_data);
    list($html, $img_changed) = seojuice_apply_image_attrs($html, $api_data, $current_url);
    if ($img_changed && !headers_sent()) { header('x-seojuice-img: ' . seojuice_image_header_value($img_changed)); }
    $html = seojuice_inject_internal_links($html, $api_data);
    $html = seojuice_apply_diffs($html, $api_data);
    $html = seojuice_add_ssr_flag($html, $api_data);
    
    $html = apply_filters('seojuice_transformed_html', $html, $api_data);
    
    return $html;
}

function seojuice_get_current_url(): string {
    $protocol = is_ssl() ? 'https://' : 'http://';
    $host = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : '';
    $request_uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
    $path = strtok($request_uri, '?');
    return $protocol . $host . $path;
}

function seojuice_is_valid_content_url(string $url): bool {
    $path = wp_parse_url($url, PHP_URL_PATH);
    if (!$path) {
        $path = '/';
    }
    
    $blocked_paths = array(
        '/wp-includes/',
        '/wp-content/',
        '/wp-admin/',
        '/wp-json/',
        '/feed/',
        '/xmlrpc.php',
        '/wp-login.php',
        '/wp-cron.php',
    );
    
    foreach ($blocked_paths as $blocked) {
        if (stripos($path, $blocked) !== false) {
            return false;
        }
    }
    
    $blocked_extensions = array(
        '.js', '.css', '.map', '.json',
        '.png', '.jpg', '.jpeg', '.gif', '.webp', '.svg', '.ico',
        '.woff', '.woff2', '.ttf', '.eot',
        '.pdf', '.zip', '.xml', '.txt',
        '.mp3', '.mp4', '.webm', '.ogg',
    );
    
    $path_lower = strtolower($path);
    foreach ($blocked_extensions as $ext) {
        if (substr($path_lower, -strlen($ext)) === $ext) {
            return false;
        }
    }
    
    if (strlen($path) > 500) {
        return false;
    }
    
    if (preg_match('/[<>\{\}\[\]\(\)=]/', $path)) {
        return false;
    }
    
    return true;
}

function seojuice_is_html_response(): bool {
    $headers = headers_list();
    $has_content_type = false;
    foreach ($headers as $header) {
        if (stripos($header, 'content-type') !== false) {
            $has_content_type = true;
            if (stripos($header, 'text/html') !== false) {
                return true;
            }
        }
    }
    // No content-type header set yet — assume HTML (WordPress default behavior)
    return !$has_content_type;
}

function seojuice_validate_api_response($data): bool {
    if (!is_array($data)) {
        return false;
    }

    if (!empty($data['errors'])) {
        return false;
    }

    // Must have at least one actionable field
    $has_content = !empty($data['title'])
        || !empty($data['meta_description'])
        || !empty($data['suggestions'])
        || !empty($data['images'])
        || !empty($data['structured_data'])
        || !empty($data['og_title'])
        || (isset($data['diffs']) && is_array($data['diffs']) && !empty($data['diffs']));

    if (!$has_content) {
        return false;
    }

    // Validate suggestions structure if present
    if (isset($data['suggestions']) && !is_array($data['suggestions'])) {
        return false;
    }

    // Validate images structure if present
    if (isset($data['images']) && !is_array($data['images'])) {
        return false;
    }

    // Validate diffs structure if present
    if (isset($data['diffs']) && !is_array($data['diffs'])) {
        return false;
    }

    return true;
}

function seojuice_fetch_api_data(string $url): ?array {
    $api_url = SEOJUICE_API_BASE . '/suggestions?url=' . urlencode($url);
    
    $timeout = apply_filters('seojuice_api_timeout', 5);
    
    $response = wp_remote_get($api_url, array(
        'timeout' => $timeout,
        'headers' => array(
            'User-Agent' => 'SEOJuice-WordPress/' . SEOJUICE_PLUGIN_VERSION,
            'X-WordPress-Plugin' => 'true'
        )
    ));
    
    if (is_wp_error($response)) {
        seojuice_log_error('API request failed', array(
            'url' => $url,
            'error' => $response->get_error_message()
        ));
        return null;
    }
    
    $status_code = wp_remote_retrieve_response_code($response);
    if ($status_code !== 200) {
        seojuice_log_error('API returned non-200 status', array(
            'url' => $url,
            'status' => $status_code
        ));
        return null;
    }
    
    $body = wp_remote_retrieve_body($response);
    $data = json_decode($body, true);
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        seojuice_log_error('JSON parse error', array(
            'url' => $url,
            'error' => json_last_error_msg()
        ));
        return null;
    }
    
    return $data;
}

function seojuice_log_error(string $message, array $context = array()): void {
    if (defined('WP_DEBUG') && WP_DEBUG) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional debug logging behind WP_DEBUG
        error_log(sprintf(
            'SEOJuice: %s - %s',
            $message,
            wp_json_encode($context)
        ));
    }
}

function seojuice_get_cached_api_data(string $url): ?array {
    $cache_key = 'seojuice_api_' . md5($url);
    
    $data = wp_cache_get($cache_key, 'seojuice');
    if ($data !== false) {
        return $data;
    }
    
    $data = get_transient($cache_key);
    if ($data !== false) {
        $cache_ttl = apply_filters('seojuice_cache_ttl', SEOJUICE_CACHE_TTL);
        wp_cache_set($cache_key, $data, 'seojuice', $cache_ttl);
        return $data;
    }
    
    return null;
}

function seojuice_cache_api_data(string $url, array $data): void {
    $cache_key = 'seojuice_api_' . md5($url);
    $cache_ttl = apply_filters('seojuice_cache_ttl', SEOJUICE_CACHE_TTL);
    
    wp_cache_set($cache_key, $data, 'seojuice', $cache_ttl);
    set_transient($cache_key, $data, $cache_ttl);
}

// The operator's off switch: the API answers errors=["disabled"]. Remember it for
// 60 s under its own key, as the expiry time and never as a payload, so the next
// renders skip the API call. The key starts with seojuice_api_, so the clear-all
// query and seojuice_clear_url_cache remove it too.
function seojuice_api_disabled_key(string $url): string {
    return 'seojuice_api_off_' . md5($url);
}

function seojuice_cache_api_disabled(string $url, int $ttl = 60): void {
    $key = seojuice_api_disabled_key($url);
    $expires = time() + $ttl;
    wp_cache_set($key, $expires, 'seojuice', $ttl);
    set_transient($key, $expires, $ttl);
}

function seojuice_api_disabled_is_fresh(string $url): bool {
    $key = seojuice_api_disabled_key($url);
    $expires = wp_cache_get($key, 'seojuice');
    if ($expires === false) {
        $expires = get_transient($key);
    }
    return is_int($expires) && $expires > time();
}

function seojuice_clear_all_caches(): bool {
    global $wpdb;
    
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Intentional cache clearing operation
    $deleted = $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} 
             WHERE option_name LIKE %s 
             OR option_name LIKE %s",
            '_transient_seojuice_api_%',
            '_transient_timeout_seojuice_api_%'
        )
    );
    
    if (function_exists('wp_cache_flush_group')) {
        wp_cache_flush_group('seojuice');
    }

    delete_transient('seojuice_cache_count');

    return $deleted !== false;
}

function seojuice_scheme_swapped_url(string $url): string {
    if (strpos($url, 'https://') === 0) {
        return 'http://' . substr($url, 8);
    }
    if (strpos($url, 'http://') === 0) {
        return 'https://' . substr($url, 7);
    }
    return $url;
}

function seojuice_clear_url_cache(string $url): int {
    // A rejected-scheme or whitespace-only entry normalizes to '' via
    // esc_url_raw(); without this guard it still burns two option lookups
    // probing md5('') and md5('/') for nothing — up to 400 per capped request.
    if ($url === '') {
        return 0;
    }
    // The runtime caches per page URL (seojuice_cache_api_data); the same page can
    // be requested with or without a trailing slash, so drop both keys.
    // seojuice_get_current_url() derives the scheme from is_ssl(), which reads
    // false behind a TLS-terminating proxy — the runtime then self-caches under
    // an http:// key even though the site (and our crawler) is https://. Add
    // the scheme-swapped counterpart of every trailing-slash variant so a
    // proxied-HTTPS site's clear isn't a silent no-op against a key it never
    // wrote.
    // Returns the number of variants that actually held an entry (object cache
    // or transient) — a syntactically-accepted URL that was never cached
    // returns 0, so callers can report a real hit count instead of just an
    // accepted-count (F4).
    $slash_variants = array($url, rtrim($url, '/'), rtrim($url, '/') . '/');
    $variants = array_merge($slash_variants, array_map('seojuice_scheme_swapped_url', $slash_variants));
    $hits = 0;
    foreach (array_unique($variants) as $variant) {
        $cache_key = 'seojuice_api_' . md5($variant);
        $object_hit = wp_cache_delete($cache_key, 'seojuice');
        $transient_hit = delete_transient($cache_key);
        $off_key = seojuice_api_disabled_key($variant);
        $off_hit = wp_cache_delete($off_key, 'seojuice');
        $off_transient_hit = delete_transient($off_key);
        if ($object_hit || $transient_hit || $off_hit || $off_transient_hit) {
            $hits++;
        }
    }
    return $hits;
}

/**
 * Insert $insert plus a newline before the first real </$name> (not inside a comment,
 * script, style, title, textarea, noscript or template). Returns $html unchanged when
 * the page has no real end tag. The closer match ends at the next ">" or the end of the
 * page, so unfinished closers cannot make the scan quadratic.
 */
function seojuice_insert_before_end_tag(string $html, string $name, string $insert): string {
    $scan = '/<!--(?:-?>|.*?(?:-->|$))|<(script|style|title|textarea|noscript|template)(?=[\s\/>]).*?(?:<\/\1(?=[\s\/>])[^>]*(?:>|$)|$)|<\/' . preg_quote($name, '/') . '\s*>/is';
    $offset = 0;
    while (preg_match($scan, $html, $hit, PREG_OFFSET_CAPTURE, $offset)) {
        $start = $hit[0][1];
        $len = strlen($hit[0][0]);
        if (stripos($hit[0][0], '</' . $name) === 0 && !isset($hit[1])) {
            return substr($html, 0, $start) . $insert . "\n</" . $name . '>' . substr($html, $start + $len);
        }
        $offset = $start + max($len, 1);
    }
    return $html;
}

function seojuice_replace_or_inject_tag(string $html, string $find_pattern, string $new_tag): string {
    if (preg_match($find_pattern, $html)) {
        return preg_replace_callback($find_pattern, static function () use ($new_tag) { return $new_tag; }, $html, 1);
    }
    return seojuice_insert_before_end_tag($html, 'head', $new_tag);
}

/**
 * <meta> tags inside <head>, as byte spans plus parsed attributes. Tags inside
 * comments, <script>, <style>, <noscript> and <template> are skipped, and so is
 * everything after </head>. Quoted values may contain '>' and apostrophes.
 *
 * @return array{head_end:int, tags:array<int,array{0:int,1:int,2:array<string,string>}>}|null
 */
function seojuice_head_meta_spans(string $html): ?array {
    // Walk forward once: comments and script-like blocks are skipped, the first </head>
    // outside them ends the head. Nothing after it is scanned.
    $skip = array();
    $head_end = null;
    $offset = 0;
    $scan = '/<!--.*?(?:-->|$)|<(script|style|noscript|template)\b.*?(?:<\/\1\s*>|$)|<\/head\s*>/is';
    while (preg_match($scan, $html, $hit, PREG_OFFSET_CAPTURE, $offset)) {
        if (stripos($hit[0][0], '</head') === 0) {
            $head_end = $hit[0][1];
            break;
        }
        $end = $hit[0][1] + strlen($hit[0][0]);
        $skip[] = array($hit[0][1], $end);
        $offset = $end;
    }
    if ($head_end === null) {
        return null;
    }
    $head = substr($html, 0, $head_end);
    $tags = array();
    if (preg_match_all('/<meta\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i', $head, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
        foreach ($m as $hit) {
            $start = $hit[0][1];
            $inside = false;
            foreach ($skip as $range) {
                if ($start >= $range[0] && $start < $range[1]) { $inside = true; break; }
            }
            if ($inside) { continue; }
            $attrs = array();
            if (preg_match_all('/([^\s"\'<>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/', $hit[1][0], $a, PREG_SET_ORDER)) {
                foreach ($a as $pair) {
                    $name = strtolower($pair[1]);
                    if (isset($attrs[$name])) { continue; }
                    $attrs[$name] = ($pair[2] ?? '') !== '' ? $pair[2] : (($pair[3] ?? '') !== '' ? $pair[3] : ($pair[4] ?? ''));
                }
            }
            $tags[] = array($start, strlen($hit[0][0]), $attrs);
        }
    }
    return array('head_end' => $head_end, 'tags' => $tags);
}

function seojuice_meta_span_matches(array $span, string $attr, string $key): bool {
    $v = $span[2][strtolower($attr)] ?? null;
    return $v !== null && strtolower(trim($v)) === strtolower($key);
}

/**
 * Replace the first head <meta> whose $attr (name|property) equals $key, in any
 * attribute order and quote style; insert $new_tag before </head> when none
 * matches. $insert=false makes it replace-only. Splices strings, never
 * re-serialises the page.
 */
function seojuice_replace_meta_tag(string $html, string $attr, string $key, string $new_tag, bool $insert = true): string {
    $found = seojuice_head_meta_spans($html);
    if ($found === null) {
        return $html;
    }
    $matches = array();
    foreach ($found['tags'] as $span) {
        if (seojuice_meta_span_matches($span, $attr, $key)) {
            $matches[] = $span;
        }
    }
    if ($matches) {
        // Later duplicates go, back to front so earlier offsets stay valid.
        foreach (array_reverse(array_slice($matches, 1)) as $dup) {
            $len = $dup[1];
            if (substr($html, $dup[0] + $len, 1) === "\n") { $len++; }
            $html = substr($html, 0, $dup[0]) . substr($html, $dup[0] + $len);
        }
        return substr($html, 0, $matches[0][0]) . $new_tag . substr($html, $matches[0][0] + $matches[0][1]);
    }
    if (!$insert) {
        return $html;
    }
    return substr($html, 0, $found['head_end']) . $new_tag . "\n" . substr($html, $found['head_end']);
}

// Sizes, alt and the Twitter card image describe the old picture once og:image changes.
function seojuice_sync_image_companions(string $html, string $image_url): string {
    $companions = array('og:image:width', 'og:image:height', 'og:image:secure_url', 'og:image:alt');
    $html = seojuice_remove_meta_tags($html, 'property', $companions);
    $html = seojuice_remove_meta_tags($html, 'name', $companions);
    foreach (array('name', 'property') as $tw_attr) {
        $tw = '<meta ' . $tw_attr . '="twitter:image" content="' . esc_url($image_url) . '">';
        $html = seojuice_replace_meta_tag($html, $tw_attr, 'twitter:image', $tw, false);
    }
    return $html;
}

function seojuice_remove_meta_tags(string $html, string $attr, array $keys): string {
    $found = seojuice_head_meta_spans($html);
    if ($found === null) {
        return $html;
    }
    foreach (array_reverse($found['tags']) as $span) {
        foreach ($keys as $key) {
            if (seojuice_meta_span_matches($span, $attr, $key)) {
                $len = $span[1];
                if (substr($html, $span[0] + $len, 1) === "\n") { $len++; }
                $html = substr($html, 0, $span[0]) . substr($html, $span[0] + $len);
                break;
            }
        }
    }
    return $html;
}

/**
 * Normalize a decoded JSON-LD payload into a flat list of node arrays.
 * Handles the three shapes schema.org allows: a single node (has '@type'),
 * a '@graph' wrapper, or an already-flat list of nodes.
 */
function seojuice_normalize_schema_nodes($decoded): array {
    if (!is_array($decoded)) {
        return array();
    }
    if (isset($decoded['@type'])) {
        return array($decoded);
    }
    if (isset($decoded['@graph']) && is_array($decoded['@graph'])) {
        return $decoded['@graph'];
    }
    return $decoded;
}

/**
 * Types that make a proposed schema @type redundant. Static lists mirrored
 * in the Python engine, loader.js and the SSR worker; one shared case table
 * (tests/fixtures/schema_covers_cases.json) drives every copy.
 */
function seojuice_schema_covers(): array {
    return array(
        'Article' => array(
            'Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'ScholarlyArticle', 'Report'
        ),
        'WebPage' => array(
            'WebPage', 'CollectionPage', 'AboutPage', 'ContactPage', 'ItemPage', 'ProfilePage', 'FAQPage',
            'QAPage', 'SearchResultsPage', 'CheckoutPage', 'MedicalWebPage', 'RealEstateListing'
        ),
        'Organization' => array(
            'Organization', 'Corporation', 'NGO', 'EducationalOrganization', 'School', 'CollegeOrUniversity',
            'ElementarySchool', 'HighSchool', 'MiddleSchool', 'Preschool', 'GovernmentOrganization',
            'NewsMediaOrganization', 'MedicalOrganization', 'ResearchOrganization', 'SportsOrganization',
            'SportsTeam', 'PerformingGroup', 'OnlineBusiness', 'OnlineStore', 'Airline', 'Consortium',
            'LibrarySystem', 'WorkersUnion', 'LocalBusiness', 'AccountingService', 'AutomotiveBusiness',
            'AutoDealer', 'AutoRepair', 'Dentist', 'EmergencyService', 'EntertainmentBusiness',
            'FinancialService', 'FoodEstablishment', 'Bakery', 'BarOrPub', 'CafeOrCoffeeShop', 'Restaurant',
            'GovernmentOffice', 'HealthAndBeautyBusiness', 'BeautySalon', 'DaySpa', 'HairSalon',
            'HomeAndConstructionBusiness', 'Electrician', 'GeneralContractor', 'Plumber', 'InternetCafe',
            'LegalService', 'Attorney', 'Notary', 'LodgingBusiness', 'Hotel', 'Hostel', 'Motel',
            'MedicalBusiness', 'Pharmacy', 'Physician', 'ProfessionalService', 'RealEstateAgent',
            'RecyclingCenter', 'SelfStorage', 'ShoppingCenter', 'SportsActivityLocation', 'Store',
            'TouristInformationCenter', 'TravelAgency', 'Person'
        ),
    );
}

function seojuice_schema_type_covered(string $proposed, array $present): bool {
    $covers = seojuice_schema_covers();
    $covering = isset($covers[$proposed]) ? $covers[$proposed] : array($proposed);
    return count(array_intersect($covering, $present)) > 0;
}

function seojuice_strip_own_schema(string $html): string {
    return preg_replace_callback(
        '/<script([^>]+type=["\']application\/ld\+json["\'][^>]*)>.*?<\/script>\n?/is',
        static function (array $m): string {
            return preg_match('/\sdata-seojuice(?=[\s=>\/]|$)/i', $m[1]) ? '' : $m[0];
        },
        $html
    );
}

/**
 * Collect every '@type' already present in the page's existing
 * <script type="application/ld+json"> blocks. Malformed blocks are
 * skipped, never fatal.
 */
function seojuice_existing_schema_types(string $html): array {
    $types = array();

    if (!preg_match_all('/<script([^>]+type=["\']application\/ld\+json["\'][^>]*)>(.*?)<\/script>/is', $html, $matches)) {
        return $types;
    }

    foreach ($matches[2] as $i => $block) {
        // Our own injected schema (tagged) is not the site's schema.
        if (preg_match('/\sdata-seojuice(?=[\s=>\/]|$)/i', $matches[1][$i])) {
            continue;
        }
        $decoded = json_decode(trim($block), true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            continue;
        }

        foreach (seojuice_normalize_schema_nodes($decoded) as $node) {
            if (!is_array($node) || !isset($node['@type'])) {
                continue;
            }
            foreach ((array) $node['@type'] as $type) {
                if (is_string($type) && $type !== '') {
                    $types[$type] = true;
                }
            }
        }
    }

    return array_keys($types);
}

/**
 * Keep only the nodes whose '@type' is not already covered by $present.
 * A node with an array '@type' is considered present only if ALL of its
 * types are already present. Nodes with no '@type' are always kept.
 */
function seojuice_filter_missing_schema_nodes(array $nodes, array $present): array {
    $missing = array();

    foreach ($nodes as $node) {
        if (!is_array($node) || !isset($node['@type'])) {
            $missing[] = $node;
            continue;
        }

        $all_present = true;
        foreach ((array) $node['@type'] as $type) {
            if (!is_string($type) || !seojuice_schema_type_covered($type, $present)) {
                $all_present = false;
                break;
            }
        }

        if (!$all_present) {
            $missing[] = $node;
        }
    }

    return $missing;
}

function seojuice_inject_meta_tags(string $html, array $api_data): string {
    $meta_tags = array(
        array(
            'key'     => 'title',
            'build'   => static function(string $val): string { return '<title>' . esc_html($val) . '</title>'; },
            'pattern' => '/<title[^>]*>.*?<\/title>/is',
        ),
        array(
            'key'     => 'meta_description',
            'build'   => static function(string $val): string { return '<meta name="description" content="' . esc_attr($val) . '">'; },
            'attr'    => 'name', 'match' => 'description',
        ),
        array(
            'key'     => 'meta_keywords',
            'build'   => static function(string $val): string { return '<meta name="keywords" content="' . esc_attr($val) . '">'; },
            'attr'    => 'name', 'match' => 'keywords',
        ),
        array(
            'key'     => 'og_title',
            'build'   => static function(string $val): string { return '<meta property="og:title" content="' . esc_attr($val) . '">'; },
            'attr'    => 'property', 'match' => 'og:title',
        ),
        array(
            'key'     => 'og_description',
            'build'   => static function(string $val): string { return '<meta property="og:description" content="' . esc_attr($val) . '">'; },
            'attr'    => 'property', 'match' => 'og:description',
        ),
        array(
            'key'     => 'og_url',
            'build'   => static function(string $val): string { return '<meta property="og:url" content="' . esc_url($val) . '">'; },
            'attr'    => 'property', 'match' => 'og:url',
        ),
        array(
            'key'     => 'og_image',
            'build'   => static function(string $val): string { return '<meta property="og:image" content="' . esc_url($val) . '">'; },
            'attr'    => 'property', 'match' => 'og:image',
        ),
    );

    foreach ($meta_tags as $tag) {
        $value = $api_data[$tag['key']] ?? '';
        // A non-string service value must not reach a string-typed builder
        // (TypeError on PHP 8 would break the page render).
        if (is_string($value) && $value !== '' && $value !== 'null') {
            $new_tag = ($tag['build'])($value);
            if (isset($tag['pattern'])) {
                $html = seojuice_replace_or_inject_tag($html, $tag['pattern'], $new_tag);
                continue;
            }
            $html = seojuice_replace_meta_tag($html, $tag['attr'], $tag['match'], $new_tag);
            if ($tag['key'] === 'og_image') {
                $html = seojuice_sync_image_companions($html, $value);
            }
        }
    }

    // Not a payload field: a page that ends up with og:image and no twitter:card gets one.
    // Mirrors the worker: only with the payload flag twitter_card and a field to apply ("null" is empty).
    $meta_ran = false;
    foreach ($meta_tags as $tag) {
        if (is_string($api_data[$tag['key']] ?? null) && $api_data[$tag['key']] !== '' && $api_data[$tag['key']] !== 'null') { $meta_ran = true; break; }
    }
    if ($meta_ran && ($api_data['twitter_card'] ?? false) === true) {
        $head = seojuice_head_meta_spans($html);
        if ($head !== null) {
            $has_og_image = false;
            $has_card = false;
            foreach ($head['tags'] as $span) {
                if (seojuice_meta_span_matches($span, 'property', 'og:image') && ($span[2]['content'] ?? '') !== '') { $has_og_image = true; }
                if (seojuice_meta_span_matches($span, 'name', 'twitter:card') || seojuice_meta_span_matches($span, 'property', 'twitter:card')) { $has_card = true; }
            }
            if ($has_og_image && !$has_card) {
                $html = seojuice_insert_before_end_tag($html, 'head', '<meta name="twitter:card" content="summary_large_image">');
            }
        }
    }

    // Structured data: gap-fill only — inject nodes whose @type the page
    // doesn't already ship (via theme/Yoast/etc), never duplicate one.
    if (isset($api_data['structured_data']) && !empty($api_data['structured_data']) && $api_data['structured_data'] !== 'null') {
        $structured_data = is_string($api_data['structured_data']) ? json_decode($api_data['structured_data'], true) : null;
        if ($structured_data && json_last_error() === JSON_ERROR_NONE) {
            $nodes = seojuice_normalize_schema_nodes($structured_data);
            // Tagged scripts are ours: replace, never append.
            $html = seojuice_strip_own_schema($html);
            $present_types = seojuice_existing_schema_types($html);
            $missing_nodes = seojuice_filter_missing_schema_nodes($nodes, $present_types);

            if (!empty($missing_nodes)) {
                // JSON_HEX_TAG neutralizes a literal </script> inside any
                // string value (e.g. a UGC-derived breadcrumb label), which
                // would otherwise break out of this <script> block — stored
                // XSS on every SSR render. JSON_UNESCAPED_SLASHES alone does
                // NOT protect against that.
                $new_schema = '<script type="application/ld+json" data-seojuice="schema">' .
                             wp_json_encode($missing_nodes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) .
                             '</script>';
                $html = seojuice_insert_before_end_tag($html, 'head', $new_schema);
            }
        }
    }

    return $html;
}

function seojuice_img_read_attr(string $attributes, string $name): ?string {
    if (!preg_match('/(?:^|\s)' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $attributes, $m)) {
        return null;
    }
    return (isset($m[1]) && $m[1] !== '') ? $m[1] : (isset($m[2]) ? $m[2] : '');
}

function seojuice_img_candidates(string $attributes): array {
    $out = array();
    foreach (array('src', 'data-src', 'data-lazy-src', 'data-lazy', 'data-original') as $name) {
        $v = seojuice_img_read_attr($attributes, $name);
        if ($v !== null && $v !== '') {
            $out[] = $v;
        }
    }
    foreach (array('srcset', 'data-srcset') as $name) {
        $v = seojuice_img_read_attr($attributes, $name);
        if ($v !== null && $v !== '') {
            foreach (explode(',', $v) as $part) {
                $pieces = preg_split('/\s+/', trim($part));
                if (!empty($pieces[0])) {
                    $out[] = $pieces[0];
                }
            }
        }
    }
    return $out;
}

// Lowercase host plus non-default port; userinfo dropped (matches URL.host).
function seojuice_img_host_port(array $u, string $scheme): string {
    $host = strtolower((string) $u['host']);
    $port = isset($u['port']) ? $u['port'] : null;
    if ($port === null || ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
        return $host;
    }
    return $host . ':' . $port;
}

function seojuice_img_remove_dot_segments(string $path): string {
    $out = array();
    $segments = explode('/', $path);
    $last = count($segments) - 1;
    foreach ($segments as $i => $seg) {
        if ($seg === '.') {
            if ($i === $last) { $out[] = ''; }
            continue;
        }
        if ($seg === '..') {
            if (count($out) > 1) { array_pop($out); }
            if ($i === $last) { $out[] = ''; }
            continue;
        }
        $out[] = $seg;
    }
    return implode('/', $out);
}

// Absolute scheme/host/path for $ref resolved against $base, or null when unresolvable.
function seojuice_img_resolve(string $ref, ?string $base): ?array {
    $r = wp_parse_url($ref);
    if ($r === false) { return null; }
    if (isset($r['scheme'])) {
        if (!isset($r['host'])) { return null; }
        $path = seojuice_img_remove_dot_segments(isset($r['path']) ? $r['path'] : '/');
        return array(strtolower($r['scheme']), seojuice_img_host_port($r, strtolower($r['scheme'])), $path === '' ? '/' : $path);
    }
    if ($base === null || $base === '') { return null; }
    $b = wp_parse_url($base);
    if ($b === false || !isset($b['scheme'], $b['host'])) { return null; }
    $scheme = strtolower($b['scheme']);
    $host = seojuice_img_host_port($b, $scheme);
    if (strpos($ref, '//') === 0) {
        $r2 = wp_parse_url($scheme . ':' . $ref);
        if ($r2 === false || !isset($r2['host'])) { return null; }
        $host = seojuice_img_host_port($r2, $scheme);
        $path = isset($r2['path']) ? $r2['path'] : '/';
    } elseif (isset($r['path']) && strpos($r['path'], '/') === 0) {
        $path = $r['path'];
    } elseif (isset($r['path']) && $r['path'] !== '') {
        $base_path = isset($b['path']) ? $b['path'] : '/';
        $dir = substr($base_path, 0, (int) strrpos($base_path, '/') + 1);
        $path = ($dir === '' ? '/' : $dir) . $r['path'];
    } else {
        $path = isset($b['path']) ? $b['path'] : '/';
    }
    $path = seojuice_img_remove_dot_segments($path);
    return array($scheme, $host, $path === '' ? '/' : $path);
}

// Mirrors JS decodeURI: reserved escapes stay encoded, invalid UTF-8 keeps the input.
function seojuice_img_decode_uri(string $path): string {
    $parts = preg_split('/(%(?:3B|2F|3F|3A|40|26|3D|2B|24|2C|23))/i', $path, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) { return $path; }
    foreach ($parts as $i => $part) {
        if ($i % 2 === 0) {
            $decoded = rawurldecode($part);
            if (preg_match('//u', $decoded) !== 1) { return $path; }
            $parts[$i] = $decoded;
        }
    }
    return implode('', $parts);
}

// Match key shared with the worker: resolve against payload base, then the request URL,
// then fall back to the raw string. data:/blob: candidates never match.
function seojuice_img_match_key(string $candidate, ?string $base, ?string $request_url = null, bool $unwrapped = false): ?string {
    if ($candidate === '' || preg_match('/^(data|blob):/i', $candidate)) {
        return null;
    }
    $parts = seojuice_img_resolve($candidate, $base);
    if ($parts === null && $request_url !== null) {
        $parts = seojuice_img_resolve($candidate, $request_url);
    }
    if ($parts === null) {
        return seojuice_normalize_image_url($candidate);
    }
    // Next.js optimizer: the image is the `url` param, not the endpoint. Unwrap once.
    if (!$unwrapped && in_array($parts[2], ['/_next/image', '/_next/image/'], true)) {
        parse_str((string) wp_parse_url($candidate, PHP_URL_QUERY), $query);
        if (isset($query['url']) && is_string($query['url']) && $query['url'] !== '') {
            return seojuice_img_match_key($query['url'], $parts[0] . '://' . $parts[1] . $parts[2], null, true);
        }
    }
    return seojuice_normalize_image_url($parts[0] . '://' . $parts[1] . seojuice_img_decode_uri($parts[2]));
}

function seojuice_transform_images(string $html, array $api_data): string {
    if (!isset($api_data['images']) || !is_array($api_data['images']) || empty($api_data['images'])) {
        return $html;
    }
    
    $base = (isset($api_data['base']) && is_string($api_data['base']) && $api_data['base'] !== '') ? $api_data['base'] : null;
    $request_url = null;
    if (isset($_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'])) {
        $request_host = sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST']));
        $request_uri = esc_url_raw(wp_unslash($_SERVER['REQUEST_URI']));
        $request_url = ((function_exists('is_ssl') && is_ssl()) ? 'https://' : 'http://') . $request_host . $request_uri;
    }

    $image_map = array();
    $override_keys = array();
    foreach ($api_data['images'] as $img) {
        if (!is_array($img)) {
            continue;
        }
        $is_override = !empty($img['customer_override']);

        if (!empty($img['url']) && (!empty($img['alt_text']) || $is_override)) {
            $key = seojuice_img_match_key((string) $img['url'], $base, $request_url);
            if ($key !== null) {
                $image_map[$key] = isset($img['alt_text']) ? (string) $img['alt_text'] : '';
                if ($is_override) { $override_keys[$key] = true; }
            }
        }
    }
    
    if (empty($image_map)) {
        return $html;
    }
    
    $overwrite = isset($api_data['overwrite_existing_alt_text']) && $api_data['overwrite_existing_alt_text'] === true;

    $rewrite_tag = function($img_tag, $attributes) use ($image_map, $override_keys, $base, $request_url, $overwrite) {
            
            $src = null;
            foreach (seojuice_img_candidates($attributes) as $candidate) {
                $key = seojuice_img_match_key($candidate, $base, $request_url);
                if ($key !== null && isset($image_map[$key])) {
                    $src = $key;
                    break;
                }
            }

            if ($src !== null) {
                $normalized_src = $src;
                if (isset($image_map[$normalized_src])) {
                    $alt_pattern = '/(^|\s)alt\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i';
                    $has_alt = preg_match($alt_pattern, $attributes, $alt_match) === 1;
                    // An alt this pattern cannot read (no quotes): leave the image alone.
                    if (!$has_alt && preg_match('/(?:^|\s)alt\s*=/i', $attributes)) {
                        return $img_tag;
                    }
                    $existing_alt = $has_alt ? (isset($alt_match[3]) ? $alt_match[3] : $alt_match[2]) : '';
                    $trimmed_alt = preg_replace('/^\s+|\s+$/u', '', $existing_alt);
                    if (!is_string($trimmed_alt)) {
                        $trimmed_alt = trim($existing_alt);
                    }

                    if ($overwrite || isset($override_keys[$normalized_src]) || mb_strlen($trimmed_alt, 'UTF-8') < 5) {
                        $alt_text = esc_attr($image_map[$normalized_src]);

                        if ($has_alt) {
                            $new_attributes = preg_replace_callback($alt_pattern, static function ($m) use ($alt_text) { return $m[1] . 'alt="' . $alt_text . '"'; }, $attributes, 1);
                            if (is_string($new_attributes)) {
                                $img_tag = substr($img_tag, 0, 4) . $new_attributes . '>';
                            }
                        } else {
                            $img_tag = substr($img_tag, 0, 4) . ' alt="' . $alt_text . '"' . substr($img_tag, 4);
                        }
                    }
                }
            }
            
            return $img_tag;
    };

    // The end of a tag is found with the quote-aware helper: a ">" inside an
    // attribute value (class="[&>img]:w-full") does not end the tag.
    if (preg_match_all('/<img(?=[\s\/])/i', $html, $starts, PREG_OFFSET_CAPTURE) < 1) {
        return $html;
    }
    $out = '';
    $last = 0;
    foreach ($starts[0] as $start) {
        $pos = $start[1];
        if ($pos < $last) {
            continue;
        }
        $gt = seojuice_link_tag_end($html, $pos + 4);
        if ($gt === -1) {
            continue;
        }
        $img_tag = substr($html, $pos, $gt - $pos + 1);
        $out .= substr($html, $last, $pos - $last) . $rewrite_tag($img_tag, substr($img_tag, 4, -1));
        $last = $gt + 1;
    }

    return $out . substr($html, $last);
}

// Absolute href of $candidate against $base (scheme://host/path?query), for the LCP prefix test.
function seojuice_img_abs_href(string $candidate, ?string $base): ?string {
    if ($candidate === '' || preg_match('/^(data|blob):/i', $candidate)) {
        return null;
    }
    $parts = seojuice_img_resolve($candidate, $base);
    if ($parts === null) {
        return null;
    }
    $query = wp_parse_url($candidate, PHP_URL_QUERY);
    return $parts[0] . '://' . $parts[1] . $parts[2] . (is_string($query) && $query !== '' ? '?' . $query : '');
}

function seojuice_img_has_attr(string $attributes, string $name): bool {
    return preg_match('/(?:^|\s)' . preg_quote($name, '/') . '(?=[\s=\/>]|$)/i', $attributes) === 1;
}

function seojuice_image_header_value(array $changed): string {
    return implode(',', array_values(array_intersect(array('lcp', 'dims'), $changed)));
}

// F6/F7, same rules as the worker's applyImageAttrs: the LCP <img> loses loading="lazy" and
// gets fetchpriority="high"; an <img> with no size gets the known width/height.
// Returns [html, changed] with changed a subset of ['lcp', 'dims'].
function seojuice_apply_image_attrs(string $html, array $api_data, string $request_url = ''): array {
    $none = array($html, array());
    $lcp = (isset($api_data['lcp_image']) && is_array($api_data['lcp_image'])
        && isset($api_data['lcp_image']['url']) && is_string($api_data['lcp_image']['url']) && $api_data['lcp_image']['url'] !== '')
        ? $api_data['lcp_image'] : null;
    $base = (isset($api_data['base']) && is_string($api_data['base']) && $api_data['base'] !== '') ? $api_data['base'] : ($request_url !== '' ? $request_url : null);
    $dims = array();
    if (isset($api_data['image_dims']) && is_array($api_data['image_dims'])) {
        foreach ($api_data['image_dims'] as $d) {
            if (!is_array($d) || !isset($d['url']) || !is_string($d['url']) || !isset($d['width'], $d['height'])
                || !is_int($d['width']) || !is_int($d['height']) || $d['width'] <= 0 || $d['height'] <= 0) {
                continue;
            }
            $key = seojuice_img_match_key($d['url'], $base, null);
            if ($key !== null && !isset($dims[$key])) {
                $dims[$key] = $d;
            }
        }
    }
    if ($lcp === null && !$dims) {
        return $none;
    }
    $prefix = $lcp !== null && !empty($lcp['prefix']);
    $lcp_key = ($lcp !== null && !$prefix) ? seojuice_img_match_key($lcp['url'], $base, null) : null;

    // <img> spans in document order; comments and raw-text elements are skipped, <picture> depth tracked.
    $imgs = array();
    $depth = 0;
    $n = strlen($html);
    $offset = 0;
    $scan = '/<!--.*?(?:-->|$)|<(script|style|textarea|title)(?=[\s\/>]).*?(?:<\/\1(?=[\s\/>])[^>]*(?:>|$)|$)|<(\/?)(img|picture)(?=[\s\/>])/is';
    while ($offset < $n && preg_match($scan, $html, $hit, PREG_OFFSET_CAPTURE, $offset)) {
        $start = $hit[0][1];
        $offset = $start + max(strlen($hit[0][0]), 1);
        if (!isset($hit[3])) {
            continue;
        }
        $tag = strtolower($hit[3][0]);
        if ($tag === 'picture') {
            $depth = $hit[2][0] === '/' ? max(0, $depth - 1) : $depth + 1;
            continue;
        }
        if ($hit[2][0] === '/') {
            continue;
        }
        $gt = seojuice_link_tag_end($html, $start + 4);
        if ($gt === -1) {
            continue;
        }
        $imgs[] = array('start' => $start, 'end' => $gt, 'attrs' => substr($html, $start + 4, $gt - $start - 4), 'picture' => $depth > 0);
        $offset = $gt + 1;
    }

    $lcp_idx = -1;
    if ($lcp !== null) {
        $hits = array();
        foreach ($imgs as $i => $img) {
            foreach (seojuice_img_candidates($img['attrs']) as $c) {
                if ($prefix) {
                    $href = seojuice_img_abs_href($c, $base);
                    $ok = $href !== null && strpos($href, $lcp['url']) === 0;
                } else {
                    $ok = $lcp_key !== null && seojuice_img_match_key($c, $base, null) === $lcp_key;
                }
                if ($ok) { $hits[] = $i; break; }
            }
        }
        if ($hits && (!$prefix || count($hits) === 1)) {
            $lcp_idx = $hits[0];
        }
    }

    $changed = array();
    $out = '';
    $last = 0;
    foreach ($imgs as $i => $img) {
        $attrs = $img['attrs'];
        $lcp_done = false;
        $dims_done = false;
        if ($i === $lcp_idx) {
            $next = (string) preg_replace('/\sloading\s*=\s*(?:"lazy"|\'lazy\')/i', '', $attrs);
            if (!seojuice_img_has_attr($next, 'fetchpriority')) {
                $next = ' fetchpriority="high"' . $next;
            }
            if ($next !== $attrs) { $attrs = $next; $lcp_done = true; }
        }
        if ($dims && !$img['picture']
            && !seojuice_img_has_attr($attrs, 'width') && !seojuice_img_has_attr($attrs, 'height')
            && !seojuice_img_has_attr($attrs, 'srcset') && !seojuice_img_has_attr($attrs, 'data-srcset')) {
            $style = seojuice_img_read_attr($attrs, 'style');
            if ($style === null || $style === '' || preg_match('/(?:^|[^-\w])(?:width|height)\s*:/i', $style) !== 1) {
                foreach (seojuice_img_candidates($attrs) as $c) {
                    $key = seojuice_img_match_key($c, $base, null);
                    if ($key !== null && isset($dims[$key])) {
                        $attrs = ' width="' . $dims[$key]['width'] . '" height="' . $dims[$key]['height'] . '"' . $attrs;
                        $dims_done = true;
                        break;
                    }
                }
            }
        }
        if ($lcp_done || $dims_done) {
            if ($lcp_done) { $changed['lcp'] = true; }
            if ($dims_done) { $changed['dims'] = true; }
            $out .= substr($html, $last, $img['start'] - $last) . '<img' . $attrs . '>';
            $last = $img['end'] + 1;
        }
    }
    if (!$changed) {
        return $none;
    }
    return array($out . substr($html, $last), array_values(array_intersect(array('lcp', 'dims'), array_keys($changed))));
}

function seojuice_normalize_image_url(string $url): string {
    $url = strtok($url, '?');
    $url = preg_replace('#^https?:#', '', $url);
    return $url;
}

// Rulebook RB3/RB4 (docs/delivery-rulebook.md), the same design as the worker's
// injectInternalLinks: one tokenizer pass with the stack of open elements, then
// each keyword in payload order. Only the linked text is rewritten; every other
// byte of the page stays as it was.
function seojuice_inject_internal_links(string $html, array $api_data): string {
    if (!isset($api_data['suggestions']) || !is_array($api_data['suggestions']) || empty($api_data['suggestions'])) {
        return $html;
    }

    try {
        return seojuice_link_keywords($html, $api_data);
    } catch (\Throwable $e) {
        return $html;
    }
}

function seojuice_link_keywords(string $html, array $api_data): string {
    $is_asian = isset($api_data['isAsian']) && $api_data['isAsian'];
    $custom_class = isset($api_data['custom_link_class']) && is_string($api_data['custom_link_class']) ? $api_data['custom_link_class'] : '';
    $content_only = !empty($api_data['insert_into_content_only']);

    // CJK text has no spaces and short runs: the 20-character floor is not applied to it.
    $floor = $is_asian ? 1 : 20;
    $placed = array();
    $runs = seojuice_link_text_runs($html, $content_only, $floor, $placed);
    if (empty($runs)) {
        return $html;
    }

    $replaced_keywords = array();
    $edits = array();

    foreach ($api_data['suggestions'] as $link) {
        if (!is_array($link) || empty($link['keyword']) || empty($link['url']) || !is_string($link['keyword']) || !is_string($link['url'])) {
            continue;
        }

        $keyword = $link['keyword'];
        $rt_id = (isset($link['id']) && is_scalar($link['id']) && preg_match('/^\d+\z/', (string) $link['id'])) ? (string) $link['id'] : '';
        $keyword_lower = mb_strtolower($keyword, 'UTF-8');
        if (isset($replaced_keywords[$keyword_lower])) {
            continue;
        }

        $href = esc_url($link['url']);
        if ($href === '' || isset($placed[$href])) {
            continue;
        }

        $min_length = $is_asian ? 1 : max(20, 3 * mb_strlen($keyword, 'UTF-8'));
        $escaped_keyword = preg_quote($keyword, '/');
        if ($is_asian) {
            $pattern = '/(?<=[\p{Han}\p{Hiragana}\p{Katakana}]|^)' . $escaped_keyword . '(?=[\p{Han}\p{Hiragana}\p{Katakana}\.\!\?\)\]\/]|$)/u';
        } else {
            $pattern = '/(?<=^|\s|[(\[{<"\'«‹„|\/\-:])' . $escaped_keyword . '(?=$|\s|[)\]}>"\'»›|\/\-.,:;!?])/iu';
        }
        $context_words = (isset($link['context']) && is_string($link['context'])) ? array_flip(seojuice_link_fit_words($link['context'])) : array();

        // The first eligible run with a match, and the run that best fits the
        // context: most context-word occurrences, the first run on a tie.
        $first = null;
        $best = null;
        $best_score = 0;
        for ($r = 0, $run_count = count($runs); $r < $run_count; $r++) {
            if ($runs[$r]['e'] - $runs[$r]['s'] < $min_length) {
                continue;
            }
            if ($runs[$r]['text'] === null) {
                seojuice_link_decode_run($html, $runs[$r]);
            }
            if ($runs[$r]['trimmed'] < $min_length || strpos($runs[$r]['lower'], $keyword_lower) === false) {
                continue;
            }
            if (preg_match($pattern, $runs[$r]['text'], $m, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $candidate = array($r, $m[0][1], strlen($m[0][0]));
            if ($first === null) {
                $first = $candidate;
            }
            if (empty($context_words)) {
                break;
            }
            if ($runs[$r]['words'] === null) {
                $runs[$r]['words'] = seojuice_link_fit_words($runs[$r]['text']);
            }
            $score = 0;
            foreach ($runs[$r]['words'] as $word) {
                if (isset($context_words[$word])) {
                    $score++;
                }
            }
            if ($score > $best_score) {
                $best_score = $score;
                $best = $candidate;
            }
        }
        $chosen = $best_score >= 2 ? $best : $first;
        if ($chosen === null) {
            continue;
        }

        $run = $runs[$chosen[0]];
        $start = seojuice_link_raw_offset($run, $chosen[1]);
        $end = seojuice_link_raw_offset($run, $chosen[1] + $chosen[2]);
        if ($start < $run['s'] || $end <= $start || $end > $run['e']) {
            continue;
        }

        $classes = 'seojuice-link';
        if ($custom_class !== '') {
            $classes .= ' ' . esc_attr($custom_class);
        }
        $rt_attr = $rt_id !== '' ? ' data-seojuice-rt="' . esc_attr($rt_id) . '"' : '';
        // The anchor text is the page's own text as written: its casing and its entities.
        $edits[] = array($start, $end, '<a href="' . $href . '" class="' . $classes . '"' . $rt_attr . '>' . substr($html, $start, $end - $start) . '</a>');
        $replaced_keywords[$keyword_lower] = true;

        $pieces = array();
        if ($start - $run['s'] >= $floor) {
            $pieces[] = array('s' => $run['s'], 'e' => $start, 'text' => null, 'map' => null, 'trimmed' => 0, 'lower' => null, 'words' => null);
        }
        if ($run['e'] - $end >= $floor) {
            $pieces[] = array('s' => $end, 'e' => $run['e'], 'text' => null, 'map' => null, 'trimmed' => 0, 'lower' => null, 'words' => null);
        }
        array_splice($runs, $chosen[0], 1, $pieces);
    }

    if (empty($edits)) {
        return $html;
    }

    usort($edits, static function ($a, $b) {
        return $a[0] - $b[0];
    });
    $out = '';
    $last = 0;
    foreach ($edits as $edit) {
        $out .= substr($html, $last, $edit[0] - $last) . $edit[2];
        $last = $edit[1];
    }
    return $out . substr($html, $last);
}

// Offset of the ">" that ends a tag, searched from $from; -1 when the tag never
// ends. A ">" inside a quoted attribute value does not end the tag.
function seojuice_link_tag_end(string $html, int $from): int {
    $n = strlen($html);
    $i = $from;
    while ($i < $n) {
        $i += strcspn($html, '>=', $i);
        if ($i >= $n) {
            return -1;
        }
        if ($html[$i] === '>') {
            return $i;
        }
        $i++;
        while ($i < $n && ord($html[$i]) <= 32) {
            $i++;
        }
        if ($i < $n && ($html[$i] === '"' || $html[$i] === "'")) {
            $close = strpos($html, $html[$i], $i + 1);
            if ($close === false) {
                $gt = strpos($html, '>', $i);
                return $gt === false ? -1 : $gt;
            }
            $i = $close + 1;
        }
    }
    return -1;
}

function seojuice_link_attr(string $tag_text, string $name): ?string {
    if (preg_match('/(?:^|\s)' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag_text, $m) !== 1) {
        return null;
    }
    return isset($m[2]) ? $m[2] : $m[1];
}

// Eligible text runs in document order, as byte offsets into $html. Void tags
// and self-closing tags open nothing; an end tag closes its nearest open
// element; the content of script, style, title and textarea is never text.
// $placed collects the href of each a.seojuice-link already on the page.
function seojuice_link_text_runs(string $html, bool $content_only, int $floor, array &$placed): array {
    static $void_tags = array('area' => 1, 'base' => 1, 'br' => 1, 'col' => 1, 'embed' => 1, 'hr' => 1, 'img' => 1, 'input' => 1, 'link' => 1, 'meta' => 1, 'param' => 1, 'source' => 1, 'track' => 1, 'wbr' => 1);
    static $raw_text_tags = array('script' => 1, 'style' => 1, 'title' => 1, 'textarea' => 1);
    // Inert or not visible: no link at any depth inside these (the worker's LINK_INERT_TAGS).
    static $inert_tags = array('template' => 1, 'noscript' => 1, 'iframe' => 1, 'option' => 1, 'select' => 1, 'button' => 1);
    // A text run is not eligible when its parent or grandparent is one of these.
    static $unwanted_tags = array('h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'a' => 1, 'canvas' => 1, 'table' => 1, 'img' => 1, 'figcaption' => 1, 'script' => 1, 'style' => 1, 'title' => 1);
    // The snippet's content-area class list (loader.js, contentOnlyTags).
    static $content_classes = array(
        'content' => 1, 'article' => 1, 'prose' => 1, 'article-section' => 1, 'content-area' => 1, 'post-body' => 1, 'post-content' => 1,
        'elementor-element' => 1, 'elementor-widget-container' => 1, 'elementor-widget-theme-post-content' => 1, 'blog-post' => 1,
        'article-body' => 1, 'spnc-post-content' => 1, 'articlebody' => 1, 'wysiwyg-text' => 1, 'entry-content' => 1, 'detail-description' => 1,
        'product-description' => 1,
    );

    $name_stop = '/>';
    for ($c = 0; $c <= 32; $c++) {
        $name_stop .= chr($c);
    }

    $runs = array();
    // Frame: tag, unwanted, inside a link, inside the content area, inside inert content.
    $stack = array();
    $open = array();
    $n = strlen($html);
    $i = 0;
    $text_start = 0;
    $stray = false;
    while ($i < $n) {
        $lt = strpos($html, '<', $i);
        if ($lt === false) {
            break;
        }
        $c = $lt + 1 < $n ? $html[$lt + 1] : '';
        // "</" plus a non-letter is a bogus comment: it ends at the next ">".
        $bogus_end = $c === '/' && !($lt + 2 < $n && ctype_alpha($html[$lt + 2]));
        if ($c === '!' || $c === '?' || $bogus_end) {
            if (substr($html, $lt, 4) === '<!--') {
                $end = strpos($html, '-->', $lt + 4);
                $end = $end === false ? $n : $end + 3;
            } else {
                $end = $lt + 2 <= $n ? strpos($html, '>', $lt + 2) : false;
                $end = $end === false ? $n : $end + 1;
            }
            if (!$stray && $lt - $text_start >= $floor && seojuice_link_run_allowed($stack, $content_only)) {
                $runs[] = array('s' => $text_start, 'e' => $lt, 'text' => null, 'map' => null, 'trimmed' => 0, 'lower' => null, 'words' => null);
            }
            $i = $text_start = $end;
            $stray = false;
            continue;
        }
        $closing = $c === '/';
        $name_start = $lt + ($closing ? 2 : 1);
        $first = $name_start < $n ? (ord($html[$name_start]) | 32) : 0;
        // A "<" that starts no tag is text.
        if ($first < 97 || $first > 122) {
            $stray = true;
            $i = $lt + 1;
            continue;
        }
        if (!$stray && $lt - $text_start >= $floor && seojuice_link_run_allowed($stack, $content_only)) {
            $runs[] = array('s' => $text_start, 'e' => $lt, 'text' => null, 'map' => null, 'trimmed' => 0, 'lower' => null, 'words' => null);
        }
        $j = $name_start + 1;
        $j += strcspn($html, $name_stop, $j);
        $tag = strtolower(substr($html, $name_start, $j - $name_start));
        $gt = seojuice_link_tag_end($html, $j);
        $end = $gt === -1 ? $n : $gt + 1;
        if ($closing) {
            if (!empty($open[$tag])) {
                do {
                    $frame = array_pop($stack);
                    $open[$frame[0]]--;
                } while ($frame[0] !== $tag);
            }
        } elseif (isset($raw_text_tags[$tag])) {
            $content_end = $n;
            if ($end < $n && preg_match('/<\/' . $tag . '[\s>\/]/i', $html, $m, PREG_OFFSET_CAPTURE, $end) === 1) {
                $content_end = $m[0][1];
            }
            $close_gt = $content_end < $n ? strpos($html, '>', $content_end) : false;
            $end = $close_gt === false ? $n : $close_gt + 1;
        } else {
            // A browser ends an open link at the next link start tag, so an unclosed
            // <a> does not make the rest of the page count as link text.
            if ($tag === 'a' && !empty($open['a'])) {
                do {
                    $frame = array_pop($stack);
                    $open[$frame[0]]--;
                } while ($frame[0] !== 'a');
            }
            $depth = count($stack);
            $in_link = $tag === 'a' || ($depth > 0 && $stack[$depth - 1][2]);
            $in_content = $depth > 0 && $stack[$depth - 1][3];
            if ($tag === 'a' || ($content_only && !$in_content)) {
                $tag_text = substr($html, $lt, $end - $lt);
                $classes = array();
                if (stripos($tag_text, 'class') !== false) {
                    $classes = preg_split('/\s+/', (string) seojuice_link_attr($tag_text, 'class'), -1, PREG_SPLIT_NO_EMPTY);
                    if (!is_array($classes)) {
                        $classes = array();
                    }
                }
                if ($tag === 'a' && in_array('seojuice-link', $classes, true)) {
                    $placed_href = seojuice_link_attr($tag_text, 'href');
                    if ($placed_href !== null) {
                        $placed[$placed_href] = true;
                    }
                }
                if ($content_only) {
                    foreach ($classes as $class) {
                        if (isset($content_classes[$class])) {
                            $in_content = true;
                            break;
                        }
                    }
                }
            }
            // Browsers ignore the slash of <a ... />: the text after it is link text.
            if (!isset($void_tags[$tag]) && ($tag === 'a' || $html[$end - 2] !== '/')) {
                $in_inert = isset($inert_tags[$tag]) || ($depth > 0 && $stack[$depth - 1][4]);
                $stack[] = array($tag, isset($unwanted_tags[$tag]), $in_link, $in_content, $in_inert);
                $open[$tag] = (isset($open[$tag]) ? $open[$tag] : 0) + 1;
            }
        }
        $i = $text_start = $end;
        $stray = false;
    }
    if (!$stray && $n - $text_start >= $floor && seojuice_link_run_allowed($stack, $content_only)) {
        $runs[] = array('s' => $text_start, 'e' => $n, 'text' => null, 'map' => null, 'trimmed' => 0, 'lower' => null, 'words' => null);
    }
    return $runs;
}

function seojuice_link_run_allowed(array $stack, bool $content_only): bool {
    $depth = count($stack);
    if ($depth > 0 && ($stack[$depth - 1][1] || $stack[$depth - 1][2] || $stack[$depth - 1][4])) {
        return false;
    }
    if ($depth > 1 && $stack[$depth - 2][1]) {
        return false;
    }
    if ($content_only && !($depth > 0 && $stack[$depth - 1][3])) {
        return false;
    }
    return true;
}

/**
 * UTF-8 bytes of one Unicode scalar value (callers pass 1..0x10FFFF, no surrogates).
 * Same result as mb_chr($code, 'UTF-8'), without needing WordPress 7.1's polyfill.
 */
function seojuice_utf8_chr($code) {
    if ($code < 0x80) {
        return chr($code);
    }
    if ($code < 0x800) {
        return chr(0xC0 | ($code >> 6)) . chr(0x80 | ($code & 0x3F));
    }
    if ($code < 0x10000) {
        return chr(0xE0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
    }
    return chr(0xF0 | ($code >> 18)) . chr(0x80 | (($code >> 12) & 0x3F)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
}

// Fills the run's text, entities decoded. Each 'map' entry is one decoded
// entity (decoded offset, raw offset, decoded length, raw length), so a match
// maps back to the HTML as written. An entity outside the table stays as
// written, so a keyword next to it finds no match.
function seojuice_link_decode_run(string $html, array &$run): void {
    static $entities = array(
        'amp' => '&', 'lt' => '<', 'gt' => '>', 'quot' => '"', 'apos' => "'", 'nbsp' => "\u{00A0}",
        'ndash' => "\u{2013}", 'mdash' => "\u{2014}", 'hellip' => "\u{2026}", 'lsquo' => "\u{2018}", 'rsquo' => "\u{2019}",
        'ldquo' => "\u{201C}", 'rdquo' => "\u{201D}", 'laquo' => "\u{00AB}", 'raquo' => "\u{00BB}",
        'copy' => "\u{00A9}", 'reg' => "\u{00AE}", 'trade' => "\u{2122}",
    );

    $raw = substr($html, $run['s'], $run['e'] - $run['s']);
    $text = $raw;
    if (strpos($raw, '&') !== false && preg_match_all('/&(?:#(\d{1,7})|#[xX]([0-9a-fA-F]{1,6})|([a-zA-Z][a-zA-Z0-9]{1,31}));/', $raw, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        $map = array();
        $decoded = '';
        $last = 0;
        foreach ($matches as $m) {
            $ch = null;
            if (isset($m[3]) && $m[3][1] >= 0) {
                $ch = isset($entities[$m[3][0]]) ? $entities[$m[3][0]] : null;
            } else {
                $code = (isset($m[2]) && $m[2][1] >= 0) ? hexdec($m[2][0]) : (int) $m[1][0];
                if ($code > 0 && $code <= 0x10FFFF && ($code < 0xD800 || $code > 0xDFFF)) {
                    $ch = seojuice_utf8_chr($code);
                    if (!is_string($ch) || $ch === '') {
                        $ch = null;
                    }
                }
            }
            if ($ch === null) {
                continue;
            }
            $decoded .= substr($raw, $last, $m[0][1] - $last);
            $map[] = array(strlen($decoded), $m[0][1], strlen($ch), strlen($m[0][0]));
            $decoded .= $ch;
            $last = $m[0][1] + strlen($m[0][0]);
        }
        if ($last > 0) {
            $text = $decoded . substr($raw, $last);
            $run['map'] = $map;
        }
    }
    $run['text'] = $text;
    // Invalid UTF-8 gives null here: the run then stays below every length floor.
    $trimmed = preg_replace('/^\s+|\s+$/u', '', $text);
    $run['trimmed'] = is_string($trimmed) ? mb_strlen($trimmed, 'UTF-8') : 0;
    $run['lower'] = mb_strtolower($text, 'UTF-8');
}

function seojuice_link_raw_offset(array $run, int $decoded_offset): int {
    $shift = 0;
    if ($run['map']) {
        foreach ($run['map'] as $entity) {
            if ($decoded_offset <= $entity[0]) {
                break;
            }
            $shift += $entity[3] - $entity[2];
        }
    }
    return $run['s'] + $decoded_offset + $shift;
}

// Lower-case word tokens of 4+ characters (letters and digits, NFKC).
function seojuice_link_fit_words(string $text): array {
    $text = mb_strtolower($text, 'UTF-8');
    if (class_exists('Normalizer')) {
        $normalized = \Normalizer::normalize($text, \Normalizer::FORM_KC);
        if (is_string($normalized)) {
            $text = $normalized;
        }
    }
    if (!preg_match_all('/[\p{L}\p{N}]+/u', $text, $m)) {
        return array();
    }
    $words = array();
    foreach ($m[0] as $word) {
        if (mb_strlen($word, 'UTF-8') >= 4) {
            $words[] = $word;
        }
    }
    return $words;
}

function seojuice_add_ssr_flag(string $html, array $api_data = array()): string {
    $config = array(
        'ssr' => true,
        'track_page_views' => !empty($api_data['track_page_views']),
        'track_link_clicks' => !empty($api_data['track_link_clicks']),
    );
    $script = '<script>window.seojuiceSSR = true; window.seojuiceConfig = ' . wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
    $script .= "\n<script>" . seojuice_highlight_script() . "</script>";
    return seojuice_insert_before_end_tag($html, 'body', $script);
}

// Static on purpose: same bytes with or without ?sj_highlight=, so cached pages never differ.
function seojuice_highlight_script(): string {
    return <<<'SJHL'
(function () {
  if (window.__sjHighlightInit) return;
  window.__sjHighlightInit = true;
  var id = null;
  try { id = new URLSearchParams(window.location.search).get('sj_highlight'); } catch (e) { return; }
  if (id === null || !/^\d+$/.test(id)) return;
  var selector = '[data-seojuice-cs="' + id + '"],[data-seojuice-rt="' + id + '"],[data-seojuice-diff-id="' + id + '"]';
  var target = null, banner = null, observer = null, timer = null, saved = null;
  function dismiss() {
    if (target && saved) { target.style.outline = saved.outline; target.style.outlineOffset = saved.offset; }
    if (banner && banner.parentNode) banner.parentNode.removeChild(banner);
    target = null; banner = null;
    document.removeEventListener('click', dismiss, true);
    document.removeEventListener('keydown', onKey, true);
  }
  function onKey(e) { if (e.key === 'Escape') dismiss(); }
  function listen() {
    document.addEventListener('click', dismiss, true);
    document.addEventListener('keydown', onKey, true);
  }
  function stop() {
    if (observer) { observer.disconnect(); observer = null; }
    if (timer) { clearTimeout(timer); timer = null; }
  }
  function found(el) {
    stop();
    target = el;
    saved = { outline: el.style.outline, offset: el.style.outlineOffset };
    el.style.outline = '3px solid #0051C3';
    el.style.outlineOffset = '4px';
    el.setAttribute('data-seojuice-highlighted', '');
    var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    el.scrollIntoView({ block: 'center', behavior: calm ? 'auto' : 'smooth' });
    listen();
  }
  function missing() {
    stop();
    banner = document.createElement('div');
    banner.setAttribute('role', 'status');
    banner.setAttribute('data-seojuice-highlight-banner', '');
    banner.style.cssText = 'display:flex;align-items:center;position:fixed;left:50%;bottom:16px;transform:translateX(-50%);z-index:2147483647;max-width:90vw;padding:10px 14px;background:#fff;color:#1c1917;border:1px solid #d6d3d1;border-radius:8px;font:14px/1.4 system-ui,sans-serif;box-shadow:0 1px 2px rgba(0,0,0,.08)';
    var text = document.createElement('span');
    text.textContent = "We couldn't find this change on the page. Your site's cache may still show the old version.";
    var close = document.createElement('button');
    close.type = 'button';
    close.setAttribute('aria-label', 'Dismiss');
    close.setAttribute('data-seojuice-highlight-close', '');
    close.textContent = '\u00d7';
    close.style.cssText = 'margin-left:12px;padding:0 6px;border:0;background:transparent;color:#57534e;font:20px/1 system-ui,sans-serif;cursor:pointer';
    close.addEventListener('click', dismiss);
    banner.appendChild(text);
    banner.appendChild(close);
    document.body.appendChild(banner);
    listen();
  }
  function check() {
    var el = document.querySelector(selector);
    if (el) found(el);
  }
  function start() {
    check();
    if (target) return;
    observer = new MutationObserver(check);
    observer.observe(document.documentElement, { childList: true, subtree: true });
    timer = setTimeout(function () { check(); if (!target) missing(); }, 6000);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
SJHL;
}

function seojuice_add_cache_compatibility(): void {
    $cache_plugins = seojuice_get_active_cache_plugins();
    
    if (empty($cache_plugins)) {
        return;
    }
    
    foreach ($cache_plugins as $plugin) {
        if ($plugin === 'nitropack') {
            add_filter('nitropack_skip_cache_detection', '__return_true');
            add_filter('nitropack_cacheable_page', '__return_true', 999);
        }
    }
}
add_action('init', 'seojuice_add_cache_compatibility', 1);

function seojuice_get_cache_plugin_names(): array {
    return array(
        'nitropack' => 'NitroPack',
        'wp-rocket' => 'WP Rocket',
        'litespeed' => 'LiteSpeed Cache',
        'w3-total-cache' => 'W3 Total Cache',
        'wp-super-cache' => 'WP Super Cache',
        'siteground-optimizer' => 'SiteGround Optimizer',
        'autoptimize' => 'Autoptimize',
        'hummingbird' => 'Hummingbird',
        'wp-fastest-cache' => 'WP Fastest Cache',
        'cache-enabler' => 'Cache Enabler',
    );
}

function seojuice_cache_compatibility_notice(): void {
    if (!current_user_can('manage_options')) {
        return;
    }

    $cache_plugins = seojuice_get_active_cache_plugins();
    if (empty($cache_plugins)) {
        return;
    }

    $mode = get_option('seojuice_mode', SEOJUICE_MODE_SSR);
    if ($mode !== SEOJUICE_MODE_SSR) {
        return;
    }

    $cache_names = seojuice_get_cache_plugin_names();

    $detected_names = array();
    foreach ($cache_plugins as $plugin) {
        if (isset($cache_names[$plugin])) {
            $detected_names[] = $cache_names[$plugin];
        }
    }
    
    if (!empty($detected_names)) {
        $list = implode(', ', $detected_names);
        echo '<div class="notice notice-info is-dismissible">';
        echo '<p><strong>SEOJuice Cache Compatibility:</strong> Detected ' . esc_html($list) . '. ';
        echo 'SEOJuice will run after cache optimization to add SEO enhancements. The changes are optimized for speed.</p>';
        echo '</div>';
    }
}
add_action('admin_notices', 'seojuice_cache_compatibility_notice');

function seojuice_add_admin_menu(): void {
    add_options_page(
        'SEOJuice Settings',
        'SEOJuice',
        'manage_options',
        'seojuice-settings',
        'seojuice_render_settings_page'
    );
}
add_action('admin_menu', 'seojuice_add_admin_menu');

function seojuice_render_settings_page(): void {
    if (!current_user_can('manage_options')) {
        return;
    }
    
    $active_tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : 'general';
    
    if (isset($_POST['seojuice_settings_submit'])) {
        check_admin_referer('seojuice_settings_nonce');
        
        $mode = isset($_POST['seojuice_mode']) ? sanitize_text_field(wp_unslash($_POST['seojuice_mode'])) : '';
        $js_source = isset($_POST['seojuice_js_source']) ? sanitize_text_field(wp_unslash($_POST['seojuice_js_source'])) : '';
        
        $updated = false;
        
        if (in_array($mode, [SEOJUICE_MODE_SSR, SEOJUICE_MODE_SNIPPET])) {
            update_option('seojuice_mode', $mode);
            $updated = true;
        }
        
        if (in_array($js_source, [SEOJUICE_JS_SOURCE_CDN, SEOJUICE_JS_SOURCE_LOCAL])) {
            update_option('seojuice_js_source', $js_source);
            $updated = true;
        }
        
        if ($updated) {
            echo '<div class="notice notice-success"><p>Settings saved successfully!</p></div>';
        } else {
            echo '<div class="notice notice-error"><p>Invalid settings selected.</p></div>';
        }
    }
    
    if (isset($_POST['seojuice_clear_cache'])) {
        check_admin_referer('seojuice_clear_cache_nonce');
        
        $success = seojuice_clear_all_caches();
        if ($success) {
            echo '<div class="notice notice-success"><p>Cache cleared successfully!</p></div>';
        } else {
            echo '<div class="notice notice-error"><p>Failed to clear cache.</p></div>';
        }
    }
    
    if (isset($_POST['seojuice_connect'])) {
        check_admin_referer('seojuice_connect_nonce');
        seojuice_handle_connection();
    }
    
    if (isset($_POST['seojuice_disconnect'])) {
        check_admin_referer('seojuice_disconnect_nonce');
        seojuice_handle_disconnect();
    }
    
    if (isset($_POST['seojuice_save_autopublish_settings'])) {
        check_admin_referer('seojuice_autopublish_settings_nonce');
        $category_id = intval($_POST['seojuice_default_category'] ?? 1);
        update_option('seojuice_default_category', $category_id);
        echo '<div class="notice notice-success"><p>Auto-publish settings saved!</p></div>';
    }
    
    $current_mode = get_option('seojuice_mode', SEOJUICE_MODE_SSR);
    $current_js_source = get_option('seojuice_js_source', SEOJUICE_JS_SOURCE_CDN);
    $cache_count = seojuice_get_cache_count();
    $is_connected = get_option('seojuice_connected', false);
    
    ?>
    <div class="wrap">
        <h1>SEOJuice Settings</h1>
        
        <h2 class="nav-tab-wrapper">
            <a href="?page=seojuice-settings&tab=general" class="nav-tab <?php echo $active_tab === 'general' ? 'nav-tab-active' : ''; ?>">General</a>
            <a href="?page=seojuice-settings&tab=autopublish" class="nav-tab <?php echo $active_tab === 'autopublish' ? 'nav-tab-active' : ''; ?>">Auto-Publish</a>
            <a href="?page=seojuice-settings&tab=articles" class="nav-tab <?php echo $active_tab === 'articles' ? 'nav-tab-active' : ''; ?>">SEOJuice Articles</a>
        </h2>
        
        <?php if ($active_tab === 'general'): ?>
        <form method="post" action="">
            <?php wp_nonce_field('seojuice_settings_nonce'); ?>
            
            <table class="form-table">
                <tr>
                    <th scope="row">Operation Mode</th>
                    <td>
                        <fieldset>
                            <label>
                                <input type="radio" name="seojuice_mode" value="<?php echo esc_attr(SEOJUICE_MODE_SSR); ?>" 
                                       <?php checked($current_mode, SEOJUICE_MODE_SSR); ?>>
                                <strong>SSR Mode (Recommended)</strong>
                                <p class="description">Server-side rendering: Faster, better for SEO, content injected before page loads.</p>
                            </label>
                            <br><br>
                            <label>
                                <input type="radio" name="seojuice_mode" value="<?php echo esc_attr(SEOJUICE_MODE_SNIPPET); ?>" 
                                       <?php checked($current_mode, SEOJUICE_MODE_SNIPPET); ?>>
                                <strong>Snippet Mode</strong>
                                <p class="description">Client-side JavaScript only: For testing or compatibility with specific themes.</p>
                            </label>
                        </fieldset>
                        <p class="description">
                            <em>Note: View tracking is enabled in both modes.</em>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">JavaScript Source</th>
                    <td>
                        <fieldset>
                            <label>
                                <input type="radio" name="seojuice_js_source" value="<?php echo esc_attr(SEOJUICE_JS_SOURCE_CDN); ?>" 
                                       <?php checked($current_js_source, SEOJUICE_JS_SOURCE_CDN); ?>>
                                <strong>CDN (Default)</strong>
                                <p class="description">Load from cdn.seojuice.io - Fast global delivery, automatically updated.</p>
                            </label>
                            <br><br>
                            <label>
                                <input type="radio" name="seojuice_js_source" value="<?php echo esc_attr(SEOJUICE_JS_SOURCE_LOCAL); ?>" 
                                       <?php checked($current_js_source, SEOJUICE_JS_SOURCE_LOCAL); ?>>
                                <strong>Local Hosting</strong>
                                <p class="description">Serve from your WordPress site - Better for privacy, no external dependencies.</p>
                            </label>
                        </fieldset>
                        <p class="description">
                            <em>Note: Local hosting eliminates external requests but requires plugin updates for JS changes.</em>
                        </p>
                    </td>
                </tr>
            </table>
            
            <p class="submit">
                <input type="submit" name="seojuice_settings_submit" class="button button-primary" value="Save Settings">
            </p>
        </form>
        
        <hr>
        
        <h2>Cache Management</h2>
        <table class="form-table">
            <tr>
                <th scope="row">Cache Status</th>
                <td>
                    <p><strong><?php echo number_format($cache_count); ?></strong> pages cached</p>
                    <p class="description">Cache expires after 6 hours. Cached data includes SEO meta tags and link suggestions.</p>
                </td>
            </tr>
            <tr>
                <th scope="row">Clear Cache</th>
                <td>
                    <form method="post" action="" style="display: inline;">
                        <?php wp_nonce_field('seojuice_clear_cache_nonce'); ?>
                        <input type="submit" name="seojuice_clear_cache" class="button button-secondary" 
                               value="Clear All SEOJuice Cache" 
                               onclick="return confirm('Are you sure you want to clear all cached SEO data?');">
                    </form>
                    <p class="description">Use this if you've updated your SEO settings or want to force refresh.</p>
                </td>
            </tr>
        </table>
        
        <?php
        $cache_plugins = seojuice_get_active_cache_plugins();
        if (!empty($cache_plugins)) {
            echo '<hr><h2>Cache Plugin Compatibility</h2>';
            echo '<table class="form-table"><tr><th scope="row">Detected Cache Plugins</th><td>';
            
            $cache_names = seojuice_get_cache_plugin_names();
            
            echo '<ul>';
            foreach ($cache_plugins as $plugin) {
                $name = isset($cache_names[$plugin]) ? $cache_names[$plugin] : $plugin;
                echo '<li><strong>' . esc_html($name) . '</strong> - Compatible ✓</li>';
            }
            echo '</ul>';
            echo '<p class="description">SEOJuice automatically adjusts to work with these plugins.</p>';
            echo '</td></tr></table>';
        }
        ?>
        
        <hr>
        
        <h2>Testing & Debugging</h2>
        <p>Add <code>?seojuice_refresh=1</code> to any URL to bypass cache and fetch fresh SEO data.</p>
        <p>Example: <code><?php echo esc_url(home_url('/?seojuice_refresh=1')); ?></code></p>
    </div>
    <?php endif; ?>
    
    <?php if ($active_tab === 'autopublish'): ?>
    <div style="margin-top: 20px;">
        <h2>Auto-Publish Connection</h2>
        
        <?php if ($is_connected): ?>
            <div class="notice notice-success inline" style="padding: 10px; margin: 10px 0;">
                <p><strong>✓ Connected to SEOJuice</strong></p>
                <p>Connected on: <?php echo esc_html(get_option('seojuice_connected_date', 'Unknown')); ?></p>
                <p>API Key: <?php echo esc_html(substr(get_option('seojuice_api_key', ''), 0, 10) . '...'); ?></p>
            </div>
            
            <hr style="margin: 30px 0;">
            
            <h3>WordPress Settings</h3>
            <form method="post" action="">
                <?php wp_nonce_field('seojuice_autopublish_settings_nonce'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">Default Category</th>
                        <td>
                            <?php
                            $categories = get_categories(array('hide_empty' => false));
                            $selected_category = get_option('seojuice_default_category', 1);
                            ?>
                            <select name="seojuice_default_category">
                                <?php foreach ($categories as $category): ?>
                                    <option value="<?php echo esc_attr($category->term_id); ?>" <?php selected($selected_category, $category->term_id); ?>>
                                        <?php echo esc_html($category->name); ?> (<?php echo esc_html($category->count); ?> posts)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">Auto-published articles will be assigned to this category.</p>
                        </td>
                    </tr>
                </table>
                <p class="submit">
                    <input type="submit" name="seojuice_save_autopublish_settings" class="button button-primary" value="Save Settings">
                </p>
            </form>
            
            <hr style="margin: 30px 0;">
            
            <h3>Configure Auto-Publish Settings</h3>
            <?php
            $site_domain = wp_parse_url(home_url(), PHP_URL_HOST);
            $dashboard_url = 'https://seojuice.io/dashboard/' . urlencode($site_domain) . '/keyword-suggestions';
            ?>
            <p>Visit your <a href="<?php echo esc_url($dashboard_url); ?>" target="_blank">SEOJuice Content Gap page</a> to:</p>
            <ul style="list-style: disc; margin-left: 20px;">
                <li>Select which content gap suggestions to auto-publish</li>
                <li>Configure publishing frequency (every 1-7 days)</li>
                <li>Set number of articles per batch</li>
                <li>Choose default publish status (draft/pending/publish)</li>
            </ul>
            
            <hr style="margin: 30px 0;">
            
            <form method="post" action="">
                <?php wp_nonce_field('seojuice_disconnect_nonce'); ?>
                <input type="submit" name="seojuice_disconnect" class="button button-secondary" value="Disconnect from SEOJuice" onclick="return confirm('Are you sure you want to disconnect? This will disable auto-publishing.');">
            </form>
        <?php else: ?>
            <div class="notice notice-warning inline" style="padding: 10px; margin: 10px 0;">
                <p><strong>Not Connected</strong></p>
                <p>Connect your WordPress site to SEOJuice to enable automatic publishing of content gap articles.</p>
            </div>
            
            <h3>How It Works</h3>
            <ol style="margin-left: 20px;">
                <li>Click the "Connect & Enable Auto-Publish" button below</li>
                <li>WordPress will automatically connect to your SEOJuice account</li>
                <li>Configure your auto-publish settings in the SEOJuice dashboard</li>
                <li>Select content gap suggestions to auto-publish</li>
                <li>Articles will be automatically published to WordPress as drafts</li>
            </ol>
            
            <form method="post" action="" style="margin-top: 20px;">
                <?php wp_nonce_field('seojuice_connect_nonce'); ?>
                <input type="submit" name="seojuice_connect" class="button button-primary button-hero" value="Connect & Enable Auto-Publish">
            </form>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    
    <?php if ($active_tab === 'articles'): ?>
    <div style="margin-top: 20px;">
        <h2>SEOJuice Articles</h2>
        
        <?php
        $articles_per_page = 20;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination parameter
        $articles_paged = max(1, intval($_GET['articles_page'] ?? 1));

        // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Low volume admin-only query
        $query = new WP_Query(array(
            'post_type' => 'post',
            'posts_per_page' => $articles_per_page,
            'paged' => $articles_paged,
            'meta_key' => '_seojuice_published',
            'meta_value' => true,
            'orderby' => 'date',
            'order' => 'DESC',
            'post_status' => array('publish', 'draft', 'pending'),
        ));
        $seojuice_posts = $query->posts;
        $total_count = (int) $query->found_posts;
        $total_pages = (int) $query->max_num_pages;

        $published_count = 0;
        if ($total_count > 0) {
            $pub_query = new WP_Query(array(
                'post_type' => 'post',
                'posts_per_page' => 1,
                'meta_key' => '_seojuice_published',
                'meta_value' => true,
                'post_status' => 'publish',
                'fields' => 'ids',
            ));
            // phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            $published_count = (int) $pub_query->found_posts;
        }
        $draft_count = $total_count - $published_count;
        ?>
        
        <div style="display: flex; gap: 20px; margin: 20px 0;">
            <div style="background: #f0f0f1; padding: 15px; border-radius: 4px; flex: 1;">
                <h3 style="margin: 0 0 5px 0;">Total Articles</h3>
                <p style="font-size: 24px; font-weight: bold; margin: 0;"><?php echo esc_html($total_count); ?></p>
            </div>
            <div style="background: #d4edda; padding: 15px; border-radius: 4px; flex: 1;">
                <h3 style="margin: 0 0 5px 0;">Published</h3>
                <p style="font-size: 24px; font-weight: bold; margin: 0;"><?php echo esc_html($published_count); ?></p>
            </div>
            <div style="background: #fff3cd; padding: 15px; border-radius: 4px; flex: 1;">
                <h3 style="margin: 0 0 5px 0;">Drafts</h3>
                <p style="font-size: 24px; font-weight: bold; margin: 0;"><?php echo esc_html($draft_count); ?></p>
            </div>
        </div>
        
        <?php if (!empty($seojuice_posts)): ?>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th>Title</th>
                    <th>Status</th>
                    <th>Published Date</th>
                    <th>Keywords</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($seojuice_posts as $post): 
                    $keywords = json_decode(get_post_meta($post->ID, '_seojuice_keywords', true) ?? '[]', true);
                    $published_date = get_post_meta($post->ID, '_seojuice_published_date', true);
                ?>
                <tr>
                    <td><strong><?php echo esc_html($post->post_title); ?></strong></td>
                    <td>
                        <?php if ($post->post_status === 'publish'): ?>
                            <span style="color: #46b450;">● Published</span>
                        <?php elseif ($post->post_status === 'draft'): ?>
                            <span style="color: #f0b849;">● Draft</span>
                        <?php else: ?>
                            <span style="color: #999;">● <?php echo esc_html(ucfirst($post->post_status)); ?></span>
                        <?php endif; ?>
                    </td>
                    <td><?php echo esc_html($published_date ? gmdate('M d, Y', strtotime($published_date)) : 'N/A'); ?></td>
                    <td><?php echo esc_html(is_array($keywords) ? implode(', ', array_slice($keywords, 0, 3)) : ''); ?></td>
                    <td>
                        <a href="<?php echo esc_url(get_edit_post_link($post->ID)); ?>">Edit</a> | 
                        <a href="<?php echo esc_url(get_permalink($post->ID)); ?>" target="_blank">View</a>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($total_pages > 1): ?>
        <div class="tablenav bottom">
            <div class="tablenav-pages">
                <span class="displaying-num"><?php echo esc_html($total_count); ?> items</span>
                <?php
                $page_links = paginate_links(array(
                    'base' => add_query_arg('articles_page', '%#%'),
                    'format' => '',
                    'current' => $articles_paged,
                    'total' => $total_pages,
                    'prev_text' => '&laquo;',
                    'next_text' => '&raquo;',
                ));
                if ($page_links) {
                    echo '<span class="pagination-links">' . wp_kses_post($page_links) . '</span>';
                }
                ?>
            </div>
        </div>
        <?php endif; ?>

        <?php else: ?>
        <div class="notice notice-info inline" style="padding: 10px; margin: 20px 0;">
            <p>No SEOJuice articles found. Once you enable auto-publishing, articles will appear here.</p>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    </div>
    <?php
}

function seojuice_get_cache_count(): int {
    $cached_count = get_transient('seojuice_cache_count');
    if ($cached_count !== false) {
        return (int) $cached_count;
    }

    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin display only
    $count = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->options}
             WHERE option_name LIKE %s",
            '_transient_seojuice_api_%'
        )
    );
    $count = (int) $count;
    set_transient('seojuice_cache_count', $count, 300);
    return $count;
}

function seojuice_register_rest_routes(): void {
    register_rest_route('seojuice/v1', '/status', array(
        'methods' => 'GET',
        'callback' => 'seojuice_rest_status',
        'permission_callback' => 'seojuice_rest_permission_check',
    ));

    register_rest_route('seojuice/v1', '/front-page', array(
        'methods' => 'GET',
        'callback' => 'seojuice_rest_get_front_page',
        'permission_callback' => 'seojuice_rest_permission_check',
    ));

    register_rest_route('seojuice/v1', '/lookup', array(
        'methods' => 'GET',
        'callback' => 'seojuice_rest_lookup',
        'permission_callback' => 'seojuice_rest_permission_check',
    ));

    register_rest_route('seojuice/v1', '/cache/clear', array(
        'methods' => 'POST',
        'callback' => 'seojuice_rest_clear_cache',
        'permission_callback' => 'seojuice_rest_permission_check',
    ));

    register_rest_route('seojuice/v1', '/publish', array(
        'methods' => 'POST',
        'callback' => 'seojuice_rest_publish_post',
        'permission_callback' => 'seojuice_rest_permission_check',
    ));
    
    register_rest_route('seojuice/v1', '/posts', array(
        'methods' => 'GET',
        'callback' => 'seojuice_rest_get_posts',
        'permission_callback' => 'seojuice_rest_permission_check',
    ));

    register_rest_route('seojuice/v1', '/posts/(?P<id>\d+)', array(
        'methods' => 'GET',
        'callback' => 'seojuice_rest_get_post',
        'permission_callback' => 'seojuice_rest_permission_check',
        'args' => array(
            'id' => array('validate_callback' => 'seojuice_validate_numeric_id'),
        ),
    ));

    register_rest_route('seojuice/v1', '/posts/(?P<id>\d+)', array(
        'methods' => 'PUT',
        'callback' => 'seojuice_rest_update_post',
        'permission_callback' => 'seojuice_rest_permission_check',
        'args' => array(
            'id' => array('validate_callback' => 'seojuice_validate_numeric_id'),
        ),
    ));

    register_rest_route('seojuice/v1', '/posts/(?P<id>\d+)', array(
        'methods' => 'DELETE',
        'callback' => 'seojuice_rest_delete_post',
        'permission_callback' => 'seojuice_rest_permission_check',
        'args' => array(
            'id' => array('validate_callback' => 'seojuice_validate_numeric_id'),
        ),
    ));

    register_rest_route('seojuice/v1', '/posts/(?P<id>\d+)/apply', array(
        'methods' => 'POST',
        'callback' => 'seojuice_rest_apply_changes',
        'permission_callback' => 'seojuice_rest_permission_check',
        'args' => array(
            'id' => array('validate_callback' => 'seojuice_validate_numeric_id'),
        ),
    ));

    register_rest_route('seojuice/v1', '/posts/(?P<id>\d+)/revert', array(
        'methods' => 'POST',
        'callback' => 'seojuice_rest_revert_changes',
        'permission_callback' => 'seojuice_rest_permission_check',
        'args' => array(
            'id' => array('validate_callback' => 'seojuice_validate_numeric_id'),
        ),
    ));

    // C-2: targeted persisted-id lookup — lets the spine verify "did our write
    // land?" against the plugin's own registry instead of scraping the
    // rendered page (which a page builder / cache can legitimately not show).
    register_rest_route('seojuice/v1', '/posts/(?P<id>\d+)/persisted-ids', array(
        'methods' => 'GET',
        'callback' => 'seojuice_rest_get_persisted_ids',
        'permission_callback' => 'seojuice_rest_permission_check',
        'args' => array(
            'id' => array('validate_callback' => 'seojuice_validate_numeric_id'),
        ),
    ));

    // C-1's compensating action for a `not_rendered` verdict: drop ids from the
    // persisted registry WITHOUT touching post_content, so the runtime
    // `/suggestions` filter (seojuice_filter_persisted_from_api_data) stops
    // excluding them. Deliberately NOT the same as /revert, which restores
    // before_state and strips body markup.
    register_rest_route('seojuice/v1', '/posts/(?P<id>\d+)/drop-persisted', array(
        'methods' => 'POST',
        'callback' => 'seojuice_rest_drop_persisted',
        'permission_callback' => 'seojuice_rest_permission_check',
        'args' => array(
            'id' => array('validate_callback' => 'seojuice_validate_numeric_id'),
        ),
    ));

    register_rest_route('seojuice/v1', '/attachments/(?P<id>\d+)/alt', array(
        'methods' => 'GET',
        'callback' => 'seojuice_rest_get_attachment_alt',
        'permission_callback' => 'seojuice_rest_permission_check',
        'args' => array(
            'id' => array('validate_callback' => 'seojuice_validate_numeric_id'),
        ),
    ));

    register_rest_route('seojuice/v1', '/footprint', array(
        'methods' => 'GET',
        'callback' => 'seojuice_rest_footprint',
        'permission_callback' => 'seojuice_rest_permission_check',
    ));

    register_rest_route('seojuice/v1', '/remove-all', array(
        'methods' => 'POST',
        'callback' => 'seojuice_rest_remove_all',
        'permission_callback' => 'seojuice_rest_permission_check',
    ));

    register_rest_route('seojuice/v1', '/footer-backlink', array(
        'methods' => 'POST',
        'callback' => 'seojuice_rest_footer_backlink',
        'permission_callback' => 'seojuice_rest_permission_check',
    ));

    // Provision: returns this plugin's delivery API key to an authenticated WP
    // administrator (so it works with a WP Application Password over core auth).
    // SEOJuice calls this once, right after auto-installing the plugin via the
    // Authorize-Application password, to learn the key it must use for delivery —
    // the plugin's REST routes authenticate by X-SEOJuice-API-Key, not WP auth.
    register_rest_route('seojuice/v1', '/provision', array(
        'methods' => 'GET',
        'callback' => 'seojuice_rest_provision',
        'permission_callback' => function () { return current_user_can('manage_options'); },
    ));
}
// E2E-only routes do NOT live in this plugin: they live in an mu-plugin that is
// excluded from the release build (see compose/local/wordpress/mu-e2e-*.php).
// Nothing test-only may be reachable on a real site — a route registered here
// ships to every customer, and 2.11.1 and earlier shipped /e2e/restore-api-key
// that way.
add_action('rest_api_init', 'seojuice_register_rest_routes');

// Returns the plugin's delivery API key (generating one on first call), marking the
// site connected. Authenticated as a WP administrator — so an Application Password
// works — this is how the one-click connect flow obtains the delivery credential.
function seojuice_rest_provision($request) {
    $key = get_option('seojuice_api_key');
    if (empty($key)) {
        $key = wp_generate_password(40, false);
        update_option('seojuice_api_key', $key);
    }
    update_option('seojuice_connected', true);
    // Credential in the body — forbid any proxy/CDN/page-cache from storing it.
    $resp = new WP_REST_Response(
        array('api_key' => $key, 'plugin_version' => SEOJUICE_PLUGIN_VERSION),
        200
    );
    $resp->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    return $resp;
}

// Allow data-seojuice-cs and class through wp_kses_post on every tag that url_replace
// can target so the revert marker survives wp_update_post sanitisation.  <a> also keeps
// 'class' for internal-link styling.  data-seojuice-cs (persisted) is distinct from
// data-seojuice-diff-id (render-time buffer).
add_filter('wp_kses_allowed_html', function ($tags, $context) {
    if ($context !== 'post') {
        return $tags;
    }
    if (isset($tags['a'])) {
        $tags['a']['data-seojuice-cs'] = true;
        $tags['a']['class']            = true;
    }
    foreach (array('img', 'source', 'video', 'audio', 'iframe', 'picture', 'link') as $t) {
        if (!isset($tags[$t])) {
            $tags[$t] = array();
        }
        $tags[$t]['data-seojuice-cs'] = true;
    }
    // Responsive-image and loading attributes that core's post allowlist lacks.
    // Imported and classic posts store them; without these the content save guard
    // would block alt fixes on those posts.
    $tags['img']['srcset']        = true;
    $tags['img']['sizes']         = true;
    $tags['img']['decoding']      = true;
    $tags['img']['fetchpriority'] = true;
    return $tags;
}, 10, 2);

// Priority 999: run AFTER WordPress (rest_cookie_check_errors at 100) and after
// third-party security plugins (Disable REST API uses 20), so our own routes
// stay reachable under them. This filter never authenticates anybody: only
// seojuice_rest_permission_check() (X-SEOJuice-API-Key) and WordPress' own
// manage_options check may do that.
add_filter('rest_authentication_errors', 'seojuice_allow_plugin_rest_routes', 999);

function seojuice_rest_permission_check($request) {
    $api_key = $request->get_header('X-SEOJuice-API-Key');
    $stored_key = get_option('seojuice_api_key');

    if (empty($stored_key)) {
        // `rest_not_configured` fires for two very different reasons: an
        // outage destroyed the key (seojuice_connected stays true — this
        // site still considers itself connected) or the admin pressed
        // Disconnect (seojuice_handle_disconnect clears both options, so
        // this is false). Surface that distinction — boolean only, nothing
        // else — so a server-side repair can tell "re-provision" apart from
        // "the customer opted out; leave it alone."
        return new WP_Error(
            'rest_not_configured',
            'SEOJuice API is not configured on this site.',
            array('status' => 403, 'site_connected' => (bool) get_option('seojuice_connected', false))
        );
    }

    if (empty($api_key)) {
        return new WP_Error('rest_missing_api_key', 'X-SEOJuice-API-Key header is required.', array('status' => 401));
    }

    if (hash_equals((string) $stored_key, (string) $api_key)) {
        return true;
    }

    // Failed attempts are counted per client address, not per supplied key:
    // a caller-chosen bucket name would let every request create a new row.
    // The correct key is checked first, so this limit can never lock it out.
    $client_ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    if (!filter_var($client_ip, FILTER_VALIDATE_IP)) {
        $client_ip = 'unknown';
    }
    $rate_limit_key = 'seojuice_rest_rate_limit_' . md5($client_ip);
    $attempts = (int) get_transient($rate_limit_key);

    if ($attempts >= 50) {
        return new WP_Error('rest_rate_limit', 'Rate limit exceeded. Try again later.', array('status' => 429));
    }

    set_transient($rate_limit_key, $attempts + 1, 3600);
    return new WP_Error('rest_invalid_api_key', 'Invalid API key.', array('status' => 401));
}

// Advertised because the inline alt op (seojuice_apply_inline_alt) exists; an old plugin must not claim it.
const SEOJUICE_CAP_ALT_INLINE = true;

// Title keys of the SEO plugins that are active. AIOSEO is not supported: with only
// AIOSEO active this is empty and the server serves the title at runtime.
function seojuice_active_seo_title_keys() {
    $keys = array();
    if (defined('WPSEO_VERSION')) { $keys[] = '_yoast_wpseo_title'; }
    if (class_exists('RankMath')) { $keys[] = 'rank_math_title'; }
    if (defined('SEOPRESS_VERSION')) { $keys[] = '_seopress_titles_title'; }
    return $keys;
}

// Which SEO plugin is active, as the server's value set: rank_math|yoast|seopress|aioseo|none.
function seojuice_detected_seo_plugin() {
    if (class_exists('RankMath')) { return 'rank_math'; }
    if (defined('WPSEO_VERSION')) { return 'yoast'; }
    if (defined('SEOPRESS_VERSION')) { return 'seopress'; }
    if (defined('AIOSEO_VERSION') || function_exists('aioseo')) { return 'aioseo'; }
    return 'none';
}

// SEOJuice is the SEO plugin when none is active (or AIOSEO, whose storage we do not write).
const SEOJUICE_OWN_META_KEYS = array(
    'meta_description' => '_seojuice_meta_description',
    'og_title'         => '_seojuice_og_title',
    'og_description'   => '_seojuice_og_description',
    'og_image'         => '_seojuice_og_image',
);

function seojuice_own_meta_active(): bool {
    return !in_array(seojuice_detected_seo_plugin(), array('rank_math', 'yoast', 'seopress'), true);
}

// Meta description and OG post-meta key of the one active SEO plugin, else our own key.
function seojuice_active_seo_meta_keys(string $field): array {
    $map = array(
        'rank_math' => array(
            'meta_description' => 'rank_math_description',
            'og_title'         => 'rank_math_facebook_title',
            'og_description'   => 'rank_math_facebook_description',
            'og_image'         => 'rank_math_facebook_image',
        ),
        'yoast' => array(
            'meta_description' => '_yoast_wpseo_metadesc',
            'og_title'         => '_yoast_wpseo_opengraph-title',
            'og_description'   => '_yoast_wpseo_opengraph-description',
            'og_image'         => '_yoast_wpseo_opengraph-image',
        ),
        'seopress' => array(
            'meta_description' => '_seopress_titles_desc',
            'og_title'         => '_seopress_social_fb_title',
            'og_description'   => '_seopress_social_fb_desc',
            'og_image'         => '_seopress_social_fb_img',
            'twitter_image'    => '_seopress_social_twitter_img',
        ),
    );
    $key = $map[seojuice_detected_seo_plugin()][$field] ?? SEOJUICE_OWN_META_KEYS[$field] ?? null;
    return $key === null ? array() : array($key);
}

// Rank Math 1.0.281 renders og:image from `rank_math_facebook_image_id` (OpenGraph\Image::set_image_post_meta,
// includes/opengraph/class-image.php:403-411) and the featured image; the URL key is not read. Its
// `rank_math/opengraph/{facebook,twitter}/image` filter (class-image.php:222-226) replaces the image URL
// and drops the old width/height metadata. Our URL key wins unless it is the URL of the attachment
// Rank Math already points at (a pair the site owner set).
function seojuice_rank_math_image_filter($url) {
    if (seojuice_detected_seo_plugin() !== 'rank_math' || is_admin() || is_feed() || !is_singular()) { return $url; }
    $post_id = (int) get_queried_object_id();
    if ($post_id <= 0) { return $url; }
    $ours = (string) get_post_meta($post_id, 'rank_math_facebook_image', true);
    if ($ours === '') { return $url; }
    $att = (int) get_post_meta($post_id, 'rank_math_facebook_image_id', true);
    if ($att > 0 && function_exists('wp_get_attachment_url') && wp_get_attachment_url($att) === $ours) { return $url; }
    return $ours;
}
add_filter('rank_math/opengraph/facebook/image', 'seojuice_rank_math_image_filter', 20);
add_filter('rank_math/opengraph/twitter/image', 'seojuice_rank_math_image_filter', 20);

function seojuice_capture_keys_before(int $post_id, array $keys): array {
    $before = array();
    foreach ($keys as $k) {
        $present = metadata_exists('post', $post_id, $k);
        $before[$k] = array('present' => $present, 'value' => $present ? (string) get_post_meta($post_id, $k, true) : null);
    }
    return $before;
}

// Our own meta/OG values go into the head on singular views when no supported SEO plugin is
// active. wp_head output is buffered so a tag the theme or AIOSEO already prints is replaced,
// never repeated.
function seojuice_own_head_values(): array {
    if (is_admin() || is_feed() || !is_singular() || !seojuice_own_meta_active()) { return array(); }
    $id = (int) get_queried_object_id();
    if ($id <= 0) { return array(); }
    $out = array();
    foreach (SEOJUICE_OWN_META_KEYS as $field => $key) {
        $v = (string) get_post_meta($id, $key, true);
        if ($v !== '') { $out[$field] = $v; }
    }
    return $out;
}

function seojuice_render_own_meta(string $head, array $values): string {
    $html = '<head>' . $head . '</head>';
    if (isset($values['meta_description'])) {
        $html = seojuice_replace_meta_tag($html, 'name', 'description', '<meta name="description" content="' . esc_attr($values['meta_description']) . '">');
    }
    foreach (array('og_title' => 'og:title', 'og_description' => 'og:description') as $field => $prop) {
        if (isset($values[$field])) {
            $html = seojuice_replace_meta_tag($html, 'property', $prop, '<meta property="' . $prop . '" content="' . esc_attr($values[$field]) . '">');
        }
    }
    if (isset($values['og_image'])) {
        $html = seojuice_replace_meta_tag($html, 'property', 'og:image', '<meta property="og:image" content="' . esc_url($values['og_image']) . '">');
        $html = seojuice_sync_image_companions($html, $values['og_image']);
    }
    return substr($html, 6, -7);
}

function seojuice_own_head_start() {
    if (!seojuice_own_head_values()) { return; }
    ob_start();
    $GLOBALS['seojuice_own_head_buffering'] = ob_get_level();
}
add_action('wp_head', 'seojuice_own_head_start', 0);

function seojuice_own_head_end() {
    if (empty($GLOBALS['seojuice_own_head_buffering'])) { return; }
    $level = $GLOBALS['seojuice_own_head_buffering'];
    unset($GLOBALS['seojuice_own_head_buffering']);
    // Another wp_head callback left a buffer open on top of ours: closing the top one would
    // process its output. Leave both; PHP flushes them unprocessed.
    if (ob_get_level() !== $level) { return; }
    $head = (string) ob_get_clean();
    echo seojuice_render_own_meta($head, seojuice_own_head_values()); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tag values escaped in seojuice_render_own_meta
}
add_action('wp_head', 'seojuice_own_head_end', 99999);

function seojuice_read_active_seo_meta($post_id, string $field): string {
    foreach (seojuice_active_seo_meta_keys($field) as $k) {
        return (string) get_post_meta($post_id, $k, true);
    }
    return '';
}

function seojuice_write_meta_description($post_id, string $meta): void {
    foreach (seojuice_active_seo_meta_keys('meta_description') as $k) {
        seojuice_update_post_meta($post_id, $k, $meta);
    }
}

function seojuice_read_seo_title($post_id) {
    if (seojuice_pin_capable() === 'core') {
        return (string) get_post_meta($post_id, SEOJUICE_OWN_TITLE_KEY, true);
    }
    foreach (seojuice_active_seo_title_keys() as $k) {
        $v = (string) get_post_meta($post_id, $k, true);
        if ($v !== '') { return $v; }
    }
    return '';
}

const SEOJUICE_OWN_TITLE_KEY = '_seojuice_seo_title';
const SEOJUICE_PIN_KEY       = '_seojuice_h1_pin';
const SEOJUICE_TITLE_PRIORITY = 15;

// True when a title/SEO plugin we cannot write for controls the document title.
function seojuice_unsupported_title_owner_active() {
    return defined('AIOSEO_VERSION') || class_exists('AIOSEO\\Plugin\\AIOSEO')
        || function_exists('the_seo_framework') || defined('THE_SEO_FRAMEWORK_VERSION')
        || defined('SLIM_SEO_VER');
}

// True when a callback that is not ours sits on $tag at a priority above $min_prio
// (null = any priority).
// WordPress core formats document_title with these (default-filters.php); they never replace it.
const SEOJUICE_CORE_TITLE_FORMATTERS = array('wptexturize', 'convert_chars', 'esc_html', 'capital_P_dangit');

function seojuice_foreign_title_callback($tag, $min_prio = null) {
    global $wp_filter;
    if (empty($wp_filter[$tag])) { return false; }
    $h = $wp_filter[$tag];
    $cbs = is_object($h) && isset($h->callbacks) ? $h->callbacks : (is_array($h) ? $h : array());
    foreach ($cbs as $prio => $fns) {
        if ($min_prio !== null && (int) $prio <= $min_prio) { continue; }
        foreach ((array) $fns as $fn) {
            $f = is_array($fn) && isset($fn['function']) ? $fn['function'] : $fn;
            if (is_string($f) && (strpos($f, 'seojuice_') === 0 || in_array($f, SEOJUICE_CORE_TITLE_FORMATTERS, true))) { continue; }
            return true;
        }
    }
    return false;
}

// A foreign pre_get_document_title or document_title callback at any priority, or a
// document_title_parts callback after ours, can replace what we render.
function seojuice_foreign_title_conflict() {
    return seojuice_foreign_title_callback('pre_get_document_title')
        || seojuice_foreign_title_callback('document_title')
        || seojuice_foreign_title_callback('document_title_parts', SEOJUICE_TITLE_PRIORITY);
}

// Front-end verdict: $wp_filter during a REST apply can miss filters added only on
// front-end hooks, so a rendered singular request records what it saw. It runs at
// wp_head priority 0 so it also sees title filters added on template_redirect or wp_head.
function seojuice_record_title_render_conflict() {
    if (!empty($GLOBALS['seojuice_title_conflict_checked']) || is_admin() || is_feed() || !is_singular()) { return; }
    $GLOBALS['seojuice_title_conflict_checked'] = true;
    $conflict = seojuice_foreign_title_conflict();
    $cur = get_option('seojuice_title_render_conflict', null);
    if (is_array($cur) && !empty($cur['conflict']) === $conflict) { return; }
    update_option('seojuice_title_render_conflict', array('conflict' => $conflict, 'at' => time()), false);
}
add_action('wp_head', 'seojuice_record_title_render_conflict', 0);

// 'seo_plugin' | 'core' | 'unsupported'. Spec 2.2a pin-proven gate.
function seojuice_pin_capable() {
    if (seojuice_unsupported_title_owner_active()) { return 'unsupported'; }
    if (seojuice_active_seo_title_keys()) { return 'seo_plugin'; }
    if (!function_exists('current_theme_supports') || !current_theme_supports('title-tag')) { return 'unsupported'; }
    if (seojuice_foreign_title_conflict()) { return 'unsupported'; }
    $rc = get_option('seojuice_title_render_conflict', null);
    if (is_array($rc) && !empty($rc['conflict'])) { return 'unsupported'; }
    return 'core';
}

function seojuice_pin_key() {
    $keys = seojuice_active_seo_title_keys();
    return $keys ? $keys[0] : SEOJUICE_PIN_KEY;
}

// Returns the post meta string for $key on a singular front-end view of its post, or ''.
function seojuice_title_meta_for_view($key) {
    if (is_admin() || is_feed() || !is_singular()) { return ''; }
    $id = (int) get_queried_object_id();
    if ($id <= 0) { return ''; }
    return (string) get_post_meta($id, $key, true);
}

function seojuice_filter_pre_document_title($title) {
    $v = seojuice_title_meta_for_view(SEOJUICE_OWN_TITLE_KEY);
    if ($v === '' || seojuice_pin_capable() !== 'core') { return $title; }
    // A non-empty pre_get_document_title result skips core's own escaping.
    return esc_html($v);
}
add_filter('pre_get_document_title', 'seojuice_filter_pre_document_title', SEOJUICE_TITLE_PRIORITY);

function seojuice_filter_document_title_parts($parts) {
    // Core builds a static front page title from site name and tagline, not post_title.
    if (is_front_page()) { return $parts; }
    if (seojuice_title_meta_for_view(SEOJUICE_OWN_TITLE_KEY) !== '') { return $parts; }
    $pin = seojuice_title_meta_for_view(SEOJUICE_PIN_KEY);
    if ($pin === '' || seojuice_pin_capable() !== 'core') { return $parts; }
    if (!is_array($parts)) { $parts = array(); }
    $parts['title'] = $pin;
    return $parts;
}
add_filter('document_title_parts', 'seojuice_filter_document_title_parts', SEOJUICE_TITLE_PRIORITY);

function seojuice_capabilities() {
    $caps = array('persistent_apply', 'footer_backlink', 'url_replace', 'cache_clear', 'apply_reasons', 'content_save_guard', 'seo_title', 'headline', 'lookup', 'text_anchor');
    if (SEOJUICE_CAP_ALT_INLINE) {
        $caps[] = 'alt_inline';
    }
    $caps[] = 'alt_customer_override';
    return $caps;
}

function seojuice_rest_status($request) {
    try {
        return new WP_REST_Response(array(
            'status' => 'ok',
            'version' => SEOJUICE_PLUGIN_VERSION,
            'capabilities' => seojuice_capabilities(),
            'seo_plugin' => seojuice_detected_seo_plugin(),
        ), 200);
    } catch (Exception $e) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- REST API error logging
        error_log('SEOJuice: Status check error - ' . $e->getMessage());
        return new WP_REST_Response(array(
            'status' => 'error',
            'message' => 'Status check failed',
        ), 500);
    }
}

function seojuice_rest_get_front_page($request) {
    // D2 follow-up (spec): a static front page has no slug in its own URL —
    // "/" never resolves through the ordinary slug lookup — but its post id
    // IS a static WP option, not a mystery. Lets the spine resolve meta_update
    // changesets targeting the site root instead of leaving them permanently
    // unresolvable.
    try {
        $show_on_front = get_option('show_on_front');
        $page_on_front = (int) get_option('page_on_front');
        return new WP_REST_Response(array(
            'show_on_front' => $show_on_front,
            'page_on_front' => ($show_on_front === 'page' && $page_on_front) ? $page_on_front : null,
        ), 200);
    } catch (Exception $e) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- REST API error logging
        error_log('SEOJuice: Front page lookup error - ' . $e->getMessage());
        return new WP_REST_Response(array(
            'status' => 'error',
            'message' => 'Front page lookup failed',
        ), 500);
    }
}

function seojuice_lookup_path(string $url): string {
    $path = wp_parse_url($url, PHP_URL_PATH);
    return rtrim(is_string($path) ? $path : '', '/');
}

// Contract: 200 with {id, type, rest_base, link} for one post, or {reason} where
// reason is ambiguous | not_found | not_a_post. A candidate whose permalink path
// equals `path` wins; without a path match a single candidate is returned.
function seojuice_rest_lookup($request) {
    if (seojuice_request_website_id($request) <= 0) {
        return new WP_REST_Response(array(
            'success' => false,
            'message' => 'X-SEOJuice-Website-Id is required',
        ), 400);
    }
    $slug = sanitize_title((string) $request->get_param('slug'));
    $raw_path = $request->get_param('path');
    $path = is_string($raw_path) ? rtrim(seojuice_lookup_path($raw_path), '/') : '';
    if ($slug === '') {
        return new WP_REST_Response(array('reason' => 'not_found'), 200);
    }

    $query = new WP_Query(array(
        'name' => $slug,
        'post_type' => array_values(get_post_types(array('public' => true))),
        'post_status' => 'publish',
        'posts_per_page' => 20,
        'no_found_rows' => true,
        'fields' => 'ids',
        'ignore_sticky_posts' => true,
    ));
    $candidates = array();
    foreach ((array) $query->posts as $post_id) {
        $link = (string) get_permalink($post_id);
        $candidates[] = array('id' => (int) $post_id, 'link' => $link, 'path' => seojuice_lookup_path($link));
    }

    $chosen = $candidates;
    if ($path !== '' && count($candidates) > 1) {
        $chosen = array_values(array_filter($candidates, function ($c) use ($path) {
            return $c['path'] === $path;
        }));
    }
    if (count($chosen) === 1) {
        $type = get_post_type($chosen[0]['id']);
        $type_object = get_post_type_object($type);
        return new WP_REST_Response(array(
            'id' => $chosen[0]['id'],
            'type' => $type,
            'rest_base' => ($type_object && !empty($type_object->show_in_rest)) ? ($type_object->rest_base ?: $type) : null,
            'link' => $chosen[0]['link'],
        ), 200);
    }
    if (count($chosen) > 1 || count($candidates) > 1) {
        return new WP_REST_Response(array('reason' => 'ambiguous'), 200);
    }

    foreach (get_taxonomies(array('public' => true)) as $taxonomy) {
        if (get_term_by('slug', $slug, $taxonomy)) {
            return new WP_REST_Response(array('reason' => 'not_a_post'), 200);
        }
    }
    if (get_user_by('slug', $slug)) {
        return new WP_REST_Response(array('reason' => 'not_a_post'), 200);
    }
    return new WP_REST_Response(array('reason' => 'not_found'), 200);
}

function seojuice_rest_clear_cache($request) {
    // F1: a POST whose Content-Type is rewritten/stripped by a WAF or proxy makes
    // WP_REST_Request::get_param('urls') return null (JSON params are only in the
    // lookup order under a JSON content type) — that used to fall into the
    // "!is_array" branch and silently flush the entire site cache. Flush-all is
    // now only reachable via an explicit `all` flag, which GET/query params
    // (always in the lookup order) can still carry even when Content-Type is lost.
    $urls = $request->get_param('urls');
    $all  = $request->get_param('all');
    if ($all === true || $all === '1' || $all === 'true') {
        seojuice_clear_all_caches();
        return new WP_REST_Response(array('cleared' => -1), 200);
    }
    if (!is_array($urls) || count($urls) === 0) {
        return new WP_REST_Response(array(
            'code' => 'rest_missing_urls',
            'message' => 'urls must be a non-empty array; pass all=true to clear everything.',
        ), 400);
    }
    // F2: each URL costs several wp_options reads/writes; reject an oversized
    // list before the loop rather than array_slice-ing it, so a rejection never
    // performs partial work the caller can't tell apart from a real clear.
    if (count($urls) > 200) {
        return new WP_REST_Response(array(
            'code' => 'rest_too_many_urls',
            'message' => 'At most 200 urls per request.',
        ), 400);
    }
    // F4: 'cleared' counts strings accepted for processing; 'hits' counts
    // variants that actually existed in cache — a scheme-less, relative or
    // rejected-scheme URL is accepted but scores 0 hits, not a phantom clear.
    $cleared = 0;
    $hits = 0;
    foreach ($urls as $url) {
        if (is_string($url) && $url !== '') {
            $cleared++;
            $hits += seojuice_clear_url_cache(esc_url_raw($url));
        }
    }
    return new WP_REST_Response(array('cleared' => $cleared, 'hits' => $hits), 200);
}

function seojuice_rest_publish_post($request) {
    try {
        $params = $request->get_json_params();
        
        if (!is_array($params)) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => 'Invalid request format',
            ), 400);
        }
        
        $title = sanitize_text_field($params['title'] ?? '');
        $content = wp_kses_post($params['content'] ?? '');
        $status = sanitize_text_field($params['status'] ?? 'draft');
        $meta_description = sanitize_text_field($params['meta_description'] ?? '');
        $keywords = is_array($params['keywords'] ?? null) ? $params['keywords'] : array();
        $suggestion_id = intval($params['seojuice_suggestion_id'] ?? 0);
        $website_id = intval($params['seojuice_website_id'] ?? 0);

        // Every published post is stamped with the website it belongs to. A
        // missing or zero id would stamp a post that every website can reach,
        // and a body id that contradicts the header is not trusted.
        $header_website_id = seojuice_request_website_id($request);
        if ($website_id <= 0 || ($header_website_id > 0 && $header_website_id !== $website_id)) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => 'A valid seojuice_website_id is required',
            ), 400);
        }

        if (empty($title) || empty($content)) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => 'Title and content are required',
            ), 400);
        }

        if (strlen($title) > 200) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => 'Title is too long (max 200 characters)',
            ), 400);
        }

        // === Idempotency: layer 1 — short-TTL key cache ===
        // SEOJuice's auto-publish task sends X-SEOJuice-Idempotency-Key per
        // (suggestion_id, attempt). If we've seen it already, return the
        // cached post_id instead of inserting a duplicate. Belt-and-
        // suspenders with layer 2 below.
        $idem_key = $request->get_header('x_seojuice_idempotency_key');
        if (!empty($idem_key) && preg_match('/^[A-Za-z0-9_-]{1,128}$/', $idem_key)) {
            $cached = get_transient('seojuice_idem_' . $idem_key);
            if (is_array($cached) && !empty($cached['post_id'])) {
                return new WP_REST_Response(array(
                    'success' => true,
                    'post_id' => intval($cached['post_id']),
                    'post_url' => get_permalink(intval($cached['post_id'])),
                    'deduped' => 'idempotency_key',
                ), 200);
            }
        }

        // === Idempotency: layer 2 — _seojuice_suggestion_id meta lookup ===
        // Any prior publish for this suggestion_id wins. Defends against
        // retries that arrive with a fresh idempotency key after the old
        // key's transient expired (24h TTL below).
        if ($suggestion_id > 0) {
            $existing = get_posts(array(
                'post_type' => 'post',
                'post_status' => array('draft', 'pending', 'publish', 'private', 'future'),
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- authenticated publish only; one-row dedup lookup.
                'meta_key' => '_seojuice_suggestion_id',
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above.
                'meta_value' => $suggestion_id,
                'numberposts' => 1,
                'fields' => 'ids',
            ));
            if (!empty($existing)) {
                $existing_id = intval($existing[0]);
                return new WP_REST_Response(array(
                    'success' => true,
                    'post_id' => $existing_id,
                    'post_url' => get_permalink($existing_id),
                    'deduped' => 'suggestion_id',
                ), 200);
            }
        }

        $category_id = intval(get_option('seojuice_default_category', 1));

        $post_data = array(
            'post_title' => $title,
            'post_content' => $content,
            'post_status' => in_array($status, array('draft', 'pending', 'publish')) ? $status : 'draft',
            'post_category' => array($category_id),
            'post_type' => 'post',
        );

        $post_id = wp_insert_post($post_data, true);
        
        if (is_wp_error($post_id)) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- REST API error logging
            error_log('SEOJuice: Failed to create post - ' . $post_id->get_error_message());
            return new WP_REST_Response(array(
                'success' => false,
                'message' => 'Failed to create post',
            ), 500);
        }
        
        seojuice_update_post_meta($post_id, '_seojuice_published', true);
        seojuice_update_post_meta($post_id, '_seojuice_suggestion_id', $suggestion_id);
        seojuice_update_post_meta($post_id, '_seojuice_published_date', current_time('mysql'));
        seojuice_update_post_meta($post_id, '_seojuice_keywords', wp_json_encode($keywords));
        seojuice_update_post_meta($post_id, '_seojuice_website_id', $website_id);

        // Cache the idempotency key → post_id mapping (24h) so retries
        // arriving with the same key short-circuit at layer 1 above.
        if (!empty($idem_key) && preg_match('/^[A-Za-z0-9_-]{1,128}$/', $idem_key)) {
            set_transient(
                'seojuice_idem_' . $idem_key,
                array('post_id' => $post_id),
                DAY_IN_SECONDS
            );
        }
        
        if (!empty($meta_description)) {
            seojuice_write_meta_description($post_id, $meta_description);
        }
        
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational audit logging
        error_log(sprintf('SEOJuice: Published post %d - %s', $post_id, $title));
        
        return new WP_REST_Response(array(
            'success' => true,
            'post_id' => $post_id,
            'post_url' => get_permalink($post_id),
            'edit_url' => get_edit_post_link($post_id, 'raw'),
        ), 201);
        
    } catch (Exception $e) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- REST API error logging
        error_log('SEOJuice: Publish error - ' . $e->getMessage());
        return new WP_REST_Response(array(
            'success' => false,
            'message' => 'Failed to create post due to an error',
        ), 500);
    }
}

function seojuice_rest_get_posts($request) {
    try {
        $per_page = intval($request->get_param('per_page') ?? 100);
        
        if ($per_page < 1 || $per_page > 100) {
            $per_page = 100;
        }
        
        // Tenant isolation: a request only sees its own website's posts (plus
        // not-yet-stamped legacy posts), never another website's on a shared
        // or multisite install. A request that names no website sees nothing.
        $request_website_id = seojuice_request_website_id($request);
        if ($request_website_id <= 0) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => 'X-SEOJuice-Website-Id is required',
            ), 400);
        }

        $args = array(
            'post_type' => 'post',
            'posts_per_page' => $per_page,
            'orderby' => 'date',
            'order' => 'DESC',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- authenticated REST call, bounded by per_page (max 100); the plugin's own posts only.
            'meta_query' => array(
                'relation' => 'AND',
                array('key' => '_seojuice_published', 'value' => true),
                array(
                    'relation' => 'OR',
                    array('key' => '_seojuice_website_id', 'value' => $request_website_id),
                    array('key' => '_seojuice_website_id', 'value' => '0'),
                    array('key' => '_seojuice_website_id', 'compare' => 'NOT EXISTS'),
                ),
            ),
        );

        $posts = get_posts($args);
        
        if (!is_array($posts)) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => 'Failed to retrieve posts',
            ), 500);
        }
        
        $result = array();
        
        foreach ($posts as $post) {
            $keywords_meta = get_post_meta($post->ID, '_seojuice_keywords', true);
            $keywords = json_decode($keywords_meta ?: '[]', true);
            
            if (!is_array($keywords)) {
                $keywords = array();
            }
            
            $result[] = array(
                'id' => $post->ID,
                'title' => $post->post_title,
                'status' => $post->post_status,
                'url' => get_permalink($post->ID),
                'edit_url' => get_edit_post_link($post->ID, 'raw'),
                'published_date' => get_post_meta($post->ID, '_seojuice_published_date', true),
                'keywords' => $keywords,
                'suggestion_id' => get_post_meta($post->ID, '_seojuice_suggestion_id', true),
            );
        }
        
        return new WP_REST_Response($result, 200);
        
    } catch (Exception $e) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- REST API error logging
        error_log('SEOJuice: Get posts error - ' . $e->getMessage());
        return new WP_REST_Response(array(
            'success' => false,
            'message' => 'Failed to retrieve posts',
        ), 500);
    }
}

/**
 * Fetch a post that was published by SEOJuice.
 * Returns WP_Post on success, WP_REST_Response error on failure.
 *
 * @param int $post_id WordPress post ID.
 * @return WP_Post|WP_REST_Response
 */
// The SEOJuice website this delivery is scoped to, from the request header.
// 0 = unscoped (older backend) — callers treat that as "no website constraint".
function seojuice_request_website_id($request): int {
    if (!$request || !method_exists($request, 'get_header')) {
        return 0;
    }
    $raw = $request->get_header('X-SEOJuice-Website-Id');
    return $raw !== null ? intval($raw) : 0;
}

// Tenant isolation. A request must name its website: an unscoped request
// reaches no post. An unstamped post (legacy / not yet delivered, stamp absent
// or 0) is in scope for the naming website and is stamped on its next apply;
// a stamped post belongs only to its own website.
function seojuice_post_in_website_scope(int $post_id, int $request_website_id): bool {
    if ($request_website_id <= 0) {
        return false;
    }
    $post_website_id = intval(get_post_meta($post_id, '_seojuice_website_id', true));
    if ($post_website_id <= 0) {
        return true;
    }
    return $post_website_id === $request_website_id;
}

function seojuice_get_owned_post(int $post_id, int $request_website_id = 0) {
    $post = get_post($post_id);

    if (!$post instanceof WP_Post) {
        return new WP_REST_Response(array(
            'success' => false,
            'message' => 'Post not found',
        ), 404);
    }

    if ($post->post_status === 'trash') {
        return new WP_REST_Response(array(
            'success' => false,
            'message' => 'Post not found',
        ), 404);
    }

    $is_owned = get_post_meta($post_id, '_seojuice_published', true);
    if (!$is_owned) {
        return new WP_REST_Response(array(
            'success' => false,
            'message' => 'Post not found',
        ), 404);
    }

    // Cross-website request: refuse, and do not leak the post's existence.
    if (!seojuice_post_in_website_scope($post_id, $request_website_id)) {
        return new WP_REST_Response(array(
            'success' => false,
            'message' => 'Post not found',
        ), 404);
    }

    return $post;
}

// P-1: apply/revert/get_post/persisted-ids target content_patch surgical writes,
// whose entire corpus is CLIENT-authored pages — pages that never carry
// `_seojuice_published` (that meta is written only by the SEOJuice-authored
// publish flow). Gating those routes on it 404s every one of them. Ownership
// for THESE routes means "in tenant scope for the requesting website", not
// "created by us" — the API key already gates which site can call at all, and
// seojuice_post_in_website_scope() still enforces cross-website isolation on a
// shared/multisite install. seojuice_get_owned_post() (above) stays the strict
// gate for update_post/delete_post, which mutate or destroy the whole post and
// must only ever touch posts SEOJuice created.
function seojuice_get_scoped_post(int $post_id, int $request_website_id = 0) {
    $post = get_post($post_id);

    if (!$post instanceof WP_Post) {
        return new WP_REST_Response(array(
            'success' => false,
            'message' => 'Post not found',
        ), 404);
    }

    if ($post->post_status === 'trash') {
        return new WP_REST_Response(array(
            'success' => false,
            'message' => 'Post not found',
        ), 404);
    }

    if (!seojuice_post_in_website_scope($post_id, $request_website_id)) {
        return new WP_REST_Response(array(
            'success' => false,
            'message' => 'Post not found',
        ), 404);
    }

    return $post;
}

function seojuice_rest_get_persisted_ids($request) {
    $post_id = intval($request->get_param('id'));
    $owned = seojuice_get_scoped_post($post_id, seojuice_request_website_id($request));
    if ($owned instanceof WP_REST_Response) {
        return $owned;
    }
    return new WP_REST_Response(array(
        'persisted_ids' => seojuice_get_persisted_ids($post_id),
    ), 200);
}

function seojuice_rest_drop_persisted($request) {
    $post_id = intval($request->get_param('id'));
    $owned = seojuice_get_scoped_post($post_id, seojuice_request_website_id($request));
    if ($owned instanceof WP_REST_Response) {
        return $owned;
    }
    $params = $request->get_json_params();
    $ids = isset($params['changeset_ids']) && is_array($params['changeset_ids'])
        ? array_map('intval', $params['changeset_ids']) : array();
    foreach ($ids as $cs_id) {
        seojuice_drop_persisted($post_id, $cs_id);
    }
    return new WP_REST_Response(array('success' => true, 'dropped' => $ids), 200);
}

// Raw body only for what a visitor can read: the text-anchor check needs
// published content, never private, protected or internal post types.
function seojuice_post_content_raw($post) {
    $public = get_post_types(array('public' => true));
    if ($post->post_status !== 'publish' || !empty($post->post_password)
        || !in_array($post->post_type ?? '', $public, true)) {
        return null;
    }
    return (string) $post->post_content;
}

function seojuice_rest_get_post($request) {
    try {
        $post_id = intval($request->get_param('id'));
        // P-1: scoped, not owned — content_patch's read-back proof targets
        // client-authored pages, which never carry `_seojuice_published`.
        $post = seojuice_get_scoped_post($post_id, seojuice_request_website_id($request));

        if ($post instanceof WP_REST_Response) {
            return $post;
        }

        $keywords_meta = get_post_meta($post_id, '_seojuice_keywords', true);
        $keywords = json_decode($keywords_meta ?: '[]', true);
        if (!is_array($keywords)) {
            $keywords = array();
        }

        return new WP_REST_Response(array(
            'id' => $post->ID,
            'title' => $post->post_title,
            'seo_title' => seojuice_read_seo_title($post_id),
            'h1_raw' => seojuice_read_h1_raw($post),
            'status' => $post->post_status,
            'url' => get_permalink($post->ID),
            'edit_url' => get_edit_post_link($post->ID, 'raw'),
            'published_date' => get_post_meta($post_id, '_seojuice_published_date', true),
            'keywords' => $keywords,
            'suggestion_id' => get_post_meta($post_id, '_seojuice_suggestion_id', true),
            'meta_description' => seojuice_read_active_seo_meta($post_id, 'meta_description'),
            'og_title' => seojuice_read_active_seo_meta($post_id, 'og_title'),
            'og_description' => seojuice_read_active_seo_meta($post_id, 'og_description'),
            'og_image' => seojuice_read_active_seo_meta($post_id, 'og_image'),
            'content_raw' => seojuice_post_content_raw($post),
        ), 200);

    } catch (Exception $e) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- REST API error logging
        error_log('SEOJuice: Get post error - ' . $e->getMessage());
        return new WP_REST_Response(array(
            'success' => false,
            'message' => 'Failed to retrieve post',
        ), 500);
    }
}

function seojuice_backup_post(WP_Post $post) {
    $post_id = $post->ID;
    $backup = array(
        'title' => $post->post_title,
        'content' => $post->post_content,
        'status' => $post->post_status,
        'meta_description' => seojuice_read_active_seo_meta($post_id, 'meta_description'),
        'keywords' => json_decode(get_post_meta($post_id, '_seojuice_keywords', true) ?: '[]', true),
        'backed_up_at' => gmdate('c'),
    );
    seojuice_update_post_meta($post_id, '_seojuice_backup', wp_json_encode($backup));
}

function seojuice_rest_update_post($request) {
    try {
        $post_id = intval($request->get_param('id'));
        $post = seojuice_get_owned_post($post_id, seojuice_request_website_id($request));

        if ($post instanceof WP_REST_Response) {
            return $post;
        }

        seojuice_backup_post($post);

        $params = $request->get_json_params();
        $post_data = array('ID' => $post_id);
        $has_update = false;

        if (isset($params['title'])) {
            $post_data['post_title'] = sanitize_text_field($params['title']);
            $has_update = true;
        }

        if (isset($params['content'])) {
            $post_data['post_content'] = wp_kses_post($params['content']);
            $has_update = true;
        }

        if (isset($params['status'])) {
            $allowed_statuses = array('draft', 'pending', 'publish');
            if (in_array($params['status'], $allowed_statuses, true)) {
                $post_data['post_status'] = $params['status'];
                $has_update = true;
            }
        }

        if ($has_update) {
            $result = seojuice_update_post($post_data, true);
            if (is_wp_error($result)) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- REST API error logging
                error_log('SEOJuice: Failed to update post ' . $post_id . ' - ' . $result->get_error_message());
                return new WP_REST_Response(array(
                    'success' => false,
                    'message' => 'Failed to update post',
                ), 500);
            }
        }

        if (isset($params['meta_description'])) {
            $meta = sanitize_text_field($params['meta_description']);
            seojuice_write_meta_description($post_id, $meta);
        }

        if (isset($params['keywords']) && is_array($params['keywords'])) {
            seojuice_update_post_meta($post_id, '_seojuice_keywords', wp_json_encode($params['keywords']));
        }

        return new WP_REST_Response(array(
            'success' => true,
            'post_id' => $post_id,
            'post_url' => get_permalink($post_id),
            'edit_url' => get_edit_post_link($post_id, 'raw'),
        ), 200);

    } catch (Exception $e) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- REST API error logging
        error_log('SEOJuice: Update post error - ' . $e->getMessage());
        return new WP_REST_Response(array(
            'success' => false,
            'message' => 'Failed to update post',
        ), 500);
    }
}

function seojuice_rest_delete_post($request) {
    try {
        $post_id = intval($request->get_param('id'));
        $post = seojuice_get_owned_post($post_id, seojuice_request_website_id($request));

        if ($post instanceof WP_REST_Response) {
            return $post;
        }

        seojuice_backup_post($post);

        $result = wp_trash_post($post_id);

        if (!$result) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => 'Failed to trash post',
            ), 500);
        }

        return new WP_REST_Response(array(
            'success' => true,
            'post_id' => $post_id,
        ), 200);

    } catch (Exception $e) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- REST API error logging
        error_log('SEOJuice: Delete post error - ' . $e->getMessage());
        return new WP_REST_Response(array(
            'success' => false,
            'message' => 'Failed to trash post',
        ), 500);
    }
}


// Being unreachable says nothing about whether the delivery key is valid, so
// this function only ever clears seojuice_api_key on the user's own explicit
// disconnect (seojuice_handle_disconnect). Every failure path below —
// transport error, a non-JSON body, a `success: false` response, or a local
// exception — keeps the key and asks the admin to retry instead. The connect
// endpoint has no dedicated "this key is invalid" signal today (its
// `success: false` shape is shared by rate-limiting, an unrecognized domain,
// and every other rejection reason), so there is nothing safe to match on;
// inventing one would just reintroduce this bug in a narrower form.
function seojuice_handle_connection(): void {
    try {
        $api_key = 'sj_' . bin2hex(random_bytes(16));
        $domain = wp_parse_url(home_url(), PHP_URL_HOST);

        if (empty($domain)) {
            echo '<div class="notice notice-error"><p>Could not determine site domain.</p></div>';
            return;
        }

        $wordpress_url = home_url();
        $wordpress_version = get_bloginfo('version');
        $connect_url = SEOJUICE_API_BASE . SEOJUICE_CONNECT_ENDPOINT;

        // Store key temporarily so the backend can verify the REST API
        update_option('seojuice_api_key', $api_key);

        $response = wp_remote_post($connect_url, array(
            'body' => wp_json_encode(array(
                'domain' => $domain,
                'wordpress_url' => $wordpress_url,
                'api_key' => $api_key,
                'wordpress_version' => $wordpress_version,
                'seo_plugin' => seojuice_detected_seo_plugin(),
            )),
            'headers' => array(
                'Content-Type' => 'application/json',
            ),
            'timeout' => 15,
        ));

        if (is_wp_error($response)) {
            seojuice_log_error('Connect request failed (transport)', array(
                'error_code' => $response->get_error_code(),
                'error' => $response->get_error_message(),
            ));
            echo '<div class="notice notice-error"><p>Connection failed: ' . esc_html($response->get_error_message()) . ' This may be temporary — please try again in a few minutes.</p></div>';
            return;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $raw_body = wp_remote_retrieve_body($response);
        $body = json_decode($raw_body, true);

        if (!is_array($body)) {
            seojuice_log_error('Connect response was not JSON', array(
                'status' => $status_code,
                'body' => substr($raw_body, 0, 200),
            ));
            echo '<div class="notice notice-error"><p>Connection failed: Unexpected response from SEOJuice (status ' . intval($status_code) . '). This may be temporary — please try again in a few minutes.</p></div>';
            return;
        }

        if ($body['success'] ?? false) {
            update_option('seojuice_connected', true);
            update_option('seojuice_connected_date', current_time('mysql'));

            $dashboard_url = $body['dashboard_url'] ?? SEOJUICE_API_BASE;
            echo '<div class="notice notice-success"><p>Connected successfully! <a href="' . esc_url($dashboard_url) . '" target="_blank">Configure auto-publish settings</a></p></div>';
        } else {
            $error_message = $body['message'] ?? 'Unknown error occurred';
            seojuice_log_error('Connect rejected', array(
                'status' => $status_code,
                'message' => $error_message,
            ));
            echo '<div class="notice notice-error"><p>Connection failed: ' . esc_html($error_message) . '</p></div>';
        }
    } catch (Exception $e) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Connection error logging
        error_log('SEOJuice connection error: ' . $e->getMessage());
        echo '<div class="notice notice-error"><p>Connection failed due to an unexpected error. Please try again or contact support.</p></div>';
    }
}

// User-initiated disconnect — the one place the delivery key should still be
// deleted: the admin explicitly asked to stop delivery on this site.
function seojuice_handle_disconnect(): void {
    delete_option('seojuice_api_key');
    delete_option('seojuice_connected');
    echo '<div class="notice notice-success"><p>Disconnected from SEOJuice successfully!</p></div>';
}

// === SEOJuice persistent-delivery spine (v2.2.0) ===
function seojuice_validate_numeric_id($value): bool {
    return is_numeric($value);
}

function seojuice_css_to_xpath(string $selector): string {
    $selector = trim($selector);
    if ($selector === '') {
        return '';
    }
    if (preg_match('/[.#\[]/', $selector)) {
        return '';
    }
    $selector = preg_replace('/\s*>\s*/', ' > ', $selector);
    $tokens = preg_split('/\s+/', trim($selector), -1, PREG_SPLIT_NO_EMPTY);
    $xpath = '';
    $child = false;
    foreach ($tokens as $tok) {
        if ($tok === '>') {
            $child = true;
            continue;
        }
        if (!preg_match('/^([a-zA-Z][a-zA-Z0-9]*)(?::nth-of-type\((\d+)\))?$/', $tok, $m)) {
            return '';
        }
        $step = $m[1];
        if (isset($m[2]) && $m[2] !== '') {
            $step .= '[' . $m[2] . ']';
        }
        $sep = ($xpath === '') ? '//' : ($child ? '/' : '//');
        $xpath .= $sep . $step;
        $child = false;
    }
    return $xpath;
}

function seojuice_parse_html_fragment_with_marker(DOMDocument $dom, string $html, $marker_id): ?DOMNode {
    if (trim($html) === '') {
        return null;
    }
    $frag = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $frag->loadHTML(
        '<?xml encoding="UTF-8" ?><div id="seojuice-frag">' . $html . '</div>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    $wrap = $frag->getElementById('seojuice-frag');
    if (!$wrap || $wrap->childNodes->length === 0) {
        return null;
    }

    $elementChildren = array();
    foreach ($wrap->childNodes as $c) {
        if ($c->nodeType === XML_ELEMENT_NODE) {
            $elementChildren[] = $c;
        }
    }

    if (count($elementChildren) === 1 && $wrap->childNodes->length === 1) {
        $node = $dom->importNode($elementChildren[0], true);
        $node->setAttribute('data-seojuice-diff-id', (string) $marker_id);
        return $node;
    }

    $span = $dom->createElement('span');
    $span->setAttribute('data-seojuice-diff-id', (string) $marker_id);
    foreach ($wrap->childNodes as $c) {
        $span->appendChild($dom->importNode($c, true));
    }
    return $span;
}

function seojuice_apply_diffs(string $html, array $api_data): string {
    $diffs = isset($api_data['diffs']) && is_array($api_data['diffs']) ? $api_data['diffs'] : array();
    if (empty($diffs)) {
        return $html;
    }

    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $ok = $dom->loadHTML(
        '<?xml encoding="UTF-8" ?><div id="seojuice-root">' . $html . '</div>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if (!$ok) {
        return $html;
    }
    $root = $dom->getElementById('seojuice-root');
    if (!$root) {
        return $html;
    }
    $xpath = new DOMXPath($dom);
    $applied = array();

    foreach ($diffs as $diff) {
        if (!is_array($diff)) {
            continue;
        }
        $id = $diff['id'] ?? null;
        $selector = $diff['selector'] ?? null;
        $operation = $diff['operation'] ?? null;
        if ($id === null || !$selector || !$operation) {
            continue;
        }
        if (in_array($id, $applied, true)) {
            continue;
        }
        $op = ($operation === 'rewrite') ? 'replace' : $operation;
        if (!in_array($op, array('replace', 'insert_before', 'insert_after', 'delete'), true)) {
            continue;
        }

        $xp = seojuice_css_to_xpath((string) $selector);
        if ($xp === '') {
            continue;
        }
        $nodes = $xpath->query($xp, $root);
        if (!$nodes || $nodes->length === 0) {
            continue;
        }
        $target = $nodes->item(0);

        if ($target instanceof DOMElement && $target->hasAttribute('data-seojuice-diff-id')) {
            continue;
        }

        $original = (string) ($diff['original_text'] ?? '');
        $skipDrift = ($op === 'delete' && $original === '');
        if (!$skipDrift && $original !== '' && stripos($target->textContent, $original) === false) {
            continue;
        }

        $replacement = (string) ($diff['replacement_html'] ?? '');
        if ($op === 'replace') {
            if ($replacement === '') {
                continue;
            }
            $node = seojuice_parse_html_fragment_with_marker($dom, $replacement, $id);
            if ($node) {
                $target->parentNode->replaceChild($node, $target);
                $applied[] = $id;
            }
        } elseif ($op === 'insert_before') {
            $node = seojuice_parse_html_fragment_with_marker($dom, $replacement, $id);
            if ($node) {
                $target->parentNode->insertBefore($node, $target);
                $applied[] = $id;
            }
        } elseif ($op === 'insert_after') {
            $node = seojuice_parse_html_fragment_with_marker($dom, $replacement, $id);
            if ($node) {
                $target->parentNode->insertBefore($node, $target->nextSibling);
                $applied[] = $id;
            }
        } elseif ($op === 'delete') {
            $comment = $dom->createComment(' seojuice-diff-id=' . $id . ' deleted ');
            $target->parentNode->replaceChild($comment, $target);
            $applied[] = $id;
        }
    }

    // No diff matched: return the body byte-for-byte. Re-serializing the
    // DOMDocument normalizes HTML entities (&mdash; -> -, &nbsp; -> nbsp, bare
    // & -> &amp;) across the WHOLE body, so a no-op apply would otherwise mutate
    // untargeted content (and builder-stored markup) on every render. Skip
    // non-destructively when we changed nothing.
    if (empty($applied)) {
        return $html;
    }

    $out = '';
    foreach ($root->childNodes as $c) {
        $out .= $dom->saveHTML($c);
    }
    $out = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $out);
    return $out;
}




function seojuice_locate_diff_target(DOMDocument $dom, DOMElement $root, string $selector, string $original_text): ?DOMElement {
    $xpath = new DOMXPath($dom);
    if ($selector === '' && $original_text !== '') {
        // Text-anchor mode: accept only an element whose whole text equals the anchor.
        $norm = static function (string $t): string {
            return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $t)), 'UTF-8');
        };
        $want = $norm($original_text);
        $hits = array();
        foreach ($xpath->query('.//*', $root) as $el) {
            if (!($el instanceof DOMElement) || $el->hasAttribute('data-seojuice-cs')) { continue; }
            if ($norm($el->textContent) !== $want) { continue; }
            $inner = false;
            foreach ($el->childNodes as $c) {
                if ($c instanceof DOMElement && !$c->hasAttribute('data-seojuice-cs') && $norm($c->textContent) === $want) { $inner = true; break; }
            }
            if (!$inner) { $hits[] = $el; }
        }
        return count($hits) === 1 ? $hits[0] : null;
    }
    $xp = seojuice_css_to_xpath($selector);
    if ($xp !== '') {
        $nodes = $xpath->query($xp, $root);
        if ($nodes && $nodes->length > 0) {
            $cand = $nodes->item(0);
            if ($cand instanceof DOMElement && !$cand->hasAttribute('data-seojuice-cs')) {
                if ($original_text === '' || stripos($cand->textContent, $original_text) !== false) {
                    return $cand;
                }
            }
        }
    }
    if ($original_text !== '') {
        foreach ($xpath->query('.//*', $root) as $el) {
            if (!($el instanceof DOMElement) || $el->hasAttribute('data-seojuice-cs')) { continue; }
            if (stripos($el->textContent, $original_text) !== false) {
                $childCarries = false;
                foreach ($el->childNodes as $c) {
                    if ($c instanceof DOMElement && stripos($c->textContent, $original_text) !== false) { $childCarries = true; break; }
                }
                if (!$childCarries) { return $el; }
            }
        }
    }
    return null;
}

// Returns array('applied'=>bool, 'content'=>string, 'before'=>array|null)
// before = array('op'=>..., 'before_html'=>..., 'anchor'=>array|null).
function seojuice_apply_content_diff(string $content, int $cs_id, array $payload): array {
    $selector  = isset($payload['location_dom']) ? (string) $payload['location_dom'] : '';
    $original  = isset($payload['original_text']) ? (string) $payload['original_text'] : '';
    $operation = isset($payload['operation']) ? (string) $payload['operation'] : '';
    $text      = isset($payload['text']) ? (string) $payload['text'] : '';
    $op = ($operation === 'rewrite') ? 'replace' : $operation;
    if (!in_array($op, array('replace', 'insert_before', 'insert_after', 'delete'), true)) {
        return array('applied' => false, 'content' => $content, 'before' => null);
    }
    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8" ?><div id="seojuice-root">' . $content . '</div>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    $root = $dom->getElementById('seojuice-root');
    if (!$root) { return array('applied' => false, 'content' => $content, 'before' => null); }
    $target = seojuice_locate_diff_target($dom, $root, $selector, $original);
    if (!$target) { return array('applied' => false, 'content' => $content, 'before' => null); }

    $before = array('op' => $op, 'before_html' => null, 'anchor' => null);

    if ($op === 'replace') {
        $inner = '';
        foreach ($target->childNodes as $c) { $inner .= $dom->saveHTML($c); }
        $before['before_html'] = $inner;
        while ($target->firstChild) { $target->removeChild($target->firstChild); }
        $target->setAttribute('data-seojuice-cs', (string) $cs_id);
        // import replacement fragment children into the target
        $tmp = new DOMDocument();
        $p2 = libxml_use_internal_errors(true);
        $tmp->loadHTML('<?xml encoding="UTF-8" ?><div id="f">' . $text . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors(); libxml_use_internal_errors($p2);
        $w = $tmp->getElementById('f');
        if ($w && $w->childNodes->length > 0) {
            foreach (iterator_to_array($w->childNodes) as $ch) { $target->appendChild($dom->importNode($ch, true)); }
        } else {
            $target->appendChild($dom->createTextNode($text));
        }
        $before['wrote_text'] = $target->textContent;
    } elseif ($op === 'insert_before' || $op === 'insert_after') {
        $node = seojuice_parse_html_fragment_with_marker($dom, $text, $cs_id);
        if (!$node) { return array('applied' => false, 'content' => $content, 'before' => null); }
        if ($node instanceof DOMElement) {
            $node->removeAttribute('data-seojuice-diff-id');
            $node->setAttribute('data-seojuice-cs', (string) $cs_id);
        }
        $before['wrote_text'] = $node->textContent;
        if ($op === 'insert_before') { $target->parentNode->insertBefore($node, $target); }
        else { $target->parentNode->insertBefore($node, $target->nextSibling); }
    } elseif ($op === 'delete') {
        $before['before_html'] = $dom->saveHTML($target);
        $before['anchor'] = array(
            'parent_tag' => $target->parentNode instanceof DOMElement ? $target->parentNode->nodeName : 'div',
            'sibling_index' => seojuice_element_index($target),
        );
        $comment = $dom->createComment(' seojuice-cs=' . $cs_id . ' deleted ');
        $target->parentNode->replaceChild($comment, $target);
    }

    $out = '';
    foreach ($root->childNodes as $c) { $out .= $dom->saveHTML($c); }
    $out = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $out);
    return array('applied' => true, 'content' => $out, 'before' => $before);
}

// Allowlist of attributes the spine may set via attribute_set. These are the safe
// accessibility attributes the Django adapter emits; anything else is rejected so a
// compromised/buggy spine can never set arbitrary attributes (e.g. style, onclick).
const SEOJUICE_ATTR_SET_ALLOWLIST = array('aria-label', 'aria-labelledby', 'role', 'lang', 'title');

// seojuice_xpath_literal() lives in includes/footprint.php (loaded at the top of
// this file) so uninstall.php — which loads only that file — can use it too.

// Set a single allowlisted attribute on the element identified by element_id in the
// post body. Mirrors seojuice_apply_content_diff's DOM dance. Tracks via the backup
// map only -- NEVER a data-seojuice-cs marker, which footprint.php:82 would treat as a
// signal to delete the whole element on /remove-all.
// Returns array('applied'=>bool, 'content'=>string, 'backup'=>array|null).
function seojuice_apply_attribute_set(string $content, int $cs_id, array $payload): array {
    $element_id = isset($payload['element_id']) ? (string) $payload['element_id'] : '';
    $attribute  = isset($payload['attribute_name']) ? (string) $payload['attribute_name'] : '';
    $value      = isset($payload['attribute_value']) ? sanitize_text_field($payload['attribute_value']) : '';
    if ($element_id === '' || !in_array($attribute, SEOJUICE_ATTR_SET_ALLOWLIST, true)) {
        return array('applied' => false, 'content' => $content, 'backup' => null);
    }
    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8" ?><div id="seojuice-root">' . $content . '</div>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    $root = $dom->getElementById('seojuice-root');
    if (!$root) { return array('applied' => false, 'content' => $content, 'backup' => null); }
    // Direct XPath -- seojuice_css_to_xpath rejects #id selectors (seojuice.php:2009).
    $xpath = new DOMXPath($dom);
    $nodes = $xpath->query('//*[@id=' . seojuice_xpath_literal($element_id) . ']', $root);
    $target = ($nodes && $nodes->length > 0) ? $nodes->item(0) : null;
    if (!($target instanceof DOMElement)) {
        return array('applied' => false, 'content' => $content, 'backup' => null);
    }
    $prior_present = $target->hasAttribute($attribute);
    $prior_value   = $prior_present ? $target->getAttribute($attribute) : '';
    if ($prior_present && $prior_value === $value) {
        return array('applied' => false, 'content' => $content, 'backup' => null);
    }
    $target->setAttribute($attribute, $value);
    $out = '';
    foreach ($root->childNodes as $c) { $out .= $dom->saveHTML($c); }
    $out = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $out);
    $backup = array(
        'element_id'     => $element_id,
        'attribute_name' => $attribute,
        'prior_value'    => $prior_value,
        'prior_present'  => $prior_present,
    );
    return array('applied' => true, 'content' => $out, 'backup' => $backup);
}

// Record an attribute_set backup under the content post's `_seojuice_attr_backups`
// map keyed by cs id (same get/normalize/set idiom as `_seojuice_alt_backups`).
function seojuice_store_attr_backup(int $post_id, int $cs_id, array $backup): void {
    $backups = get_post_meta($post_id, '_seojuice_attr_backups', true);
    $backups = is_array($backups) ? $backups : array();
    $backups[(string) $cs_id] = $backup;
    seojuice_update_post_meta($post_id, '_seojuice_attr_backups', $backups);
}

// Apply a url_replace change: swap (or remove) an HTML attribute on every matching
// element in the post body. Mirrors seojuice_apply_content_diff's DOM dance.
//
// action='replace': sets $payload['attr'] to $payload['new_url'] on each element
//   whose current attribute value equals $payload['old_url']; tags the element with
//   data-seojuice-cs so revert (and /remove-all) can find it.
// action='unlink': removes the element and leaves an HTML comment marker
//   <!-- seojuice-cs=N deleted --> so seojuice_reinsert_deleted can restore it.
//
// Idempotency: elements already carrying data-seojuice-cs=N OR already bearing the
// new_url are skipped so a double-apply is a no-op.
//
// Returns array('applied'=>bool, 'content'=>string, 'before'=>array|null).
//   'before' contains {action, tag, attr, old_url, new_url} for 'replace', or
//   {action, tag, before_html} for 'unlink' — stored via seojuice_store_url_backup.
// Tags and attributes the url_replace op is permitted to touch.
// Anything outside these sets is rejected so a buggy/compromised spine cannot
// rewrite arbitrary attributes (e.g. onclick, style) or non-media elements.
const SEOJUICE_URL_REPLACE_TAG_ALLOWLIST  = array('a', 'img', 'source', 'video', 'audio', 'iframe', 'picture', 'link');
const SEOJUICE_URL_REPLACE_ATTR_ALLOWLIST = array('href', 'src', 'srcset');

function seojuice_apply_url_replace(string $content, int $cs_id, array $payload): array {
    $tag     = isset($payload['tag'])     ? strtolower((string) $payload['tag'])     : '';
    $attr    = isset($payload['attr'])    ? strtolower((string) $payload['attr'])    : '';
    $old_url = isset($payload['old_url']) ? (string) $payload['old_url'] : '';
    $new_url = isset($payload['new_url']) ? esc_url_raw($payload['new_url'])         : '';
    $action  = isset($payload['action']) && $payload['action'] === 'unlink' ? 'unlink' : 'replace';

    // Reject disallowed tags or attributes before touching the DOM.
    if (!in_array($tag, SEOJUICE_URL_REPLACE_TAG_ALLOWLIST, true)
            || !in_array($attr, SEOJUICE_URL_REPLACE_ATTR_ALLOWLIST, true)) {
        return array('applied' => false, 'content' => $content, 'before' => null);
    }

    if ($tag === '' || ($action === 'replace' && ($attr === '' || $old_url === '' || $new_url === ''))
            || ($action === 'unlink' && ($attr === '' || $old_url === ''))) {
        return array('applied' => false, 'content' => $content, 'before' => null);
    }

    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML(
        '<?xml encoding="UTF-8" ?><div id="seojuice-root">' . $content . '</div>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    $root = $dom->getElementById('seojuice-root');
    if (!$root) { return array('applied' => false, 'content' => $content, 'before' => null); }

    $cs_str   = (string) $cs_id;
    $changed  = 0;
    $before   = null;

    foreach (iterator_to_array($root->getElementsByTagName($tag)) as $el) {
        if (!($el instanceof DOMElement)) { continue; }
        // Idempotency: skip if this changeset was already applied to the element.
        if ($el->getAttribute('data-seojuice-cs') === $cs_str) { continue; }
        // Only touch elements whose attribute currently holds the old URL.
        if ($el->getAttribute($attr) !== $old_url) { continue; }

        if ($action === 'replace') {
            if ($before === null) {
                $before = array('action' => 'replace', 'tag' => $tag, 'attr' => $attr,
                                'old_url' => $old_url, 'new_url' => $new_url);
            }
            $el->setAttribute($attr, $new_url);
            $el->setAttribute('data-seojuice-cs', $cs_str);
            $changed++;
        } else {
            // action === 'unlink': capture EACH matched element's HTML in document
            // order so revert/cleanup can reinsert every occurrence, not just the first.
            if ($before === null) {
                $before = array('action' => 'unlink', 'tag' => $tag, 'attr' => $attr,
                                'before_htmls' => array());
            }
            $before['before_htmls'][] = $dom->saveHTML($el);
            $comment = $dom->createComment(' seojuice-cs=' . $cs_str . ' deleted ');
            $el->parentNode->replaceChild($comment, $el);
            $changed++;
        }
    }

    if ($changed === 0) {
        return array('applied' => false, 'content' => $content, 'before' => null);
    }

    $out = '';
    foreach ($root->childNodes as $c) { $out .= $dom->saveHTML($c); }
    $out = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $out);
    return array('applied' => true, 'content' => $out, 'before' => $before);
}

// Store a url_replace backup under the content post's `_seojuice_url_backups` meta
// keyed by cs_id, using the same get/normalize/set idiom as `_seojuice_attr_backups`.
function seojuice_store_url_backup(int $post_id, int $cs_id, array $backup): void {
    $backups = get_post_meta($post_id, '_seojuice_url_backups', true);
    $backups = is_array($backups) ? $backups : array();
    $backups[(string) $cs_id] = $backup;
    seojuice_update_post_meta($post_id, '_seojuice_url_backups', $backups);
}

// Revert a single url_replace changeset:
//   action='replace': find element by data-seojuice-cs, restore old attribute, remove marker.
//   action='unlink':  find the <!-- seojuice-cs=N deleted --> comment, reinsert before_html.
// Returns true if a backup existed and was processed.
function seojuice_restore_url_backup(int $post_id, int $cs_id, ?string &$outcome = null): bool {
    $outcome = null;
    $backups = get_post_meta($post_id, '_seojuice_url_backups', true);
    $backups = is_array($backups) ? $backups : array();
    $key = (string) $cs_id;
    if (!isset($backups[$key]) || !is_array($backups[$key])) {
        return false;
    }
    $b      = $backups[$key];
    $action = isset($b['action']) ? (string) $b['action'] : 'replace';
    $post   = get_post($post_id);
    if (!$post) { return false; }
    $content = $post->post_content;
    $new_content = $content;

    if ($action === 'replace') {
        $attr    = isset($b['attr'])    ? (string) $b['attr']    : '';
        $old_url = isset($b['old_url']) ? (string) $b['old_url'] : '';
        $new_url = isset($b['new_url']) ? (string) $b['new_url'] : '';
        $marker  = 'data-seojuice-cs="' . $cs_id . '"';
        if ($attr !== '' && $old_url !== '' && strpos($content, $marker) !== false) {
            $dom = new DOMDocument();
            $prev = libxml_use_internal_errors(true);
            $dom->loadHTML(
                '<?xml encoding="UTF-8" ?><div id="seojuice-rm-root">' . $content . '</div>',
                LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
            );
            libxml_clear_errors(); libxml_use_internal_errors($prev);
            $root = $dom->getElementById('seojuice-rm-root');
            if ($root) {
                $xpath = new DOMXPath($dom);
                $nodes = $xpath->query('//*[@data-seojuice-cs="' . $cs_id . '"]', $root);
                foreach (iterator_to_array($nodes) as $el) {
                    if (!($el instanceof DOMElement)) { continue; }
                    // Drift check: if the attribute no longer holds the value we wrote, skip.
                    // The client's value stays; only our marker is removed so the sweep finds nothing.
                    if ($new_url !== '' && $el->getAttribute($attr) !== $new_url) {
                        $el->removeAttribute('data-seojuice-cs');
                        $outcome = 'drift_kept';
                        continue;
                    }
                    if ($outcome === null) { $outcome = 'restored'; }
                    $el->setAttribute($attr, $old_url);
                    $el->removeAttribute('data-seojuice-cs');
                }
                $out = '';
                foreach ($root->childNodes as $c) { $out .= $dom->saveHTML($c); }
                $new_content = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $out);
            }
        }
    } else {
        // action === 'unlink': find every comment marker and reinsert all elements.
        $needle = 'seojuice-cs=' . $cs_id . ' deleted';
        // Backward-compat: 2.7.0 backups store a single 'before_html' string;
        // 2.7.1+ store an ordered 'before_htmls' array. Resolve to a list.
        if (!empty($b['before_htmls']) && is_array($b['before_htmls'])) {
            $htmls = $b['before_htmls'];
        } elseif (!empty($b['before_html']) && is_string($b['before_html'])) {
            $htmls = array($b['before_html']);
        } else {
            $htmls = array();
        }
        if (strpos($content, $needle) !== false && !empty($htmls)) {
            $dom = new DOMDocument();
            $prev = libxml_use_internal_errors(true);
            $dom->loadHTML(
                '<?xml encoding="UTF-8" ?><div id="seojuice-rm-root">' . $content . '</div>',
                LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
            );
            libxml_clear_errors(); libxml_use_internal_errors($prev);
            $root = $dom->getElementById('seojuice-rm-root');
            if ($root) {
                $xpath = new DOMXPath($dom);
                $comments = $xpath->query('//comment()[contains(., "' . $needle . '")]', $root);
                // Snapshot comment nodes into a PHP array BEFORE mutating the DOM —
                // replacing a node mutates the live DOMNodeList and corrupts iteration.
                $comment_nodes = ($comments && $comments->length > 0)
                    ? iterator_to_array($comments, false)
                    : array();
                $pairs = min(count($comment_nodes), count($htmls));
                if ($pairs > 0) { $outcome = 'restored'; }
                for ($i = 0; $i < $pairs; $i++) {
                    $marker_node = $comment_nodes[$i];
                    $tmp = new DOMDocument();
                    $p2  = libxml_use_internal_errors(true);
                    $tmp->loadHTML(
                        '<?xml encoding="UTF-8" ?><div id="f">' . $htmls[$i] . '</div>',
                        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
                    );
                    libxml_clear_errors(); libxml_use_internal_errors($p2);
                    $w = $tmp->getElementById('f');
                    if ($w && $w->firstChild) {
                        $marker_node->parentNode->replaceChild(
                            $dom->importNode($w->firstChild, true),
                            $marker_node
                        );
                    } else {
                        $marker_node->parentNode->removeChild($marker_node);
                    }
                }
                $out = '';
                foreach ($root->childNodes as $c) { $out .= $dom->saveHTML($c); }
                $new_content = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $out);
            }
        }
    }

    if ($new_content !== $content) {
        if (seojuice_save_would_strip_content((string) $content)) {
            $outcome = 'blocked';
            return false;
        }
        seojuice_update_post(array('ID' => $post_id, 'post_content' => $new_content));
    }

    unset($backups[$key]);
    if (empty($backups)) {
        delete_post_meta($post_id, '_seojuice_url_backups');
    } else {
        seojuice_update_post_meta($post_id, '_seojuice_url_backups', $backups);
    }
    seojuice_drop_persisted($post_id, $cs_id);
    return true;
}

// ELEMENT-only sibling index (ignores comment/text/whitespace nodes - needed for
// Gutenberg post_content where block comments + whitespace are sibling nodes).
function seojuice_element_index(DOMNode $node): int {
    $i = 0; $sib = $node->previousSibling;
    while ($sib) { if ($sib->nodeType === XML_ELEMENT_NODE) { $i++; } $sib = $sib->previousSibling; }
    return $i;
}

function seojuice_store_backup(int $post_id, int $cs_id, array $before): void {
    $raw = get_post_meta($post_id, '_seojuice_backups', true);
    $map = is_string($raw) && $raw !== '' ? json_decode($raw, true) : array();
    if (!is_array($map)) {
        $map = array();
    }
    $map[(string) $cs_id] = $before;
    seojuice_update_post_meta($post_id, '_seojuice_backups', wp_json_encode($map));
}

function seojuice_get_backup(int $post_id, int $cs_id) {
    $raw = get_post_meta($post_id, '_seojuice_backups', true);
    $map = is_string($raw) && $raw !== '' ? json_decode($raw, true) : array();
    return is_array($map) && isset($map[(string) $cs_id]) ? $map[(string) $cs_id] : null;
}

function seojuice_insert_tagged_link(string $content, string $url, string $keyword, int $cs_id): string {
    if ($url === '' || $keyword === '' || stripos($content, $keyword) === false) {
        return $content;
    }
    $anchor = '<a href="' . esc_url($url) . '" class="seojuice-link" '
            . 'data-seojuice-cs="' . $cs_id . '">' . esc_html($keyword) . '</a>';
    // Whole-word, case-insensitive, first occurrence only.
    $pattern = '/\b' . preg_quote($keyword, '/') . '\b/iu';

    // Tokenize the post_content so the keyword is only ever linked inside
    // VISIBLE plain text. Page builders store grammar in regions the regex
    // must never write into: HTML tags + attributes (<img alt="keyword">),
    // HTML/block-editor comments (<!-- wp:... "keyword" -->), shortcodes
    // ([et_pb_text title="keyword"]), and existing anchors (no nested <a>).
    // A naive preg_replace on the raw string matches the FIRST occurrence
    // anywhere -- including inside those regions -- and corrupts builder
    // markup. We split into "protected" vs "text" segments and replace only
    // in the first text segment that has a whole-word match.
    $segments = seojuice_split_linkable_segments($content);
    foreach ($segments as $i => $seg) {
        if ($seg['protected']) {
            continue;
        }
        if (preg_match($pattern, $seg['text'])) {
            $segments[$i]['text'] = preg_replace_callback($pattern, static function () use ($anchor) { return $anchor; }, $seg['text'], 1);
            $out = '';
            foreach ($segments as $s) {
                $out .= $s['text'];
            }
            return $out;
        }
    }

    // The only occurrences were inside protected regions: skip
    // non-destructively rather than corrupt the builder grammar.
    return $content;
}

/**
 * Split content into ordered segments flagged protected/text. Protected
 * segments (returned verbatim, never linked into) are: HTML tags + comments
 * (anything <...>), shortcodes ([...]), and the full span of an existing
 * <a ...>...</a> element (so we never nest anchors). Everything else is
 * VISIBLE plain text eligible for a single keyword link.
 *
 * @return array<int, array{protected: bool, text: string}>
 */
function seojuice_split_linkable_segments(string $content): array {
    $segments = array();
    $len = strlen($content);
    $buf = '';
    $i = 0;
    while ($i < $len) {
        $ch = $content[$i];

        // HTML tag or comment: <...> (comments and CDATA may contain '>').
        if ($ch === '<') {
            if ($buf !== '') {
                $segments[] = array('protected' => false, 'text' => $buf);
                $buf = '';
            }
            if (substr($content, $i, 4) === '<!--') {
                $end = strpos($content, '-->', $i);
                $stop = ($end === false) ? $len : $end + 3;
            } else {
                $end = strpos($content, '>', $i);
                $stop = ($end === false) ? $len : $end + 1;
            }
            $tag = substr($content, $i, $stop - $i);

            // Existing anchor: protect the WHOLE element (open tag, inner, close)
            // so no link is nested inside it.
            if (preg_match('/^<a(\s|>)/i', $tag)) {
                $close = stripos($content, '</a>', $stop);
                if ($close !== false) {
                    $stop = $close + 4;
                    $tag = substr($content, $i, $stop - $i);
                }
            }
            $segments[] = array('protected' => true, 'text' => $tag);
            $i = $stop;
            continue;
        }

        // Shortcode: [...] (single bracket pair, no nested brackets).
        if ($ch === '[') {
            $end = strpos($content, ']', $i);
            if ($end !== false) {
                if ($buf !== '') {
                    $segments[] = array('protected' => false, 'text' => $buf);
                    $buf = '';
                }
                $stop = $end + 1;
                $segments[] = array('protected' => true, 'text' => substr($content, $i, $stop - $i));
                $i = $stop;
                continue;
            }
        }

        $buf .= $ch;
        $i++;
    }
    if ($buf !== '') {
        $segments[] = array('protected' => false, 'text' => $buf);
    }
    return $segments;
}

// Normalise an image URL for alt matching: drop scheme and query/fragment, map a
// Jetpack `i{0-3}.wp.com/{host}/` URL to `{host}/`, strip the `-{W}x{H}` and
// `-scaled` suffix before the extension.
function seojuice_alt_url_key(string $url): string {
    $u = trim($url);
    $u = preg_replace('~^[a-z][a-z0-9+.\-]*:~i', '', $u);
    $u = preg_replace('~^//~', '', $u);
    $u = preg_replace('~[?#].*$~', '', $u);
    $u = preg_replace('~^i[0-3]\.wp\.com/~i', '', $u);
    $u = preg_replace('~(-scaled)?(-\d+x\d+)?(\.[A-Za-z0-9]+)$~', '$3', $u);
    return $u;
}

// Fill empty/short (<5 chars after trim) alt on every <img> in $content whose
// URL matches $image_url. With $override (customer alt) the 5-char keep is
// skipped and $alt may be '' (decorative). Tag-level edit only: bytes outside the
// edited tags are untouched. Returns content, backup items, filled and matched counts.
function seojuice_fill_inline_alt(string $content, string $image_url, string $alt, bool $override = false): array {
    $out = array('content' => $content, 'items' => array(), 'filled' => 0, 'matched' => 0);
    $key = seojuice_alt_url_key($image_url);
    if ($key === '' || ($alt === '' && !$override) || !class_exists('WP_HTML_Tag_Processor')) {
        return $out;
    }
    $tp = new WP_HTML_Tag_Processor($content);
    $seen = array(); // raw match string => copies seen so far
    while ($tp->next_tag('img')) {
        $matched = null;
        foreach (seojuice_img_url_pairs($tp) as $pair) {
            if (seojuice_alt_url_key($pair[1]) === $key) { $matched = $pair; break; }
        }
        if ($matched === null) { continue; }
        $out['matched']++;
        $match_str = $matched[0] . ':' . $matched[1];
        $idx = $seen[$match_str] ?? 0;
        $seen[$match_str] = $idx + 1;
        list($present, $cur) = seojuice_img_alt_state($tp);
        if ($override) {
            if ($present && $cur === $alt) { continue; }
        } elseif ($present && mb_strlen(trim($cur)) >= 5) { continue; }
        $out['items'][] = array(
            'match'         => $match_str,
            'index'         => $idx,
            'prior_present' => $present,
            'prior_value'   => $cur,
            'wrote_value'   => $alt,
        );
        $tp->set_attribute('alt', $alt);
        $out['filled']++;
    }
    if ($out['filled'] > 0) {
        $out['content'] = $tp->get_updated_html();
    }
    return $out;
}

// Resolve the attachment for the same image, for the secondary attachment-meta
// write. Exact match first; otherwise accept a candidate only when the URL's
// basename equals the attached file, original_image or a size file.
function seojuice_resolve_alt_attachment(string $url): int {
    $id = (int) attachment_url_to_postid($url);
    if ($id) { return $id; }
    $clean = preg_replace('~[?#].*$~', '', $url);
    $base  = basename($clean);
    $orig  = preg_replace('~(-scaled)?(-\d+x\d+)?(\.[A-Za-z0-9]+)$~', '$3', $clean);
    $dot   = strrpos($orig, '.');
    $cands = array($orig);
    if ($dot !== false) {
        $cands[] = substr($orig, 0, $dot) . '-scaled' . substr($orig, $dot);
    }
    foreach ($cands as $cand) {
        $cid = (int) attachment_url_to_postid($cand);
        if (!$cid) { continue; }
        $files = array();
        $af = get_post_meta($cid, '_wp_attached_file', true);
        if (is_string($af) && $af !== '') { $files[] = basename($af); }
        $meta = function_exists('wp_get_attachment_metadata') ? wp_get_attachment_metadata($cid) : false;
        if (is_array($meta)) {
            if (!empty($meta['original_image'])) { $files[] = basename((string) $meta['original_image']); }
            if (!empty($meta['sizes']) && is_array($meta['sizes'])) {
                foreach ($meta['sizes'] as $sz) {
                    if (is_array($sz) && !empty($sz['file'])) { $files[] = basename((string) $sz['file']); }
                }
            }
        }
        if (in_array($base, $files, true)) { return $cid; }
    }
    return 0;
}

// Alt-text op, in memory only. Returns array(result, content, items). Nothing is
// written to the database here: the caller saves $content first and only then
// calls seojuice_commit_inline_alt(), so a failed save leaves no backup and no
// attachment change.
function seojuice_apply_inline_alt(string $content, string $url, string $alt, bool $override = false): array {
    $fill = seojuice_fill_inline_alt($content, $url, $alt, $override);
    if ($fill['filled'] < 1) {
        return array('result' => $fill['matched'] > 0 ? 'already_has_alt' : 'image_not_in_post',
                     'content' => $content, 'items' => array());
    }
    return array('result' => 'applied', 'content' => $fill['content'], 'items' => $fill['items']);
}

// Persist the inline backup entry and, as the secondary step, write attachment
// meta (only when the attachment resolves and its own alt is empty/short).
function seojuice_commit_inline_alt(int $post_id, int $cs_id, string $url, string $alt, array $items, bool $override = false): void {
    $entry = array('kind' => 'inline', 'items' => $items);
    $att_id = seojuice_resolve_alt_attachment($url);
    if ($att_id) {
        $prior = (string) get_post_meta($att_id, '_wp_attachment_image_alt', true);
        if ($override ? $prior !== $alt : mb_strlen(trim($prior)) < 5) {
            $entry['attachment'] = array('att_id' => $att_id, 'prior_alt' => $prior, 'wrote_alt' => $alt);
            seojuice_update_post_meta($att_id, '_wp_attachment_image_alt', $alt);
        }
    }
    $backups = get_post_meta($post_id, '_seojuice_alt_backups', true);
    $backups = is_array($backups) ? $backups : array();
    $backups[(string) $cs_id] = $entry;
    seojuice_update_post_meta($post_id, '_seojuice_alt_backups', $backups);
}

// ---------------------------------------------------------------------------
// headline: change the page heading (H1) without moving the search title.
// ---------------------------------------------------------------------------

// Comparison form of a heading: tags stripped, entities decoded, typographic
// quotes/dashes folded to ASCII, whitespace collapsed.
function seojuice_headline_norm($s): string {
    $s = html_entity_decode(wp_strip_all_tags((string) $s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = strtr($s, array(
        "\u{2018}" => "'", "\u{2019}" => "'", "\u{201B}" => "'", "\u{2032}" => "'",
        "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{2033}" => '"',
        "\u{2013}" => '-', "\u{2014}" => '-', "\u{2026}" => '...', "\u{00A0}" => ' ',
    ));
    return trim((string) preg_replace('/\s+/u', ' ', $s));
}

// Parses a body into a wrapper element; null on failure.
function seojuice_headline_parse(string $content): ?array {
    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8" ?><div id="seojuice-root">' . $content . '</div>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    $root = $dom->getElementById('seojuice-root');
    return $root ? array($dom, $root) : null;
}

function seojuice_elementor_has_h1($nodes, array $wanted): bool {
    if (!is_array($nodes)) { return false; }
    foreach ($nodes as $n) {
        if (!is_array($n)) { continue; }
        if (($n['widgetType'] ?? '') === 'heading'
            && strtolower((string) ($n['settings']['header_size'] ?? '')) === 'h1'
            && isset($wanted[seojuice_headline_norm($n['settings']['title'] ?? '')])) {
            return true;
        }
        if (!empty($n['elements']) && seojuice_elementor_has_h1($n['elements'], $wanted)) { return true; }
    }
    return false;
}

// True when a page builder owns the visible H1: writing post_title there would rename
// menus and leave the heading unchanged.
function seojuice_headline_in_builder(int $post_id, string $content, array $wanted): bool {
    if (get_post_meta($post_id, '_fl_builder_enabled', true)) { return true; }
    $el = get_post_meta($post_id, '_elementor_data', true);
    if (is_string($el) && $el !== '') { $el = json_decode($el, true); }
    if (seojuice_elementor_has_h1($el, $wanted)) { return true; }
    if (strpos($content, '[vc_custom_heading') !== false
        && preg_match_all('/\[vc_custom_heading\b([^\]]*)\]/', $content, $sc)) {
        foreach ($sc[1] as $attrs) {
            if (!preg_match_all('/(\w+)\s*=\s*"([^"]*)"/', $attrs, $kv, PREG_SET_ORDER)) { continue; }
            $a = array();
            foreach ($kv as $pair) { $a[$pair[1]] = $pair[2]; }
            $fc = urldecode($a['font_container'] ?? '');
            if (preg_match('/(^|\|)tag:h1(\||$)/i', $fc) && isset($wanted[seojuice_headline_norm(urldecode($a['text'] ?? ''))])) {
                return true;
            }
        }
    }
    return false;
}

// Content <h1> elements whose text matches $wanted: array('count' => n, 'text' => raw text
// of the single match, 'targetable' => the diff engine would edit that very element).
function seojuice_headline_content_h1(string $content, array $wanted): array {
    $out = array('count' => 0, 'text' => '', 'targetable' => false);
    $parsed = seojuice_headline_parse($content);
    if (!$parsed) { return $out; }
    list($dom, $root) = $parsed;
    $match = null;
    foreach ($dom->getElementsByTagName('h1') as $h) {
        if (isset($wanted[seojuice_headline_norm($h->textContent)])) { $out['count']++; $match = $h; }
    }
    if ($out['count'] !== 1) { return $out; }
    $out['text'] = $match->textContent;
    $t = seojuice_locate_diff_target($dom, $root, 'h1', $out['text']);
    for ($n = $t; $n instanceof DOMNode; $n = $n->parentNode) {
        if ($n->isSameNode($match)) { $out['targetable'] = true; break; }
    }
    return $out;
}

// Raw text the page shows as its H1: the single content <h1>, else raw post_title.
// Never get_the_title(), which wptexturize alters.
function seojuice_read_h1_raw($post): string {
    $parsed = seojuice_headline_parse((string) $post->post_content);
    if ($parsed) {
        $h1s = $parsed[0]->getElementsByTagName('h1');
        if ($h1s->length === 1) { return trim((string) $h1s->item(0)->textContent); }
    }
    return (string) $post->post_title;
}

function seojuice_default_title_template(string $key, string $post_type): string {
    $pt = $post_type !== '' ? $post_type : 'post';
    if ($key === '_yoast_wpseo_title') {
        $o = get_option('wpseo_titles', array());
        $t = is_array($o) && isset($o['title-' . $pt]) ? (string) $o['title-' . $pt] : '';
        return $t !== '' ? $t : '%%title%% %%page%% %%sep%% %%sitename%%';
    }
    if ($key === 'rank_math_title') {
        $o = get_option('rank_math_titles', array());
        $t = is_array($o) && isset($o['pt_' . $pt . '_title']) ? (string) $o['pt_' . $pt . '_title'] : '';
        return $t !== '' ? $t : '%title% %sep% %sitename%';
    }
    $o = get_option('seopress_titles_option_name', array());
    $t = is_array($o) && isset($o['seopress_titles_single_titles'][$pt]['title'])
        ? (string) $o['seopress_titles_single_titles'][$pt]['title'] : '';
    return $t !== '' ? $t : '%%post_title%% - %%sitetitle%%';
}

// Pin values to hold the search title steady across a post_title write: key => value
// to store. A value equal to the live one means no pin is needed (or one already holds).
function seojuice_headline_pin_values(int $post_id, string $mode, string $old_title, string $post_type): array {
    $vars = array('%%title%%', '%title%', '%%post_title%%');
    $out = array();
    if ($mode === 'core') {
        $cur = (string) get_post_meta($post_id, SEOJUICE_PIN_KEY, true);
        $own = (string) get_post_meta($post_id, SEOJUICE_OWN_TITLE_KEY, true);
        // An earlier pin already holds the pre-heading title; an approved search title
        // overrides the whole <title>, so the pin is not needed while it is live.
        $out[SEOJUICE_PIN_KEY] = ($cur !== '' || $own !== '') ? $cur : $old_title;
        return $out;
    }
    foreach (seojuice_active_seo_title_keys() as $key) {
        $cur = (string) get_post_meta($post_id, $key, true);
        $tpl = $cur !== '' ? $cur : seojuice_default_title_template($key, $post_type);
        $has = false;
        foreach ($vars as $v) { if (strpos($tpl, $v) !== false) { $has = true; break; } }
        $out[$key] = $has ? str_replace($vars, $old_title, $tpl) : $cur;
    }
    return $out;
}

// Applies one `headline` change. Returns array('result', 'reason', 'target', 'content',
// 'content_dirty'). Resolution order: page builder, single content <h1>, raw post_title.
function seojuice_apply_headline(int $post_id, string $content, int $cs_id, array $payload, bool $save_unsafe): array {
    $res = array('result' => 'skipped', 'reason' => '', 'target' => '', 'content' => $content, 'content_dirty' => false);
    $new = isset($payload['h1']) && is_string($payload['h1']) ? sanitize_text_field($payload['h1']) : '';
    $wanted = array();
    foreach (array('expected_h1', 'crawled_h1') as $k) {
        $n = isset($payload[$k]) && is_string($payload[$k]) ? seojuice_headline_norm($payload[$k]) : '';
        if ($n !== '') { $wanted[$n] = true; }
    }
    if ($new === '' || !$wanted) { $res['reason'] = 'invalid_payload'; return $res; }
    if (seojuice_headline_in_builder($post_id, $content, $wanted)) { $res['reason'] = 'h1_in_page_builder'; return $res; }

    $h1 = seojuice_headline_content_h1($content, $wanted);
    if ($h1['count'] === 1) {
        if (!$h1['targetable']) { $res['reason'] = 'unlocatable'; return $res; }
        if ($save_unsafe) { $res['reason'] = 'content_unsafe_to_save'; return $res; }
        $d = seojuice_apply_content_diff($content, $cs_id, array(
            'location_dom' => 'h1', 'original_text' => $h1['text'], 'operation' => 'replace',
            'text' => htmlspecialchars($new, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ));
        if (!$d['applied']) { $res['reason'] = 'unlocatable'; return $res; }
        seojuice_record_content_diff_version($post_id, $cs_id, $d['before']);
        return array('result' => 'applied', 'reason' => '', 'target' => 'content_h1',
            'content' => $d['content'], 'content_dirty' => true);
    }
    $post = get_post($post_id);
    if ($h1['count'] > 1 || !$post || !isset($wanted[seojuice_headline_norm($post->post_title)])) {
        $res['reason'] = 'h1_not_found';
        return $res;
    }

    // A static posts page builds its <title> from single_post_title(), so no pin renders.
    $mode = seojuice_pin_capable();
    if ((int) get_option('page_for_posts', 0) === $post_id || $mode === 'unsupported') {
        $res['reason'] = 'title_would_change';
        return $res;
    }
    // wp_update_post re-saves the stored body through the save filters, so a body kses would strip must not be touched.
    if ($save_unsafe) { $res['reason'] = 'content_unsafe_to_save'; return $res; }
    $old_title = (string) $post->post_title;
    $pins = seojuice_headline_pin_values($post_id, $mode, $old_title, (string) ($post->post_type ?? 'post'));
    $before = array(); $wrote = array();
    foreach ($pins as $key => $value) {
        $present = metadata_exists('post', $post_id, $key);
        $cur = (string) get_post_meta($post_id, $key, true);
        $before[$key] = array('present' => $present, 'value' => $cur);
        if ($value !== $cur) { seojuice_update_post_meta($post_id, $key, $value); }
        $wrote[$key] = $value;
    }
    $updated = seojuice_update_post(array('ID' => $post_id, 'post_title' => $new), true);
    if (is_wp_error($updated) || !$updated) {
        foreach ($before as $key => $b) {
            if ($b['present']) { seojuice_update_post_meta($post_id, $key, $b['value']); }
            else { delete_post_meta($post_id, $key); }
        }
        $res['reason'] = 'update_failed';
        return $res;
    }
    $after = get_post($post_id);
    $wrote_title = $after ? (string) $after->post_title : $new;
    seojuice_record_field_version($post_id, $cs_id, 'post_title', $old_title, $wrote_title, $before, $wrote);
    $res['result'] = 'applied';
    $res['target'] = 'post_title';
    return $res;
}

function seojuice_rest_apply_changes($request) {
    $post_id = intval($request->get_param('id'));
    $request_website_id = seojuice_request_website_id($request);
    // P-1: scoped, not owned — content_patch's entire corpus is client-authored
    // pages, which never carry `_seojuice_published`.
    $owned = seojuice_get_scoped_post($post_id, $request_website_id);
    if ($owned instanceof WP_REST_Response) {
        return $owned;
    }

    // Stamp the owning website on first delivery so later requests are scoped to
    // it (tenant isolation on shared/multisite installs). Only sets it once.
    if ($request_website_id > 0
        && intval(get_post_meta($post_id, '_seojuice_website_id', true)) <= 0) {
        seojuice_update_post_meta($post_id, '_seojuice_website_id', $request_website_id);
    }

    $params = $request->get_json_params();
    $changes = isset($params['changes']) && is_array($params['changes'])
        ? $params['changes'] : array();

    $results      = array();
    $reasons      = array();
    $targets      = array();
    $persisted_ids = array();
    $alt_commits   = array();
    $content       = $owned->post_content;
    $content_dirty = false;
    // Judged once, on the body as the client left it: kses runs on every post_content
    // save (no current user), so a body it would strip is never saved by SEOJuice.
    $save_unsafe = null;
    $content_types = array('internal_link', 'alt_text', 'attribute_set', 'url_replace', 'content_diff');

    // Fetch current registry once so the idempotency guard is O(1) per change.
    $already_persisted = seojuice_get_persisted_ids($post_id);

    foreach ($changes as $change) {
        $cs_id   = isset($change['changeset_id']) ? intval($change['changeset_id']) : 0;
        $type    = isset($change['type']) ? (string) $change['type'] : '';
        $payload = isset($change['payload']) && is_array($change['payload'])
            ? $change['payload'] : array();

        if (!$cs_id || $type === '') {
            $results[(string) $cs_id] = 'skipped';
            $reasons[(string) $cs_id] = 'invalid_payload';
            continue;
        }

        // Idempotency guard: skip a change that is already in the persisted registry.
        if (in_array($cs_id, $already_persisted, true)) {
            $results[(string) $cs_id] = 'already_applied';
            $reasons[(string) $cs_id] = 'already_applied';
            continue;
        }

        if (in_array($type, $content_types, true)) {
            if ($save_unsafe === null) {
                $save_unsafe = seojuice_save_would_strip_content((string) $owned->post_content);
            }
            if ($save_unsafe) {
                $results[(string) $cs_id] = 'skipped';
                $reasons[(string) $cs_id] = 'content_unsafe_to_save';
                continue;
            }
        }

        if ($type === 'meta') {
            $wrote_meta = false;
            if (isset($payload['meta_description'])) {
                $meta = sanitize_text_field($payload['meta_description']);
                $keys = seojuice_active_seo_meta_keys('meta_description');
                $before = seojuice_capture_keys_before($post_id, $keys);
                $wrote_map = array();
                foreach ($keys as $k) {
                    seojuice_update_post_meta($post_id, $k, $meta);
                    $wrote_map[$k] = $meta;
                }
                seojuice_record_meta_version($post_id, intval($cs_id), $before, $meta, $wrote_map);
                $wrote_meta = true;
            }
            // Gate on an actual write, like the `og` branch below. Reporting
            // 'applied' for a payload that carried nothing also stamped a
            // _seojuice_persisted id, which made the spine's read-back and
            // verified_value claims describe a write that never happened.
            if ($wrote_meta) {
                $results[(string) $cs_id] = 'applied';
                $persisted_ids[]           = $cs_id;
            } else {
                $results[(string) $cs_id] = 'skipped';
                $reasons[(string) $cs_id] = 'invalid_payload';
            }
        } elseif ($type === 'internal_link') {
            $new = seojuice_insert_tagged_link(
                $content,
                isset($payload['url']) ? (string) $payload['url'] : '',
                isset($payload['keyword']) ? (string) $payload['keyword'] : '',
                $cs_id
            );
            if ($new !== $content) {
                seojuice_store_backup($post_id, $cs_id, array('content_inserted' => true));
                $content       = $new;
                $content_dirty = true;
                $results[(string) $cs_id] = 'applied';
                $persisted_ids[]           = $cs_id;
            } else {
                $results[(string) $cs_id] = 'skipped';
                $reasons[(string) $cs_id] = 'unlocatable';
            }
        } elseif ($type === 'register') {
            $results[(string) $cs_id] = 'applied';
            $persisted_ids[] = $cs_id;
        } elseif ($type === 'seo_title') {
            $new = isset($payload['title']) ? sanitize_text_field($payload['title']) : '';
            $mode = seojuice_pin_capable();
            $keys = $mode === 'core' ? array(SEOJUICE_OWN_TITLE_KEY) : seojuice_active_seo_title_keys();
            if ($new === '') {
                $results[(string) $cs_id] = 'skipped';
                $reasons[(string) $cs_id] = 'invalid_payload';
            } elseif (empty($keys)) {
                $results[(string) $cs_id] = 'skipped';
                $reasons[(string) $cs_id] = 'no_seo_plugin';
            } else {
                $before = array(); $wrote_map = array();
                foreach ($keys as $k) {
                    $before[$k] = array('present' => metadata_exists('post', $post_id, $k),
                                        'value' => (string) get_post_meta($post_id, $k, true));
                    seojuice_update_post_meta($post_id, $k, $new);
                    $wrote_map[$k] = $new;
                }
                seojuice_record_meta_version($post_id, intval($cs_id), $before, '', $wrote_map);
                $results[(string) $cs_id] = 'applied';
                $persisted_ids[] = $cs_id;
            }
        } elseif ($type === 'headline') {
            if ($save_unsafe === null) {
                $save_unsafe = seojuice_save_would_strip_content((string) $owned->post_content);
            }
            $res = seojuice_apply_headline($post_id, $content, $cs_id, $payload, $save_unsafe);
            $results[(string) $cs_id] = $res['result'];
            if ($res['result'] === 'applied') {
                $content       = $res['content'];
                $content_dirty = $content_dirty || $res['content_dirty'];
                $targets[(string) $cs_id] = $res['target'];
                $persisted_ids[] = $cs_id;
            } else {
                $reasons[(string) $cs_id] = $res['reason'];
            }
        } elseif ($type === 'og') {
            $wrote_flag = false; $before = array(); $wrote_map = array();
            foreach (array('og_title', 'og_description', 'og_image') as $field) {
                if (!isset($payload[$field])) { continue; }
                $keys = seojuice_active_seo_meta_keys($field);
                $val = ($field === 'og_image') ? esc_url_raw($payload[$field]) : sanitize_text_field($payload[$field]);
                // SEOPress prints its own twitter:image from a separate key; keep it in step.
                if ($field === 'og_image') { $keys = array_merge($keys, seojuice_active_seo_meta_keys('twitter_image')); }
                foreach ($keys as $k) {
                    $before += seojuice_capture_keys_before($post_id, array($k));
                    seojuice_update_post_meta($post_id, $k, $val);
                    $wrote_map[$k] = $val;
                }
                $wrote_flag = true;
            }
            if ($wrote_flag) {
                seojuice_record_meta_version($post_id, intval($cs_id), $before, '', $wrote_map);
                $results[(string) $cs_id] = 'applied'; $persisted_ids[] = $cs_id;
            } else {
                $results[(string) $cs_id] = 'skipped';
                $reasons[(string) $cs_id] = 'invalid_payload';
            }
        } elseif ($type === 'alt_text') {
            $url = isset($payload['image_url']) ? esc_url_raw($payload['image_url']) : '';
            $alt = isset($payload['alt']) ? sanitize_text_field($payload['alt']) : '';
            $alt_override = !empty($payload['customer_override']) || !empty($payload['overwrite_existing']);
            if ($url === '' || ($alt === '' && empty($payload['customer_override']))) {
                $results[(string) $cs_id] = 'skipped';
                $reasons[(string) $cs_id] = 'invalid_payload';
            } else {
                $res = seojuice_apply_inline_alt($content, $url, $alt, $alt_override);
                $results[(string) $cs_id] = $res['result'];
                if ($res['result'] === 'applied') {
                    $content       = $res['content'];
                    $content_dirty = true;
                    $persisted_ids[] = $cs_id;
                    $alt_commits[]   = array($cs_id, $url, $alt, $res['items'], $alt_override);
                } else {
                    $reasons[(string) $cs_id] = $res['result'];
                }
            }
        } elseif ($type === 'attribute_set') {
            $res = seojuice_apply_attribute_set($content, $cs_id, $payload);
            if ($res['applied']) {
                seojuice_store_attr_backup($post_id, $cs_id, $res['backup']);
                $content = $res['content'];
                $content_dirty = true;
                $results[(string) $cs_id] = 'applied';
                $persisted_ids[] = $cs_id;
            } else {
                $results[(string) $cs_id] = 'skipped';
                $reasons[(string) $cs_id] = 'unlocatable';
            }
        } elseif ($type === 'url_replace') {
            $res = seojuice_apply_url_replace($content, $cs_id, $payload);
            if ($res['applied']) {
                seojuice_store_url_backup($post_id, $cs_id, $res['before']);
                $content = $res['content'];
                $content_dirty = true;
                $results[(string) $cs_id] = 'applied';
                $persisted_ids[] = $cs_id;
            } else {
                // 0 elements matched — URL is not in post_content (theme/builder asset).
                $results[(string) $cs_id] = 'skipped';
                $reasons[(string) $cs_id] = 'unlocatable';
            }
        } elseif ($type === 'content_diff') {
            $res = seojuice_apply_content_diff($content, $cs_id, $payload);
            if ($res['applied']) {
                seojuice_record_content_diff_version($post_id, $cs_id, $res['before']);
                $content = $res['content'];
                $content_dirty = true;
                $results[(string) $cs_id] = 'applied';
                $persisted_ids[] = $cs_id;
            } else {
                $results[(string) $cs_id] = 'skipped';
                $reasons[(string) $cs_id] = 'unlocatable';
            }
        } else {
            $results[(string) $cs_id] = 'skipped';
            $reasons[(string) $cs_id] = 'invalid_payload';
        }
    }

    if ($content_dirty) {
        $upd = seojuice_update_post(array('ID' => $post_id, 'post_content' => $content), true);
        if (is_wp_error($upd)) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => 'Failed to update post',
            ), 500);
        }
    }
    foreach ($alt_commits as $ac) {
        seojuice_commit_inline_alt($post_id, (int) $ac[0], $ac[1], $ac[2], $ac[3], $ac[4]);
    }
    if (!empty($persisted_ids)) {
        seojuice_mark_persisted($post_id, $persisted_ids);
    }

    $permalink = get_permalink($post_id);
    if (is_string($permalink) && $permalink !== '') {
        seojuice_clear_url_cache($permalink);
    }

    return new WP_REST_Response(array('success' => true, 'results' => $results, 'reasons' => $reasons, 'targets' => $targets), 200);
}

function seojuice_rest_revert_changes($request) {
    $post_id = intval($request->get_param('id'));
    // P-1: scoped, not owned — same reasoning as /apply above.
    $owned   = seojuice_get_scoped_post($post_id, seojuice_request_website_id($request));
    if ($owned instanceof WP_REST_Response) {
        return $owned;
    }

    $params = $request->get_json_params();
    $ids    = isset($params['changeset_ids']) && is_array($params['changeset_ids'])
        ? array_map('intval', $params['changeset_ids']) : array();

    $reverted = array();
    $outcomes = array();
    $key_outcomes = array();

    foreach ($ids as $cs_id) {
        // Restore metas + post fields + any content_diff body from the version log
        // (this saves the post itself when it touches the body).
        $was_persisted = in_array($cs_id, seojuice_get_persisted_ids($post_id), true);
        $res = seojuice_revert_changeset($post_id, $cs_id);
        // Alt text lives on the attachment, not this post's version log — restore
        // it from the per-post `_seojuice_alt_backups` map (no-op if none).
        $alt_outcome = seojuice_restore_alt_backup($post_id, $cs_id);
        // attribute_set edits are tracked off the version log too (no DOM marker) —
        // restore the prior attribute from `_seojuice_attr_backups` (no-op if none).
        $attr_outcome = null;
        $attr_restored = seojuice_restore_attr_backup($post_id, $cs_id, $attr_outcome);
        // url_replace edits store their own backup in `_seojuice_url_backups` because
        // the revert semantics differ from content_diff (attribute restore vs HTML reflow).
        $url_outcome = null;
        seojuice_restore_url_backup($post_id, $cs_id, $url_outcome);
        $outcome = $url_outcome;
        $blocked = (($res['outcome'] ?? null) === 'blocked') || $alt_outcome === 'blocked'
            || $attr_outcome === 'blocked' || $url_outcome === 'blocked';
        // content_diff edits are already handled (drift-aware) by revert_changeset.
        // Only marker-only edits (internal_link) with no history entry need the
        // surgical strip — and it must run on FRESH body, not a stale snapshot.
        if (empty($res['content_diff'])) {
            $post    = get_post($post_id);
            $content = $post ? $post->post_content : '';
            $sweep   = 'absent';
            $new     = seojuice_remove_persisted_from_content($content, $cs_id, null, $sweep);
            if ($outcome === null) {
                if ($sweep !== 'absent') {
                    $outcome = $sweep;
                } elseif ($alt_outcome === 'restored' || $attr_restored) {
                    $outcome = 'restored';
                } elseif ($alt_outcome === 'drift_kept') {
                    $outcome = 'drift_kept';
                } else {
                    $outcome = 'absent';
                }
            }
            if ($new !== $content && seojuice_save_would_strip_content((string) $content)) {
                $blocked = true;
            } elseif ($new !== $content) {
                $upd = seojuice_update_post(array('ID' => $post_id, 'post_content' => $new), true);
                if (is_wp_error($upd)) {
                    return new WP_REST_Response(array(
                        'success' => false,
                        'message' => 'Failed to update post',
                    ), 500);
                }
            }
        }
        elseif ($outcome === null) {
            $outcome = $res['outcome'] ?? 'absent';
        }
        // Per-key results for title, heading and meta changes; their change-level
        // outcome was always 'absent' before, which hid a kept client edit.
        $ko = (isset($res['key_outcomes']) && is_array($res['key_outcomes'])) ? $res['key_outcomes'] : array();
        if ($ko) {
            $key_outcomes[(string) $cs_id] = $ko;
            if ($outcome === null || $outcome === 'absent') {
                $outcome = in_array('kept_edit', $ko, true) ? 'drift_kept' : 'restored';
            }
        }
        if ($blocked) {
            $outcome = 'blocked';
            // Nothing was reverted: keep the change registered so a retry finds it.
            if ($was_persisted) { seojuice_mark_persisted($post_id, array($cs_id)); }
        }
        $outcomes[(string) $cs_id] = $outcome;
        $reverted[] = $cs_id;
    }

    $permalink = get_permalink($post_id);
    if (is_string($permalink) && $permalink !== '') {
        seojuice_clear_url_cache($permalink);
    }

    return new WP_REST_Response(array('success' => true, 'reverted' => $reverted, 'outcomes' => $outcomes, 'key_outcomes' => $key_outcomes), 200);
}

function seojuice_rest_footprint($request) {
    return new WP_REST_Response(seojuice_collect_footprint(), 200);
}

function seojuice_rest_get_attachment_alt($request) {
    $att_id = intval($request->get_param('id'));
    return new WP_REST_Response(
        array('alt' => (string) get_post_meta($att_id, '_wp_attachment_image_alt', true)),
        200
    );
}

function seojuice_allow_plugin_rest_routes($result) {
    // WHY THIS FILTER EXISTS ONLY TO *REMOVE* A BLOCK
    // -----------------------------------------------
    // Security plugins (Wordfence, Disable REST API, ...) switch the whole REST
    // API off by returning a WP_Error here. That would take SEOJuice's own
    // delivery routes down with it, and nothing in the plugin needs WordPress
    // auth for them — so this filter lifts that block for our namespaces only.
    // It never authenticates anybody.
    //
    // The previous version of this function was vulnerable. It returned `true`
    // for any request whose raw URI merely CONTAINED one of our path fragments
    // and ran first (priority 1). `true` tells WordPress "this request is
    // authenticated", so WordPress skipped its own cookie-nonce check for the
    // whole request: appending `&x=/wp-json/seojuice/v1/` to any other REST
    // route forged that route in a logged-in administrator's browser. Never
    // return a positive authentication result here, and never look at the raw
    // URI — route identity comes from WordPress itself (see below).
    //
    // Every early return keeps the incoming value: this filter can only ever
    // remove a blanket block, never introduce or upgrade one.
    if (!is_wp_error($result) || !seojuice_is_blanket_rest_block($result) || !seojuice_is_own_rest_route()) {
        return $result;
    }

    // Only unblock callers that present a credential this plugin or WordPress
    // will actually validate. A cookie-authenticated request must never reach
    // this point without WordPress having accepted its nonce: it would let a
    // cross-site link read /provision's API key. See seojuice_rest_request_presents_credentials().
    if (!seojuice_rest_request_presents_credentials()) {
        return $result;
    }

    return null;
}

/**
 * True only for a blanket "the REST API is switched off" error, i.e. one that
 * does not carry a WordPress authentication failure of its own. Errors raised
 * by WordPress authentication use the codes below and are always passed
 * through untouched, so a bad or missing cookie nonce (rest_cookie_invalid_nonce)
 * and a rejected Application Password keep protecting what they protected.
 */
function seojuice_is_blanket_rest_block(WP_Error $error): bool {
    static $wp_auth_codes = array(
        'rest_cookie_invalid_nonce',
        'rest_application_password_failed',
        'rest_application_password_not_matched',
        'rest_application_password_ssl_required',
        'rest_invalid_credentials',
    );
    foreach ($error->get_error_codes() as $code) {
        if (in_array($code, $wp_auth_codes, true)) {
            return false;
        }
    }
    return true;
}

/**
 * True when the request is routed to one of SEOJuice's own REST namespaces.
 * Reads the route WordPress actually resolved (`$wp->query_vars['rest_route']`)
 * — never the raw request URI, which the caller controls and which is what made
 * the old check forgeable.
 */
function seojuice_is_own_rest_route(): bool {
    global $wp;
    $route = '';
    if (isset($wp->query_vars['rest_route']) && is_string($wp->query_vars['rest_route'])) {
        $route = $wp->query_vars['rest_route'];
    }
    $route = trim($route, '/');
    if ($route === '') {
        return false;
    }
    return strpos($route, 'seojuice/v1/') === 0;
}

/**
 * True when the caller presents a credential that this plugin or WordPress will
 * validate independently of the filter above: an Application Password (how the
 * one-click connect flow calls GET /provision) or SEOJuice's own delivery key
 * (always checked again by seojuice_rest_permission_check()).
 *
 * Deliberately NOT a cookie session: a cookie-authenticated request that
 * WordPress has not nonce-checked must stay blocked here.
 */
function seojuice_rest_request_presents_credentials(): bool {
    // Force WordPress to resolve the current user BEFORE reading the
    // Application Password status. When another plugin has already returned a
    // WP_Error, WordPress' own rest_cookie_check_errors() bails out before it
    // ever calls is_user_logged_in(), so determine_current_user has not run yet
    // and rest_get_authenticated_app_password() is still null. Without this,
    // lifting the block would drop the Application-Password connect flow.
    if (function_exists('wp_get_current_user')) {
        wp_get_current_user();
    }
    if (function_exists('rest_get_authenticated_app_password') && rest_get_authenticated_app_password()) {
        return true;
    }

    $stored_key = get_option('seojuice_api_key');
    $sent_key = isset($_SERVER['HTTP_X_SEOJUICE_API_KEY'])
        ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_SEOJUICE_API_KEY']))
        : '';
    return !empty($stored_key) && !empty($sent_key) && hash_equals((string) $stored_key, $sent_key);
}

function seojuice_rest_remove_all($request) {
    return new WP_REST_Response(array('success' => true, 'removed' => seojuice_remove_all_footprint()), 200);
}

/**
 * Output a visible dofollow "Powered by SEOJuice" footer credit when the
 * seojuice_footer_backlink option is enabled. Free-plan sites keep their
 * optimizations free by surfacing this link.
 */
function seojuice_render_footer_backlink(): void {
    if (!get_option('seojuice_footer_backlink')) { return; }
    echo '<div class="seojuice-credit" style="text-align:center;padding:10px 0;font-size:13px;">'
       . '<a href="https://seojuice.com">Powered by SEOJuice</a></div>';
}
add_action('wp_footer', 'seojuice_render_footer_backlink');

/**
 * Toggle the footer backlink credit on or off.
 */
function seojuice_rest_footer_backlink($request) {
    $params = $request->get_json_params();
    $enabled = !empty($params['enabled']);
    if ($enabled) { update_option('seojuice_footer_backlink', '1'); }
    else { delete_option('seojuice_footer_backlink'); }
    return new WP_REST_Response(array('enabled' => $enabled), 200);
}
