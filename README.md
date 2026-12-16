# Calico Page Cache

Calico Page Cache saves the finished HTML of eligible public WordPress pages. It supports named exclusions, global and per-page durations, desktop and mobile copies, scheduled pre-caching, and warming after edits.

## Install

1. Download [calico-page-cache.zip](https://github.com/CalicoDesignCo/calico-page-cache/releases/latest/download/calico-page-cache.zip).
2. In WordPress, open **Plugins → Add New Plugin → Upload Plugin**. Upload the ZIP and activate it.
3. Open **Calico Page Cache** in the WordPress sidebar and review your exclusions. Fresh installs enable site-wide caching for seven days, form-page caching, warming after edits, and a daily pre-cache. Upgrades keep saved settings.

Requires WordPress 6.5 or later, PHP 7.4 or later, and a single-site WordPress installation. Scheduling and pre-caching use WordPress Cron and same-site HTTP requests.

## Verify and update

On a public permalink, check the `X-Calico-Page-Cache` response header for `HIT`, `MISS`, or a bypass reason. Signed-in administrators can also check the toolbar light or select **Clear Current Page** to clear both copies of an eligible page and queue a desktop and mobile refresh through WordPress Cron. The dropdown offers **Clear All Pages**. A page refresh works even when warming after edits is off.

**Cache stats** at the top of the settings page summarizes newly cached, already cached, skipped and unsuccessful desktop and mobile copies from the last completed whole-site pre-cache.

Open **Pre-cache Report** to see why each affected URL was skipped or unsuccessful on desktop and mobile. Each completed whole-site run replaces the previous report.

Version 0.4.1 is the first GitHub-enabled build. Use the latest ZIP to replace any older build. To install future releases automatically, choose **Enable auto-updates** for Calico Page Cache under **Plugins**. Future stable releases appear in **Dashboard → Updates**. Use **Check again** to refresh the update list.

## Limits and recovery

Keep a single HTML page-cache owner. Calico skips signed-in visitors, requests with unrecognized cookies or authorization, and protected and other unsupported views. Use exclusions for personalized or precisely timed content. The form caching option can be disabled when forms need a fresh response.

Under **Tracking protection**, select pages that rely on WordPress rendering to send a conversion or generate a per-visit event ID. Calico renders these pages fresh and skips them during pre-caching and warming after edits. Browser-side tracking code stays in cached HTML. Check conversion delivery with your tracking provider.

New installs reuse existing public copies for recognized analytics cookies. Upgrades preserve prior preferences. The official Meta Pixel plugin 5.2.2 can set a fresh browser cookie automatically when compatibility checks pass. Verify consent and conversions on staging.

Experimental early delivery requires WP_CACHE and explicit selection of static pages. Leave it off for sites that depend on regular plugin or theme code for access, tracking or personalization. Disable it and save before rolling back. See [configuration and limitations](readme.txt).

Clear the cache, disable site-wide caching, or deactivate Calico if a page needs to render fresh. **Clear Calico Cache** invalidates copies immediately and queues cleanup of older Calico database entries through WordPress Cron. Copies stored in a persistent object cache expire through that cache. Deactivation stops Calico’s background jobs.

## Changelog

- **0.9.1** Added a toolbar action to clear and pre-cache one page and moved site-wide clearing into the dropdown.
- **0.9.0** Added traffic counters, progress estimates, stalled job recovery, per-page tools, conversion suggestions, Site Health integration, automatic Meta compatibility, template exclusions and experimental early delivery.
- **0.8.0** Added analytics-only hits, timeouts, retry handling and pre-cache reporting.

- **0.7.0** — Added per-page pre-cache diagnostics, searchable page selectors, and clearer settings sections.
- **0.6.1** — Added opt-in support for cacheable responses that set only the official Meta Pixel browser cookie.
- **0.6.0** — Added Tracking protection and named exclusions for pages that rely on server-side conversion tracking.
- **0.5.1** — Clear Calico Cache now queues targeted database cleanup and preserves refreshed copies.
- **0.5.0** — New-install presets, summary stats for the last pre-cache, and the cat-and-lightning icon in the toolbar.
- **0.4.1** — First public release with native WordPress updates from GitHub.
- **0.4.0** — Added warming after edits and a dedicated WordPress sidebar menu.
- **0.3.0** — Added scheduled and manual pre-caching, form controls, and fixed an authorization bypass.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
