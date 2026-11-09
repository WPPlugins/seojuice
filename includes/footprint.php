<?php
// SEOJuice footprint module: persistence helpers, version log, audit, removal.
// HOOK-FREE — safe to require from uninstall.php without loading the main plugin.

if (!defined('ABSPATH')) { exit; }

// update_post_meta() unslashes its value (core expects slashed data), recursively
// for arrays. Every plugin meta write goes through here so backslashes in JSON
// strings and array values survive.
function seojuice_update_post_meta($post_id, $key, $value) {
    return update_post_meta($post_id, $key, wp_slash($value));
}

// wp_update_post() unslashes its input (core expects slashed data). Every plugin
// write goes through here so backslashes in post content/titles survive a save.
function seojuice_update_post(array $data, $wp_error = false) {
    return wp_update_post(wp_slash($data), $wp_error);
}

// Multiset of "tag|attribute" keys (plus "tag|" once per element) for a body.
function seojuice_markup_signature(string $content): array {
    $sig = array();
    $tp = new WP_HTML_Tag_Processor($content);
    while ($tp->next_tag()) {
        $tag = strtolower((string) $tp->get_tag());
        $sig[$tag . '|'] = ($sig[$tag . '|'] ?? 0) + 1;
        foreach ((array) $tp->get_attribute_names_with_prefix('') as $name) {
            $key = $tag . '|' . strtolower((string) $name);
            $sig[$key] = ($sig[$key] ?? 0) + 1;
        }
    }
    return $sig;
}

// First tag or attribute that WordPress's save-time kses filter would remove from
// $content, as "tag" or "tag[attr]"; null when kses keeps all markup. Entity, quote
// and whitespace normalisation never counts. When the markup cannot be judged
// (no tag processor) answers 'unknown' so callers do not save.
function seojuice_kses_first_loss(string $content): ?string {
    if (!function_exists('wp_filter_post_kses') || has_filter('content_save_pre', 'wp_filter_post_kses') === false) {
        return null;
    }
    if (!class_exists('WP_HTML_Tag_Processor')) {
        return 'unknown';
    }
    $after = wp_unslash(wp_filter_post_kses(wp_slash($content)));
    $before_sig = seojuice_markup_signature($content);
    $after_sig  = seojuice_markup_signature((string) $after);
    foreach ($before_sig as $key => $n) {
        if (($after_sig[$key] ?? 0) < $n) {
            list($tag, $attr) = explode('|', $key, 2);
            return $attr === '' ? $tag : $tag . '[' . $attr . ']';
        }
    }
    return null;
}

// True when saving $content through wp_update_post would make kses remove markup.
// Plugin REST requests run with no current user, so core applies kses to every
// post_content save; markup the author was allowed to save (iframe, script, form,
// svg) would be stripped. Callers skip the save instead of damaging the post.
function seojuice_save_would_strip_content(string $content): bool {
    return seojuice_kses_first_loss($content) !== null;
}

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
    seojuice_update_post_meta($post_id, '_seojuice_persisted', wp_json_encode($merged));
}

function seojuice_drop_persisted(int $post_id, int $id): void {
    $remaining = array_values(array_filter(
        seojuice_get_persisted_ids($post_id),
        static function ($existing) use ($id) { return (int) $existing !== (int) $id; }
    ));
    seojuice_update_post_meta($post_id, '_seojuice_persisted', wp_json_encode($remaining));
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

function seojuice_collapse_ws(string $s): string {
    return trim((string) preg_replace('/\s+/u', ' ', $s));
}

// True only for the exact shape seojuice_insert_tagged_link writes: href, class exactly
// "seojuice-link", the marker, and text-only children.
function seojuice_is_canonical_inserted_link(DOMElement $node): bool {
    if ($node->getAttribute('class') !== 'seojuice-link') { return false; }
    foreach ($node->attributes as $attr) {
        if ($attr->name === 'href' || $attr->name === 'data-seojuice-cs') { continue; }
        if ($attr->name === 'class' && $attr->value === 'seojuice-link') { continue; }
        return false;
    }
    foreach ($node->childNodes as $child) {
        if ($child->nodeType !== XML_TEXT_NODE) { return false; }
    }
    return true;
}

// Unproven means keep. Removes an element only when $wrote_text proves SEOJuice inserted
// it and its text is unchanged; unwraps only the canonical inserted link; otherwise
// strips just the marker. $outcome: removed|unwrapped|marker_stripped|absent.
function seojuice_remove_persisted_from_content(string $content, int $cs_id, ?string $wrote_text = null, ?string &$outcome = null): string {
    $outcome = 'absent';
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
    $seen = array();
    foreach (iterator_to_array($nodes) as $node) {
        if (!($node instanceof DOMElement)) { continue; }
        $is_a = strtolower($node->nodeName) === 'a';
        if ($is_a && seojuice_is_canonical_inserted_link($node)) {
            while ($node->firstChild) {
                $node->parentNode->insertBefore($node->firstChild, $node);
            }
            $node->parentNode->removeChild($node);
            $seen['unwrapped'] = true;
        } elseif (!$is_a && $wrote_text !== null
            && seojuice_collapse_ws($node->textContent) === seojuice_collapse_ws($wrote_text)) {
            $node->parentNode->removeChild($node);
            $seen['removed'] = true;
        } else {
            $node->removeAttribute('data-seojuice-cs');
            $seen['marker_stripped'] = true;
        }
    }
    foreach (array('marker_stripped', 'removed', 'unwrapped') as $o) {
        if (isset($seen[$o])) { $outcome = $o; break; }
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
    seojuice_update_post_meta($post_id, '_seojuice_history', wp_json_encode($h));
}

function seojuice_record_field_version(int $post_id, int $cs_id, string $field, $before_value, $wrote_value = null, array $meta_before = array(), array $meta_wrote = array()): void {
    $h = seojuice_get_history($post_id);
    $entry = array(
        'cs' => $cs_id, 'ts' => time(), 'before' => $meta_before,
        'before_fields' => array($field => array('value' => $before_value)),
    );
    if ($wrote_value !== null) { $entry['wrote_fields'] = array($field => $wrote_value); }
    if (!empty($meta_wrote)) { $entry['wrote'] = $meta_wrote; }
    $h[] = $entry;
    seojuice_update_post_meta($post_id, '_seojuice_history', wp_json_encode($h));
}

function seojuice_record_content_diff_version(int $post_id, int $cs_id, array $before): void {
    $h = seojuice_get_history($post_id);
    $entry = array('cs' => $cs_id, 'ts' => time(), 'type' => 'content_diff',
        'op' => isset($before['op']) ? (string) $before['op'] : 'replace',
        'before_html' => isset($before['before_html']) ? $before['before_html'] : null);
    if (!empty($before['anchor'])) { $entry['anchor'] = $before['anchor']; }
    if (isset($before['wrote_text'])) { $entry['wrote_text'] = $before['wrote_text']; }
    $h[] = $entry;
    seojuice_update_post_meta($post_id, '_seojuice_history', wp_json_encode($h));
}

// Index of the nearest entry after $i, from another changeset, whose $section
// (`before` or `before_fields`) records $key; null when none. That entry wrote
// over entry $i's value, so it now owns the live value for $key.
function seojuice_history_next_owner(array $h, int $i, int $cs_id, string $section, string $key): ?int {
    for ($j = $i + 1, $n = count($h); $j < $n; $j++) {
        if ((int) ($h[$j]['cs'] ?? 0) === $cs_id) { continue; }
        if (isset($h[$j][$section]) && is_array($h[$j][$section]) && array_key_exists($key, $h[$j][$section])) {
            return $j;
        }
    }
    return null;
}

// Title variables an SEO plugin template can hold; a pin replaces them with the old post_title.
function seojuice_title_template_vars(): array {
    return array('%%title%%', '%title%', '%%post_title%%');
}

// A history entry written by a heading change: it records post_title in before_fields.
function seojuice_history_is_heading(array $e): bool {
    return ($e['type'] ?? '') !== 'content_diff'
        && isset($e['before_fields']['post_title']) && is_array($e['before_fields']['post_title']);
}

// A search-title rollback hands its key to the heading entries that passed it through
// (spec 2.4). Those entries recorded the title key with before equal to this entry's wrote.
// Leaving the key as it is, or restoring a value that is empty or built from post_title,
// would let the heading show in the search title. So the key gets the pin the heading
// needs (the restored template with the old post_title), and the heading entries take it
// over: the first one restores the title's before, so rolling it back removes the pin.
// Returns false when no heading entry follows, so the plain splice rules apply.
function seojuice_revert_title_into_headings(int $post_id, array &$h, int $i, string $key, array $rec, string $s_wrote, array &$key_out): bool {
    $chain = array();
    $expected = $s_wrote;
    $cs_id = (int) ($h[$i]['cs'] ?? 0);
    $follow = null;
    for ($j = $i + 1, $n = count($h); $j < $n; $j++) {
        $e = $h[$j];
        if ((int) ($e['cs'] ?? 0) === $cs_id || !isset($e['before'][$key])) { continue; }
        $b = $e['before'][$key];
        $passes = seojuice_history_is_heading($e) && !empty($b['present'])
            && (string) ($b['value'] ?? '') === $expected
            && isset($e['wrote']) && is_array($e['wrote']) && array_key_exists($key, $e['wrote']);
        if (!$passes) { $follow = $j; break; }
        $chain[] = $j;
        $expected = (string) $e['wrote'][$key];
    }
    if (!$chain) { return false; }

    if ($follow === null && (string) get_post_meta($post_id, $key, true) !== $expected) {
        $key_out[$key] = 'kept_edit';
        return true;
    }
    $rec_val = (string) ($rec['value'] ?? '');
    $final = array('present' => !empty($rec['present']), 'value' => $rec_val);
    $tpl = $rec_val;
    if ($tpl === '' && function_exists('seojuice_default_title_template')) {
        $post = get_post($post_id);
        $tpl = seojuice_default_title_template($key, $post ? (string) ($post->post_type ?? 'post') : 'post');
    }
    $has_var = false;
    foreach (seojuice_title_template_vars() as $v) { if (strpos($tpl, $v) !== false) { $has_var = true; break; } }
    if ($has_var) {
        $old = (string) ($h[$chain[0]]['before_fields']['post_title']['value'] ?? '');
        $final = array('present' => true, 'value' => str_replace(seojuice_title_template_vars(), $old, $tpl));
    }
    foreach ($chain as $n => $j) {
        $h[$j]['before'][$key] = $n === 0 ? $rec : $final;
        $h[$j]['wrote'][$key] = $final['value'];
    }
    if ($follow !== null) {
        $fb = $h[$follow]['before'][$key];
        if (!empty($fb['present']) && (string) ($fb['value'] ?? '') === $expected) { $h[$follow]['before'][$key] = $final; }
        return true;
    }
    if ($final['present']) { seojuice_update_post_meta($post_id, $key, $final['value']); $key_out[$key] = 'restored'; }
    else { delete_post_meta($post_id, $key); $key_out[$key] = 'absent_restored'; }
    return true;
}

// Without an SEO plugin a heading is held by the pin key. When no search title is live
// after a rollback and a heading entry never wrote its pin (it was applied while a
// search title overrode the title), write the pin now: the pre-heading post_title.
function seojuice_guard_core_pin(int $post_id, array &$h): void {
    $pin = '_seojuice_h1_pin';
    if ((string) get_post_meta($post_id, '_seojuice_seo_title', true) !== ''
        || (string) get_post_meta($post_id, $pin, true) !== '') { return; }
    $open = array();
    foreach ($h as $j => $e) {
        if (seojuice_history_is_heading($e) && isset($e['wrote'][$pin]) && (string) $e['wrote'][$pin] === '') { $open[] = $j; }
    }
    if (!$open) { return; }
    $old = (string) ($h[$open[0]]['before_fields']['post_title']['value'] ?? '');
    if ($old === '') { return; }
    seojuice_update_post_meta($post_id, $pin, $old);
    foreach ($open as $n => $j) {
        $h[$j]['wrote'][$pin] = $old;
        if ($n > 0) { $h[$j]['before'][$pin] = array('present' => true, 'value' => $old); }
    }
}

// Returns skipped (keys and fields left because the client changed them), content_diff,
// outcome, and key_outcomes: key or field => restored | kept_edit | absent_restored.
// A key handed to a later live change has no outcome: it stays as that change left it.
function seojuice_revert_changeset(int $post_id, int $cs_id): array {
    $h = seojuice_get_history($post_id);
    $drop = array();
    $skipped = array();
    $key_out = array();
    $own_title_touched = false;
    $content_diff_handled = false;
    $outcome = null;
    $blocked = false;
    foreach (array_keys($h) as $i) {
        $entry = $h[$i];
        if ((int) ($entry['cs'] ?? 0) !== $cs_id) { continue; }
        if (($entry['type'] ?? '') === 'content_diff') {
            $content_diff_handled = true;
            $post = get_post($post_id);
            if ($post) {
                $res = seojuice_revert_content_diff($post->post_content, $entry, $cs_id, $entry['wrote_text'] ?? null);
                if ($res['content'] !== $post->post_content && seojuice_save_would_strip_content((string) $post->post_content)) {
                    $blocked = true;
                    $outcome = 'blocked';
                    continue;
                }
                if ($res['content'] !== $post->post_content) { seojuice_update_post(array('ID' => $post_id, 'post_content' => $res['content'])); }
                if (!$res['reverted'] && !empty($res['skipped'])) { $skipped[] = 'content'; }
                if (isset($res['outcome'])) { $outcome = $res['outcome']; }
                $co = (string) ($res['outcome'] ?? '');
                if (in_array($co, array('drift_kept', 'marker_stripped'), true)) { $key_out['content'] = 'kept_edit'; }
                elseif (!empty($res['reverted'])) { $key_out['content'] = 'restored'; }
            }
        }
        $drop[$i] = true;
        // A later live change wrote over this key: leave the live value and hand
        // this entry's before to that change, so rolling it back skips this value.
        $wrote = (isset($entry['wrote']) && is_array($entry['wrote'])) ? $entry['wrote'] : null;
        foreach (($entry['before'] ?? array()) as $key => $rec) {
            if ($key === '_seojuice_seo_title') { $own_title_touched = true; }
            // A search title followed by heading entries that passed its key through.
            if ($wrote !== null && array_key_exists($key, $wrote) && !seojuice_history_is_heading($entry)
                && seojuice_revert_title_into_headings($post_id, $h, $i, (string) $key, $rec, (string) $wrote[$key], $key_out)) {
                continue;
            }
            // Only an entry that proves what it wrote may chain: when the next
            // entry's before is that write, hand it this before value. When a client
            // value sits between them, the next entry already restores the client
            // value; drop this record. Legacy entries (no wrote) keep the blind replay.
            $owner = ($wrote !== null && array_key_exists($key, $wrote))
                ? seojuice_history_next_owner($h, $i, $cs_id, 'before', (string) $key) : null;
            if ($owner !== null) {
                $next = $h[$owner]['before'][$key];
                if (!empty($next['present']) && (string) ($next['value'] ?? '') === (string) $wrote[$key]) {
                    $h[$owner]['before'][$key] = $rec;
                }
                continue;
            }
            if ($wrote !== null && array_key_exists($key, $wrote)
                && (string) get_post_meta($post_id, $key, true) !== (string) $wrote[$key]) {
                $skipped[] = $key;
                $key_out[$key] = 'kept_edit';
                continue;
            }
            if (!empty($rec['present'])) { seojuice_update_post_meta($post_id, $key, $rec['value']); $key_out[$key] = 'restored'; }
            else { delete_post_meta($post_id, $key); $key_out[$key] = 'absent_restored'; }
        }
        $wf = (isset($entry['wrote_fields']) && is_array($entry['wrote_fields'])) ? $entry['wrote_fields'] : null;
        foreach (($entry['before_fields'] ?? array()) as $field => $rec) {
            $owner = ($wf !== null && array_key_exists($field, $wf))
                ? seojuice_history_next_owner($h, $i, $cs_id, 'before_fields', (string) $field) : null;
            if ($owner !== null) {
                if ((string) ($h[$owner]['before_fields'][$field]['value'] ?? '') === (string) $wf[$field]) {
                    $h[$owner]['before_fields'][$field] = $rec;
                }
                continue;
            }
            if ($wf !== null && array_key_exists($field, $wf)) {
                $post = get_post($post_id);
                $cur = ($post && $field === 'post_title') ? (string) $post->post_title : '';
                if ($cur !== (string) $wf[$field]) { $skipped[] = $field; $key_out[$field] = 'kept_edit'; continue; }
            }
            seojuice_update_post(array('ID' => $post_id, $field => $rec['value']));
            $key_out[$field] = 'restored';
        }
    }
    $kept = array();
    foreach ($h as $i => $entry) {
        if (!isset($drop[$i])) { $kept[] = $entry; }
    }
    if ($own_title_touched) { seojuice_guard_core_pin($post_id, $kept); }
    seojuice_update_post_meta($post_id, '_seojuice_history', wp_json_encode($kept));
    if (!$blocked) { seojuice_drop_persisted($post_id, $cs_id); }
    return array('skipped' => $skipped, 'content_diff' => $content_diff_handled, 'outcome' => $outcome, 'key_outcomes' => $key_out);
}

// Alt text lives on the attachment (`_wp_attachment_image_alt`), not the content
// post, so the per-post version log above can't catch it. The apply path records
// each write under the content post's `_seojuice_alt_backups` map keyed by cs id:
//   array('<cs_id>' => array('att_id' => N, 'prior_alt' => '...'))
function seojuice_get_alt_backups(int $post_id): array {
    $raw = get_post_meta($post_id, '_seojuice_alt_backups', true);
    return is_array($raw) ? $raw : array();
}

// Raw (attr, value) URL pairs an <img> exposes: src, data-src, data-lazy-src,
// data-original, and every srcset entry. Shared by the inline alt fill (apply) and
// its revert, so both see the same "match" identity: "<attr>:<raw value>".
function seojuice_img_url_pairs($tp): array {
    $pairs = array();
    foreach (array('src', 'data-src', 'data-lazy-src', 'data-original') as $attr) {
        $v = $tp->get_attribute($attr);
        if (is_string($v) && $v !== '') {
            $pairs[] = array($attr, $v);
        }
    }
    $ss = $tp->get_attribute('srcset');
    if (is_string($ss) && $ss !== '') {
        foreach (explode(',', $ss) as $entry) {
            $parts = preg_split('/\s+/', trim($entry));
            if (!empty($parts[0])) {
                $pairs[] = array('srcset', $parts[0]);
            }
        }
    }
    return $pairs;
}

// Current alt of the tag as array(present, value). A bare `alt` attribute is
// present with an empty value.
function seojuice_img_alt_state($tp): array {
    $v = $tp->get_attribute('alt');
    if ($v === null) {
        return array(false, '');
    }
    return array(true, is_string($v) ? $v : '');
}

// Inline entry revert: restore each item only where the matching <img> still
// carries exactly the alt we wrote. An item records the index of its copy among
// the images with the same match; that copy is tried first. If it exists but its
// alt drifted, the item is kept (never re-pointed at another copy). If the copy
// is gone (fewer matching images now), fall back to the first unconsumed copy
// that still carries our alt. Returns array(content, restored_count).
function seojuice_restore_inline_alt_items(string $content, array $items): array {
    if (!class_exists('WP_HTML_Tag_Processor') || empty($items)) {
        return array($content, 0);
    }
    $consumed = array(); // img ordinal => true
    $restored = 0;
    foreach ($items as $item) {
        if (!is_array($item) || !isset($item['match'], $item['wrote_value'])) {
            continue;
        }
        $match   = (string) $item['match'];
        $wrote   = (string) $item['wrote_value'];
        $present = !empty($item['prior_present']);
        $prior   = isset($item['prior_value']) ? (string) $item['prior_value'] : '';
        $want    = isset($item['index']) ? (int) $item['index'] : null;
        // Pass 1: collect matching copies.
        $tp  = new WP_HTML_Tag_Processor($content);
        $ord = -1;
        $copies = array(); // match-index => array(ordinal, alt_present, alt_value)
        while ($tp->next_tag('img')) {
            $ord++;
            $hit = false;
            foreach (seojuice_img_url_pairs($tp) as $pair) {
                if ($pair[0] . ':' . $pair[1] === $match) { $hit = true; break; }
            }
            if (!$hit) { continue; }
            list($has_alt, $cur) = seojuice_img_alt_state($tp);
            $copies[] = array($ord, $has_alt, $cur);
        }
        $target = null;
        if ($want !== null && isset($copies[$want])) {
            $c = $copies[$want];
            if (!isset($consumed[$c[0]]) && $c[1] && $c[2] === $wrote) { $target = $c[0]; }
        } else {
            foreach ($copies as $c) {
                if (!isset($consumed[$c[0]]) && $c[1] && $c[2] === $wrote) { $target = $c[0]; break; }
            }
        }
        if ($target === null) { continue; }
        // Pass 2: edit the chosen ordinal.
        $tp  = new WP_HTML_Tag_Processor($content);
        $ord = -1;
        while ($tp->next_tag('img')) {
            $ord++;
            if ($ord !== $target) { continue; }
            if ($present) {
                $tp->set_attribute('alt', $prior);
                $content = $tp->get_updated_html();
            } else {
                $tp->remove_attribute('alt');
                $after = $tp->get_updated_html();
                // remove_attribute() leaves the whitespace that separated it; drop
                // that one doubled space so the tag is byte-identical to the original.
                $d = 0;
                $n = min(strlen($content), strlen($after));
                while ($d < $n && $content[$d] === $after[$d]) { $d++; }
                if ($d > 0 && $d < strlen($after) && ctype_space($after[$d]) && ctype_space($after[$d - 1])) {
                    $after = substr($after, 0, $d) . substr($after, $d + 1);
                }
                $content = $after;
            }
            break;
        }
        $consumed[$target] = true;
        $restored++;
    }
    return array($content, $restored);
}

// Restore a single attachment-alt part (att_id/prior_alt/wrote_alt), drift-aware.
function seojuice_restore_attachment_alt_part(array $part): bool {
    $att_id = isset($part['att_id']) ? (int) $part['att_id'] : 0;
    $prior  = isset($part['prior_alt']) ? (string) $part['prior_alt'] : '';
    $wrote  = isset($part['wrote_alt']) ? (string) $part['wrote_alt'] : null;
    if (!$att_id) {
        return false;
    }
    // Drift-aware: if the client changed the alt after we wrote it, leave
    // their value untouched. Old backups (no 'wrote_alt') restore
    // unconditionally, preserving prior behavior.
    $current = (string) get_post_meta($att_id, '_wp_attachment_image_alt', true);
    if ($wrote !== null && $current !== $wrote) {
        return false; // client edited after us — skip the value restore
    }
    if ($prior === '') {
        delete_post_meta($att_id, '_wp_attachment_image_alt');
    } else {
        seojuice_update_post_meta($att_id, '_wp_attachment_image_alt', $prior);
    }
    return true;
}

// Restore a single cs's prior alt, drop its backup entry + persisted id.
// Entry shapes: legacy attachment `{att_id, prior_alt, wrote_alt}` and
// `{kind:'inline', items:[...], attachment?:{...}}`. Returns the outcome:
// 'restored' (something provably ours was put back), 'drift_kept' (a backup
// existed but the customer's value was kept), 'absent' (no backup), 'blocked'
// (the save would strip markup or failed; nothing changed, the backup stays).
function seojuice_restore_alt_backup(int $post_id, int $cs_id): string {
    $backups = seojuice_get_alt_backups($post_id);
    $key = (string) $cs_id;
    if (!isset($backups[$key]) || !is_array($backups[$key])) {
        return 'absent';
    }
    $entry = $backups[$key];
    $restored = false;
    if (isset($entry['kind']) && $entry['kind'] === 'inline') {
        $post = get_post($post_id);
        if ($post && isset($post->post_content) && !empty($entry['items']) && is_array($entry['items'])) {
            list($new, $n) = seojuice_restore_inline_alt_items((string) $post->post_content, $entry['items']);
            if ($new !== (string) $post->post_content) {
                if (seojuice_save_would_strip_content((string) $post->post_content)) {
                    return 'blocked';
                }
                $upd = seojuice_update_post(array('ID' => $post_id, 'post_content' => $new), true);
                if (is_wp_error($upd) || !$upd) {
                    // Save failed: nothing was restored, keep the backup for a retry.
                    return 'blocked';
                }
            }
            if ($n > 0) { $restored = true; }
        }
        if (!empty($entry['attachment']) && is_array($entry['attachment'])) {
            if (seojuice_restore_attachment_alt_part($entry['attachment'])) { $restored = true; }
        }
    } else {
        $restored = seojuice_restore_attachment_alt_part($entry);
    }
    unset($backups[$key]);
    if (empty($backups)) {
        delete_post_meta($post_id, '_seojuice_alt_backups');
    } else {
        seojuice_update_post_meta($post_id, '_seojuice_alt_backups', $backups);
    }
    seojuice_drop_persisted($post_id, $cs_id);
    return $restored ? 'restored' : 'drift_kept';
}

// Restore every recorded alt for a post, then drop the backup meta.
// Returns array('kept' => drift_kept count, 'blocked' => blocked count).
function seojuice_restore_all_alt_backups(int $post_id): array {
    $counts = array('kept' => 0, 'blocked' => 0);
    foreach (array_keys(seojuice_get_alt_backups($post_id)) as $cs_id) {
        $o = seojuice_restore_alt_backup($post_id, (int) $cs_id);
        if ($o === 'drift_kept') { $counts['kept']++; }
        if ($o === 'blocked') { $counts['blocked']++; }
    }
    delete_post_meta($post_id, '_seojuice_alt_backups');
    return $counts;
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
function seojuice_restore_attr_backup(int $post_id, int $cs_id, ?string &$outcome = null): bool {
    $outcome = null;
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
                if (seojuice_save_would_strip_content((string) $content)) {
                    $outcome = 'blocked';
                    return false;
                }
                seojuice_update_post(array('ID' => $post_id, 'post_content' => $out));
            }
        }
    }

    unset($backups[$key]);
    if (empty($backups)) {
        delete_post_meta($post_id, '_seojuice_attr_backups');
    } else {
        seojuice_update_post_meta($post_id, '_seojuice_attr_backups', $backups);
    }
    seojuice_drop_persisted($post_id, $cs_id);
    return true;
}

// Restore every recorded body-attribute edit for a post, then drop the backup meta.
// Returns how many restores were blocked because the save would strip markup.
function seojuice_restore_all_attr_backups(int $post_id): int {
    $blocked = 0;
    foreach (array_keys(seojuice_get_attr_backups($post_id)) as $cs_id) {
        $o = null;
        seojuice_restore_attr_backup($post_id, (int) $cs_id, $o);
        if ($o === 'blocked') { $blocked++; }
    }
    delete_post_meta($post_id, '_seojuice_attr_backups');
    return $blocked;
}

// Restore every recorded url_replace edit for a post: for each backup, locate the
// data-seojuice-cs="N" element, restore the original attribute, and strip the marker.
// Drops the backup meta when done.  Must be called BEFORE seojuice_remove_persisted_from_content
// so the marker is gone before the generic sweep runs — otherwise a tagged non-<a> element
// (e.g. <img>) would be deleted instead of restored.
//
// This function is intentionally self-contained (no call to seojuice_restore_url_backup in
// seojuice.php) because uninstall.php loads ONLY this file, not seojuice.php.
// Returns array('kept' => drift_kept count, 'blocked' => 1 when the save was skipped).
function seojuice_restore_all_url_backups(int $post_id): array {
    $counts = array('kept' => 0, 'blocked' => 0);
    $backups = get_post_meta($post_id, '_seojuice_url_backups', true);
    if (!is_array($backups) || empty($backups)) {
        return $counts;
    }

    // Process all backups against one fresh fetch of the post body, writing once.
    $post = get_post($post_id);
    if (!$post) {
        delete_post_meta($post_id, '_seojuice_url_backups');
        return $counts;
    }
    $content = $post->post_content;
    $original = $content;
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
            $drift = false;
            foreach (iterator_to_array($nodes) as $el) {
                if (!($el instanceof DOMElement)) { continue; }
                // Swap the attribute back only if it still holds the value we wrote
                // (drift-safe — don't clobber a manual edit), but ALWAYS strip our marker
                // so the generic persisted-sweep below can't delete this element.
                if ($new_url === '' || $el->getAttribute($attr) === $new_url) {
                    $el->setAttribute($attr, $old_url);
                } else {
                    $drift = true;
                }
                $el->removeAttribute('data-seojuice-cs');
            }
            if ($drift) { $counts['kept']++; }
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
        if (seojuice_save_would_strip_content((string) $original)) {
            $counts['blocked'] = 1;
        } else {
            seojuice_update_post(array('ID' => $post_id, 'post_content' => $content));
        }
    }
    delete_post_meta($post_id, '_seojuice_url_backups');
    return $counts;
}

function seojuice_restore_post_from_history(int $post_id): array {
    $h = seojuice_get_history($post_id);
    $skipped = array();
    // Reverse-replay: applying each entry's `before` latest->earliest lands on
    // the earliest entry's before = the true pre-SEOJuice value. Drift-aware:
    // if the client edited a key/field since we wrote it, leave their value.
    // Only the latest entry for a key judges drift; once it finds a client edit,
    // earlier entries for that key leave it too.
    $drifted = array();
    for ($i = count($h) - 1; $i >= 0; $i--) {
        $entry = $h[$i];
        $wrote = (isset($entry['wrote']) && is_array($entry['wrote'])) ? $entry['wrote'] : null;
        foreach (($entry['before'] ?? array()) as $key => $rec) {
            if (isset($drifted['m:' . $key])) { continue; }
            if ($wrote !== null && array_key_exists($key, $wrote)
                && (string) get_post_meta($post_id, $key, true) !== (string) $wrote[$key]) {
                $skipped[] = $key;
                $drifted['m:' . $key] = true;
                continue;
            }
            if (!empty($rec['present'])) { seojuice_update_post_meta($post_id, $key, $rec['value']); }
            else { delete_post_meta($post_id, $key); }
        }
        $wf = (isset($entry['wrote_fields']) && is_array($entry['wrote_fields'])) ? $entry['wrote_fields'] : null;
        if (!empty($entry['before_fields']) && is_array($entry['before_fields'])) {
            foreach ($entry['before_fields'] as $field => $rec) {
                if (isset($drifted['f:' . $field])) { continue; }
                if ($wf !== null && array_key_exists($field, $wf)) {
                    $post = get_post($post_id);
                    $cur = ($post && $field === 'post_title') ? (string) $post->post_title : '';
                    if ($cur !== (string) $wf[$field]) { $skipped[] = $field; $drifted['f:' . $field] = true; continue; }
                }
                seojuice_update_post(array('ID' => $post_id, $field => $rec['value']));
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

    // Read in bounded pages: remove-all must see every post SEOJuice touched,
    // but a single unbounded query can exhaust memory on a large site.
    $posts = array();
    $page_size = 200;
    for ($paged = 1; $paged <= 500; $paged++) {
        $page = get_posts(array(
            'post_type' => 'any', 'post_status' => 'any',
            'posts_per_page' => $page_size, 'paged' => $paged,
            'orderby' => 'ID', 'order' => 'ASC',
            'fields' => 'ids', 'no_found_rows' => true,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- authenticated footprint/remove-all only; EXISTS on the plugin's own meta keys, paged.
            'meta_query' => array('relation' => 'OR',
                array('key' => '_seojuice_published', 'compare' => 'EXISTS'),
                array('key' => '_seojuice_history', 'compare' => 'EXISTS'),
                array('key' => '_seojuice_persisted', 'compare' => 'EXISTS'),
                array('key' => '_seojuice_alt_backups', 'compare' => 'EXISTS'),
                array('key' => '_seojuice_attr_backups', 'compare' => 'EXISTS'),
                array('key' => '_seojuice_url_backups', 'compare' => 'EXISTS'),
            ),
        ));
        $new_ids = array_diff($page, $posts);
        $posts = array_merge($posts, $new_ids);
        if (count($page) < $page_size || empty($new_ids)) {
            break;
        }
    }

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

// True when SEOJuice recorded any edit that lives in post_content.
function seojuice_post_has_content_edits(int $post_id): bool {
    if (!empty(seojuice_get_persisted_ids($post_id))
        || !empty(seojuice_get_alt_backups($post_id))
        || !empty(seojuice_get_attr_backups($post_id))) {
        return true;
    }
    $url = get_post_meta($post_id, '_seojuice_url_backups', true);
    if (is_array($url) && !empty($url)) { return true; }
    foreach (seojuice_get_history($post_id) as $entry) {
        if (($entry['type'] ?? '') === 'content_diff') { return true; }
    }
    return false;
}

// Returns how many content edits stayed because the customer changed them
// (outcome marker_stripped or drift_kept). $blocked is set true when a content
// save was skipped because it would strip markup.
function seojuice_clean_post_footprint(int $post_id, ?bool &$blocked = null): int {
    $kept = 0;
    $blocked = false;
    // A post whose body kses would damage keeps every SEOJuice meta, so a later
    // revert (for example after the customer removes the embed) still works.
    if (seojuice_post_has_content_edits($post_id)) {
        $guard_post = get_post($post_id);
        if ($guard_post && seojuice_save_would_strip_content((string) $guard_post->post_content)) {
            $blocked = true;
            return 0;
        }
    }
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
            if ($res['content'] !== $content) { $content = $res['content']; $changed = true; }
            if (in_array($res['outcome'] ?? '', array('marker_stripped', 'drift_kept'), true)) { $kept++; }
        }
        if ($changed && seojuice_save_would_strip_content((string) $post->post_content)) {
            $blocked = true;
        } elseif ($changed) {
            seojuice_update_post(array('ID' => $post_id, 'post_content' => $content));
        }
    }
    // 1. restore shared SEO metas via reverse-replay of the version log (also deletes _seojuice_history)
    seojuice_restore_post_from_history($post_id);
    // 2. restore url_replace edits (swap attr back, strip data-seojuice-cs marker) BEFORE
    //    the generic persisted-element sweep, so the marker is gone before it runs.
    $url_counts = seojuice_restore_all_url_backups($post_id);
    $kept += $url_counts['kept'];
    if ($url_counts['blocked'] > 0) { $blocked = true; }
    // 2b. surgically revert remaining persisted content edits, then save if changed
    //     Only a content_diff insert with stored wrote_text can be deleted (and only if its
    //     text is unchanged); everything else loses just its marker.
    $proof = array();
    foreach ($history as $h_entry) {
        if (($h_entry['type'] ?? '') === 'content_diff'
            && in_array(($h_entry['op'] ?? ''), array('insert_before', 'insert_after'), true)
            && isset($h_entry['wrote_text'])) {
            $proof[(int) ($h_entry['cs'] ?? 0)] = (string) $h_entry['wrote_text'];
        }
    }
    $persisted = seojuice_get_persisted_ids($post_id);
    if (!empty($persisted)) {
        $post = get_post($post_id);
        if ($post) {
            $content = $post->post_content;
            foreach ($persisted as $cs) {
                $content = seojuice_remove_persisted_from_content($content, (int) $cs, $proof[(int) $cs] ?? null, $cs_outcome);
                if ($cs_outcome === 'marker_stripped' || $cs_outcome === 'drift_kept') { $kept++; }
            }
            if ($content !== $post->post_content && seojuice_save_would_strip_content((string) $post->post_content)) {
                $blocked = true;
            } elseif ($content !== $post->post_content) {
                seojuice_update_post(array('ID' => $post_id, 'post_content' => $content));
            }
        }
    }
    // 3. restore any attachment alt text (lives off-post) then drop the backup map
    $alt_counts = seojuice_restore_all_alt_backups($post_id);
    $kept += $alt_counts['kept'];
    if ($alt_counts['blocked'] > 0) { $blocked = true; }
    // 3b. restore any body-attribute edits (tracked off the version log) then drop the map
    if (seojuice_restore_all_attr_backups($post_id) > 0) { $blocked = true; }
    // 4. delete owned metas (created posts are KEPT — only ownership meta removed)
    foreach (array('_seojuice_published','_seojuice_suggestion_id','_seojuice_published_date',
        '_seojuice_keywords','_seojuice_website_id','_seojuice_persisted','_seojuice_backups','_seojuice_backup','_seojuice_alt_backups','_seojuice_attr_backups','_seojuice_url_backups') as $k) {
        delete_post_meta($post_id, $k);
    }
    return $kept;
}

function seojuice_remove_all_footprint(array $opts = array()): array {
    $fp = seojuice_collect_footprint();
    $kept = 0;
    $blocked = 0;
    foreach ($fp['posts'] as $p) {
        $post_blocked = false;
        $kept += seojuice_clean_post_footprint((int) $p['id'], $post_blocked);
        if ($post_blocked) { $blocked++; }
    }

    foreach (array('seojuice_api_key','seojuice_connected','seojuice_connected_date',
        'seojuice_default_category','seojuice_js_source','seojuice_mode','seojuice_version','seojuice_footer_backlink') as $o) {
        delete_option($o);
    }
    global $wpdb;
    // One bulk delete of the plugin's own transients on an explicit remove-all;
    // there is no cached read to invalidate.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off cleanup of this plugin's own transients.
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
        $wpdb->esc_like('_transient_seojuice_') . '%',
        $wpdb->esc_like('_transient_timeout_seojuice_') . '%'
    ));

    return array('posts_cleaned' => count($fp['posts']), 'options_deleted' => count($fp['options']), 'kept' => $kept, 'blocked' => $blocked);
}

function seojuice_revert_content_diff(string $content, array $entry, int $cs_id, ?string $wrote_html = null): array {
    $marker = 'data-seojuice-cs="' . $cs_id . '"';
    $op = isset($entry['op']) ? (string) $entry['op'] : 'replace';
    if ($op === 'insert_before' || $op === 'insert_after') {
        if (strpos($content, $marker) === false) { return array('content'=>$content,'reverted'=>false,'skipped'=>true,'outcome'=>'absent'); }
        $new = seojuice_remove_persisted_from_content($content, $cs_id, $wrote_html, $outcome);
        if ($outcome === 'marker_stripped' || $outcome === 'absent') {
            return array('content'=>$new,'reverted'=>false,'skipped'=>true,'outcome'=>$outcome);
        }
        return array('content'=>$new, 'reverted'=>true, 'skipped'=>false, 'outcome'=>$outcome);
    }
    if ($op === 'delete') {
        $res = seojuice_reinsert_deleted($content, $cs_id, $entry);
        $res['outcome'] = $res['reverted'] ? 'restored' : 'absent';
        return $res;
    }
    // replace/rewrite
    if (strpos($content, $marker) === false) { return array('content'=>$content,'reverted'=>false,'skipped'=>true,'outcome'=>'absent'); }
    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8" ?><div id="seojuice-rm-root">' . $content . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    $root = $dom->getElementById('seojuice-rm-root');
    $xpath = new DOMXPath($dom);
    $nodes = $xpath->query('//*[@data-seojuice-cs="' . $cs_id . '"]', $root);
    if (!$nodes || $nodes->length === 0) { return array('content'=>$content,'reverted'=>false,'skipped'=>true,'outcome'=>'absent'); }
    $target = $nodes->item(0);
    if ($wrote_html !== null && trim($target->textContent) !== trim($wrote_html)) {
        // Client edited it: keep their element, drop only our marker (mirrors R2).
        $target->removeAttribute('data-seojuice-cs');
        $out = '';
        foreach ($root->childNodes as $c) { $out .= $dom->saveHTML($c); }
        return array('content'=>preg_replace('/^<\?xml[^>]*\?>\s*/', '', $out),'reverted'=>false,'skipped'=>true,'outcome'=>'drift_kept');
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
    return array('content'=>preg_replace('/^<\?xml[^>]*\?>\s*/', '', $out), 'reverted'=>true, 'skipped'=>false, 'outcome'=>'restored');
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
