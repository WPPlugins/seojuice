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
// A copy pasted into an HTML embed runs in an about:srcdoc frame: it has no page
// of its own to change, and its request and page view would count the visit twice.
if (typeof window.SEOJuice === 'undefined' && /^https?:$/.test(window.location.protocol)) {
    // Service data never becomes markup or a script URL on the customer's page:
    // links accept only http(s) targets, classes only plain class tokens.
    const safeHttpUrl = (value) => {
      try {
        const url = new URL(String(value), window.location.href);
        return url.protocol === 'http:' || url.protocol === 'https:' ? url.href : null;
      } catch (e) {
        return null;
      }
    };
    // Text under these tags (as parent or grandparent) never receives a link.
    const unwantedTags = ["H1", "H2", "H3", "H4", "H5", "A", "CANVAS", "TABLE", "IMG", "FIGCAPTION", "SCRIPT"];
    // Text patches: the block and forbidden-region lists mirror seojuice/utils/snippet_blocks.json.
    // Whitespace is Python str.split(): JS \s differs (U+FEFF; lacks U+001C-001F, U+0085).
    const WS_RE = /[\u0009-\u000d\u001c-\u0020\u0085\u00a0\u1680\u2000-\u200a\u2028\u2029\u202f\u205f\u3000]+/;
    const normalizeText = (t) => (t || '').split(WS_RE).filter((part) => part.length).join(' ');
    const PATCH_BLOCKS = 'p, h2, h3, h4, h5, h6, li, blockquote';
    const PATCH_FORBIDDEN = 'nav, header, footer, aside, form, button, label, select, textarea, template, noscript, iframe, [contenteditable], [aria-hidden="true" i]';
    const FORBIDDEN_ATTR_PREFIX = 'data-seojuice';
    const hasSeojuiceAttr = (el) => {
      for (let n = el; n && n.nodeType === 1; n = n.parentElement) {
        for (const a of n.attributes) if (a.name.startsWith(FORBIDDEN_ATTR_PREFIX)) return true;
      }
      return false;
    };
    // A block a framework may hold several nodes of is left alone: one text node only.
    const isSingleText = (el) => el.childNodes.length === 1 && el.firstChild.nodeType === 3;
    // Read now: currentScript is null later and under eval. The own host is used
    // only when this script itself came from it; any doubt means smart.
    const ownBase = (() => {
      try {
        const src = document.currentScript && document.currentScript.src;
        const host = window.__sjDataHost;
        if (!src || typeof host !== 'string') return null;
        const own = new URL(host);
        return new URL(src).host === own.host ? own.origin : null;
      } catch (e) {
        return null;
      }
    })();
    let ownFailed = false;
    const answeredBy = new WeakMap();
    const dataBase = () => (ownBase && !ownFailed ? ownBase : 'https://smart.seojuice.io');
    const safeClassNames = (value) => (typeof value === 'string' && /^[A-Za-z0-9_\- ]{1,200}$/.test(value) ? value : '');
    const SEOJuice = {
        writtenAlts: new WeakMap(),
        // Elements this page view patched; the CMS writers use the same marker attribute.
        patched: new Map(),
        splitData: new Map(),
        inflight: new Set(),
        init() {
          if (window.loadedSeojuice) return;
          
          window.loadedSeojuice = true;
          this.counts = { asked: 0, applied: 0 };
          this.cp = { asked: 0, applied: 0, miss: 0, ambiguous: 0 };
          this.rep = { on: Math.random() < 0.1, sent: false, err: 'none', src: 'smart', base: this.viewBase || 0 };
  
          const currentPageUrl = this.cleanUrl(window.location.href);
          this.fetchSuggestions(currentPageUrl);
        },
        
        cleanUrl(url) {
          // List of URL parameters to remove
          const parametersToRemove = [
            'utm_.*?',
            'utm_source=.*?',
            'utm_medium=.*?',
            'utm_campaign=.*?',
            'utm_content=.*?',
            'utm_term=.*?',
            'campaign_id=.*?',
            'cid=.*?',
            'lid=.*?',
            '_pos=.*?',
            'add-to-cart=.*?',
            'logged_in=.*?',
            '_sid=.*?',
            'offer=.*?',
            't=.*?',
            'sscid=.*?',
            '_kx=.*?',
            'email=.*?',
            'rdt_cid=.*?',
            'rdt_uid=.*?',
            'rdt_sid=.*?',
            'timestamp=.*?',
            'orderby=.*?',
            'ad_group_id=.*?',
            'cvg_source=.*?',
            'cvg_adid=.*?',
            'cvg_cid=.*?',
            'filter_product_brand=.*?',
            'filtering=.*?',
            'filter_brand=.*?',
            'gclid=.*?',
            'fbclid=.*?',
            'theme=.*?',
            'source=.*?',
            'gad_source=.*?',
            'msclkid=.*?',
            'gbraid=.*?',
            'tw_source=.*?',
            'tw_campaignid=.*?',
            'gad_campaignid=.*?',
            'tw_adgroupid=.*?',
            '.*?session.*?id=.*?',
            '.*?_session_id=.*?',
            'noscrubs_session_id=.*?',
            // Needs its own entry: "phpsessid" does not contain the substring
            // "session", so the generic catcher above misses it. PHP/WordPress
            // sites that propagate the session in the URL would otherwise send
            // a live session id to /suggestions.
            'phpsessid=.*?',
            'tw_keywordid=.*?',
            'tw_placementid=.*?',
            '_gl=.*?',
            '_ga_.*?',
            '_gcl_.*?',
            'tw_adid=.*?',
            'placement=.*?',
            'ad_position=.*?',
            'ad_extension_id=.*?',
            'search=.*?',
            'geolocation=.*?',
            'kw=.*?',
            'kwid=.*?',
            'glcid=.*?',
            // WordPress plugin editor preview ("view as visitor") link params.
            '_wpnonce=.*?',
            'seojuice_preview=.*?',
            'sj_highlight=.*?',
          ];
  
          // Regex pattern with all parameters to NOT send them to SEOJuice
          const pattern = `(?<=&|\\?)(${parametersToRemove.join('|')})(&|$)`;
  
          // Remove matching parameters from URL
          return url.replace(new RegExp(pattern, 'igm'), '');
        },
  
        showError(text) {
          console.warn('[SeoJuice] Error:', text);
        },
  
        fetchSuggestions(url) {
          let answered = false;
          this.inflight.add(url);
          this.takeSuggestions(url)
            .then((data) => {
              answered = true;
              this.inflight.delete(url);
              if (this.rep && this.rep.src !== 'embedded') this.rep.src = answeredBy.get(data) || 'smart';
              this.processSuggestions(data, url);
            })
            .catch((error) => {
              this.inflight.delete(url);
              this.showError(error);
              this.sendReport(answered ? 'apply' : 'fetch');
            });
        },

        // One report per sampled page view, at the end of the first full apply
        // pass, or at pagehide when that pass never ended. Never throws.
        sendReport(err) {
          const rep = this.rep;
          if (!rep || !rep.on || rep.sent) return;
          rep.sent = true;
          try {
            const now = performance.now();
            const nav = performance.getEntriesByType('navigation')[0];
            const ready = Math.max((nav && nav.domContentLoadedEventEnd) || 0, rep.base);
            const int = (n) => Math.min(600000, Math.max(0, Math.round(n) || 0));
            const skips = this.skips || {};
            const body = JSON.stringify({
              v: String(window.__sjV || ''),
              fw: this.detectFramework() || 'none',
              src: rep.src,
              t_nav: int(now - rep.base),
              t_dom: int(now - ready),
              err: rep.err !== 'none' ? rep.err : (err || 'none'),
              skips: { rb1: int(skips.rb1), rb5: int(skips.rb5) },
              asked: int(this.counts.asked),
              applied: int(this.counts.applied),
              cp: {
                asked: int(this.cp.asked),
                applied: int(this.cp.applied),
                miss: int(this.cp.miss),
                ambiguous: int(this.cp.ambiguous),
              },
              url: window.location.origin + '/',
            });
            const url = dataBase() + '/snippet-report';
            if (!(navigator.sendBeacon && navigator.sendBeacon(url, body))) {
              fetch(url, { method: 'POST', body, keepalive: true, mode: 'no-cors' }).catch(() => {});
            }
          } catch (e) {}
        },

        requestSuggestions(url) {
          const path = '/suggestions?url=' + encodeURIComponent(url);
          const tag = (src) => (data) => {
            if (data && typeof data === 'object') answeredBy.set(data, src);
            return data;
          };
          const viaSmart = () => fetch('https://smart.seojuice.io' + path)
            .then(response => response.json())
            .then(tag('smart'));
          if (!ownBase || ownFailed) return viaSmart();
          const controller = new AbortController();
          const timer = setTimeout(() => controller.abort(), 2000);
          return fetch(ownBase + path, { redirect: 'error', signal: controller.signal })
            .then(response => {
              if (!response.ok) throw new Error('status ' + response.status);
              return response.json();
            })
            .then(data => {
              if (!data || typeof data !== 'object' || Array.isArray(data)) throw new Error('not an object');
              return data;
            })
            .then(data => {
              clearTimeout(timer);
              return tag('own')(data);
            }, () => {
              clearTimeout(timer);
              ownFailed = true;
              return viaSmart();
            });
        },

        // The first page's request starts when the script runs, in parallel
        // with parsing and hydration, which init() waits for.
        prefetchSuggestions(firstPage) {
          if (window.loadedSeojuice || document.prerendering || document.visibilityState === 'prerender') return;
          const url = this.cleanUrl(window.location.href);
          const embedded = firstPage && this.readEmbed(url);
          if (embedded) {
            this.prefetched = { url, request: Promise.resolve(embedded), embedded: true };
            return;
          }
          const request = this.requestSuggestions(url);
          request.catch(() => {}); // fetchSuggestions reports the error
          this.prefetched = { url, request };
        },

        // The worker's block: the payload for this page, fetched under 6 h ago.
        readEmbed(url) {
          try {
            const e = window.__sjEmbed;
            const ok = e && typeof e === 'object' && e.url === url
              && typeof e.fetched_at === 'number' && isFinite(e.fetched_at)
              && Date.now() / 1000 - e.fetched_at < 21600
              && e.payload && typeof e.payload === 'object' && !Array.isArray(e.payload);
            return ok ? e.payload : null;
          } catch (err) {
            return null;
          }
        },

        // A prefetched answer serves only the URL it was asked for, once.
        takeSuggestions(url) {
          const prefetched = this.prefetched;
          this.prefetched = null;
          if (prefetched && prefetched.url === url) {
            if (prefetched.embedded && this.rep) {
              this.rep.src = 'embedded';
              this.rep.on = true;
            }
            return prefetched.request;
          }
          return this.requestSuggestions(url);
        },
  
        processSuggestions(data, url) {
          // An answer for an earlier route is dropped, with no page view. A hash change is not a new route.
          const now = this.cleanUrl(window.location.href);
          if (now.split('#')[0] !== String(url).split('#')[0]) {
            // A same-path change (a query) starts no new request by itself: ask once for the current URL.
            const samePath = new URL(String(url), window.location.href).pathname === window.location.pathname;
            const answered = this.current && this.current.url.split('#')[0] === now.split('#')[0];
            if (samePath && !answered && window.loadedSeojuice && !this.inflight.has(now) && !(this.prefetched && this.prefetched.url === now) && this.reasked !== now) {
              this.reasked = now;
              this.fetchSuggestions(now);
            }
            return;
          }
          const { errors, is_active, track_page_views, track_link_clicks } = data;

          // Always attempt to record the page view first — tracking must not
          // depend on whether suggestions were available. trackPageView itself
          // skips a view only when both referrer and user agent are empty.
          // An editor's "view as visitor" preview is not a human view.
          const isEditorPreview = new URLSearchParams(window.location.search).has('seojuice_preview');
          if (track_page_views !== false && !isEditorPreview) {
            this.trackPageView(window.location.href, document.referrer, navigator.userAgent);
          }

          if (errors && errors.length > 0) {
            errors.forEach(this.showError);
            // A page we never crawled is normal traffic, not a snippet failure.
            this.sendReport(errors.length === 1 && errors[0] === "Page doesn't exist" ? 'unknown' : 'payload');
            return;
          }

          this.track_page_views = track_page_views;
          this.track_link_clicks = track_link_clicks;

          this.current = { url: url || this.cleanUrl(window.location.href), data, reapplies: 0 };
          this.applyChanges(data);
          this.sendReport();
          this.watchPage();
        },

        // True when node, or an ancestor, is an element this page view patched.
        inPatched(node) {
          if (!this.patched.size) return false;
          for (let el = node && node.nodeType === 1 ? node : node && node.parentElement; el; el = el.parentElement) {
            if (this.patched.has(el)) return true;
          }
          return false;
        },

        // Replaces whole blocks of text with the approved wording. textContent only:
        // the replacement is never parsed as HTML. Safe to repeat.
        processTextPatches(patches) {
          const list = Array.isArray(patches)
            ? patches.filter((p) => p && p.id != null && /^\d+$/.test(String(p.id)) && typeof p.original_text === 'string' && typeof p.replacement_text === 'string' && normalizeText(p.original_text))
            : [];
          const ids = new Set(list.map((p) => String(p.id)));
          for (const [el, rec] of Array.from(this.patched)) {
            if (ids.has(rec.id) && el.isConnected) continue;
            if (el.isConnected) {
              if (isSingleText(el) && normalizeText(el.textContent) === rec.replacement) el.firstChild.data = rec.original;
              if (el.getAttribute('data-seojuice-cs') === rec.id) el.removeAttribute('data-seojuice-cs');
            }
            this.patched.delete(el);
          }
          if (!list.length || !document.body) return;
          const byText = new Map();
          for (const el of document.body.querySelectorAll(PATCH_BLOCKS)) {
            if (el.children.length) continue;
            const t = normalizeText(el.textContent);
            if (!byText.has(t)) byText.set(t, []);
            byText.get(t).push(el);
          }
          for (const p of list) {
            const id = String(p.id);
            this.cp.asked++;
            const ours = (el) => {
              const rec = this.patched.get(el);
              return !!rec && rec.id === id && el.getAttribute('data-seojuice-cs') === id;
            };
            const done = (byText.get(p.replacement_text) || []).filter(ours);
            if (done.length) {
              this.cp.applied++;
              continue;
            }
            const candidates = (byText.get(p.original_text) || []).filter((el) => {
              if (el.closest(PATCH_FORBIDDEN)) return false;
              // A block this patch already marked is only checked from its parent up.
              return ours(el) ? !hasSeojuiceAttr(el.parentElement) : !hasSeojuiceAttr(el);
            });
            if (candidates.length > 1) this.cp.ambiguous++;
            else if (candidates.length === 0 || !isSingleText(candidates[0])) this.cp.miss++;
            else {
              const el = candidates[0];
              const rec = this.patched.get(el);
              this.patched.set(el, { id, original: rec ? rec.original : el.textContent, replacement: p.replacement_text });
              el.firstChild.data = p.replacement_text;
              el.setAttribute('data-seojuice-cs', id);
              this.cp.applied++;
            }
          }
        },

        // Every change is safe to repeat: a second pass only adds what is missing.
        applyChanges(data) {
          // Our own edits must not wake the watcher.
          if (this.observer) this.observer.disconnect();
          this.skips = { rb1: 0, rb5: 0 };
          this.counts = { asked: 0, applied: 0 };
          this.cp = { asked: 0, applied: 0, miss: 0, ambiguous: 0 };
          try {
            this.processTextPatches(data.text_patches);
            this.updateMetaTags(data);
            this.updateH1(data.h1);
            this.processStructuredData(data.structured_data);
            const missing = this.processLinks(data.suggestions, data.isAsian, data.insert_into_content_only, data.custom_link_class);
            if (this.current) this.current.missing = missing;
            this.processImages(data.images, data.base, data.overwrite_existing_alt_text === true);
            this.processAccessibilityElements(data.accessibility);
            this.processAccessibilityFixes(data.accessibility_config);
            this.processBrokenLinkFixes(data.broken_link_fixes);
          } finally {
            if (this.observer) this.observer.observe(document, { childList: true, subtree: true, characterData: true });
          }
        },

        // Frameworks and late scripts can render content after our pass, or
        // re-render the nodes we changed. Apply the same answer again once
        // the page is quiet, a bounded number of times per page. New text
        // counts only while a link has found no place yet, so page noise
        // after a complete pass does not use up the passes.
        watchPage() {
          if (this.observer || typeof MutationObserver === 'undefined') return;
          const inert = /^(SCRIPT|STYLE|LINK|META|NOSCRIPT|TEMPLATE|IFRAME)$/;
          const relevant = (record) => {
            for (const node of record.removedNodes) {
              if (node.nodeType === 1 && (node.matches('a.seojuice-link') || node.querySelector('a.seojuice-link'))) return true;
            }
            if (this.patched.size) {
              // Only blocks this page view patched; the marker attribute alone proves nothing.
              for (const node of record.removedNodes) {
                if (node.nodeType !== 1) continue;
                if (this.patched.has(node)) return true;
                for (const marked of node.querySelectorAll('[data-seojuice-cs]')) if (this.patched.has(marked)) return true;
              }
              if ((record.type === 'childList' || record.type === 'characterData') && this.inPatched(record.target)) return true;
            }
            for (const node of record.addedNodes) {
              if (node.nodeType === 1 && (node.matches('h1') || node.querySelector('h1'))) return true;
            }
            if (!this.current.missing) return false;
            // A framework can turn a placeholder into the real text in place.
            if (record.type === 'characterData') return record.target.data.length >= 20;
            for (const node of record.addedNodes) {
              if (node.nodeType === 1 && inert.test(node.tagName)) continue;
              if ((node.nodeType === 1 || node.nodeType === 3) && node.textContent.length >= 20) return true;
            }
            return false;
          };
          let quiet = null;
          let cap = null;
          const reapply = () => {
            clearTimeout(quiet);
            clearTimeout(cap);
            quiet = cap = null;
            const current = this.current;
            if (!current || current.reapplies >= 10 || current.url.split('#')[0] !== this.cleanUrl(window.location.href).split('#')[0]) return;
            current.reapplies += 1;
            this.applyChanges(current.data);
          };
          this.observer = new MutationObserver((records) => {
            if (!this.current || this.current.reapplies >= 10 || !records.some(relevant)) return;
            clearTimeout(quiet);
            quiet = setTimeout(reapply, 50);
            if (!cap) cap = setTimeout(reapply, 1000);
          });
          // The whole document: a framework may replace <body> itself.
          this.observer.observe(document, { childList: true, subtree: true, characterData: true });
        },

        // Resolves once the page is parsed and, on a server-rendered framework
        // page, hydrated. React 18 discards and re-renders the whole page when
        // hydration meets nodes it did not render, so nothing changes before.
        whenPageReady() {
          return this.ready || (this.ready = new Promise((resolve) => {
            const start = () => this.whenHydrated().then(resolve);
            if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true });
            else start();
          }));
        },

        whenHydrated() {
          const framework = this.detectFramework();
          if (!framework) return Promise.resolve();
          return new Promise((resolve) => {
            let poll = null;
            let done = false;
            // No hydration signal (Svelte, or a framework we cannot read):
            // fall back to the old timing, 250 ms after the load event.
            const finish = () => {
              if (done) return;
              done = true;
              clearTimeout(poll);
              resolve();
            };
            const afterLoad = () => setTimeout(finish, 250);
            if (document.readyState === 'complete') afterLoad();
            else window.addEventListener('load', afterLoad, { once: true });
            setTimeout(finish, 5000);
            const check = () => {
              if (this.isHydrated(framework)) finish();
              else if (!done) poll = setTimeout(check, 50);
            };
            check();
          });
        },

        detectFramework() {
          const byId = (id) => document.getElementById(id);
          const w = window;
          if (byId('__next') || w.__NEXT_DATA__ || w.__next_f || byId('___gatsby') || w.__remixContext
            || w.__reactRouterContext || document.querySelector('[data-reactroot]') || this.reactContainer()) return 'react';
          if (byId('__nuxt') || w.__NUXT__ || byId('__NUXT_DATA__') || document.querySelector('[data-server-rendered]')) return 'vue';
          if (document.querySelector('[ng-server-context], [ngh]')) return 'angular';
          if (Object.keys(w).some((k) => k.startsWith('__sveltekit_'))) return 'svelte';
          return null;
        },

        hasKey(node, prefix) {
          return Object.keys(node).some((k) => k.startsWith(prefix));
        },

        reactContainer() {
          const candidates = [document, document.documentElement, document.body, document.getElementById('__next'),
            document.getElementById('___gatsby'), document.getElementById('root'), document.getElementById('app')];
          return candidates.find((node) => node && this.hasKey(node, '__reactContainer$')) || null;
        },

        isHydrated(framework) {
          if (framework === 'react') {
            const container = this.reactContainer();
            if (!container) return false;
            const root = container === document ? document.body : container;
            const nodes = Array.from(root.querySelectorAll('h1, p, li'));
            const middle = Math.max(0, Math.floor(nodes.length / 2) - 5);
            const sample = nodes.length <= 30 ? nodes
              : nodes.slice(0, 10).concat(nodes.slice(middle, middle + 10), nodes.slice(-10));
            if (!sample.length) return false;
            return sample.every((node) => {
              if (this.hasKey(node, '__reactFiber$')) return true;
              // React never claims the children of a dangerouslySetInnerHTML
              // element (CMS content). Any other node without a fiber sits in
              // a Suspense boundary that is not hydrated yet.
              for (let el = node.parentElement; el && el !== root.parentElement; el = el.parentElement) {
                const propsKey = Object.keys(el).find((k) => k.startsWith('__reactProps$'));
                if (propsKey) return !!(el[propsKey] && el[propsKey].dangerouslySetInnerHTML);
              }
              return false;
            });
          }
          if (framework === 'vue') {
            const root = document.querySelector('#__nuxt, #app, [data-server-rendered]');
            return !!(root && (root.__vue_app__ || root.__vue__));
          }
          if (framework === 'angular') {
            // Angular removes each [ngh] attribute as it claims that element,
            // in every build. Without hydration there is no [ngh] and no
            // __nghData__ in the transfer state: keep waiting (load fallback).
            if (document.querySelector('[ngh]')) {
              this.sawNgh = true;
              return false;
            }
            return !!this.sawNgh || Array.from(document.querySelectorAll('script[type="application/json"]'))
              .some((el) => el.textContent.includes('"__nghData__"'));
          }
          return false;
        },

        // After a client-side route change, wait until the framework stops
        // replacing the page, at most 1 s.
        whenDomSettles() {
          return new Promise((resolve) => {
            if (typeof MutationObserver === 'undefined' || !document.body) return resolve();
            let quiet = null;
            let cap = null;
            const observer = new MutationObserver(() => {
              clearTimeout(quiet);
              quiet = setTimeout(finish, 50);
            });
            function finish() {
              observer.disconnect();
              clearTimeout(quiet);
              clearTimeout(cap);
              resolve();
            }
            observer.observe(document.body, { childList: true, subtree: true, characterData: true });
            quiet = setTimeout(finish, 50);
            cap = setTimeout(finish, 1000);
          });
        },
  
        updateMetaTags({ og_title, og_description, og_url, og_image, meta_description, meta_keywords, title }) {
          const metaTagsConfig = [
            { selector: 'meta[property="og:title"]', content: og_title, type: 'property', attr: 'og:title' },
            { selector: 'meta[property="og:description"]', content: og_description, type: 'property', attr: 'og:description' },
            { selector: 'meta[property="og:url"]', content: og_url, type: 'property', attr: 'og:url' },
            { selector: 'meta[property="og:image"]', content: og_image, type: 'property', attr: 'og:image' },
            { selector: 'meta[name="description"]', content: meta_description, type: 'name', attr: 'description' },
            { selector: 'meta[name="keywords"]', content: meta_keywords, type: 'name', attr: 'keywords' }
          ];
  
          metaTagsConfig.forEach(({ selector, content, type, attr }) => {
            if (!content) return;
            if (content === 'null') return;
            this.counts.asked++;
  
            let tag = document.querySelector(selector);
  
            if (tag) {
              tag.setAttribute('content', content);
            } else {
              tag = document.createElement('meta');
              tag.setAttribute(type, attr);
              tag.setAttribute('content', content);
              document.head.appendChild(tag);
            }
            if (tag.getAttribute('content') === content) this.counts.applied++;
          });
  
          // Handle title separately
          if (title) {
            this.counts.asked++;
            let titleTag = document.querySelector('title');
            if (titleTag) {
              titleTag.textContent = title;
            } else {
              titleTag = document.createElement('title');
              titleTag.textContent = title;
              document.head.appendChild(titleTag);
            }
            if (titleTag.textContent === title) this.counts.applied++;
          }
        },
  
        updateH1(h1) {
          if (!h1) return;
          this.counts.asked++;

          const existingH1s = document.querySelectorAll('h1');

          // Multiple H1s — too risky to manipulate
          if (existingH1s.length > 1) {
            this.skips.rb5++;
            return;
          }

          if (existingH1s.length === 1) {
            // Replace existing H1 text
            existingH1s[0].textContent = h1;
            this.counts.applied++;
          } else {
            // No H1 — create and prepend to main content area
            const h1Element = document.createElement('h1');
            h1Element.textContent = h1;
            const container = document.querySelector('main')
              || document.querySelector('article')
              || document.querySelector('[role="main"]')
              || document.querySelector('.content')
              || document.querySelector('#content');
            if (container) {
              container.prepend(h1Element);
              this.counts.applied++;
            }
          }
        },

        // B2 — gap-fill dedup: mirrors transform.ts's replaceMetaTags contract
        // (SDK-node). Our payload is normalized to a flat node list. We
        // collect every `@type` already present in ANY existing ld+json
        // script on the page — this includes the Yoast graph, since it's
        // just a `script[type="application/ld+json"]` like any other — and
        // only append the nodes whose `@type` is missing.
        processStructuredData(structuredDataString) {
          if (!structuredDataString) return;
          if (structuredDataString === 'null') return;

          try {
            // Defensive single-or-double decode: the real /suggestions payload
            // is single JSON-encoded, so the first parse already yields the
            // object. Legacy callers may still send a double-encoded string
            // (JSON string of a JSON string) — tolerate that too by parsing
            // again only if the first parse still yields a string. Mirrors
            // the Worker's and transform.ts's decode.
            let structuredData = JSON.parse(structuredDataString);
            if (typeof structuredData === 'string') {
              structuredData = JSON.parse(structuredData);
            }

            // Normalize to a flat node list: an array is used as-is, a
            // `{"@graph": [...]}` wrapper is unwrapped to its inner nodes
            // (matches the WordPress plugin's seojuice_normalize_schema_nodes),
            // otherwise a single node is wrapped.
            let nodes;
            if (Array.isArray(structuredData)) {
              nodes = structuredData;
            } else if (structuredData && typeof structuredData === 'object' && Array.isArray(structuredData['@graph'])) {
              nodes = structuredData['@graph'];
            } else {
              nodes = [structuredData];
            }

            const collectTypes = (node, types) => {
              if (Array.isArray(node)) {
                node.forEach(item => collectTypes(item, types));
                return;
              }
              if (!node || typeof node !== 'object') return;
              if (Array.isArray(node['@graph'])) {
                node['@graph'].forEach(item => collectTypes(item, types));
              }
              const t = node['@type'];
              if (typeof t === 'string') {
                types.add(t);
              } else if (Array.isArray(t)) {
                t.forEach(tt => { if (typeof tt === 'string') types.add(tt); });
              }
            };

            const SCHEMA_COVERS = {
              Article: [
                'Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'ScholarlyArticle', 'Report'
              ],
              WebPage: [
                'WebPage', 'CollectionPage', 'AboutPage', 'ContactPage', 'ItemPage', 'ProfilePage',
                'FAQPage', 'QAPage', 'SearchResultsPage', 'CheckoutPage', 'MedicalWebPage',
                'RealEstateListing'
              ],
              Organization: [
                'Organization', 'Corporation', 'NGO', 'EducationalOrganization', 'School',
                'CollegeOrUniversity', 'ElementarySchool', 'HighSchool', 'MiddleSchool', 'Preschool',
                'GovernmentOrganization', 'NewsMediaOrganization', 'MedicalOrganization',
                'ResearchOrganization', 'SportsOrganization', 'SportsTeam', 'PerformingGroup',
                'OnlineBusiness', 'OnlineStore', 'Airline', 'Consortium', 'LibrarySystem', 'WorkersUnion',
                'LocalBusiness', 'AccountingService', 'AutomotiveBusiness', 'AutoDealer', 'AutoRepair',
                'Dentist', 'EmergencyService', 'EntertainmentBusiness', 'FinancialService',
                'FoodEstablishment', 'Bakery', 'BarOrPub', 'CafeOrCoffeeShop', 'Restaurant',
                'GovernmentOffice', 'HealthAndBeautyBusiness', 'BeautySalon', 'DaySpa', 'HairSalon',
                'HomeAndConstructionBusiness', 'Electrician', 'GeneralContractor', 'Plumber', 'InternetCafe',
                'LegalService', 'Attorney', 'Notary', 'LodgingBusiness', 'Hotel', 'Hostel', 'Motel',
                'MedicalBusiness', 'Pharmacy', 'Physician', 'ProfessionalService', 'RealEstateAgent',
                'RecyclingCenter', 'SelfStorage', 'ShoppingCenter', 'SportsActivityLocation', 'Store',
                'TouristInformationCenter', 'TravelAgency', 'Person'
              ],
            };
            // A proposed type is redundant when any covering type is already present.
            const isTypeCovered = (proposed, present) => {
              const covering = SCHEMA_COVERS[proposed] || [proposed];
              return covering.some(t => present.has(t));
            };

            const nodeAlreadyPresent = (node, present) => {
              if (!node || typeof node !== 'object' || Array.isArray(node)) return false;
              const t = node['@type'];
              if (typeof t === 'string') return isTypeCovered(t, present);
              if (Array.isArray(t) && t.length > 0) {
                return t.every(tt => typeof tt === 'string' && isTypeCovered(tt, present));
              }
              return false;
            };

            const present = new Set();
            document.querySelectorAll('script[type="application/ld+json"]:not([data-seojuice])').forEach(el => {
              try {
                collectTypes(JSON.parse(el.textContent), present);
              } catch (error) {
                // skip an unparsable existing ld+json block, never abort gap-fill
              }
            });

            // Tagged scripts are ours (e.g. injected server-side): replace, never append.
            document.querySelectorAll('script[type="application/ld+json"][data-seojuice]').forEach(el => el.remove());

            const missing = nodes.filter(node => !nodeAlreadyPresent(node, present));
            if (missing.length === 0) return;

            const script = document.createElement('script');
            script.type = 'application/ld+json';
            script.setAttribute('data-seojuice', 'schema');
            script.textContent = JSON.stringify(missing, null, 2);
            document.head.appendChild(script);

          } catch (error) {
            if (this.rep && this.rep.err === 'none') this.rep.err = 'schema';
            this.showError('Failed to process structured data: ' + error.message);
          }
        },
  
        processLinks(links, isAsian, insertIntoContentOnly, custom_link_class) {
          if (!Array.isArray(links)) return false;
  
          const contentOnlyTags = '.content, .article, .prose, .article-section, .content-area, .post-body, .post-content, .elementor-element, .elementor-widget-container, .elementor-widget-theme-post-content, .blog-post, .article-body, .spnc-post-content, .article-body, .articlebody, .wysiwyg-text, .entry-content, .detail-description, .product-description';
          const alreadyReplaced = new Set();
          const extraClass = safeClassNames(custom_link_class);
          this.undoForeignWrites();
          // A repeat pass keeps the links an earlier pass placed.
          const placed = new Set();
          document.querySelectorAll('a.seojuice-link').forEach(a => placed.add(a.getAttribute('href') + '\n' + a.textContent.toLowerCase()));
          const textIndex = this.indexTextNodes(document.body);
          let missing = 0;
          links.forEach(link => {
            const href = safeHttpUrl(link.url);
            if (!href) return;
            this.counts.asked++;
            if (placed.size && typeof link.keyword === 'string') {
              const text = new DOMParser().parseFromString(link.keyword, 'text/html').body.textContent || '';
              if (placed.has(href + '\n' + text.toLowerCase())) {
                this.counts.applied++;
                return;
              }
            }
            const el = document.createElement('a');
            el.href = href;
            el.innerText = link.keyword;
            el.className = 'seojuice-link';
            if (link.id != null && /^\d+$/.test(String(link.id))) el.setAttribute('data-seojuice-rt', String(link.id));
            if (extraClass) {
              el.className += ' ' + extraClass;
            }
  
            const before = alreadyReplaced.size;
            this.replaceText(document.body, link.keyword, el, isAsian, insertIntoContentOnly, contentOnlyTags, alreadyReplaced, link.context, textIndex);
            if (alreadyReplaced.size === before) missing += 1;
            else this.counts.applied++;
          });
          // Links with no place on the page yet; the watcher retries them.
          return missing;
        },
        // We track anonymous statistics about internal links clicks that were generated by us.
        // No cookies are used.
        linkClick(clickedUrl, sourceUrl, changeId) {
          try {
            // Get referrer information
            const referrer = document.referrer || '';
            const cleanReferrer = referrer.split('?')[0];
  
            // Send tracking request asynchronously with referrer
            const trackingUrl = new URL(dataBase() + '/clicks');
            trackingUrl.searchParams.set('url', clickedUrl);
            trackingUrl.searchParams.set('source', sourceUrl);
            trackingUrl.searchParams.set('referrer', cleanReferrer);
            if (changeId && /^\d+$/.test(String(changeId))) trackingUrl.searchParams.set('rt', String(changeId));
  
            fetch(trackingUrl.toString()).catch(error => {});
          } catch (error) {}
        },
        // We track anonymous statistics about the sources of the views.
        // We track only page views to understand where the anonymized users are coming from.
        // We record every visit, including direct visits; the server classifies the source (AI search referrer, crawler e.g. Googlebot, Perplexity, ChatGPT, etc.).
        // We don't gather any information about the user — only the source and if it's a crawler.
        // No cookies are used.
        trackPageView(pageUrl, referrer, userAgent) {
          try {
      
            // We skip the page view only when both referrer and user agent are empty. Direct visits are counted.
            if ((!referrer || referrer.length < 1) && (!userAgent || userAgent.length < 1)) {
              return;
            }
  
            if (referrer.includes('seojuice.io')) {
              return;
            }
  
            // Don't track if referrer is from the same domain
            try {
              if (referrer && referrer.length > 0) {
                const pageHostname = new URL(pageUrl).hostname;
                const referrerHostname = new URL(referrer).hostname;
                if (pageHostname === referrerHostname) {
                  return;
                }
              }
            } catch (e) {
              return;
            }
          
            // We don't need the query parameters in the URL
            const cleanPageUrl = pageUrl.split('?')[0];
            // AI assistants (Gemini, ChatGPT) tag links with utm_source and often
            // send no referrer; the tag is the only signal of where the visit came from.
            let utmSource = '';
            try {
              utmSource = new URL(pageUrl).searchParams.get('utm_source') || '';
            } catch (e) {}
  
            const viewUrl = new URL(dataBase() + '/views');
            viewUrl.searchParams.set('url', cleanPageUrl);
            viewUrl.searchParams.set('referrer', referrer);
            viewUrl.searchParams.set('user_agent', userAgent);
            if (utmSource) {
              viewUrl.searchParams.set('utm_source', utmSource.slice(0, 200));
            }
  
            fetch(viewUrl.toString()).catch(() => {});
          } catch (error) {}
        },
  
        // Nearest ancestor element commonly styled as a block (card, list item,
        // table cell, etc). Used only by the teaser-card guard in replaceText
        // below, to reason about "the visible chunk of copy this text lives in"
        // without depending on computed CSS (unavailable/unreliable pre-paint).
        nearestBlockAncestor(el) {
          const blockTags = ["DIV", "P", "SECTION", "ARTICLE", "LI", "TD", "TH", "HEADER", "FOOTER", "ASIDE", "BLOCKQUOTE"];
          let current = el;
          while (current && current !== document.body && current.tagName) {
            if (blockTags.includes(current.tagName)) return current;
            current = current.parentElement;
          }
          return el;
        },

        // Every text node under root that a keyword could link, in document
        // order, with the text the link filters read. processLinks builds it
        // once and keeps it current after each inserted link, instead of
        // walking the whole page per keyword.
        indexTextNodes(root) {
          const entries = [];
          const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
          while (walker.nextNode()) this.addTextEntry(entries, walker.currentNode);
          return entries;
        },

        // Skips text the filters always reject: under 20 characters, or below
        // an unwanted tag. Neither changes while links are inserted.
        addTextEntry(entries, node) {
          const text = node.textContent;
          const trimmedLength = text.trim().length;
          if (trimmedLength < 20) return;
          if (this.inPatched(node)) return;
          const parent = node.parentNode;
          if (unwantedTags.includes(parent.tagName) || unwantedTags.includes(parent.parentNode.tagName)) return;
          entries.push({ node, text, trimmedLength, upper: null, words: null });
        },

        replaceText(node, keyword, link, isAsian, insertIntoContentOnly, contentOnlyTags, alreadyReplaced, context, textIndex) {
          if (alreadyReplaced.has(keyword.toLowerCase())) return;
          const entries = textIndex || this.indexTextNodes(node);

          // Normalize the keyword to handle UTF-8 characters
          const plainTextPhrase = new DOMParser().parseFromString(keyword, 'text/html').body.textContent || "";
          const escapedPlainTextPhrase = plainTextPhrase.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
          const upperPhrase = plainTextPhrase.toUpperCase();
          const minLength = Math.max(20, keyword.length * 3);

          const accepts = (entry) => {
            // Skip nodes with too little text to avoid replacing menu items etc
            if (entry.trimmedLength < minLength) return false;

            // A case-insensitive regex match implies the upper-cased text holds
            // the upper-cased phrase, so a node without it never matches. This
            // cheap check runs before the ancestor checks, which read the DOM.
            if (entry.upper === null) entry.upper = entry.text.toUpperCase();
            if (!entry.upper.includes(upperPhrase)) return false;

            const textNode = entry.node;
            const parent = textNode.parentNode;
            const grandparent = parent.parentNode;

            // Check for content-only restriction
            if (insertIntoContentOnly && !parent.closest(contentOnlyTags)) return false;

            // Check for .link class
            if (textNode.classList?.contains('link') || parent.classList?.contains('link') || grandparent.classList?.contains('link')) {
              return false;
            }

            // Reject a compact teaser card: a short block (<200 chars) that
            // has no link of its own but is immediately followed by a
            // sibling <a> — its own CTA button (e.g. "En savoir plus").
            // Text here reads like a product teaser, not article copy a
            // link should land in. Checked in one direction only (next,
            // not previous) so a block that merely follows some other
            // card's unrelated CTA is never caught by mistake.
            const block = this.nearestBlockAncestor(parent);
            if (block.nextElementSibling?.tagName === 'A' && block.textContent.trim().length < 200 && !block.querySelector('a')) {
              return false;
            }

            return true;
          };

          const regex = isAsian
            ? new RegExp(`(?<=[\\p{IsHan}\\p{IsBopo}\\p{IsHira}\\p{IsKatakana}]?)${escapedPlainTextPhrase}[\\.{!\\?}(|\\]\\\\]?(?![a-zA-Z])(?=[\\)\\/]?)`, 'i')
            : new RegExp(
              `(?<=^|\\s|[([{<"'«‹„"'|/]|\\-|:|'|'|')` +
              `${escapedPlainTextPhrase}` +
              `(?=$|\\s|[)\\]}>"'»›"'|/]|\\-|[.,:;!?]|'|'|')`,
              'gi'
            );

          // Collects accepted matches in DOM order; with stopAtFirst it returns
          // as soon as one is found.
          const candidates = [];
          const collect = (stopAtFirst) => {
            for (let i = 0; i < entries.length; i++) {
              const entry = entries[i];
              if (!accepts(entry)) continue;
              const match = entry.text.match(regex);
              if (!match) continue;
              const matchedText = match[0];
              const anchorIndex = matchedText.toLowerCase().indexOf(keyword.toLowerCase());
              if (anchorIndex === -1) continue;
              if (!this.isCompleteWordOrPhrase(matchedText, keyword)) continue;
              candidates.push({ textNode: entry.node, matchedText, anchorIndex, entry, index: i });
              if (stopAtFirst) return;
            }
          };

          // Backwards compatibility: with no context (older cached payloads,
          // or a suggestion whose matched_text was never captured), behave
          // exactly as before — first accepted match in DOM order wins.
          //
          // Context-aware: the backend picked a specific sentence at
          // generation time (matched_text). Collect every DOM location the
          // keyword could go, then prefer whichever text node's surrounding
          // words overlap that sentence, instead of always taking the first
          // DOM occurrence — that's what let a hero-section anchor text land
          // inside an unrelated compact teaser card sharing the same keyword.
          collect(!context);
          if (candidates.length === 0) return;

          const chosen = (context && this.pickContextMatch(candidates, context)) || candidates[0];
          const afterLink = this.replaceTextWithLink(chosen.textNode, chosen.matchedText, chosen.anchorIndex, keyword, link);
          // The split shortened the chosen node and added the rest after the
          // link. The link's own text sits under an <a>, which no keyword accepts.
          const parts = [];
          this.addTextEntry(parts, chosen.textNode);
          this.addTextEntry(parts, afterLink);
          entries.splice(chosen.index, 1, ...parts);
          alreadyReplaced.add(keyword.toLowerCase());
        },

        // Normalizes text to lowercase word tokens (Unicode-aware, so accented
        // words like "qualité" and "certifiée" tokenize correctly).
        normalizeWords(text) {
          return ((text || '').toLowerCase().normalize('NFKC').match(/[\p{L}\p{N}]+/gu)) || [];
        },

        // The stored matched_text is a normalized excerpt, not a byte-exact
        // substring of the rendered DOM — whitespace, entities and minor page
        // edits since generation time all differ it from the live text. Rather
        // than require an exact (or even fuzzy-substring) match, score each
        // candidate node by how many significant (4+ char) context words it
        // shares with the excerpt, and take the highest-scoring one. This is
        // forgiving of paraphrase/reflow while still being decisive: a
        // teaser card sharing only the keyword itself scores 0, while the
        // hero block the backend actually picked shares many surrounding
        // words with the stored excerpt.
        pickContextMatch(candidates, context) {
          const contextWords = new Set(this.normalizeWords(context).filter(w => w.length >= 4));
          if (contextWords.size === 0) return null;

          let best = null;
          let bestScore = 0;
          candidates.forEach(candidate => {
            // Cached per node: the same paragraphs are candidates for many keywords.
            const entry = candidate.entry;
            const nodeWords = entry.words || (entry.words = this.normalizeWords(entry.text));
            let score = 0;
            nodeWords.forEach(w => { if (w.length >= 4 && contextWords.has(w)) score++; });
            if (score > bestScore) {
              bestScore = score;
              best = candidate;
            }
          });

          // Require at least 2 shared significant words so a single
          // coincidental match never outranks the plain first-match fallback.
          return bestScore >= 2 ? best : null;
        },
  
        isCompleteWordOrPhrase(matchedText, keyword) {
          const trimmedMatch = matchedText.toLowerCase().trim();
          return trimmedMatch === keyword.toLowerCase() ||
                ['.', ',', '!', ')', '?', '"', '’'].includes(trimmedMatch.slice(-1));
        },
  
        replaceTextWithLink(textNode, matchedText, anchorIndex, keyword, link) {
          const matchIndex = textNode.textContent.indexOf(matchedText);
          const newLink = link.cloneNode(true);
          // Anchor text must be the page's own text, not the stored (often
          // lowercased) keyword — otherwise we silently rewrite the
          // customer's published copy (ticket #34). Read the slice before
          // splitText() truncates textNode's own textContent.
          newLink.textContent = textNode.textContent.substr(matchIndex + anchorIndex, keyword.length);
          const afterLink = textNode.splitText(matchIndex + anchorIndex);
          afterLink.textContent = afterLink.textContent.substring(keyword.length);
          textNode.parentNode.insertBefore(newLink, afterLink);
          this.splitData.set(textNode, textNode.data);
          this.splitData.set(afterLink, afterLink.data);
  
          return afterLink;
        },

        // Svelte and Vue keep the text node they rendered and write the next
        // route's text into it. Our split left only the part before the link in
        // that node, so the new text would sit beside the old link and the old
        // rest. When a node we left was written by the page, drop our link and
        // the text after it; the new pass then links the new text.
        undoForeignWrites() {
          this.splitData.forEach((data, node) => {
            if (!node.isConnected) {
              this.splitData.delete(node);
              return;
            }
            if (node.data === data) return;
            this.splitData.delete(node);
            let next = node.nextSibling;
            while (next && (this.splitData.has(next) || (next.nodeType === 1 && next.classList.contains('seojuice-link')))) {
              const after = next.nextSibling;
              this.splitData.delete(next);
              next.remove();
              next = after;
            }
          });
        },
  
        processImages(images, base, overwriteExisting) {
          if (!Array.isArray(images)) return;
  
          // Get all images once upfront
          const imgElements = document.querySelectorAll('img');
  
          const normalizeUrl = (url) => {
            url = url.split('?')[0];
            if (url.startsWith('https:')) {
              return url.substring(6);
            }
            if (url.startsWith('http:')) {
              return url.substring(5);
            }
            return url;
          };

          // Resolve against the payload base (page.url), not location.href, so
          // the key equals the stored urljoin(page.url, raw) form.
          const matchKey = (candidate, baseUrl, unwrapped = false) => {
            if (!candidate) return null;
            let resolved;
            try {
              resolved = new URL(candidate, baseUrl || document.baseURI);
            } catch (e) {
              try {
                resolved = new URL(candidate, document.baseURI);
              } catch (e2) {
                return /^(data|blob):/i.test(candidate) ? null : normalizeUrl(candidate);
              }
            }
            if (resolved.protocol === 'data:' || resolved.protocol === 'blob:') return null;
            // Next.js optimizer: the image is the `url` param, not the endpoint. Unwrap once.
            if (!unwrapped && (resolved.pathname === '/_next/image' || resolved.pathname === '/_next/image/')) {
              const original = resolved.searchParams.get('url');
              if (original) return matchKey(original, resolved.href, true);
            }
            let path = resolved.pathname;
            try {
              path = decodeURI(path);
            } catch (e) {}
            return normalizeUrl(resolved.protocol + '//' + resolved.host + path);
          };

          const srcsetUrls = (value) =>
            (value || '').split(',').map(s => s.trim().split(/\s+/)[0]).filter(Boolean);

          const imageCandidates = (img) => {
            const out = [];
            ['src', 'data-src', 'data-lazy-src', 'data-lazy', 'data-original'].forEach(name => {
              const v = img.getAttribute(name);
              if (v) out.push(v);
            });
            ['srcset', 'data-srcset'].forEach(name => {
              srcsetUrls(img.getAttribute(name)).forEach(u => out.push(u));
            });
            return out;
          };
  
          // Create a Map for O(1) lookups
          const imageMap = new Map();
          const overrideKeys = new Set();
          images.forEach(img => {
            if (!img.url || !(img.alt_text || img.customer_override)) return;
            const key = matchKey(img.url, base);
            if (key === null) return;
            imageMap.set(key, img.alt_text || '');
            if (img.customer_override) overrideKeys.add(key);
          });
  
          this.counts.asked += imageMap.size;
          const satisfied = new Set();
          imgElements.forEach(img => {
            for (const candidate of imageCandidates(img)) {
              const key = matchKey(candidate, base);
              if (key !== null && imageMap.has(key) && (imageMap.get(key) || overrideKeys.has(key))) {
                const current = img.getAttribute('alt') || '';
                if (current === imageMap.get(key) && (current !== '' || img.hasAttribute('alt'))) {
                  satisfied.add(key);
                  return;
                }
                if (overrideKeys.has(key)) {
                  img.alt = imageMap.get(key);
                  this.writtenAlts.set(img, img.alt);
                  satisfied.add(key);
                  return;
                }
                // An alt we wrote earlier is not the site's own: frameworks reuse the node for the next route's image.
                if (overwriteExisting || current.trim().length < 5 || this.writtenAlts.get(img) === current || img.getAttribute('data-seojuice') === 'alt') {
                  img.alt = imageMap.get(key);
                  this.writtenAlts.set(img, img.alt);
                  satisfied.add(key);
                } else {
                  this.skips.rb1++;
                }
                return;
              }
            }
          });
          this.counts.applied += satisfied.size;
        },
  
        processAccessibilityElements(accessibilityData) {
          if (!Array.isArray(accessibilityData)) return;
  
          const hasOwnName = (el, expected) => {
            const label = (el.getAttribute('aria-label') || '').trim();
            if (label && label !== (expected || '').trim()) return true;
            if ((el.getAttribute('aria-labelledby') || '').trim()) return true;
            if ((el.getAttribute('title') || '').trim()) return true;
            if ((el.getAttribute('placeholder') || '').trim()) return true;
            if ((el.labels && el.labels.length) || el.closest('label')) return true;
            const formField = el.tagName === 'SELECT' || el.tagName === 'INPUT';
            const inNoscript = node => {
              for (let p = node.parentNode; p && p !== el; p = p.parentNode) {
                if (p.nodeName === 'NOSCRIPT') return true;
              }
              return false;
            };
            if (!formField) {
              const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
              for (let n = walker.nextNode(); n; n = walker.nextNode()) {
                if ((n.nodeValue || '').trim() && !inNoscript(n)) return true;
              }
            }
            return Array.from(el.querySelectorAll('img')).some(
              img => !inNoscript(img) && (img.getAttribute('alt') || '').trim()
            );
          };
  
          accessibilityData.forEach(element => {
            const { tag_id, aria_label } = element;
            const stableSelector = element.selector;
  
            const idEl = tag_id ? document.getElementById(tag_id) : null;
            let matches = [];
            if (typeof stableSelector === 'string' && stableSelector) {
              try {
                matches = Array.from(document.querySelectorAll(stableSelector));
              } catch (e) {
                matches = [];
              }
            }
            const pool = [];
            (idEl ? [idEl] : []).concat(matches).forEach(el => {
              if (pool.indexOf(el) === -1) pool.push(el);
            });
            if (!pool.length) return;
  
            const candidates = pool.filter(el => !hasOwnName(el, aria_label));
            const identifying = typeof stableSelector === 'string'
              && (stableSelector.indexOf('[href=') !== -1 || stableSelector.indexOf('[name=') !== -1);
            let targets = candidates;
            if (candidates.length > 1 && !identifying) {
              targets = idEl && candidates.indexOf(idEl) !== -1 ? [idEl] : [];
            }
            targets.forEach(el => this.improveAccessibility(el, aria_label));
          });
        },
  
        improveAccessibility(element, suggestedAriaLabel) {
          if (!element.getAttribute('aria-label') && suggestedAriaLabel) {
            element.setAttribute('aria-label', suggestedAriaLabel);
          }
  
          // Improve form controls
          if (element.tagName === 'INPUT' || element.tagName === 'SELECT' || element.tagName === 'TEXTAREA') {
            if (!element.getAttribute('id')) {
              const uniqueId = `seojuice-${Math.random().toString(36).substr(2, 9)}`;
              element.setAttribute('id', uniqueId);
            }
            if (!element.getAttribute('aria-label')) {
              element.setAttribute('aria-label', suggestedAriaLabel || element.placeholder || element.name || 'Input field');
            }
          }
  
          // Improve links
          if (element.tagName === 'A' && !element.getAttribute('aria-label')) {
            element.setAttribute('aria-label', suggestedAriaLabel || 'Link');
          }
  
          // Improve buttons
          if (element.tagName === 'BUTTON' && !element.getAttribute('aria-label')) {
            element.setAttribute('aria-label', suggestedAriaLabel || 'Button');
          }
        },

        processAccessibilityFixes(config) {
          if (!config || !config.enabled) return;

          this.fixLanguageAttribute(config.language);
          this.fixClickableDivs();
          this.fixUnlabeledFormControls();
        },

        fixLanguageAttribute(lang) {
          if (lang && !document.documentElement.getAttribute('lang')) {
            document.documentElement.setAttribute('lang', lang);
          }
        },

        fixClickableDivs() {
          document.querySelectorAll('div[onclick], span[onclick]').forEach(el => {
            // Never touch a consent/CMP banner — it's a compliance surface
            // we don't own, and its nested div[onclick] structure is exactly
            // the shape that amplifies below.
            if (this.isInsideConsentContainer(el)) return;

            if (!el.getAttribute('role')) el.setAttribute('role', 'button');
            if (!el.getAttribute('tabindex')) el.setAttribute('tabindex', '0');
            if (!el.getAttribute('aria-label')) {
              const text = (el.textContent || '').trim().substring(0, 100);
              if (text) el.setAttribute('aria-label', text);
            }

            // A nested clickable (div[onclick] inside another div[onclick])
            // only needs ONE keyboard-activation handler — the outermost.
            // Wiring every level makes a single Enter press amplify into
            // multiple onclick activations as the synthetic click bubbles
            // into each ancestor's own keydown listener.
            if (el.parentElement && el.parentElement.closest('div[onclick], span[onclick]')) return;

            // Allow keyboard activation. Guard with a real marker — the
            // inline-attribute check `onkeydown` is never set by
            // addEventListener, so it can't detect an already-bound
            // listener and would stack a new one on every call.
            if (el.dataset.sjKeydownBound) return;
            el.dataset.sjKeydownBound = '1';
            el.addEventListener('keydown', function(e) {
              if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                e.stopPropagation();
                this.click();
              }
            });
          });
        },

        // Broad, cheap (one ancestor walk per candidate) detection of known
        // consent/CMP banners so fixClickableDivs never rewrites a
        // compliance surface we don't own. Matches common CMP id/class/
        // attribute substrings, plus any dialog-ish ancestor whose own text
        // reads like a cookie/consent notice. If nothing matches, the
        // element is processed as before — we never silently skip everything.
        isInsideConsentContainer(el) {
          const markers = [
            'getterms', 'cookie', 'consent', 'cmp', 'gdpr', 'onetrust', 'cookiebot',
            'iubenda', 'termly', 'klaro', 'osano', 'usercentrics', 'borlabs',
            'complianz', 'didomi', 'quantcast', 'trustarc'
          ];
          const consentWording = /cookie|consent/i;

          let node = el;
          while (node && node.nodeType === 1 && node !== document.body) {
            const haystack = (
              (node.id || '') + ' ' +
              (node.className || '') + ' ' +
              (node.getAttribute('aria-label') || '')
            ).toLowerCase();

            if (markers.some(marker => haystack.includes(marker))) return true;
            if (node.hasAttribute('data-cmp') || node.hasAttribute('data-consent')) return true;

            const isDialog = node.getAttribute('role') === 'dialog' || node.getAttribute('aria-modal') === 'true';
            if (isDialog && consentWording.test(node.textContent || '')) return true;

            node = node.parentElement;
          }
          return false;
        },

        fixUnlabeledFormControls() {
          document.querySelectorAll('input, select, textarea').forEach(el => {
            if (el.type === 'hidden' || el.type === 'submit') return;
            if (el.getAttribute('aria-label') || el.getAttribute('aria-labelledby')) return;
            if (el.id) {
              try {
                const esc = typeof CSS !== 'undefined' && CSS.escape ? CSS.escape : v => v.replace(/([^\w-])/g, '\\$1');
                if (document.querySelector('label[for="' + esc(el.id) + '"]')) return;
              } catch (e) {
                // skip
              }
            }
            if (el.closest('label')) return;

            const label = el.placeholder || el.name || el.title || '';
            if (label) el.setAttribute('aria-label', label);
          });
        },

        processBrokenLinkFixes(fixes) {
            if (!Array.isArray(fixes) || fixes.length === 0) return;
            fixes.forEach(fix => {
                const { broken_url, action, replacement_url } = fix;
                if (!broken_url || !action) return;

                document.querySelectorAll('a').forEach(a => {
                    if (a.href !== broken_url && a.getAttribute('href') !== broken_url) return;

                    if (action === 'unlink') {
                        const span = document.createElement('span');
                        span.textContent = a.textContent;
                        a.parentNode.replaceChild(span, a);
                    } else if (action === 'replace' && replacement_url) {
                        const href = safeHttpUrl(replacement_url);
                        if (href) a.setAttribute('href', href);
                    }
                });
            });
        },
      };

      // Publish the instance so the outer `typeof window.SEOJuice ===
      // 'undefined'` guard at the top of this file actually works. Without
      // this assignment the whole file re-executes on every re-fire (GTM
      // tag re-trigger, duplicate script tag), stacking duplicate tracking
      // beacons and listeners.
      window.SEOJuice = SEOJuice;

      function registerListeners() {
        if (typeof window === 'undefined') return;
        // Own flag, not a window.SEOJuice check — by this point in a first
        // (and only) execution window.SEOJuice is already assigned above,
        // so reusing that check would make this function a permanent no-op.
        if (window.seojuiceListenersRegistered) return;
        window.seojuiceListenersRegistered = true;

        document.addEventListener('click', (e) => {
          if (!SEOJuice.track_link_clicks) return;
          const link = e.target && e.target.closest ? e.target.closest('a.seojuice-link') : null;
          if (!link) return;
          SEOJuice.linkClick(link.href, window.location.href, link.getAttribute('data-seojuice-rt') || link.getAttribute('data-seojuice-cs'));
        });

        window.addEventListener('pagehide', () => SEOJuice.sendReport('unfinished'));

        let currentPath;
        let route = 0;
  
        function handleRouteChange() {
          // Only trigger if the path has actually changed
          if (currentPath !== window.location.pathname) {
            const first = currentPath === undefined;
            currentPath = window.location.pathname;
            window.loadedSeojuice = false;
            const thisRoute = ++route;
            SEOJuice.viewBase = first ? 0 : performance.now();
            // The new page's answer loads while the framework renders it.
            if (!first) SEOJuice.prefetchSuggestions();
            const ready = SEOJuice.whenPageReady();
            (first ? ready : ready.then(() => SEOJuice.whenDomSettles())).then(() => {
              if (thisRoute === route) SEOJuice.init();
            });
          }
        }
  
        // Handle client-side navigation
        const pushState = history.pushState;
        history.pushState = function() {
          pushState.apply(this, arguments);
          handleRouteChange();
        };
        const replaceState = history.replaceState;
        history.replaceState = function() {
          replaceState.apply(this, arguments);
          handleRouteChange();
        };
  
        // Handle browser back/forward
        window.addEventListener("popstate", handleRouteChange);
  
        // Handle initial load and prerender cases
        if (document.visibilityState === "prerender") {
          document.addEventListener("visibilitychange", function() {
            if (!currentPath && document.visibilityState === "visible") {
              handleRouteChange();
            }
          });
        } else {
          handleRouteChange();
        }
      }
  
      SEOJuice.prefetchSuggestions(true);
      registerListeners();
  }
  