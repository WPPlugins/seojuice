<?php
/*
Plugin Name: SEOJuice
Description: SEOJuice automated on-page SEO optimization with server-side rendering for better performance and crawlability.
Author: Vadim Kravcenko
Version: 2.1.0
Author URI: https://seojuice.io
License: GPLv2
Requires at least: 5.0
Requires PHP: 7.4
*/

if (!defined('ABSPATH')) exit;

const SEOJUICE_PLUGIN_VERSION = '2.1.0';
const SEOJUICE_API_BASE = 'https://smart.seojuice.io';
const SEOJUICE_CONNECT_ENDPOINT = '/api/wordpress/connect';
const SEOJUICE_CACHE_TTL = 21600;
const SEOJUICE_MODE_SSR = 'ssr';
const SEOJUICE_MODE_SNIPPET = 'snippet';
const SEOJUICE_JS_SOURCE_CDN = 'cdn';
const SEOJUICE_JS_SOURCE_LOCAL = 'local';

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

function seojuice_init(): void {
    $mode = get_option('seojuice_mode', SEOJUICE_MODE_SSR);
    
    add_action('wp_enqueue_scripts', 'seojuice_enqueue_tracking_script');
    
    if ($mode === SEOJUICE_MODE_SSR) {
        add_action('template_redirect', 'seojuice_start_output_buffer', 1);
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
            array('strategy' => 'defer')
        );
    } else {
        wp_enqueue_script(
            'seojuice-script',
            'https://cdn.seojuice.io/suggestions.v1.js',
            array(),
            SEOJUICE_PLUGIN_VERSION,
            array('strategy' => 'defer')
        );
    }
    
    add_filter('rocket_minify_excluded_external_js', 'seojuice_exclude_from_optimizers');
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
        return;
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
        $api_data = seojuice_fetch_api_data($current_url);
        
        if (!$api_data || !seojuice_validate_api_response($api_data)) {
            header('X-SEOJuice-Cache: MISS-NO-DATA');
            return $html;
        }
        
        seojuice_cache_api_data($current_url, $api_data);
        header('X-SEOJuice-Cache: MISS');
    } else {
        header('X-SEOJuice-Cache: HIT');
    }
    
    $html = seojuice_inject_meta_tags($html, $api_data);
    $html = seojuice_transform_images($html, $api_data);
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
        || !empty($data['diffs']);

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

function seojuice_replace_or_inject_tag(string $html, string $find_pattern, string $new_tag): string {
    if (preg_match($find_pattern, $html)) {
        return preg_replace($find_pattern, $new_tag, $html, 1);
    }
    return preg_replace('/<\/head>/i', $new_tag . "\n</head>", $html, 1);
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
            'pattern' => '/<meta\s+name=["\']description["\']\s+content=["\'][^"\']*["\']\s*\/?>/i',
        ),
        array(
            'key'     => 'meta_keywords',
            'build'   => static function(string $val): string { return '<meta name="keywords" content="' . esc_attr($val) . '">'; },
            'pattern' => '/<meta\s+name=["\']keywords["\']\s+content=["\'][^"\']*["\']\s*\/?>/i',
        ),
        array(
            'key'     => 'og_title',
            'build'   => static function(string $val): string { return '<meta property="og:title" content="' . esc_attr($val) . '">'; },
            'pattern' => '/<meta\s+property=["\']og:title["\']\s+content=["\'][^"\']*["\']\s*\/?>/i',
        ),
        array(
            'key'     => 'og_description',
            'build'   => static function(string $val): string { return '<meta property="og:description" content="' . esc_attr($val) . '">'; },
            'pattern' => '/<meta\s+property=["\']og:description["\']\s+content=["\'][^"\']*["\']\s*\/?>/i',
        ),
        array(
            'key'     => 'og_url',
            'build'   => static function(string $val): string { return '<meta property="og:url" content="' . esc_url($val) . '">'; },
            'pattern' => '/<meta\s+property=["\']og:url["\']\s+content=["\'][^"\']*["\']\s*\/?>/i',
        ),
        array(
            'key'     => 'og_image',
            'build'   => static function(string $val): string { return '<meta property="og:image" content="' . esc_url($val) . '">'; },
            'pattern' => '/<meta\s+property=["\']og:image["\']\s+content=["\'][^"\']*["\']\s*\/?>/i',
        ),
    );

    foreach ($meta_tags as $tag) {
        $value = $api_data[$tag['key']] ?? '';
        if (!empty($value)) {
            $new_tag = ($tag['build'])($value);
            $html = seojuice_replace_or_inject_tag($html, $tag['pattern'], $new_tag);
        }
    }

    // Structured data: always append (don't replace existing JSON-LD blocks)
    if (isset($api_data['structured_data']) && !empty($api_data['structured_data']) && $api_data['structured_data'] !== 'null') {
        $structured_data = json_decode($api_data['structured_data'], true);
        if ($structured_data && json_last_error() === JSON_ERROR_NONE) {
            $new_schema = '<script type="application/ld+json">' .
                         wp_json_encode($structured_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) .
                         '</script>';
            $html = preg_replace('/<\/head>/i', $new_schema . "\n</head>", $html, 1);
        }
    }

    return $html;
}

function seojuice_transform_images(string $html, array $api_data): string {
    if (!isset($api_data['images']) || !is_array($api_data['images']) || empty($api_data['images'])) {
        return $html;
    }
    
    $image_map = array();
    foreach ($api_data['images'] as $img) {
        if (!is_array($img)) {
            continue;
        }
        
        if (!empty($img['url']) && !empty($img['alt_text'])) {
            $normalized_url = seojuice_normalize_image_url($img['url']);
            $image_map[$normalized_url] = $img['alt_text'];
        }
    }
    
    if (empty($image_map)) {
        return $html;
    }
    
    $html = preg_replace_callback(
        '/<img([^>]+)>/i',
        function($matches) use ($image_map) {
            $img_tag = $matches[0];
            $attributes = $matches[1];
            
            $src_patterns = array(
                'src',
                'data-src',
                'data-lazy-src',
                'data-original'
            );
            
            $src = null;
            foreach ($src_patterns as $pattern) {
                if (preg_match('/' . $pattern . '=["\']([^"\']+)["\']/', $attributes, $src_match)) {
                    $src = $src_match[1];
                    break;
                }
            }
            
            if ($src) {
                $normalized_src = seojuice_normalize_image_url($src);
                
                if (isset($image_map[$normalized_src])) {
                    $existing_alt = '';
                    if (preg_match('/alt=["\']([^"\']*)["\']/', $img_tag, $alt_match)) {
                        $existing_alt = $alt_match[1];
                    }
                    
                    if (empty($existing_alt) || mb_strlen($existing_alt) < 5) {
                        $alt_text = esc_attr($image_map[$normalized_src]);
                        
                        if (preg_match('/alt=["\'][^"\']*["\']/', $img_tag)) {
                            $img_tag = preg_replace('/alt=["\'][^"\']*["\']/', 'alt="' . $alt_text . '"', $img_tag);
                        } else {
                            $img_tag = str_replace('<img', '<img alt="' . $alt_text . '"', $img_tag);
                        }
                    }
                }
            }
            
            return $img_tag;
        },
        $html
    );
    
    return $html;
}

function seojuice_normalize_image_url(string $url): string {
    $url = strtok($url, '?');
    $url = preg_replace('#^https?:#', '', $url);
    return $url;
}

function seojuice_inject_internal_links(string $html, array $api_data): string {
    if (!isset($api_data['suggestions']) || !is_array($api_data['suggestions']) || empty($api_data['suggestions'])) {
        return $html;
    }
    
    $content_area = seojuice_extract_content_area($html);
    if (!$content_area) {
        return $html;
    }
    
    $suggestions = $api_data['suggestions'];
    $is_asian = isset($api_data['isAsian']) && $api_data['isAsian'];
    $custom_class = isset($api_data['custom_link_class']) && !empty($api_data['custom_link_class']) ? $api_data['custom_link_class'] : '';
    
    $replaced_keywords = array();
    $processed_content = $content_area['content'];
    
    foreach ($suggestions as $link) {
        if (!is_array($link) || empty($link['keyword']) || empty($link['url'])) {
            continue;
        }
        
        $keyword = $link['keyword'];
        $url = $link['url'];
        $keyword_lower = mb_strtolower($keyword, 'UTF-8');
        
        if (in_array($keyword_lower, $replaced_keywords)) {
            continue;
        }
        
        $escaped_keyword = preg_quote($keyword, '/');
        
        if ($is_asian) {
            $pattern = '/(?<=[\p{Han}\p{Hiragana}\p{Katakana}]|^)' . $escaped_keyword . '(?=[\p{Han}\p{Hiragana}\p{Katakana}\.\!\?\)\]\/]|$)/u';
        } else {
            $pattern = '/(?<=^|\s|[\(\[\{<"\'\«\‹\„\"\'\|\/\-\:\'\'])' . 
                      $escaped_keyword . 
                      '(?=$|\s|[\)\]\}>\"\'\»\›\"\'\|\/\-\.\,\:\;\!\?\'\'])' . 
                      '/i';
        }
        
        $keyword_replaced = false;
        
        $processed_content = preg_replace_callback(
            '/<(p|li|span|div|td|blockquote|dd|figcaption)(\s[^>]*)?>([^<]+)</is',
            function($matches) use ($pattern, $keyword, $url, $custom_class, &$replaced_keywords, $keyword_lower, &$keyword_replaced) {
                $tag = $matches[1];
                $attrs = $matches[2] ?? '';
                $text = $matches[3];
                
                if ($keyword_replaced) {
                    return $matches[0];
                }
                
                if (preg_match($pattern, $text)) {
                    $classes = 'seojuice-link';
                    if ($custom_class) {
                        $classes .= ' ' . esc_attr($custom_class);
                    }
                    $class_attr = ' class="' . $classes . '"';
                    $replacement = '<a href="' . esc_url($url) . '"' . $class_attr . '>' . esc_html($keyword) . '</a>';
                    
                    $text = preg_replace($pattern, $replacement, $text, 1);
                    $replaced_keywords[] = $keyword_lower;
                    $keyword_replaced = true;
                }
                
                return '<' . $tag . $attrs . '>' . $text . '<';
            },
            $processed_content
        );
        
        if ($keyword_replaced) {
            continue;
        }
    }
    
    if ($processed_content === $content_area['content']) {
        return $html;
    }

    return substr_replace($html, $processed_content, $content_area['offset'], strlen($content_area['content']));
}

function seojuice_apply_diffs(string $html, array $api_data): string {
    if (empty($api_data['diffs']) || !is_array($api_data['diffs'])) {
        return $html;
    }

    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $loaded = $dom->loadHTML(
        '<?xml encoding="UTF-8">' . $html,
        LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED
    );
    libxml_clear_errors();
    if (!$loaded) {
        return $html;
    }

    $xpath = new DOMXPath($dom);

    foreach ($api_data['diffs'] as $diff) {
        if (!isset($diff['id'], $diff['selector'], $diff['operation'])) {
            continue;
        }
        $diff_id = (int) $diff['id'];

        // Idempotency: skip if marker already present (WP SSR or prior pass).
        $marker_query = sprintf('//*[@data-seojuice-diff-id="%d"]', $diff_id);
        if ($xpath->query($marker_query)->length > 0) {
            continue;
        }

        $xpath_expr = seojuice_css_to_xpath($diff['selector']);
        if (!$xpath_expr) {
            seojuice_log_error('Unsupported selector', array(
                'diff_id' => $diff_id, 'selector' => $diff['selector']
            ));
            seojuice_beacon_diff_missed($diff_id);
            continue;
        }

        $nodes = $xpath->query($xpath_expr);
        if (!$nodes || $nodes->length === 0) {
            seojuice_beacon_diff_missed($diff_id);
            continue;
        }
        $target = $nodes->item(0);

        // Soft drift check
        if (!empty($diff['original_text'])) {
            $current = $target->textContent ?? '';
            if (stripos($current, $diff['original_text']) === false) {
                seojuice_beacon_diff_missed($diff_id);
                continue;
            }
        }

        $operation = $diff['operation'];
        $replacement_html = $diff['replacement_html'] ?? '';

        try {
            if ($operation === 'delete') {
                $comment = $dom->createComment(sprintf(
                    'seojuice-diff-id=%d deleted',
                    $diff_id
                ));
                $target->parentNode->replaceChild($comment, $target);
            } elseif ($operation === 'replace' || $operation === 'rewrite') {
                $fragment = seojuice_parse_html_fragment_with_marker(
                    $dom, $replacement_html, $diff_id
                );
                if ($fragment) {
                    $target->parentNode->replaceChild($fragment, $target);
                }
            } elseif ($operation === 'insert_before') {
                $fragment = seojuice_parse_html_fragment_with_marker(
                    $dom, $replacement_html, $diff_id
                );
                if ($fragment) {
                    $target->parentNode->insertBefore($fragment, $target);
                }
            } elseif ($operation === 'insert_after') {
                $fragment = seojuice_parse_html_fragment_with_marker(
                    $dom, $replacement_html, $diff_id
                );
                if ($fragment) {
                    if ($target->nextSibling) {
                        $target->parentNode->insertBefore($fragment, $target->nextSibling);
                    } else {
                        $target->parentNode->appendChild($fragment);
                    }
                }
            }
        } catch (\Throwable $e) {
            seojuice_log_error('Diff application threw', array(
                'diff_id' => $diff_id, 'error' => $e->getMessage()
            ));
        }
    }

    return $dom->saveHTML();
}

function seojuice_parse_html_fragment_with_marker(DOMDocument $dom, string $html, int $diff_id) {
    if ($html === '') {
        return null;
    }

    $tmp = new DOMDocument();
    libxml_use_internal_errors(true);
    $tmp->loadHTML(
        '<?xml encoding="UTF-8"><div id="seojuice_wrapper">' . $html . '</div>',
        LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED
    );
    libxml_clear_errors();

    $wrapper = $tmp->getElementById('seojuice_wrapper');
    if (!$wrapper) {
        return null;
    }

    $children = iterator_to_array($wrapper->childNodes);
    $element_children = array_filter(
        $children, fn($n) => $n->nodeType === XML_ELEMENT_NODE
    );

    if (count($element_children) === 1) {
        $only = reset($element_children);
        $only->setAttribute('data-seojuice-diff-id', (string) $diff_id);
        return $dom->importNode($only, true);
    }

    // Multi-root — wrap in <span data-seojuice-diff-id> per spec convention.
    $span = $dom->createElement('span');
    $span->setAttribute('data-seojuice-diff-id', (string) $diff_id);
    foreach ($children as $child) {
        $imported = $dom->importNode($child, true);
        $span->appendChild($imported);
    }
    return $span;
}

function seojuice_css_to_xpath(string $css): string {
    /*
     * Minimal CSS-to-XPath translator scoped to selector shapes the producer
     * emits (see seojuice/content/pipeline/dom_path.py): tag, tag > tag,
     * tag:nth-of-type(n).
     */
    $css = trim($css);
    if ($css === '') {
        return '';
    }

    $parts = preg_split('/\s*>\s*/', $css);
    $xpath_parts = array();

    foreach ($parts as $part) {
        if (preg_match('/^([a-z0-9]+)(?::nth-of-type\((\d+)\))?$/i', $part, $m)) {
            $tag = $m[1];
            $idx = $m[2] ?? null;
            if ($idx !== null) {
                $xpath_parts[] = sprintf('%s[%d]', $tag, (int) $idx);
            } else {
                $xpath_parts[] = $tag;
            }
        } else {
            return ''; // Unsupported selector shape
        }
    }

    return '//' . implode('/', $xpath_parts);
}

function seojuice_beacon_diff_missed(int $diff_id): void {
    $url = SEOJUICE_API_BASE . '/diffs/' . $diff_id . '/missed';
    wp_remote_post($url, array(
        'blocking' => false,
        'timeout' => 1,
        'headers' => array('User-Agent' => 'SEOJuice-WordPress/' . SEOJUICE_PLUGIN_VERSION),
    ));
}

function seojuice_extract_content_area(string $html): ?array {
    $content_selectors = array(
        // === ELEMENTOR ===
        '/<div[^>]*class="[^"]*\belementor-widget-theme-post-content[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*class="[^"]*\belementor-post__content[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*data-elementor-type="wp-post"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*class="[^"]*\belementor-element[^"]*"[^>]*>(.*?)<\/div>/is',
        
        // === DIVI (Elegant Themes) ===
        '/<div[^>]*class="[^"]*\bet_pb_post_content[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*class="[^"]*\bet_builder_inner_content[^"]*"[^>]*>(.*?)<\/div>/is',
        
        // === WPBAKERY (Visual Composer) ===
        '/<div[^>]*class="[^"]*\bwpb_text_column[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*class="[^"]*\bvc_column-inner[^"]*"[^>]*>(.*?)<\/div>/is',
        
        // === BEAVER BUILDER ===
        '/<div[^>]*class="[^"]*\bfl-post-content[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*class="[^"]*\bfl-builder-content[^"]*"[^>]*>(.*?)<\/div>/is',
        
        // === OXYGEN BUILDER ===
        '/<div[^>]*class="[^"]*\boxy-post-content[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*class="[^"]*\bct-section-inner-wrap[^"]*"[^>]*>(.*?)<\/div>/is',
        
        // === BRICKS BUILDER ===
        '/<div[^>]*class="[^"]*\bbrxe-post-content[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*class="[^"]*\bbricks-layout-inner[^"]*"[^>]*>(.*?)<\/div>/is',
        
        // === GUTENBERG / BLOCK EDITOR ===
        '/<div[^>]*class="[^"]*\bwp-block-post-content[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*class="[^"]*\bis-layout-constrained[^"]*"[^>]*>(.*?)<\/div>/is',
        
        // === THRIVE ARCHITECT ===
        '/<div[^>]*class="[^"]*\btve_post_content[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*class="[^"]*\bthrv_wrapper[^"]*"[^>]*>(.*?)<\/div>/is',
        
        // === BRIZY ===
        '/<div[^>]*class="[^"]*\bbrz-root__container[^"]*"[^>]*>(.*?)<\/div>/is',
        
        // === BREAKDANCE ===
        '/<div[^>]*class="[^"]*\bbde-entry-content[^"]*"[^>]*>(.*?)<\/div>/is',
        
        // === AVADA ===
        '/<div[^>]*class="[^"]*\bfusion-fullwidth[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*class="[^"]*\bpost-content[^"]*"[^>]*>(.*?)<\/div>/is',
        
        // === THEME.CO (X / Pro / Cornerstone) ===
        '/<div[^>]*class="[^"]*\bx-main[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*class="[^"]*\bcs-content[^"]*"[^>]*>(.*?)<\/div>/is',
        
        // === POPULAR THEMES ===
        // Astra
        '/<div[^>]*class="[^"]*\bast-entry-content[^"]*"[^>]*>(.*?)<\/div>/is',
        // GeneratePress
        '/<div[^>]*class="[^"]*\binside-article[^"]*"[^>]*>(.*?)<\/div>/is',
        // Neve
        '/<div[^>]*class="[^"]*\bnv-content-wrap[^"]*"[^>]*>(.*?)<\/div>/is',
        // Kadence
        '/<div[^>]*class="[^"]*\bentry-content-wrap[^"]*"[^>]*>(.*?)<\/div>/is',
        
        // === GENERIC SEMANTIC HTML ===
        '/<article[^>]*class="[^"]*\b(post|entry|content|article|hentry)[^"]*"[^>]*>(.*?)<\/article>/is',
        '/<article[^>]*>(.*?)<\/article>/is',
        '/<main[^>]*>(.*?)<\/main>/is',
        '/<div[^>]*role="main"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*role="article"[^>]*>(.*?)<\/div>/is',
        
        // === SCHEMA.ORG MARKUP ===
        '/<div[^>]*itemprop="articleBody"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*itemprop="text"[^>]*>(.*?)<\/div>/is',
        
        // === GENERIC CLASSES (catch-all, lower priority) ===
        '/<div[^>]*class="[^"]*\b(entry-content|post-content|article-content|page-content|single-content)[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*class="[^"]*\bsite-main[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*class="[^"]*\bcontent-area[^"]*"[^>]*>(.*?)<\/div>/is',
        
        // === ID SELECTORS (common fallbacks) ===
        '/<div[^>]*id="content"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*id="main-content"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*id="primary"[^>]*>(.*?)<\/div>/is',        
    );
    
    foreach ($content_selectors as $selector) {
        if (preg_match($selector, $html, $matches, PREG_OFFSET_CAPTURE)) {
            return array(
                'content' => $matches[0][0],
                'offset' => $matches[0][1],
                'inner' => isset($matches[2]) ? $matches[2][0] : $matches[1][0],
            );
        }
    }

    return null;
}

function seojuice_add_ssr_flag(string $html, array $api_data = array()): string {
    $config = array(
        'ssr' => true,
        'track_page_views' => !empty($api_data['track_page_views']),
        'track_link_clicks' => !empty($api_data['track_link_clicks']),
    );
    $script = '<script>window.seojuiceSSR = true; window.seojuiceConfig = ' . wp_json_encode($config) . ';</script>';
    $html = preg_replace('/<\/body>/i', $script . "\n</body>", $html, 1);
    return $html;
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
        delete_option('seojuice_api_key');
        delete_option('seojuice_connected');
        echo '<div class="notice notice-success"><p>Disconnected from SEOJuice successfully!</p></div>';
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
            'id' => array('validate_callback' => 'is_numeric'),
        ),
    ));

    register_rest_route('seojuice/v1', '/posts/(?P<id>\d+)', array(
        'methods' => 'PUT',
        'callback' => 'seojuice_rest_update_post',
        'permission_callback' => 'seojuice_rest_permission_check',
        'args' => array(
            'id' => array('validate_callback' => 'is_numeric'),
        ),
    ));

    register_rest_route('seojuice/v1', '/posts/(?P<id>\d+)', array(
        'methods' => 'DELETE',
        'callback' => 'seojuice_rest_delete_post',
        'permission_callback' => 'seojuice_rest_permission_check',
        'args' => array(
            'id' => array('validate_callback' => 'is_numeric'),
        ),
    ));
}
add_action('rest_api_init', 'seojuice_register_rest_routes');

/**
 * Allow unauthenticated access to SEOJuice REST routes.
 *
 * Security plugins (Wordfence, iThemes Security, Disable REST API, etc.)
 * often block REST API access for non-logged-in users via the
 * rest_authentication_errors filter. This ensures our routes are reachable
 * since they have their own API-key-based auth in permission_callback.
 */
function seojuice_allow_rest_access($result) {
    if ($result === true || is_wp_error($result)) {
        return $result;
    }

    $request_uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
    if (strpos($request_uri, '/wp-json/seojuice/v1/') !== false || strpos($request_uri, '?rest_route=/seojuice/v1/') !== false) {
        return true;
    }

    return $result;
}
add_filter('rest_authentication_errors', 'seojuice_allow_rest_access', 1);

function seojuice_rest_permission_check($request) {
    $api_key = $request->get_header('X-SEOJuice-API-Key');
    $stored_key = get_option('seojuice_api_key');

    if (empty($stored_key)) {
        return new WP_Error('rest_not_configured', 'SEOJuice API is not configured on this site.', array('status' => 403));
    }

    if (empty($api_key)) {
        return new WP_Error('rest_missing_api_key', 'X-SEOJuice-API-Key header is required.', array('status' => 401));
    }

    $rate_limit_key = 'seojuice_rest_rate_limit_' . md5($api_key);
    $attempts = get_transient($rate_limit_key);

    if ($attempts === false) {
        $attempts = 0;
    }

    if ($attempts >= 50) {
        return new WP_Error('rest_rate_limit', 'Rate limit exceeded. Try again later.', array('status' => 429));
    }

    $is_valid = hash_equals($stored_key, $api_key);

    if (!$is_valid) {
        set_transient($rate_limit_key, $attempts + 1, 3600);
        return new WP_Error('rest_invalid_api_key', 'Invalid API key.', array('status' => 401));
    }

    return true;
}

function seojuice_rest_status($request) {
    try {
        return new WP_REST_Response(array(
            'status' => 'ok',
            'version' => SEOJUICE_PLUGIN_VERSION,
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
        
        update_post_meta($post_id, '_seojuice_published', true);
        update_post_meta($post_id, '_seojuice_suggestion_id', $suggestion_id);
        update_post_meta($post_id, '_seojuice_published_date', current_time('mysql'));
        update_post_meta($post_id, '_seojuice_keywords', wp_json_encode($keywords));
        update_post_meta($post_id, '_seojuice_website_id', $website_id);
        
        if (!empty($meta_description)) {
            update_post_meta($post_id, '_yoast_wpseo_metadesc', $meta_description);
            update_post_meta($post_id, '_aioseop_description', $meta_description);
            update_post_meta($post_id, 'rank_math_description', $meta_description);
            update_post_meta($post_id, '_seopress_titles_desc', $meta_description);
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
        
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- REST API, limited by per_page
        $args = array(
            'post_type' => 'post',
            'posts_per_page' => $per_page,
            'meta_key' => '_seojuice_published',
            'meta_value' => true,
            'orderby' => 'date',
            'order' => 'DESC',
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
function seojuice_get_owned_post(int $post_id) {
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

    return $post;
}

function seojuice_rest_get_post($request) {
    try {
        $post_id = intval($request->get_param('id'));
        $post = seojuice_get_owned_post($post_id);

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
            'status' => $post->post_status,
            'url' => get_permalink($post->ID),
            'edit_url' => get_edit_post_link($post->ID, 'raw'),
            'published_date' => get_post_meta($post_id, '_seojuice_published_date', true),
            'keywords' => $keywords,
            'suggestion_id' => get_post_meta($post_id, '_seojuice_suggestion_id', true),
            'meta_description' => get_post_meta($post_id, '_yoast_wpseo_metadesc', true),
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
        'meta_description' => get_post_meta($post_id, '_yoast_wpseo_metadesc', true),
        'keywords' => json_decode(get_post_meta($post_id, '_seojuice_keywords', true) ?: '[]', true),
        'backed_up_at' => gmdate('c'),
    );
    update_post_meta($post_id, '_seojuice_backup', wp_json_encode($backup));
}

function seojuice_rest_update_post($request) {
    try {
        $post_id = intval($request->get_param('id'));
        $post = seojuice_get_owned_post($post_id);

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
            $result = wp_update_post($post_data, true);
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
            update_post_meta($post_id, '_yoast_wpseo_metadesc', $meta);
            update_post_meta($post_id, '_aioseop_description', $meta);
            update_post_meta($post_id, 'rank_math_description', $meta);
            update_post_meta($post_id, '_seopress_titles_desc', $meta);
        }

        if (isset($params['keywords']) && is_array($params['keywords'])) {
            update_post_meta($post_id, '_seojuice_keywords', wp_json_encode($params['keywords']));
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
        $post = seojuice_get_owned_post($post_id);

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

        // Save old key so we can restore it if the new connection fails
        $old_api_key = get_option('seojuice_api_key');

        // Store new key so the backend can verify the REST API
        update_option('seojuice_api_key', $api_key);

        $response = wp_remote_post($connect_url, array(
            'body' => wp_json_encode(array(
                'domain' => $domain,
                'wordpress_url' => $wordpress_url,
                'api_key' => $api_key,
                'wordpress_version' => $wordpress_version,
            )),
            'headers' => array(
                'Content-Type' => 'application/json',
            ),
            'timeout' => 15,
        ));

        if (is_wp_error($response)) {
            seojuice_restore_api_key($old_api_key);
            echo '<div class="notice notice-error"><p>Connection failed: ' . esc_html($response->get_error_message()) . '</p></div>';
            return;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (!is_array($body)) {
            seojuice_restore_api_key($old_api_key);
            echo '<div class="notice notice-error"><p>Connection failed: Invalid response from SEOJuice.</p></div>';
            return;
        }

        if ($body['success'] ?? false) {
            update_option('seojuice_connected', true);
            update_option('seojuice_connected_date', current_time('mysql'));

            $dashboard_url = $body['dashboard_url'] ?? SEOJUICE_API_BASE;
            echo '<div class="notice notice-success"><p>Connected successfully! <a href="' . esc_url($dashboard_url) . '" target="_blank">Configure auto-publish settings</a></p></div>';
        } else {
            seojuice_restore_api_key($old_api_key);

            $error_message = $body['message'] ?? 'Unknown error occurred';
            echo '<div class="notice notice-error"><p>Connection failed: ' . esc_html($error_message) . '</p></div>';
        }
    } catch (Exception $e) {
        seojuice_restore_api_key($old_api_key ?? '');
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Connection error logging
        error_log('SEOJuice connection error: ' . $e->getMessage());
        echo '<div class="notice notice-error"><p>Connection failed due to an unexpected error. Please try again or contact support.</p></div>';
    }
}

/**
 * Restore the previous API key on connection failure, or delete if there was none.
 */
function seojuice_restore_api_key(string $old_key): void {
    if (!empty($old_key)) {
        update_option('seojuice_api_key', $old_key);
    } else {
        delete_option('seojuice_api_key');
    }
}
