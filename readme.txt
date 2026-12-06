=== Calico Page Cache ===
Requires at least: 6.5
Requires PHP: 7.4
Stable tag: 0.7.0
License: GPL-2.0-or-later

Site-wide HTML caching for eligible public content on single-site WordPress installations.

== Installation ==

1. On staging, upload the ZIP via Plugins > Add New Plugin > Upload Plugin, then activate it.
2. Open Calico Page Cache in the WordPress admin sidebar. Under Excluded pages, pick pages by name that should always render fresh for visitors.
3. Review the global duration in minutes, hours or days. New installs use seven days. Use Per-page duration overrides to set a different duration for individual pages by name.
4. Review the site-wide switch and save any changes. New installs start with caching, form-page caching, and warming after edits enabled. Upgrades preserve saved settings. Upgrades from 0.1 keep duration overrides and leave the site-wide switch off until enabled.
5. Visit a public permalink in a private browsing window. In the Network tab, select the main document and look for the X-Calico-Page-Cache response header. Expect MISS followed by HIT on a second network request before expiration. BYPASS includes a reason.
6. When signed in as an administrator, use Clear Calico Cache in the toolbar to invalidate the entire Calico cache. On public URLs the light is green when a copy for signed-out visitors is cached for your device and red otherwise. Reload the page to refresh the indicator.

== Behavior ==

Calico runs after WordPress resolves the request and before the template renders. Cache hits skip template rendering. CSS and JavaScript are served as usual. Desktop Chrome and Firefox can share an entry, with a separate entry for mobile requests.

Canonical public pages, posts, eligible public custom post types, and the main blog page qualify. Search, archives, paginated views, WooCommerce products and endpoints, and URLs with a query string bypass Calico. Requests with cookies, authorization, previews and protected pages also bypass Calico. Forms can be cached by default. Clear the Pages with forms checkbox to bypass every response with an HTML form, or use an exclusion or a shorter duration for a specific page.

WordPress post updates, Elementor editor saves and menu updates invalidate Calico entries. Exclude pages that depend on server-rendered popups, banners or calendars when they must change at an exact time.

Under Tracking protection, select confirmation pages or other pages that rely on WordPress rendering to send tracking events or generate per-visit event IDs. These pages render fresh and are skipped by both warmers. Browser-side tracking code stays in cached HTML. Calico uses conservative request and response checks for cookies and URL parameters. Verify conversion delivery with your tracking provider.

Tracking protection also includes an optional compatibility setting for the official Meta Pixel plugin 5.2.2. It allows eligible visits to reuse public HTML while Meta sends its own fresh _fbp cookie. The setting defaults to off. Incoming cookies, ad-click URL parameters, and other cookies set by the response still bypass Calico. Verify conversions in staging before enabling this setting on a live site.

Use one HTML caching layer for the test. Calico detects an active WordPress advanced-cache.php drop-in. Host-level and CDN page caching must be checked at the host or CDN. Calico uses WordPress transients and does not edit wp-config.php, .htaccess or CDN settings.

== Pre-caching ==

Open Calico Page Cache and choose a repeating interval in minutes, hours or days, a weekly weekday and time, or a monthly day (1–30) and time. New installs schedule a pre-cache every day. Calendar schedules use the WordPress site timezone. Months without the selected day are skipped.

Save the settings to schedule the next run, or click Pre-cache Now to queue a background run immediately. Both need site-wide caching enabled. Pre-caching makes same-site requests in batches for desktop and mobile and follows the existing exclusions and bypass rules. Fresh entries are reused and keep their original expiration. Cache stats at the top of the settings page show how many copies the last completed whole-site run filled, reused, skipped or could not confirm.

The Pre-cache Report tab lists skipped and unsuccessful URLs with separate reasons for desktop and mobile. The latest completed whole-site run replaces the previous report.

WordPress Cron can run late if the site has little traffic. Pre-caching also needs the host to allow WordPress to connect to the public site over HTTP or HTTPS.

Warm the edited page after saving is on by default. Calico queues the published URL roughly 20 seconds after a WordPress or Elementor save, combining saves for the same URL while its job is pending. The job follows the current exclusions and form setting, warms desktop and mobile, and works with the site-wide pre-cache schedule off. Clear the checkbox to turn off this behavior.

== Updates and recovery ==

Install version 0.4.1 once from the GitHub release ZIP. After that, use Dashboard > Updates > Check again for new stable releases. The updater reads public GitHub release metadata without needing a GitHub account.

If a page needs to render fresh, use Clear Calico Cache in the admin toolbar or turn off site-wide caching in the plugin settings. Clear Calico Cache discards old copies immediately and uses WordPress Cron to remove invalidated Calico HTML stored in the database in small batches. Copies stored in a persistent object cache expire through that cache. Deactivating Calico stops its background jobs.

== Changelog ==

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
