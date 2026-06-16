<?php
// SEOJuice footprint module: persistence helpers, version log, audit, removal.
// HOOK-FREE — safe to require from uninstall.php without loading the main plugin.

if (!defined('ABSPATH')) { exit; }

function seojuice_shared_meta_keys(): array {
    return array('_yoast_wpseo_metadesc', '_aioseop_description', 'rank_math_description', '_seopress_titles_desc');
}

// ---- relocated persistence helpers (moved verbatim from seojuice.php) ----
function seojuice_get_persisted_ids(int $post_id): array {
    $raw = get_post_meta($post_id, '_seojuice_persisted', true);
    $ids = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $raw;
    if (!is_array($ids)) {
        return array();
    }
    $ids = array_values(array_unique(array_map('intval', $ids)));
    sort($ids);
    return $ids;
}

function seojuice_mark_persisted(int $post_id, array $ids): void {
    $merged = array_merge(seojuice_get_persisted_ids($post_id), array_map('intval', $ids));
    $merged = array_values(array_unique($merged));
    sort($merged);
    update_post_meta($post_id, '_seojuice_persisted', wp_json_encode($merged));
}

function seojuice_drop_persisted(int $post_id, int $id): void {
    $remaining = array_values(array_filter(
        seojuice_get_persisted_ids($post_id),
        static function ($existing) use ($id) { return (int) $existing !== (int) $id; }
    ));
    update_post_meta($post_id, '_seojuice_persisted', wp_json_encode($remaining));
}

function seojuice_filter_persisted_from_api_data(array $api_data, array $persisted_ids): array {
    if (empty($persisted_ids)) {
        return $api_data;
    }
    $persisted = array_flip(array_map('intval', $persisted_ids));
    foreach (array('diffs', 'suggestions') as $key) {
        if (empty($api_data[$key]) || !is_array($api_data[$key])) {
            continue;
        }
        $api_data[$key] = array_values(array_filter(
            $api_data[$key],
            static function ($entry) use ($persisted) {
                return !(isset($entry['id']) && isset($persisted[(int) $entry['id']]));
            }
        ));
    }
    return $api_data;
}

function seojuice_remove_persisted_from_content(string $content, int $cs_id): string {
    if (strpos($content, 'data-seojuice-cs="' . $cs_id . '"') === false) {
        return $content;
    }
    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML(
        '<?xml encoding="UTF-8" ?><div id="seojuice-rm-root">' . $content . '</div>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    $root = $dom->getElementById('seojuice-rm-root');
    if (!$root) {
        return $content;
    }
    $xpath = new DOMXPath($dom);
    $nodes = $xpath->query('//' . '*[@data-seojuice-cs="' . $cs_id . '"]');
    foreach (iterator_to_array($nodes) as $node) {
        if (strtolower($node->nodeName) === 'a') {
            while ($node->firstChild) {
                $node->parentNode->insertBefore($node->firstChild, $node);
            }
            $node->parentNode->removeChild($node);
        } else {
            $node->parentNode->removeChild($node);
        }
    }

    $out = '';
    foreach ($root->childNodes as $c) {
        $out .= $dom->saveHTML($c);
    }
    return preg_replace('/^<\?xml[^>]*\?>\s*/', '', $out);
}

function seojuice_capture_meta_before(int $post_id): array {
    $before = array();
    foreach (seojuice_shared_meta_keys() as $key) {
        $present = metadata_exists('post', $post_id, $key);
        $before[$key] = array(
            'present' => $present,
            'value' => $present ? (string) get_post_meta($post_id, $key, true) : null,
        );
    }
    return $before;
}

function seojuice_get_history(int $post_id): array {
    $raw = get_post_meta($post_id, '_seojuice_history', true);
    $h = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $raw;
    return is_array($h) ? $h : array();
}

function seojuice_record_meta_version(int $post_id, int $cs_id, array $before, string $after, array $wrote = array()): void {
    $h = seojuice_get_history($post_id);
    $entry = array('cs' => $cs_id, 'ts' => time(), 'before' => $before, 'after' => $after);
    if (!empty($wrote)) { $entry['wrote'] = $wrote; }
    $h[] = $entry;
    update_post_meta($post_id, '_seojuice_history', wp_json_encode($h));
}

function seojuice_record_field_version(int $post_id, int $cs_id, string $field, $before_value, $wrote_value = null): void {
    $h = seojuice_get_history($post_id);
    $entry = array(
        'cs' => $cs_id, 'ts' => time(), 'before' => array(),
        'before_fields' => array($field => array('value' => $before_value)),
    );
    if ($wrote_value !== null) { $entry['wrote_fields'] = array($field => $wrote_value); }
    $h[] = $entry;
    update_post_meta($post_id, '_seojuice_history', wp_json_encode($h));
}

function seojuice_record_content_diff_version(int $post_id, int $cs_id, array $before): void {
    $h = seojuice_get_history($post_id);
    $entry = array('cs' => $cs_id, 'ts' => time(), 'type' => 'content_diff',
        'op' => isset($before['op']) ? (string) $before['op'] : 'replace',
        'before_html' => isset($before['before_html']) ? $before['before_html'] : null);
    if (!empty($before['anchor'])) { $entry['anchor'] = $before['anchor']; }
    if (isset($before['wrote_text'])) { $entry['wrote_text'] = $before['wrote_text']; }
    $h[] = $entry;
    update_post_meta($post_id, '_seojuice_history', wp_json_encode($h));
}

function seojuice_revert_changeset(int $post_id, int $cs_id): array {
    $h = seojuice_get_history($post_id);
    $kept = array();
    $skipped = array();
    $content_diff_handled = false;
    foreach ($h as $entry) {
        if ((int) ($entry['cs'] ?? 0) !== $cs_id) { $kept[] = $entry; continue; }
        if (($entry['type'] ?? '') === 'content_diff') {
            $content_diff_handled = true;
            $post = get_post($post_id);
            if ($post) {
                $res = seojuice_revert_content_diff($post->post_content, $entry, $cs_id, $entry['wrote_text'] ?? null);
                if ($res['reverted']) { wp_update_post(array('ID' => $post_id, 'post_content' => $res['content'])); }
                elseif (!empty($res['skipped'])) { $skipped[] = 'content'; }
            }
        }
        $wrote = (isset($entry['wrote']) && is_array($entry['wrote'])) ? $entry['wrote'] : null;
        foreach (($entry['before'] ?? array()) as $key => $rec) {
            if ($wrote !== null && array_key_exists($key, $wrote)
                && (string) get_post_meta($post_id, $key, true) !== (string) $wrote[$key]) {
                $skipped[] = $key;
                continue;
            }
            if (!empty($rec['present'])) { update_post_meta($post_id, $key, $rec['value']); }
            else { delete_post_meta($post_id, $key); }
        }
        $wf = (isset($entry['wrote_fields']) && is_array($entry['wrote_fields'])) ? $entry['wrote_fields'] : null;
        foreach (($entry['before_fields'] ?? array()) as $field => $rec) {
            if ($wf !== null && array_key_exists($field, $wf)) {
                $post = get_post($post_id);
                $cur = ($post && $field === 'post_title') ? (string) $post->post_title : '';
                if ($cur !== (string) $wf[$field]) { $skipped[] = $field; continue; }
            }
            wp_update_post(array('ID' => $post_id, $field => $rec['value']));
        }
    }
    update_post_meta($post_id, '_seojuice_history', wp_json_encode($kept));
    seojuice_drop_persisted($post_id, $cs_id);
    return array('skipped' => $skipped, 'content_diff' => $content_diff_handled);
}

// Alt text lives on the attachment (`_wp_attachment_image_alt`), not the content
// post, so the per-post version log above can't catch it. The apply path records
// each write under the content post's `_seojuice_alt_backups` map keyed by cs id:
//   array('<cs_id>' => array('att_id' => N, 'prior_alt' => '...'))
function seojuice_get_alt_backups(int $post_id): array {
    $raw = get_post_meta($post_id, '_seojuice_alt_backups', true);
    return is_array($raw) ? $raw : array();
}

// Restore a single cs's prior attachment alt, drop its backup entry + persisted id.
// Returns true if a backup existed and was restored.
function seojuice_restore_alt_backup(int $post_id, int $cs_id): bool {
    $backups = seojuice_get_alt_backups($post_id);
    $key = (string) $cs_id;
    if (!isset($backups[$key]) || !is_array($backups[$key])) {
        return false;
    }
    $att_id = isset($backups[$key]['att_id']) ? (int) $backups[$key]['att_id'] : 0;
    $prior  = isset($backups[$key]['prior_alt']) ? (string) $backups[$key]['prior_alt'] : '';
    $wrote  = isset($backups[$key]['wrote_alt']) ? (string) $backups[$key]['wrote_alt'] : null;
    if ($att_id) {
        // Drift-aware: if the client changed the alt after we wrote it, leave
        // their value untouched. Old backups (no 'wrote_alt') restore
        // unconditionally, preserving prior behavior.
        $current = (string) get_post_meta($att_id, '_wp_attachment_image_alt', true);
        if ($wrote !== null && $current !== $wrote) {
            // client edited after us — skip the value restore
        } elseif ($prior === '') {
            delete_post_meta($att_id, '_wp_attachment_image_alt');
        } else {
            update_post_meta($att_id, '_wp_attachment_image_alt', $prior);
        }
    }
    unset($backups[$key]);
    if (empty($backups)) {
        delete_post_meta($post_id, '_seojuice_alt_backups');
    } else {
        update_post_meta($post_id, '_seojuice_alt_backups', $backups);
    }
    seojuice_drop_persisted($post_id, $cs_id);
    return true;
}

// Restore every recorded attachment alt for a post, then drop the backup meta.
function seojuice_restore_all_alt_backups(int $post_id): void {
    foreach (array_keys(seojuice_get_alt_backups($post_id)) as $cs_id) {
        seojuice_restore_alt_backup($post_id, (int) $cs_id);
    }
    delete_post_meta($post_id, '_seojuice_alt_backups');
}

// attribute_set edits live in the post body but are tracked off the version log (no
// data-seojuice-cs marker — that would make /remove-all delete the whole element). The
// apply path records each write under the content post's `_seojuice_attr_backups` map
// keyed by cs id:
//   array('<cs_id>' => array('element_id' => '...', 'attribute_name' => 'aria-label',
//                            'prior_value' => '...', 'prior_present' => true|false))
function seojuice_get_attr_backups(int $post_id): array {
    $raw = get_post_meta($post_id, '_seojuice_attr_backups', true);
    return is_array($raw) ? $raw : array();
}

// Escape a string for use as an XPath string literal. XPath 1.0 has no escape
// sequence, so a value containing both ' and " must be assembled with concat().
// Lives here (not in seojuice.php) because uninstall.php loads ONLY this file and
// the attribute-restore path below depends on it.
function seojuice_xpath_literal(string $value): string {
    if (strpos($value, "'") === false) {
        return "'" . $value . "'";
    }
    if (strpos($value, '"') === false) {
        return '"' . $value . '"';
    }
    $parts = explode("'", $value);
    $pieces = array();
    foreach ($parts as $i => $part) {
        if ($i > 0) { $pieces[] = '"\'"'; }
        if ($part !== '') { $pieces[] = "'" . $part . "'"; }
    }
    return 'concat(' . implode(', ', $pieces) . ')';
}

// Restore a single cs's prior attribute on the located body element, drop its backup
// entry + persisted id. Re-parses FRESH body so it is drift-aware and order-independent:
// no-op if the backup is absent or the element is gone.
function seojuice_restore_attr_backup(int $post_id, int $cs_id): bool {
    $backups = seojuice_get_attr_backups($post_id);
    $key = (string) $cs_id;
    if (!isset($backups[$key]) || !is_array($backups[$key])) {
        return false;
    }
    $element_id    = isset($backups[$key]['element_id']) ? (string) $backups[$key]['element_id'] : '';
    $attribute     = isset($backups[$key]['attribute_name']) ? (string) $backups[$key]['attribute_name'] : '';
    $prior_value   = isset($backups[$key]['prior_value']) ? (string) $backups[$key]['prior_value'] : '';
    $prior_present = !empty($backups[$key]['prior_present']);

    $post = get_post($post_id);
    if ($post && $element_id !== '' && $attribute !== '') {
        $content = $post->post_content;
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8" ?><div id="seojuice-root">' . $content . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors(); libxml_use_internal_errors($prev);
        $root = $dom->getElementById('seojuice-root');
        if ($root) {
            $xpath = new DOMXPath($dom);
            $nodes = $xpath->query('//*[@id=' . seojuice_xpath_literal($element_id) . ']', $root);
            $target = ($nodes && $nodes->length > 0) ? $nodes->item(0) : null;
            if ($target instanceof DOMElement) {
                if ($prior_present) { $target->setAttribute($attribute, $prior_value); }
                else { $target->removeAttribute($attribute); }
                $out = '';
                foreach ($root->childNodes as $c) { $out .= $dom->saveHTML($c); }
                $out = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $out);
                wp_update_post(array('ID' => $post_id, 'post_content' => $out));
            }
        }
    }

    unset($backups[$key]);
    if (empty($backups)) {
        delete_post_meta($post_id, '_seojuice_attr_backups');
    } else {
        update_post_meta($post_id, '_seojuice_attr_backups', $backups);
    }
    seojuice_drop_persisted($post_id, $cs_id);
    return true;
}

// Restore every recorded body-attribute edit for a post, then drop the backup meta.
function seojuice_restore_all_attr_backups(int $post_id): void {
    foreach (array_keys(seojuice_get_attr_backups($post_id)) as $cs_id) {
        seojuice_restore_attr_backup($post_id, (int) $cs_id);
    }
    delete_post_meta($post_id, '_seojuice_attr_backups');
}

// Restore every recorded url_replace edit for a post: for each backup, locate the
// data-seojuice-cs="N" element, restore the original attribute, and strip the marker.
// Drops the backup meta when done.  Must be called BEFORE seojuice_remove_persisted_from_content
// so the marker is gone before the generic sweep runs — otherwise a tagged non-<a> element
// (e.g. <img>) would be deleted instead of restored.
//
// This function is intentionally self-contained (no call to seojuice_restore_url_backup in
// seojuice.php) because uninstall.php loads ONLY this file, not seojuice.php.
function seojuice_restore_all_url_backups(int $post_id): void {
    $backups = get_post_meta($post_id, '_seojuice_url_backups', true);
    if (!is_array($backups) || empty($backups)) {
        return;
    }

    // Process all backups against one fresh fetch of the post body, writing once.
    $post = get_post($post_id);
    if (!$post) {
        delete_post_meta($post_id, '_seojuice_url_backups');
        return;
    }
    $content = $post->post_content;
    $dirty   = false;

    foreach ($backups as $cs_id => $b) {
        if (!is_array($b)) { continue; }
        $cs_id  = (int) $cs_id;
        $action = isset($b['action']) ? (string) $b['action'] : 'replace';

        if ($action === 'replace') {
            $attr    = isset($b['attr'])    ? (string) $b['attr']    : '';
            $old_url = isset($b['old_url']) ? (string) $b['old_url'] : '';
            $new_url = isset($b['new_url']) ? (string) $b['new_url'] : '';
            $marker  = 'data-seojuice-cs="' . $cs_id . '"';
            if ($attr === '' || $old_url === '' || strpos($content, $marker) === false) {
                continue;
            }
            $dom  = new DOMDocument();
            $prev = libxml_use_internal_errors(true);
            $dom->loadHTML(
                '<?xml encoding="UTF-8" ?><div id="seojuice-rm-root">' . $content . '</div>',
                LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
            );
            libxml_clear_errors(); libxml_use_internal_errors($prev);
            $root = $dom->getElementById('seojuice-rm-root');
            if (!$root) { continue; }
            $xpath = new DOMXPath($dom);
            $nodes = $xpath->query('//*[@data-seojuice-cs="' . $cs_id . '"]', $root);
            foreach (iterator_to_array($nodes) as $el) {
                if (!($el instanceof DOMElement)) { continue; }
                // Swap the attribute back only if it still holds the value we wrote
                // (drift-safe — don't clobber a manual edit), but ALWAYS strip our marker
                // so the generic persisted-sweep below can't delete this element.
                if ($new_url === '' || $el->getAttribute($attr) === $new_url) {
                    $el->setAttribute($attr, $old_url);
                }
                $el->removeAttribute('data-seojuice-cs');
            }
            $out = '';
            foreach ($root->childNodes as $c) { $out .= $dom->saveHTML($c); }
            $content = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $out);
            $dirty   = true;
        } elseif ($action === 'unlink') {
            // For unlink, the element was removed and comment markers left. Reinsert all.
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
            if (strpos($content, $needle) === false || empty($htmls)) { continue; }
            $dom  = new DOMDocument();
            $prev = libxml_use_internal_errors(true);
            $dom->loadHTML(
                '<?xml encoding="UTF-8" ?><div id="seojuice-rm-root">' . $content . '</div>',
                LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
            );
            libxml_clear_errors(); libxml_use_internal_errors($prev);
            $root = $dom->getElementById('seojuice-rm-root');
            if (!$root) { continue; }
            $xpath    = new DOMXPath($dom);
            $comments = $xpath->query('//comment()[contains(., "' . $needle . '")]', $root);
            // Snapshot comment nodes BEFORE mutating the DOM to avoid live-list corruption.
            $comment_nodes = ($comments && $comments->length > 0)
                ? iterator_to_array($comments, false)
                : array();
            if (empty($comment_nodes)) { continue; }
            $pairs = min(count($comment_nodes), count($htmls));
            for ($i = 0; $i < $pairs; $i++) {
                $marker_node = $comment_nodes[$i];
                $tmp  = new DOMDocument();
                $p2   = libxml_use_internal_errors(true);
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
            $content = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $out);
            $dirty   = true;
        }
    }

    if ($dirty) {
        wp_update_post(array('ID' => $post_id, 'post_content' => $content));
    }
    delete_post_meta($post_id, '_seojuice_url_backups');
}

function seojuice_restore_post_from_history(int $post_id): array {
    $h = seojuice_get_history($post_id);
    $skipped = array();
    // Reverse-replay: applying each entry's `before` latest->earliest lands on
    // the earliest entry's before = the true pre-SEOJuice value. Drift-aware:
    // if the client edited a key/field since we wrote it, leave their value.
    for ($i = count($h) - 1; $i >= 0; $i--) {
        $entry = $h[$i];
        $wrote = (isset($entry['wrote']) && is_array($entry['wrote'])) ? $entry['wrote'] : null;
        foreach (($entry['before'] ?? array()) as $key => $rec) {
            if ($wrote !== null && array_key_exists($key, $wrote)
                && (string) get_post_meta($post_id, $key, true) !== (string) $wrote[$key]) {
                $skipped[] = $key;
                continue;
            }
            if (!empty($rec['present'])) { update_post_meta($post_id, $key, $rec['value']); }
            else { delete_post_meta($post_id, $key); }
        }
        $wf = (isset($entry['wrote_fields']) && is_array($entry['wrote_fields'])) ? $entry['wrote_fields'] : null;
        if (!empty($entry['before_fields']) && is_array($entry['before_fields'])) {
            foreach ($entry['before_fields'] as $field => $rec) {
                if ($wf !== null && array_key_exists($field, $wf)) {
                    $post = get_post($post_id);
                    $cur = ($post && $field === 'post_title') ? (string) $post->post_title : '';
                    if ($cur !== (string) $wf[$field]) { $skipped[] = $field; continue; }
                }
                wp_update_post(array('ID' => $post_id, $field => $rec['value']));
            }
        }
    }
    delete_post_meta($post_id, '_seojuice_history');
    return array('skipped' => $skipped);
}

function seojuice_collect_footprint(): array {
    $option_keys = array('seojuice_api_key', 'seojuice_connected', 'seojuice_connected_date',
        'seojuice_default_category', 'seojuice_js_source', 'seojuice_mode', 'seojuice_version', 'seojuice_footer_backlink');
    $options_present = array();
    foreach ($option_keys as $o) { if (get_option($o, null) !== null) { $options_present[] = $o; } }

    $posts = get_posts(array(
        'post_type' => 'any', 'post_status' => 'any', 'posts_per_page' => -1,
        'fields' => 'ids',
        'meta_query' => array('relation' => 'OR',
            array('key' => '_seojuice_published', 'compare' => 'EXISTS'),
            array('key' => '_seojuice_history', 'compare' => 'EXISTS'),
            array('key' => '_seojuice_persisted', 'compare' => 'EXISTS'),
            array('key' => '_seojuice_alt_backups', 'compare' => 'EXISTS'),
            array('key' => '_seojuice_attr_backups', 'compare' => 'EXISTS'),
            array('key' => '_seojuice_url_backups', 'compare' => 'EXISTS'),
        ),
    ));

    $out = array();
    foreach ($posts as $pid) {
        $history = seojuice_get_history($pid);
        $out[] = array(
            'id' => $pid,
            'created_by_seojuice' => ((bool) get_post_meta($pid, '_seojuice_published', true))
                && ((string) get_post_meta($pid, '_seojuice_suggestion_id', true) !== ''),
            'meta_changes' => count($history),
            'persisted_edit_ids' => seojuice_get_persisted_ids($pid),
            'history' => $history,
        );
    }
    return array('options' => $options_present, 'posts' => $out, 'post_count' => count($out));
}

function seojuice_clean_post_footprint(int $post_id): void {
    // 0.5 revert surgical content_diff edits BEFORE the version log is deleted in step 1.
    //     Iterate newest->oldest so stacked patches on the same region unwind cleanly.
    $history = seojuice_get_history($post_id);
    $post = get_post($post_id);
    if ($post) {
        $content = $post->post_content;
        $changed = false;
        for ($i = count($history) - 1; $i >= 0; $i--) {
            $entry = $history[$i];
            if (($entry['type'] ?? '') !== 'content_diff') { continue; }
            $res = seojuice_revert_content_diff($content, $entry, (int) ($entry['cs'] ?? 0), $entry['wrote_text'] ?? null);
            if ($res['reverted']) { $content = $res['content']; $changed = true; }
        }
        if ($changed) { wp_update_post(array('ID' => $post_id, 'post_content' => $content)); }
    }
    // 1. restore shared SEO metas via reverse-replay of the version log (also deletes _seojuice_history)
    seojuice_restore_post_from_history($post_id);
    // 2. restore url_replace edits (swap attr back, strip data-seojuice-cs marker) BEFORE
    //    the generic persisted-element sweep, so the marker is gone and the element is not
    //    deleted by seojuice_remove_persisted_from_content (which deletes non-<a> elements).
    seojuice_restore_all_url_backups($post_id);
    // 2b. surgically revert remaining persisted content edits, then save if changed
    $persisted = seojuice_get_persisted_ids($post_id);
    if (!empty($persisted)) {
        $post = get_post($post_id);
        if ($post) {
            $content = $post->post_content;
            foreach ($persisted as $cs) { $content = seojuice_remove_persisted_from_content($content, (int) $cs); }
            if ($content !== $post->post_content) {
                wp_update_post(array('ID' => $post_id, 'post_content' => $content));
            }
        }
    }
    // 3. restore any attachment alt text (lives off-post) then drop the backup map
    seojuice_restore_all_alt_backups($post_id);
    // 3b. restore any body-attribute edits (tracked off the version log) then drop the map
    seojuice_restore_all_attr_backups($post_id);
    // 4. delete owned metas (created posts are KEPT — only ownership meta removed)
    foreach (array('_seojuice_published','_seojuice_suggestion_id','_seojuice_published_date',
        '_seojuice_keywords','_seojuice_website_id','_seojuice_persisted','_seojuice_backups','_seojuice_backup','_seojuice_alt_backups','_seojuice_attr_backups','_seojuice_url_backups') as $k) {
        delete_post_meta($post_id, $k);
    }
}

function seojuice_remove_all_footprint(array $opts = array()): array {
    $fp = seojuice_collect_footprint();
    foreach ($fp['posts'] as $p) { seojuice_clean_post_footprint((int) $p['id']); }

    foreach (array('seojuice_api_key','seojuice_connected','seojuice_connected_date',
        'seojuice_default_category','seojuice_js_source','seojuice_mode','seojuice_version','seojuice_footer_backlink') as $o) {
        delete_option($o);
    }
    global $wpdb;
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_seojuice_%' OR option_name LIKE '_transient_timeout_seojuice_%'");

    return array('posts_cleaned' => count($fp['posts']), 'options_deleted' => count($fp['options']));
}

function seojuice_revert_content_diff(string $content, array $entry, int $cs_id, ?string $wrote_html = null): array {
    $marker = 'data-seojuice-cs="' . $cs_id . '"';
    $op = isset($entry['op']) ? (string) $entry['op'] : 'replace';
    if ($op === 'insert_before' || $op === 'insert_after') {
        if (strpos($content, $marker) === false) { return array('content'=>$content,'reverted'=>false,'skipped'=>true); }
        return array('content'=>seojuice_remove_persisted_from_content($content, $cs_id), 'reverted'=>true, 'skipped'=>false);
    }
    if ($op === 'delete') { return seojuice_reinsert_deleted($content, $cs_id, $entry); }
    // replace/rewrite
    if (strpos($content, $marker) === false) { return array('content'=>$content,'reverted'=>false,'skipped'=>true); }
    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8" ?><div id="seojuice-rm-root">' . $content . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    $root = $dom->getElementById('seojuice-rm-root');
    $xpath = new DOMXPath($dom);
    $nodes = $xpath->query('//*[@data-seojuice-cs="' . $cs_id . '"]', $root);
    if (!$nodes || $nodes->length === 0) { return array('content'=>$content,'reverted'=>false,'skipped'=>true); }
    $target = $nodes->item(0);
    if ($wrote_html !== null && trim($target->textContent) !== trim($wrote_html)) {
        return array('content'=>$content,'reverted'=>false,'skipped'=>true);
    }
    while ($target->firstChild) { $target->removeChild($target->firstChild); }
    $before = isset($entry['before_html']) ? (string) $entry['before_html'] : '';
    if ($before !== '') {
        $tmp = new DOMDocument();
        $p2 = libxml_use_internal_errors(true);
        $tmp->loadHTML('<?xml encoding="UTF-8" ?><div id="f">' . $before . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors(); libxml_use_internal_errors($p2);
        $w = $tmp->getElementById('f');
        if ($w) { foreach (iterator_to_array($w->childNodes) as $ch) { $target->appendChild($dom->importNode($ch, true)); } }
    }
    $target->removeAttribute('data-seojuice-cs');
    $out = '';
    foreach ($root->childNodes as $c) { $out .= $dom->saveHTML($c); }
    return array('content'=>preg_replace('/^<\?xml[^>]*\?>\s*/', '', $out), 'reverted'=>true, 'skipped'=>false);
}

function seojuice_reinsert_deleted(string $content, int $cs_id, array $entry): array {
    $needle = 'seojuice-cs=' . $cs_id . ' deleted';
    if (strpos($content, $needle) === false) { return array('content'=>$content,'reverted'=>false,'skipped'=>true); }
    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8" ?><div id="seojuice-rm-root">' . $content . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    $root = $dom->getElementById('seojuice-rm-root');
    $xpath = new DOMXPath($dom);
    $comments = $xpath->query('//comment()[contains(., "' . $needle . '")]', $root);
    if (!$comments || $comments->length === 0) { return array('content'=>$content,'reverted'=>false,'skipped'=>true); }
    $marker = $comments->item(0);
    $before = isset($entry['before_html']) ? (string) $entry['before_html'] : '';
    if ($before !== '') {
        $tmp = new DOMDocument();
        $p2 = libxml_use_internal_errors(true);
        $tmp->loadHTML('<?xml encoding="UTF-8" ?><div id="f">' . $before . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors(); libxml_use_internal_errors($p2);
        $w = $tmp->getElementById('f');
        if ($w && $w->firstChild) { $marker->parentNode->replaceChild($dom->importNode($w->firstChild, true), $marker); }
    } else { $marker->parentNode->removeChild($marker); }
    $out = '';
    foreach ($root->childNodes as $c) { $out .= $dom->saveHTML($c); }
    return array('content'=>preg_replace('/^<\?xml[^>]*\?>\s*/', '', $out), 'reverted'=>true, 'skipped'=>false);
}
