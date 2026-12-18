=== SEOJuice ===
Contributors: seojuice
Tags: seo, internal links, ai search, meta tags, visibility tracking
Stable tag: 2.17.1
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
License: GPLv2
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Increase your website visibility across Google, ChatGPT, Claude, Gemini, and Perplexity with automated SEO optimization. 7-day trial.

== Description ==

SEOJuice helps you monitor and improve your website visibility across traditional search engines and AI platforms. Track your presence in ChatGPT, Claude, Gemini, and Perplexity while automating on-page SEO optimization.

**Start with a 7-day trial.** One plan: $59 per website per month, everything included, prices include VAT. Cancel anytime.

**Version 2.2:** Your approved SEO improvements can now be saved as real, lasting edits to your content — visible in your editor and kept even if you remove the plugin — instead of being applied only at page render. Opt-in, and fully reversible: revert any change in one click, or restore your original content on disconnect.

**Version 2.4 & 2.5:** Approved accessibility fixes (alt text, ARIA labels, roles, language attributes) now apply automatically to your live content — safe, invisible-only, and fully reversible. Connecting from your SEOJuice dashboard sets up the plugin's delivery key automatically, with no manual API key entry.

= Core Features =

**AI Visibility Tracking**
* Monitor your presence in ChatGPT, Claude, Gemini, and Perplexity
* Track AI citations and mentions
* Real-time prompt analysis

**Search Engine Visibility**
* Google Search Console integration
* Traffic and ranking monitoring
* Performance benchmarks

**Automated On-Page SEO**
* Smart internal linking with contextual suggestions
* Meta tags and structured data optimization
* AI-generated image alt text
* 95+ language support
* Optional opt-in "Powered by SEOJuice" footer link (legacy free-plan accounts only)

**Technical SEO Audits**
* Core Web Vitals monitoring
* Broken link detection
* Comprehensive site analysis

**Analytics & Reports**
* Detailed visibility metrics
* PDF reports with whitelabel support
* Competitor tracking

= How It Works =

1. Connect your WordPress site to SEOJuice
2. Automatic analysis of your content and optimization opportunities
3. Monitor your visibility across search engines and AI platforms
4. Receive actionable insights and automated improvements

= Compatibility =

Works with any WordPress theme, page builders (Elementor, Divi, Beaver Builder), caching plugins (WP Rocket, LiteSpeed, SG Optimizer), and SEO plugins (Yoast, Rank Math).

== Installation ==

1. Install via WordPress plugin directory or upload to `/wp-content/plugins/seojuice/`
2. Activate the plugin
3. Sign up at https://seojuice.io and start your 7-day trial
4. Add your WordPress site in your SEOJuice dashboard
5. Optimizations start automatically

**Optional Configuration:**
Go to Settings > SEOJuice to switch modes or manage cache.

== Frequently Asked Questions ==

= Do I need a SEOJuice account? =

Yes. Sign up at https://seojuice.io and start your 7-day trial.

= Will this slow down my website? =

No. The plugin uses intelligent caching and asynchronous loading. Optimizations are delivered efficiently with minimal overhead (<50ms for cached content).

= How are optimizations applied? =

The plugin offers two modes: server-side (default) for maximum compatibility with search engines and AI crawlers, or client-side for specific theme requirements. Both modes track your visibility metrics.

= Is this compatible with caching plugins? =

Yes. Fully compatible with NitroPack, WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, SiteGround Optimizer, Autoptimize, Hummingbird, WP Fastest Cache, Cache Enabler, and more. SEOJuice automatically detects and adjusts to work seamlessly with your caching setup.

= Does SEOJuice modify my content? =

By default, no — optimizations are applied dynamically at page render and your stored content stays untouched. If you opt in to persistent edits, approved changes are written into your posts, but every change is reversible: revert any edit with one click, or restore all your original content when you disconnect. Safe to deactivate anytime.

= Is there a free trial? =

Yes — 7 days free, then $59 per website per month, incl. VAT. Cancel anytime; if you forget to cancel, we refund your first charge.

= Does the plugin add a link to my site? =

Only if you opt in, and only for accounts on the legacy free plan. The link is a visible, dofollow link to seojuice.com in the footer of every page, and it is OFF by default — it is added only when you choose to enable it from your SEOJuice dashboard, in exchange for the free plan. You can remove it at any time: turn it off in your dashboard, use "Remove all SEOJuice changes", or deactivate the plugin.

= How do I verify it's working? =

Check your SEOJuice dashboard to see optimization statistics and visibility metrics. You can also view your page source to see optimized meta tags and internal links.

= Does this work with multilingual sites? =

Yes. Supports 95+ languages and works with WPML, Polylang, and TranslatePress.

== External Services ==

This plugin connects to SEOJuice services:

**Services Used:**
* API: smart.seojuice.io - SEO optimization data
* CDN: cdn.seojuice.io - Tracking script

**Data Processing:**
* Page URLs sent for analysis
* Content analyzed via crawlers
* No personal user data collected
* GDPR compliant

**Links:**
* Terms: https://seojuice.io/terms
* Privacy: https://seojuice.io/privacy-policy/
* DPA: https://seojuice.io/data-processing-agreement/

== Screenshots ==

1. SEOJuice Dashboard - SEO performance overview
2. Automated Internal Links - Contextual linking
3. On-Page Optimization - Enhanced visibility
4. AI Visibility Tracking - Multi-platform monitoring
5. Settings Page - Mode switching and cache management

== Changelog ==

= 2.17.1 =
* Improved compatibility with WP Rocket.

= 2.17.0 =
* Added: your own alt text, including an empty alt for a decorative image, now replaces the existing alt.

= 2.16.0 =
* Improved: the main image of a page loads first, so pages show their main content sooner.
* Improved: images without a size get their real width and height, so the page does not jump while it loads.
* Added: pages with a social image get a Twitter card, so shared links show the image.
* Improved: accessibility fixes find their element more reliably, and text fixes apply only to the exact text they replace.
* Improved: content lookups only answer requests for your own connected site.

= 2.14.0 =
* Added: a lookup endpoint that finds a published post by its slug across all public post types.
* Added: the post read endpoint also returns the post's raw content.
* Fixed: a text-matched content change now applies only to an element whose whole text matches, so other content in the same element is never replaced.
* Improved: alt text and internal links follow the same rules as our other delivery channels.
* Improved: the suggestions script loads async and skips pages inside embeds.
* Fixed: no links inside templates, iframes or buttons; the plugin pauses API calls for 60 s when the service is switched off.

= 2.13.0 =
* Security: SEOJuice API requests must now name the website they are for, so one website's changes can never reach another website's posts on a shared install.
* Security: suggestion data from the service is parsed without running any markup, and links accept only http and https addresses.
* Security: stricter input checks on the REST API, safer handling of special characters in replacements, and rate limiting of failed API key attempts by client address.
* Improved: large sites read their SEOJuice footprint in pages instead of one large query.
* Fixed: Next.js optimizer images whose address ends in a slash now get their alt text.
* Improved: code cleanup to follow WordPress coding standards.

= 2.12.0 =
* Security: fixed a REST API authentication issue. While you were logged in, a crafted link could make your browser send requests to your site without your consent.
* Fixed: the delivery API key is no longer returned to a browser session WordPress has not verified. The one-click connect flow is unaffected.
* Removed: an internal test-only endpoint that had been included in the released plugin by mistake.
* Improved: the message shown when a change cannot be found on the page now explains that your site's cache may still be serving the old version.
* Thanks to Enrico Marcolini, Claudio Marchesini and Dottor Marc for reporting the security issue.

= 2.11.1 =
* Fixed: Images served through the Next.js image optimizer (/_next/image) each get their own alt text.

= 2.11.0 =
* New: Open page on the Changes screen jumps to the change on your page and outlines it.

= 2.10.0 =
* Fixed: meta description and social sharing text are now saved to the SEO plugin you use, and only there. With no supported SEO plugin, SEOJuice stores and shows them itself, and rolling back removes them.
* Fixed: replacing a meta tag now works whatever the order of its attributes, and never leaves a duplicate.

= 2.9.0 =
* New: approved page headings can be saved in WordPress, with their own confirmation. Your search title stays as it is.
* New: Roll back all on a page puts it back as it was before SEOJuice.
* Improved: rollback tells you when it kept an edit you made yourself.

= 2.8.1 =
* Fixed: rolling back two SEOJuice changes to the same field, in any order, now restores your original value. Before, rolling back the older change first could bring it back.
* Fixed: an edit you made yourself between two SEOJuice changes is kept when you roll those changes back.

= 2.8.0 =
* Fixed: approving an SEO title no longer changes your post or page title (the heading visitors see). The new title goes into your SEO plugin's title field (Yoast SEO, Rank Math or SEOPress) and into the page's title tag. Without one of those plugins, SEOJuice shows the new title tag at page load and leaves your content alone.
* Fixed: rolling back an SEO title restores your SEO plugin's previous title. Titles changed by earlier versions can still be rolled back.
* Improved: rolling back or excluding a page now clears the SEOJuice cache at once, so visitors stop seeing the change right away.
* New: when you are logged in, the admin bar shows how many SEOJuice changes are active on the page, with a "view as visitor" link to see the page as your visitors do.

= 2.7.7 =
* Fixed: removing or reverting SEOJuice edits no longer deletes content you changed. An edit you modified is kept, and only SEOJuice's marker is removed.
* Fixed: image alt text is now saved into the post itself, so it survives and shows in your editor. Reverting restores the original.
* Fixed: backslashes and special characters are no longer corrupted when SEOJuice edits an existing post's title, content or saved backups.
* Improved: replaying a change that was already applied is now reported as already applied, and each change reports why it was skipped.
* Fixed: a meta description change that carries no description is now skipped instead of being reported as applied.
* Fixed: SEOJuice no longer saves a post when WordPress would strip embeds or scripts from it while saving. Those changes are served through the SEOJuice snippet instead, and the dashboard says why.
* Requires WordPress 6.2 or newer.

= 2.7.6 =
* Page-view tracking now reports the utm_source tag that AI assistants such as Gemini and ChatGPT add to links, so those visits count as AI traffic in SEOJuice.

= 2.7.5 =
* Improved: approved changes now appear on your site right away instead of waiting for the plugin's page cache to expire.
* Improved: homepage edits and page-level edits apply more reliably.
* Maintenance and security hardening.

= 2.7.2 =
* Fixed: a SEOJuice outage no longer disconnects your site. Previously, if the Connect button couldn't reach SEOJuice — or got back a garbled response from a proxy or CDN — the plugin threw away its own delivery key, silently blocking every optimization until someone reconnected by hand. Being unreachable says nothing about whether your key is valid, so the key is now only cleared when you click Disconnect yourself.
* Improved: connection errors now say when a failure looks temporary and is worth retrying, and include the status code so support can diagnose it.
* Improved: if your site does lose its key, SEOJuice can tell that apart from a deliberate disconnect, so it will never reconnect a site you chose to disconnect.
* Note: now requires WordPress 6.1 or newer.

= 2.7.1 =
* Fixed: undoing a broken-link removal now restores every affected link, not just the first.

= 2.7.0 =
* Maintenance and reliability improvements.

= 2.6.0 =
* Improved: Editing an image's alt text yourself after SEOJuice set it now always wins. Reverting a change or disconnecting never overwrites alt text you changed in the meantime — only the values SEOJuice still owns are restored.
* Improved: Self-hosted ("local") delivery of the optimization script now serves the same up-to-date version as the CDN, including faster server-side-rendering awareness and cleaner URL handling.
* Improved: Stronger tenant isolation on multisite and agency installs — each connected site only ever sees and edits its own posts, and a post is scoped to its site on first delivery.

= 2.5.0 =
* Improved: One-click WordPress connection. When you connect your site from the SEOJuice dashboard, the plugin now sets up its own secure delivery key automatically — no copying or pasting an API key by hand. Existing connections keep their key on reconnect, so optimizations never break.

= 2.4.0 =
* New: Approved accessibility fixes now apply to your live content — missing image alt text, ARIA labels, roles, and language attributes are added automatically. Only safe, invisible attribute fixes are applied; visual changes such as color contrast or sizing remain suggestions you review yourself.
* Improved: Every applied accessibility fix is one-click reversible and fully restored when you disconnect, just like your other persistent edits — nothing SEOJuice changed is left behind.

= 2.3.0 =
* New: One-click "Powered by SEOJuice" footer link to keep your free plan active — no theme editing.
* Improved: Page-builder compatibility (Elementor, Divi, WPBakery, Gutenberg) — optimizations never touch shortcodes, blocks, or existing links.
* Fixed: PHP 8 error on the post-management API; pages no longer change when no optimization applies.

= 2.2.0 =
* New: Opt-in persistent edits — approved content changes from your SEOJuice dashboard can be written straight into your posts instead of only at page render, so they show up in your editor and stay live even if you later remove the plugin.
* New: One-click revert for any applied edit, plus full restore of your original content when you disconnect — nothing SEOJuice changed is left behind.
* Improvement: Applied edits change only the exact text they target and never overwrite edits you make yourself afterward.

= 2.1.1 =
* Security: Connect endpoint now requires a one-time pairing token issued by the SEOJuice dashboard. Prevents a previously possible scenario where a public connect request could disrupt an active integration.
* Reliability: Two-layer duplicate-publish prevention — short-TTL idempotency key cache plus existing `_seojuice_suggestion_id` post-meta lookup. Network blips, timeouts, and retries no longer result in duplicate published articles.
* Improvement: Publish endpoint accepts `X-SEOJuice-Idempotency-Key` header for explicit retry coordination with the SEOJuice publish pipeline.
* Compatibility: Confirmed against WordPress 7.0.

= 2.1.0 =
* New: Approved content edits from your SEOJuice dashboard now apply automatically on page render
* Improvement: Better recognition of AI, search, and social crawlers for more accurate visibility tracking

= 2.0.14 =
* New: REST API endpoints for individual post management (GET, UPDATE, DELETE)
* Improvement: Update post title, content, status, meta description, and keywords via API

= 2.0.13 =
* New: Server-side bot detection — tracks AI crawlers (GPTBot, ClaudeBot, PerplexityBot, etc.) that don't execute JavaScript
* New: Non-blocking pixel tracking call on bot visits for zero page-load impact
* New: 5-minute deduplication window prevents double-counting when both JS and pixel fire

= 2.0.12 =
* Fix: HTML response detection now correctly skips non-HTML content types
* Fix: REST API rate limiting no longer counts valid requests against the limit
* Fix: SSR mode no longer makes a redundant API call for tracking flags
* Fix: Structured data injection appends instead of overwriting existing JSON-LD
* Fix: Content area reinsertion uses position-based replacement for accuracy
* Fix: Activation hook now correctly stores the current plugin version
* Fix: Connection flow indentation and code consistency
* Improvement: Refactored meta tag injection to reduce code duplication
* Improvement: Added API response schema validation
* Improvement: REST permission callback returns WP_Error with proper HTTP codes
* Improvement: Added pagination to SEOJuice Articles admin tab
* Improvement: Added Rank Math and SEOPress meta description support for auto-publish
* Improvement: Cached admin cache count query to avoid repeated DB lookups
* Improvement: Extracted cache plugin name map to shared helper
* Security: Origin header now required for WordPress connection handshake
* New: uninstall.php cleans up all plugin data on deletion
* Removed: Dead cache compatibility stub functions that did nothing

= 2.0.11 =
* Expanded content detection for 15+ page builders (Divi, WPBakery, Beaver Builder, Oxygen, Bricks, Thrive, Brizy, Breakdance)
* Added theme support: Avada, Astra, GeneratePress, Neve, Kadence
* Added Schema.org and ARIA role detection for better SSR compatibility

= 2.0.9 =
* Improvement: User-selectable category for auto-published articles
* Improvement: Removed automatic "SEOJuice Articles" category creation
* Security: Removed PHP/WordPress version disclosure from status endpoint
* Fix: WordPress coding standards compliance (gmdate, wp_parse_url, wp_json_encode)
* Fix: Added proper phpcs annotations for safe direct queries

= 2.0.7 =
* NEW: Auto-publish feature - Automatically publish content gap articles to WordPress
* NEW: WordPress connection with one-click setup (no manual API key entry)
* NEW: Article tracking tab showing all SEOJuice-published articles
* NEW: REST API endpoints for article publishing and management
* Added: Publish frequency configuration (1-7 days)
* Added: Batch size configuration (1-5 articles per batch)
* Added: Configurable publish status (draft/pending/publish)
* Added: Per-article auto-publish toggle from SEOJuice dashboard
* Added: Article metadata tracking in WordPress

= 2.0.6 =
* Added JavaScript source option: choose between CDN or local hosting
* Improved privacy option for users who prefer no external dependencies

= 2.0.5 =
* Added universal cache compatibility layer for 10+ major caching plugins
* Fixed NitroPack conflict (error 2006: third party caching system detected)
* Automatic detection and compatibility with NitroPack, WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, and more
* Smart output buffering priority adjustment when cache plugins detected
* Added admin notices showing detected cache plugins with compatibility status
* Enhanced settings page with cache plugin detection display
* Improved execution order: cache optimization runs first, then SEOJuice enhancements (for speed)
* Performance optimization: delayed buffer start only when cache plugins active
* Zero configuration required - works automatically with any supported cache plugin

= 2.0.4 =
* Fixed structured data corruption - internal links no longer injected into JSON-LD scripts
* Restricted link injection to content elements only (p, li, span, div, td, blockquote, dd, figcaption)
* Prevents links from being added inside script tags, style tags, headings, and other non-content elements

= 2.0.3 =
* Added URL validation to prevent API calls for non-content pages
* Blocked WordPress core paths (/wp-includes/, /wp-content/, /wp-admin/)
* Blocked static file extensions (.js, .css, .png, .jpg, etc.)
* Added protection against malformed/garbage URLs
* Improved performance by skipping unnecessary API requests

= 2.0.2 =
* Enhanced click tracking to only monitor SEOJuice-generated links

= 2.0.1 =
* Fixed WordPress coding standards compliance
* Updated plugin metadata and documentation
* Minor performance improvements

= 2.0.0 =
* Major Update: Server-Side Rendering (SSR) mode now default
* Added SSR mode for server-side HTML transformation
* Added admin settings page for mode switching (SSR/Snippet)
* Implemented dual caching strategy (Object Cache + Transients)
* Added cache management with clear cache functionality
* Meta tags now injected server-side (title, description, OG tags)
* Structured data (JSON-LD) server-side injection
* Image alt text transformation server-side
* Internal link injection with regex matching (Western + Asian languages)
* Added cache bypass support (?seojuice_refresh=1)
* Added X-SEOJuice-Cache header for debugging
* Updated for WordPress 6.9 compatibility
* Increased PHP requirement to 7.4
* Improved compatibility with page builders and cache plugins
* Enhanced performance with intelligent caching

= 1.0.0 =
* Initial release
* JavaScript snippet integration
* Basic internal linking

== Upgrade Notice ==

= 2.16.0 =
Faster main images, image sizes and Twitter cards. No action needed.

= 2.13.0 =
Security hardening release. We recommend updating. No action needed.

= 2.12.0 =
Security release: fixes a REST API authentication issue and a related one in the delivery key endpoint. We recommend updating.

= 2.11.1 =
Images served through the Next.js image optimizer (/_next/image) each get their own alt text.

= 2.11.0 =
Open page on the Changes screen now scrolls to the change on your page and outlines it.

= 2.10.0 =
Meta description and social text now go to your active SEO plugin, or to SEOJuice itself when you have none, and rolling back restores them. Meta tags are replaced instead of duplicated.

= 2.9.0 =
Approved page headings can now be saved in WordPress, and Roll back all puts a page back as it was before SEOJuice.

= 2.8.1 =
Rollback fix: rolling back SEOJuice changes in any order now restores the right value and keeps your own edits.

= 2.8.0 =
Important fix: SEO title changes now go to your SEO plugin's title field and never change your post or page title. Adds a "view as visitor" preview for logged-in editors.

= 2.7.1 =
Reliability fix: undoing a broken-link removal now restores every affected link.

= 2.7.0 =
Maintenance and reliability improvements.

= 2.5.0 =
Smoother setup: connecting from your SEOJuice dashboard now provisions the plugin's delivery key automatically, with no manual API key entry. Reconnecting keeps your existing key.

= 2.4.0 =
Accessibility: approved alt text, ARIA labels, roles, and language attributes now apply to your live content automatically — safe, invisible-only, and fully reversible.

= 2.3.0 =
New free-plan footer link, page-builder safety, and PHP 8 fixes. Recommended for all sites.

= 2.2.0 =
Opt-in persistent edits: approved dashboard changes can now be saved directly into your posts, with one-click revert and full content restore on disconnect. Off by default — existing render-time optimization is unchanged.

= 2.1.1 =
Security + reliability: pairing-token connect handshake prevents stranger-induced disconnects; two-layer idempotency prevents duplicate published articles on network blips. Recommended upgrade for all auto-publish users.

= 2.0.14 =
Post management API: Update or delete auto-published articles remotely with pre-modification backups for safety.

= 2.0.13 =
Server-side bot tracking: AI crawlers that skip JavaScript are now tracked automatically with zero performance impact.

= 2.0.11 =
Improved compatibility: SSR now works with 15+ page builders and popular themes.

= 2.0.9 =
Enhanced auto-publish: User-selectable categories, improved security, WordPress coding standards compliance.

= 2.0.8 =
Version Bump, cleanup

= 2.0.7 =
Major update: Auto-publish content gap articles to WordPress with one-click setup.

= 2.0.6 =
New feature: Choose between CDN or local hosting for JavaScript file. Improves privacy and reduces external dependencies. CDN remains default.

= 2.0.5 =
Universal cache compatibility: Adds automatic compatibility with 10+ major caching plugins. No configuration needed.

= 2.0.4 =
Critical fix: Prevents internal links from being injected into structured data (JSON-LD), which was causing invalid schema markup.

= 2.0.3 =
Performance fix: Prevents unnecessary API calls for WordPress core files and static assets.

= 2.0.2 =
Enhanced link tracking with seojuice-link class for better analytics and click monitoring.

= 2.0.1 =
Minor update with improved documentation and WordPress coding standards compliance.

= 2.0.0 =
Major update with enhanced AI visibility tracking and improved optimization delivery. Existing settings preserved.

== Support ==

Need help? Contact hello@seojuice.io or visit https://help.seojuice.io

Built to help you increase visibility across search engines and AI platforms. Learn more at https://seojuice.io
