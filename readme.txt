=== Calico Page Cache ===
Requires at least: 6.5
Requires PHP: 7.4
Stable tag: 0.9.1
License: GPL-2.0-or-later

Site-wide HTML caching for eligible public content on single-site WordPress installations.

== Installation ==

1. On staging, upload the ZIP via Plugins > Add New Plugin > Upload Plugin, then activate it.
2. Open Calico Page Cache in the WordPress admin sidebar. Under Excluded pages, pick pages by name that should always render fresh for visitors.
3. Review the global duration in minutes, hours or days. New installs use seven days. Use Per-page duration overrides to set a different duration for individual pages by name.
4. Review the site-wide switch and save any changes. New installs start with caching, form-page caching, and warming after edits enabled. Upgrades preserve saved settings. Upgrades from 0.1 keep duration overrides and leave the site-wide switch off until enabled.
5. Visit a public permalink in a private browsing window. In the Network tab, select the main document and look for the X-Calico-Page-Cache response header. Expect MISS followed by HIT on a second network request before expiration. BYPASS includes a reason.
6. When signed in as an administrator, choose Clear Current Page on an eligible public URL to clear and pre-cache its desktop and mobile copies through WordPress Cron. This works independently of warming after edits. Choose Clear All Pages from the dropdown to invalidate the entire cache. On public URLs the light is green when a copy for signed-out visitors is cached for your device and red otherwise. Reload the page to refresh the indicator.

== Behavior ==

Calico runs after WordPress resolves the request and before the template renders. Cache hits skip template rendering. CSS and JavaScript are served as usual. Desktop Chrome and Firefox can share an entry, with a separate entry for mobile requests.

Canonical public pages, posts, eligible public custom post types, and the main blog page qualify. Search, archives, paginated views, WooCommerce products and endpoints, and URLs with a query string bypass Calico. Authorization, previews and protected pages also bypass Calico. Only recognized analytics cookies qualify for read-only reuse on fresh installs. Existing settings are preserved, including legacy installs where reuse was off. Forms can be cached by default. Clear the Pages with forms checkbox to bypass every response with an HTML form, or use an exclusion or a shorter duration for a specific page.

WordPress post updates, Elementor editor saves and menu updates invalidate Calico entries. Exclude pages that depend on server-rendered popups, banners or calendars when they must change at an exact time.

Under Tracking protection, select confirmation pages or other pages that rely on WordPress rendering to send tracking events or generate per-visit event IDs. These pages render fresh and are skipped by both warmers. Browser-side tracking code stays in cached HTML. Calico uses conservative request and response checks for cookies and URL parameters. Verify conversion delivery with your tracking provider.

Calico detects the active official Meta Pixel plugin 5.2.2 automatically. It allows that plugin to set a fresh _fbp cookie when its required methods are available and tracking checks pass. Other response cookies bypass Calico. Unsupported versions show a warning. This replaces the old manual exception independently of analytics reuse. Verify consent, conversions and two independent visitors on staging.

Analytics-only visits can optionally reuse a fresh public copy. Supported names are _ga, _ga_ followed by an alphanumeric identifier, _gid, _fbp, _fbc and _gcl_au. Unknown cookies, ambiguous names, sessions and ad-click URL parameters bypass the cache. A cookie-bearing visit never fills a shared entry. An analytics-miss means a cookie-free visit must warm the page first. Keep this option off when content or consent depends on these identifiers.

Use one HTML caching layer for the test. Calico detects an active WordPress advanced-cache.php drop-in. Host-level and CDN page caching must be checked at the host or CDN. Calico uses WordPress transients and does not edit wp-config.php, .htaccess or CDN settings.

== Pre-caching ==

Open Calico Page Cache and choose a repeating interval in minutes, hours or days, a weekly weekday and time, or a monthly day (1–30) and time. New installs schedule a pre-cache every day. Calendar schedules use the WordPress site timezone. Months without the selected day are skipped.

Save the settings to schedule the next run, or click Pre-cache Now to queue a background run immediately. Both need site-wide caching enabled. Pre-caching makes same-site requests in batches for desktop and mobile and follows the existing exclusions and bypass rules. Fresh entries are reused and keep their original expiration. Cache stats at the top of the settings page show how many copies the last completed whole-site run filled, reused, skipped or could not confirm.

The Pre-cache Report shows item IDs, post types and separate desktop and mobile results. Query strings stay hidden. Redirects are skipped without following the destination. The per-device timeout defaults to eight seconds and accepts three to ten seconds. Whole-site runs retry timed-out devices once in later batches. Summary counts reflect final outcomes. Edit warming uses the timeout without a retry.

WordPress Cron can run late if the site has little traffic. Pre-caching also needs the host to allow WordPress to connect to the public site over HTTP or HTTPS.

Warm the edited page after saving is on by default. Calico queues the published URL roughly 20 seconds after a WordPress or Elementor save, combining saves for the same URL while its job is pending. The job follows the current exclusions and form setting, warms desktop and mobile, and works with the site-wide pre-cache schedule off. Clear the checkbox to turn off this behavior.

== Tools and early delivery ==

Use page tools to check a published URL for desktop and mobile or clear just those two copies. Checks can warm empty entries. Review suggested conversion pages before selecting them for tracking protection. Elementor library templates are skipped.

Hit rate counts hits divided by hits plus misses. Bypasses are separate. Counters use database increments per counted request. Calico registers its HIT and MISS header with Site Health. Progress and time estimates depend on WordPress Cron. The watchdog requeues stalled work up to three times before pausing for manual review.

Experimental early delivery is off by default. Use only on staging-tested static pages without custom access, redirects, personalization, scheduled content or server-side tracking. Requires WP_CACHE enabled and permission to install the reader in wp-content. A qualifying anonymous hit skips regular plugins and the theme. Early eligibility expires within five minutes. Cookies, the official Meta plugin, forms and tracking exclusions prevent early delivery. Look for X-Calico-Delivery: early. Uncheck and save to remove the unmodified Calico reader before reverting versions.

== Updates and recovery ==

Install the plugin ZIP through Plugins > Add Plugin > Upload Plugin. Use Dashboard > Updates > Check again for published stable releases. The updater reads public GitHub release metadata without needing a GitHub account.

If a page needs to render fresh, use Clear All Pages in the admin toolbar dropdown or turn off site-wide caching in the plugin settings. Clear Calico Cache discards old copies immediately and uses WordPress Cron to remove invalidated Calico HTML stored in the database in small batches. Copies stored in a persistent object cache expire through that cache. Deactivating Calico stops its background jobs.

== Changelog ==

= 0.9.1 =
* Keep native WordPress auto-update controls available between releases.
* Added a current-page toolbar action that clears and queues both device copies, with site-wide clearing in the dropdown.

= 0.9.0 =
* Added automatic Meta compatibility, new-install analytics reuse, per-page tools, conversion suggestions, traffic counters, progress estimates, stalled-job recovery, Site Health support, Elementor template exclusions and optional early delivery.

= 0.8.0 =
* Added opt-in read-only cache hits for analytics-only requests.
* Added a bounded timeout setting, shorter batches on slow sites, and one deferred retry per timed-out device.
* Identified skipped content and redirects and reported retry recoveries.

= 0.7.0 =
* Added a latest-run Pre-cache Report with per-URL and per-device explanations.
* Reorganized settings and added switches and searchable page selectors.

= 0.6.1 =
* Added opt-in support for cacheable HTML responses that set only the official Meta Pixel browser cookie.

= 0.6.0 =
* Added Tracking protection for pages that need WordPress to render each visit for conversion tracking. Both warmers skip these pages.

= 0.5.1 =
* Clear Calico Cache now queues removal of invalidated Calico database copies while preserving refreshed copies.

= 0.5.0 =
* New-install defaults enable site-wide caching for seven days, form-page caching, warming after edits, and a daily pre-cache.
* Added a pre-cache statistics summary and reused the sidebar icon in the admin toolbar.

= 0.4.1 =
* Initial public GitHub release with native WordPress update support.

= 0.4.0 =
* Added per-page warming after edits and a dedicated WordPress sidebar menu.

= 0.3.0 =
* Added scheduled and on-demand pre-caching, an optional form bypass, and a fix for empty authorization variables.
