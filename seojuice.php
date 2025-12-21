<?php
/*
Plugin Name: SEOJuice
Description: SEOJuice automated on-page SEO optimization with server-side rendering for better performance and crawlability.
Author: Vadim Kravcenko
Version: 2.0.6
Author URI: https://seojuice.io
License: GPLv2
Requires at least: 5.0
Requires PHP: 7.4
Tested with: NitroPack, WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, and more
*/

if (!defined('ABSPATH')) exit;

const SEOJUICE_PLUGIN_VERSION = '2.0.6';
const SEOJUICE_API_BASE = 'https://smart.seojuice.io';
const SEOJUICE_CACHE_TTL = 21600;
const SEOJUICE_MODE_SSR = 'ssr';
const SEOJUICE_MODE_SNIPPET = 'snippet';
const SEOJUICE_JS_SOURCE_CDN = 'cdn';
const SEOJUICE_JS_SOURCE_LOCAL = 'local';

register_activation_hook(__FILE__, 'seojuice_activate');

function seojuice_activate(): void {
    if (get_option('seojuice_mode') === false) {
        add_option('seojuice_mode', SEOJUICE_MODE_SSR);
    }
    if (get_option('seojuice_js_source') === false) {
        add_option('seojuice_js_source', SEOJUICE_JS_SOURCE_CDN);
    }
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
    if (isset($_GET['seojuice_refresh'])) {
        $refresh_value = sanitize_text_field(wp_unslash($_GET['seojuice_refresh']));
        $bypass_cache = $refresh_value === '1';
    }
    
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
    $html = seojuice_add_ssr_flag($html);
    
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
    foreach ($headers as $header) {
        if (stripos($header, 'content-type') !== false && 
            stripos($header, 'text/html') !== false) {
            return true;
        }
    }
    return true;
}

function seojuice_validate_api_response($data): bool {
    if (!is_array($data)) {
        return false;
    }
    
    if (!empty($data['errors'])) {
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
    
    return $deleted !== false;
}

function seojuice_inject_meta_tags(string $html, array $api_data): string {
    if (isset($api_data['title']) && !empty($api_data['title'])) {
        $new_title = '<title>' . esc_html($api_data['title']) . '</title>';
        if (preg_match('/<title[^>]*>.*?<\/title>/is', $html)) {
            $html = preg_replace('/<title[^>]*>.*?<\/title>/is', $new_title, $html, 1);
        } else {
            $html = preg_replace('/<\/head>/i', $new_title . "\n</head>", $html, 1);
        }
    }
    
    if (isset($api_data['meta_description']) && !empty($api_data['meta_description'])) {
        $new_meta = '<meta name="description" content="' . esc_attr($api_data['meta_description']) . '">';
        if (preg_match('/<meta\s+name=["\']description["\']\s+content=["\'][^"\']*["\']\s*\/?>/i', $html)) {
            $html = preg_replace('/<meta\s+name=["\']description["\']\s+content=["\'][^"\']*["\']\s*\/?>/i', $new_meta, $html, 1);
        } else {
            $html = preg_replace('/<\/head>/i', $new_meta . "\n</head>", $html, 1);
        }
    }
    
    if (isset($api_data['meta_keywords']) && !empty($api_data['meta_keywords'])) {
        $new_meta = '<meta name="keywords" content="' . esc_attr($api_data['meta_keywords']) . '">';
        if (preg_match('/<meta\s+name=["\']keywords["\']\s+content=["\'][^"\']*["\']\s*\/?>/i', $html)) {
            $html = preg_replace('/<meta\s+name=["\']keywords["\']\s+content=["\'][^"\']*["\']\s*\/?>/i', $new_meta, $html, 1);
        } else {
            $html = preg_replace('/<\/head>/i', $new_meta . "\n</head>", $html, 1);
        }
    }
    
    if (isset($api_data['og_title']) && !empty($api_data['og_title'])) {
        $new_meta = '<meta property="og:title" content="' . esc_attr($api_data['og_title']) . '">';
        if (preg_match('/<meta\s+property=["\']og:title["\']\s+content=["\'][^"\']*["\']\s*\/?>/i', $html)) {
            $html = preg_replace('/<meta\s+property=["\']og:title["\']\s+content=["\'][^"\']*["\']\s*\/?>/i', $new_meta, $html, 1);
        } else {
            $html = preg_replace('/<\/head>/i', $new_meta . "\n</head>", $html, 1);
        }
    }
    
    if (isset($api_data['og_description']) && !empty($api_data['og_description'])) {
        $new_meta = '<meta property="og:description" content="' . esc_attr($api_data['og_description']) . '">';
        if (preg_match('/<meta\s+property=["\']og:description["\']\s+content=["\'][^"\']*["\']\s*\/?>/i', $html)) {
            $html = preg_replace('/<meta\s+property=["\']og:description["\']\s+content=["\'][^"\']*["\']\s*\/?>/i', $new_meta, $html, 1);
        } else {
            $html = preg_replace('/<\/head>/i', $new_meta . "\n</head>", $html, 1);
        }
    }
    
    if (isset($api_data['og_url']) && !empty($api_data['og_url'])) {
        $new_meta = '<meta property="og:url" content="' . esc_url($api_data['og_url']) . '">';
        if (preg_match('/<meta\s+property=["\']og:url["\']\s+content=["\'][^"\']*["\']\s*\/?>/i', $html)) {
            $html = preg_replace('/<meta\s+property=["\']og:url["\']\s+content=["\'][^"\']*["\']\s*\/?>/i', $new_meta, $html, 1);
        } else {
            $html = preg_replace('/<\/head>/i', $new_meta . "\n</head>", $html, 1);
        }
    }
    
    if (isset($api_data['og_image']) && !empty($api_data['og_image'])) {
        $new_meta = '<meta property="og:image" content="' . esc_url($api_data['og_image']) . '">';
        if (preg_match('/<meta\s+property=["\']og:image["\']\s+content=["\'][^"\']*["\']\s*\/?>/i', $html)) {
            $html = preg_replace('/<meta\s+property=["\']og:image["\']\s+content=["\'][^"\']*["\']\s*\/?>/i', $new_meta, $html, 1);
        } else {
            $html = preg_replace('/<\/head>/i', $new_meta . "\n</head>", $html, 1);
        }
    }
    
    if (isset($api_data['structured_data']) && !empty($api_data['structured_data']) && $api_data['structured_data'] !== 'null') {
        $structured_data = json_decode($api_data['structured_data'], true);
        if ($structured_data && json_last_error() === JSON_ERROR_NONE) {
            $new_schema = '<script type="application/ld+json">' . 
                         wp_json_encode($structured_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . 
                         '</script>';
            if (preg_match('/<script\s+type=["\']application\/ld\+json["\']\s*>.*?<\/script>/is', $html)) {
                $html = preg_replace('/<script\s+type=["\']application\/ld\+json["\']\s*>.*?<\/script>/is', $new_schema, $html, 1);
            } else {
                $html = preg_replace('/<\/head>/i', $new_schema . "\n</head>", $html, 1);
            }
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
    
    return str_replace($content_area['content'], $processed_content, $html);
}

function seojuice_extract_content_area(string $html): ?array {
    $content_selectors = array(
        '/<div[^>]*class="[^"]*\belementor-widget-theme-post-content[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*class="[^"]*\belementor-post__content[^"]*"[^>]*>(.*?)<\/div>/is',
        '/<div[^>]*data-elementor-type="wp-post"[^>]*>(.*?)<\/div>/is',
        '/<article[^>]*class="[^"]*\b(post|entry|content|article)[^"]*"[^>]*>(.*?)<\/article>/is',
        '/<article[^>]*>(.*?)<\/article>/is',
        '/<main[^>]*>(.*?)<\/main>/is',
        '/<div[^>]*class="[^"]*\b(entry-content|post-content|article-content|content)[^"]*"[^>]*>(.*?)<\/div>/is',
    );
    
    foreach ($content_selectors as $selector) {
        if (preg_match($selector, $html, $matches)) {
            return array(
                'content' => $matches[0],
                'inner' => isset($matches[2]) ? $matches[2] : $matches[1]
            );
        }
    }
    
    return null;
}

function seojuice_add_ssr_flag(string $html): string {
    $script = '<script>window.seojuiceSSR = true;</script>';
    $html = preg_replace('/<\/body>/i', $script . "\n</body>", $html, 1);
    return $html;
}

function seojuice_add_cache_compatibility(): void {
    $cache_plugins = seojuice_get_active_cache_plugins();
    
    if (empty($cache_plugins)) {
        return;
    }
    
    foreach ($cache_plugins as $plugin) {
        switch ($plugin) {
            case 'nitropack':
                add_filter('nitropack_skip_cache_detection', '__return_true');
                add_filter('nitropack_cacheable_page', '__return_true', 999);
                break;
                
            case 'wp-rocket':
                add_filter('rocket_cache_reject_uri', 'seojuice_rocket_whitelist');
                add_filter('rocket_buffer', 'seojuice_protect_rocket_buffer', 999);
                break;
                
            case 'litespeed':
                add_filter('litespeed_buffer_finalize', 'seojuice_protect_litespeed_buffer', 999);
                add_filter('litespeed_optm_html_after_head', 'seojuice_litespeed_preserve');
                break;
                
            case 'w3-total-cache':
                add_filter('w3tc_processed_content', 'seojuice_protect_w3tc_buffer', 999);
                break;
                
            case 'wp-super-cache':
                add_filter('wp_super_cache_buffer', 'seojuice_protect_wpsc_buffer', 999);
                break;
                
            case 'wp-fastest-cache':
                add_filter('wpfc_buffer_callback_filter', 'seojuice_protect_wpfc_buffer', 999);
                break;
                
            case 'cache-enabler':
                add_filter('cache_enabler_before_store', 'seojuice_protect_ce_buffer', 999);
                break;
        }
    }
}
add_action('init', 'seojuice_add_cache_compatibility', 1);

function seojuice_rocket_whitelist(array $uri): array {
    return $uri;
}

function seojuice_protect_rocket_buffer(string $buffer): string {
    return $buffer;
}

function seojuice_protect_litespeed_buffer(string $buffer): string {
    return $buffer;
}

function seojuice_litespeed_preserve(string $content): string {
    return $content;
}

function seojuice_protect_w3tc_buffer(string $buffer): string {
    return $buffer;
}

function seojuice_protect_wpsc_buffer(string $buffer): string {
    return $buffer;
}

function seojuice_protect_wpfc_buffer(string $buffer): string {
    return $buffer;
}

function seojuice_protect_ce_buffer(string $buffer): string {
    return $buffer;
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
    
    $cache_names = array(
        'nitropack' => 'NitroPack',
        'wp-rocket' => 'WP Rocket',
        'litespeed' => 'LiteSpeed Cache',
        'w3-total-cache' => 'W3 Total Cache',
        'wp-super-cache' => 'WP Super Cache',
        'siteground-optimizer' => 'SiteGround Optimizer',
        'autoptimize' => 'Autoptimize',
        'hummingbird' => 'Hummingbird',
        'wp-fastest-cache' => 'WP Fastest Cache',
        'cache-enabler' => 'Cache Enabler'
    );
    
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
    
    $current_mode = get_option('seojuice_mode', SEOJUICE_MODE_SSR);
    $current_js_source = get_option('seojuice_js_source', SEOJUICE_JS_SOURCE_CDN);
    $cache_count = seojuice_get_cache_count();
    
    ?>
    <div class="wrap">
        <h1>SEOJuice Settings</h1>
        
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
            
            $cache_names = array(
                'nitropack' => 'NitroPack',
                'wp-rocket' => 'WP Rocket',
                'litespeed' => 'LiteSpeed Cache',
                'w3-total-cache' => 'W3 Total Cache',
                'wp-super-cache' => 'WP Super Cache',
                'siteground-optimizer' => 'SiteGround Optimizer',
                'autoptimize' => 'Autoptimize',
                'hummingbird' => 'Hummingbird',
                'wp-fastest-cache' => 'WP Fastest Cache',
                'cache-enabler' => 'Cache Enabler'
            );
            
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
    <?php
}

function seojuice_get_cache_count(): int {
    global $wpdb;
    $count = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->options} 
             WHERE option_name LIKE %s",
            '_transient_seojuice_api_%'
        )
    );
    return (int) $count;
}
