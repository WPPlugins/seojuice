// SEOJuice Suggestions Script
// Read more at https://seojuice.io/
// This script fetches SEO suggestions from SEOJuice and applies them to the page.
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
if (typeof window.SEOJuice === 'undefined') {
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
    const safeClassNames = (value) => (typeof value === 'string' && /^[A-Za-z0-9_\- ]{1,200}$/.test(value) ? value : '');
    const SEOJuice = {
        init() {
          if (window.loadedSeojuice) return;
          
          window.loadedSeojuice = true;
  
          const currentPageUrl = this.cleanUrl(window.location.href);
          this.fetchSuggestions(currentPageUrl);
        },
        
        enableTrackingOnly() {
          window.loadedSeojuice = true;
          
          fetch('https://smart.seojuice.io/suggestions?url=' + encodeURIComponent(this.cleanUrl(window.location.href)))
            .then(response => response.json())
            .then(data => {
              this.track_page_views = data.track_page_views;
              this.track_link_clicks = data.track_link_clicks;
              
              if (this.track_page_views !== false) {
                this.trackPageView(window.location.href, document.referrer, navigator.userAgent);
              }
              
              if (this.track_link_clicks) {
                this.setupLinkClickTracking();
              }
            })
            .catch(error => {
              console.warn('[SeoJuice] Tracking setup error:', error);
            });
        },
        
        setupLinkClickTracking() {
          if (!this.track_link_clicks) return;
          
          document.addEventListener('click', (e) => {
            const link = e.target.closest('a.seojuice-link');
            if (link && link.href) {
              this.linkClick(link.href, window.location.href);
            }
          });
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
          fetch('https://smart.seojuice.io/suggestions?url=' + encodeURIComponent(url))
            .then(response => response.json())
            .then(this.processSuggestions.bind(this))
            .catch(this.showError);
        },
  
        processSuggestions(data) {
          const {
            errors,
            base,
            isAsian,
            insert_into_content_only,
            suggestions,
            images,
            accessibility,
            is_active,
            custom_link_class,
            structured_data,
            og_title,
            og_description,
            og_url,
            og_image,
            meta_description,
            meta_keywords,
            title,
            h1,
            track_page_views,
            track_link_clicks
          } = data;

          // Always attempt to record the page view first — tracking must not
          // depend on whether suggestions were available. trackPageView itself
          // skips a view only when both referrer and user agent are empty.
          if (track_page_views !== false) {
            this.trackPageView(window.location.href, document.referrer, navigator.userAgent);
          }

          if (errors && errors.length > 0) {
            errors.forEach(this.showError);
            return;
          }
          if (!is_active) {
            console.warn('Subscribe to automated SEO On-Page Optimizations at https://seojuice.io/pricing');
          }

          this.track_page_views = track_page_views;
          this.track_link_clicks = track_link_clicks;

          this.updateMetaTags({ og_title, og_description, og_url, og_image, meta_description, meta_keywords, title });
          this.updateH1(h1);
          this.processStructuredData(structured_data);
          const linksChanged = this.processLinks(suggestions, isAsian, insert_into_content_only, custom_link_class);
          this.processImages(images, base);
          this.processAccessibilityElements(accessibility);
          this.processAccessibilityFixes(data.accessibility_config);
          this.processBrokenLinkFixes(data.broken_link_fixes);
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
  
            let tag = document.querySelector(selector);
  
            if (tag) {
              tag.setAttribute('content', content);
            } else {
              tag = document.createElement('meta');
              tag.setAttribute(type, attr);
              tag.setAttribute('content', content);
              document.head.appendChild(tag);
            }
          });
  
          // Handle title separately
          if (title) {
            let titleTag = document.querySelector('title');
            if (titleTag) {
              titleTag.textContent = title;
            } else {
              titleTag = document.createElement('title');
              titleTag.textContent = title;
              document.head.appendChild(titleTag);
            }
          }
        },
  
        updateH1(h1) {
          if (!h1) return;

          const existingH1s = document.querySelectorAll('h1');

          // Multiple H1s — too risky to manipulate
          if (existingH1s.length > 1) return;

          if (existingH1s.length === 1) {
            // Replace existing H1 text
            existingH1s[0].textContent = h1;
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
            this.showError('Failed to process structured data: ' + error.message);
          }
        },
  
        processLinks(links, isAsian, insertIntoContentOnly, custom_link_class) {
          if (!Array.isArray(links)) return false;
  
          const contentOnlyTags = '.content, .article, .prose, .article-section, .content-area, .post-body, .post-content, .elementor-element, .elementor-widget-container, .elementor-widget-theme-post-content, .blog-post, .article-body, .spnc-post-content, .article-body, .articlebody, .wysiwyg-text, .entry-content, .detail-description, .product-description';
          const alreadyReplaced = new Set();
          const extraClass = safeClassNames(custom_link_class);
          links.forEach(link => {
            const href = safeHttpUrl(link.url);
            if (!href) return;
            const el = document.createElement('a');
            el.href = href;
            el.innerText = link.keyword;
            el.className = 'seojuice-link';
            if (link.id != null && /^\d+$/.test(String(link.id))) el.setAttribute('data-seojuice-rt', String(link.id));
            if (extraClass) {
              el.className += ' ' + extraClass;
            }
  
            this.replaceText(document.body, link.keyword, el, isAsian, insertIntoContentOnly, contentOnlyTags, alreadyReplaced);
          });
          return alreadyReplaced.size > 0;
        },
        // We track anonymous statistics about internal links clicks that were generated by us.
        // No cookies are used.
        linkClick(clickedUrl, sourceUrl) {
          try {
            // Get referrer information
            const referrer = document.referrer || '';
            const cleanReferrer = referrer.split('?')[0];
  
            // Send tracking request asynchronously with referrer
            const trackingUrl = new URL('https://smart.seojuice.io/clicks');
            trackingUrl.searchParams.set('url', clickedUrl);
            trackingUrl.searchParams.set('source', sourceUrl);
            trackingUrl.searchParams.set('referrer', cleanReferrer);
  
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
  
            const viewUrl = new URL('https://smart.seojuice.io/views');
            viewUrl.searchParams.set('url', cleanPageUrl);
            viewUrl.searchParams.set('referrer', referrer);
            viewUrl.searchParams.set('user_agent', userAgent);
            if (utmSource) {
              viewUrl.searchParams.set('utm_source', utmSource.slice(0, 200));
            }
  
            fetch(viewUrl.toString()).catch(() => {});
          } catch (error) {}
        },
  
        replaceText(node, keyword, link, isAsian, insertIntoContentOnly, contentOnlyTags, alreadyReplaced) {
          const walker = document.createTreeWalker(
            node,
            NodeFilter.SHOW_TEXT,
            {
              acceptNode: function(node) {
                const parent = node.parentNode;
                const grandparent = parent.parentNode;
  
                // Check for content-only restriction
                if (insertIntoContentOnly && !parent.closest(contentOnlyTags)) {
                  return NodeFilter.FILTER_REJECT;
                }
  
                // Check for .link class
                if (node.classList?.contains('link') || parent.classList?.contains('link') || grandparent.classList?.contains('link')) {
                  return NodeFilter.FILTER_REJECT;
                }
  
                // Check unwanted tags
                const unwantedTags = ["H1", "H2", "H3", "H4", "H5", "A", "CANVAS", "TABLE", "IMG", "FIGCAPTION", "SCRIPT"];
                if (unwantedTags.includes(parent.tagName) || unwantedTags.includes(grandparent.tagName)) {
                  return NodeFilter.FILTER_REJECT;
                }
  
                // Skip nodes with too little text to avoid replacing menu items etc
                if (node.textContent.trim().length < 20 || node.textContent.trim().length < keyword.length * 3) {
                  return NodeFilter.FILTER_REJECT;
                }
  
                return NodeFilter.FILTER_ACCEPT;
              }
            }
          );
  
          // Normalize the keyword to handle UTF-8 characters
          const plainTextPhrase = new DOMParser().parseFromString(keyword, 'text/html').body.textContent || "";
          const escapedPlainTextPhrase = plainTextPhrase.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  
          const regex = isAsian
            ? new RegExp(`(?<=[\\p{IsHan}\\p{IsBopo}\\p{IsHira}\\p{IsKatakana}]?)${escapedPlainTextPhrase}[\\.{!\\?}(|\\]\\\\]?(?![a-zA-Z])(?=[\\)\\/]?)`, 'i')
            : new RegExp(
              `(?<=^|\\s|[([{<"'«‹„"'|/]|\\-|:|'|'|')` +
              `${escapedPlainTextPhrase}` +
              `(?=$|\\s|[)\\]}>"'»›"'|/]|\\-|[.,:;!?]|'|'|')`,
              'gi'
            );
  
          while (walker.nextNode()) {
            const textNode = walker.currentNode;
            if (alreadyReplaced.has(keyword.toLowerCase())) return;
  
            const match = textNode.textContent.match(regex);
            if (match) {
              const matchedText = match[0];
              const anchorIndex = matchedText.toLowerCase().indexOf(keyword.toLowerCase());
  
              if (anchorIndex !== -1) {
                if (this.isCompleteWordOrPhrase(matchedText, keyword)) {
                  this.replaceTextWithLink(textNode, matchedText, anchorIndex, keyword, link);
                  alreadyReplaced.add(keyword.toLowerCase());
                  return;
                }
              }
            }
          }
        },
  
        isCompleteWordOrPhrase(matchedText, keyword) {
          const trimmedMatch = matchedText.toLowerCase().trim();
          return trimmedMatch === keyword.toLowerCase() ||
                ['.', ',', '!', ')', '?', '"', '’'].includes(trimmedMatch.slice(-1));
        },
  
        replaceTextWithLink(textNode, matchedText, anchorIndex, keyword, link) {
          const matchIndex = textNode.textContent.indexOf(matchedText);
          const newLink = link.cloneNode(true);
          const afterLink = textNode.splitText(matchIndex + anchorIndex);
          afterLink.textContent = afterLink.textContent.substring(keyword.length);
          textNode.parentNode.insertBefore(newLink, afterLink);
  
          if (this.track_link_clicks) {
            newLink.addEventListener('click', (e) => {
              this.linkClick(newLink.href, window.location.href);
            });
          }
        },
  
        processImages(images, base) {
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
          const matchKey = (candidate, baseUrl) => {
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
          images.forEach(img => {
            const key = matchKey(img.url, base);
            if (key !== null && img.alt_text) imageMap.set(key, img.alt_text);
          });
  
          imgElements.forEach(img => {
            for (const candidate of imageCandidates(img)) {
              const key = matchKey(candidate, base);
              if (key !== null && imageMap.has(key) && imageMap.get(key)) {
                img.alt = imageMap.get(key);
                return;
              }
            }
          });
        },
  
        processAccessibilityElements(accessibilityData) {
          if (!Array.isArray(accessibilityData)) return;
  
          accessibilityData.forEach(element => {
            const { raw_tag, tag_id, class_names, aria_label, element_hash } = element;
  
            // Try to find the element using various selectors
            let targetElement = null;
  
            // Parse the raw_tag to extract attributes. DOMParser builds an
            // inert document: nothing in it runs, and it is never attached.
            const parsedElement = typeof raw_tag === 'string'
              ? new DOMParser().parseFromString(raw_tag, 'text/html').body.firstElementChild
              : null;
  
            if (parsedElement) {
              const tagName = parsedElement.tagName.toLowerCase();
              const esc = typeof CSS !== 'undefined' && CSS.escape ? CSS.escape : v => v.replace(/([^\w-])/g, '\\$1');
              const attributes = Array.from(parsedElement.attributes)
                .map(attr => `[${attr.name}="${esc(attr.value)}"]`)
                .join('');
  
              try {
                // Create a specific selector based on the parsed element
                const selector = `${tagName}${attributes}`;
                targetElement = document.querySelector(selector);
              } catch (e) {
                // Selector still invalid after escaping — skip this element
              }
  
              // If not found, try a more lenient selector
              if (!targetElement) {
                const nameVal = parsedElement.getAttribute('name');
                if (nameVal) {
                  try {
                    targetElement = document.querySelector(`${tagName}[name="${esc(nameVal)}"]`);
                  } catch (e) {
                    // skip
                  }
                }
              }
            }
  
            // If still not found, try the previous methods
            if (!targetElement && tag_id) {
              targetElement = document.getElementById(tag_id);
            }
            if (!targetElement && class_names) {
              try {
                const esc = typeof CSS !== 'undefined' && CSS.escape ? CSS.escape : v => v.replace(/([^\w-])/g, '\\$1');
                targetElement = document.querySelector(class_names.split(' ').filter(Boolean).map(c => `.${esc(c)}`).join(''));
              } catch (e) {
                // skip
              }
            }
  
            if (targetElement) {
              this.improveAccessibility(targetElement, aria_label);
            }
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
            if (!el.getAttribute('role')) el.setAttribute('role', 'button');
            if (!el.getAttribute('tabindex')) el.setAttribute('tabindex', '0');
            if (!el.getAttribute('aria-label')) {
              const text = (el.textContent || '').trim().substring(0, 100);
              if (text) el.setAttribute('aria-label', text);
            }
            // Allow keyboard activation
            if (!el.getAttribute('onkeydown')) {
              el.addEventListener('keydown', function(e) {
                if (e.key === 'Enter' || e.key === ' ') {
                  e.preventDefault();
                  this.click();
                }
              });
            }
          });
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
  
      function registerListeners() {
        if (typeof window === 'undefined') return;
        if (typeof window.SEOJuice != 'undefined') return;
  
        let currentPath;
  
        function handleRouteChange() {
          // Only trigger if the path has actually changed
          if (currentPath !== window.location.pathname) {
            currentPath = window.location.pathname;
            window.loadedSeojuice = false;
  
            // Wait for the DOM to stabilize after route change
            setTimeout(() => {
              if (document.readyState === 'complete') {
                SEOJuice.init();
              } else {
                window.addEventListener('load', SEOJuice.init.bind(SEOJuice));
              }
            }, 250);
          }
        }
  
        // Handle client-side navigation
        const pushState = history.pushState;
        history.pushState = function() {
          pushState.apply(this, arguments);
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
  
      registerListeners();
  
      setTimeout(() => {
          SEOJuice.init();
      }, 2000);
  }
  