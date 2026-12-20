=== Quiet Admin for WordPress ===
Contributors: remarkablepc, jdavidhewitt
Tags: admin notices, quiet admin, notice manager, snooze notices, clean admin, disable notices, notification center
Requires at least: 5.8
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.1.12
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Tame the noisy WordPress dashboard by triaging admin notices by priority into a dedicated notification center with snooze controls.

== Description ==

Tired of the endless barrage of *"Leave us a 5-star review"*, *"Upgrade to Pro for 40% off"*, and aggressive upsell banners cluttering every single page of your WordPress admin?

**Quiet Admin for WordPress** brings peace, focus, and productivity back to your WordPress dashboard.

Instead of crudely hiding all notices with CSS (which can dangerously bury vital security and fatal database alerts), Quiet Admin for WordPress uses PHP callback attribution to identify the exact plugin behind each notice and starts with a lightweight, WordPress-native 1-tab inbox sorted by urgency:

* **Core-Adjacent 2-Tab Layout:** `Notices` | `Settings & Modules`. Notices are grouped by plugin, ordered by highest urgency (Critical, Warnings & Updates, WordPress Core, Reviews & Promos), with native WordPress filter links and quiet `Snoozed` / `Dismissed` views that stay hidden when empty.
* **Admin Bar-First:** A single severity-colored count pill (Red, Yellow, Blue, Green) with the top 5 notices and a quick dismiss button right in the dropdown.
* **Modular Architecture:** Enable only what you need (Snooze Scheduler, Aggressive Capture). Disabled modules register zero hooks and add zero UI clutter.
* **Flexible Menu Location:** Choose a single clean location: Top Admin Bar (default) or Dashboard Sidebar.
* **Lightweight by Design:** Zero overhead for logged-out visitors, non-admin users, and unrelated AJAX/Heartbeat requests. Regular admin pages load only a ~3 KB stylesheet and a ~5 KB dependency-free script.

### Intelligent Classification Engine
Our semantic keyword and DOM parser analyzes notice structure, classes, and language to accurately distinguish between urgent technical errors and deceptive promotional banners disguised as alerts.

### Checkbox Multi-Selection & Bulk Actions
Need to triage multiple notices at once? Select notice checkboxes to reveal a bulk actions bar with "Dismiss Selected" (and "Snooze Selected" when the Snooze Scheduler is enabled).

### Optional Snooze Scheduler
Busy working on your site and can't address a notice right now? Enable the Snooze Scheduler module to snooze individual notices or selected batches for Tomorrow, 1 Week, 1 Month, or a custom date. Snoozed notices move to the `Snoozed` view and leave badge counts until their wake-up date arrives.

### Guaranteed Safety Pass-Through
Unlike blunt notice hiders, Quiet Admin for WordPress keeps Critical/Red notices and WordPress Core alerts visible on live administrative screens by default, ensuring you never miss a site-breaking issue or security update while on the job.

### Severity-Colored Admin Bar Badge
One count badge in the top Admin Toolbar, colored by the most urgent active notice: red for Critical, yellow for Warnings & Updates, blue for WordPress Core, green when only reviews and promos remain.

### Incident Recovery with Ctrl+Z
Did you accidentally dismiss an important notice out of habit? Press Ctrl+Z (or Cmd+Z on Mac) or click the Undo toast to bring it back. Dismissed notices are also kept for 14 days under the `Dismissed` view.

### Show in Admin & Mute Non-Critical Rules
Take complete control over notice sources. Every plugin group includes "Show in Admin" (let a trusted plugin's notices appear on regular screens too) and "Mute Non-Critical" (silence promos and warnings from persistent offenders while never blocking genuine Critical errors).

== Installation ==

1. Upload the `wp-quiet-admin` folder to the `/wp-content/plugins/` directory (or upload the `.zip` file via Plugins -> Add New -> Upload Plugin).
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Access your new notification hub under **Dashboard -> Quiet Admin** or via the **Quiet Admin** counter in the top toolbar.

== Frequently Asked Questions ==

= Will this hide critical errors or security warnings? =
No. By default, Quiet Admin for WordPress has Critical Pass-Through enabled. Any high-priority notices (such as fatal errors, security alerts, or database warnings) will continue to display on standard admin pages so you can resolve them immediately. Furthermore, active critical notices and snoozed notices are permanently preserved and never auto-purged by the retention cleanup.

= How does the Snooze feature work? =
Enable the Snooze Scheduler module in Settings & Modules. Then click "Snooze" on any notice (or select several with checkboxes) and choose Tomorrow, 1 Week, 1 Month, or Pick a Date. Snoozed notices move to the `Snoozed` view on the Notices screen and automatically return when their wake-up date arrives.

= What does "Show in Admin" do? =
When you set a plugin to "Show in Admin" (from its plugin group on the Notices screen, or in Settings & Modules), its notices will appear both on regular WordPress admin screens and inside the Quiet Admin hub.

= Can I mute a spammy plugin without missing critical errors? =
Yes. Clicking "Mute Non-Critical" on a plugin group (or selecting "Mute Non-Critical" in Settings) silences its promotional, informational, and warning notices across the dashboard while never blocking genuine Critical/Fatal alerts.

= Why doesn't Quiet Admin for WordPress delete ads and sidebar cards inside plugin settings pages? =
It is tempting to think: "If it looks like an ad, why doesn't Quiet Admin for WordPress delete it?"

There is a vital architectural reason why reputable notice managers never blindly scrape or delete elements from inside other plugins' settings bodies.

If Quiet Admin for WordPress started injecting aggressive DOM scrapers to delete sidebars or layout containers from third-party settings pages, it would inevitably cause catastrophic layout breakage: collapsing responsive grids, deleting license key activation boxes, removing legitimate support links, hiding save buttons, and breaking JavaScript event handlers.

Quiet Admin for WordPress is engineered as a safe, respectful traffic controller for the WordPress notification bus. It silences the floating banners that interrupt your workflow across the dashboard without tampering with the internal anatomy of third-party plugin screens.

= How does the Undo feature work? =
When you dismiss or snooze a notice (or batch of notices), an Undo toast appears with a keyboard shortcut reminder (Ctrl+Z or Cmd+Z). You can also open the `Dismissed` or `Snoozed` views on the Notices screen anytime to restore or wake up notices.

= How do updates work? =
Quiet Admin for WordPress checks its GitHub releases every 12 hours. Use "Check for updates" on the Plugins screen to check immediately; if a new version exists, you'll get an "Update Now" button right away.

= Is Quiet Admin for WordPress open source? =
Yes. Quiet Admin for WordPress is free and open-source software by RemarkablePC / David Hewitt licensed under the GNU General Public License version 2 or later.

= Where can I get help or discuss Quiet Admin for WordPress? =
Peer-to-peer discussions, questions, and feature ideas are hosted on our GitHub Discussions forum at https://github.com/remarkablepc/WP-Quiet-Admin/discussions. Please note that Quiet Admin for WordPress is independent, free open-source software provided as-is without individual, one-on-one technical support. Community members are warmly encouraged to collaborate and help one another in the discussion forums.

== Screenshots ==

1. Notices screen grouped by plugin with urgency filter links, per-plugin rules, and Dismiss Non-Critical.

== Changelog ==

= 1.1.12 =
* Fixed: Per-Plugin Notice Rules toggle (Hub / Show in Admin / Mute Non-Critical) now keeps its active color highlight immediately when selecting a non-default option, without waiting for a page reload.
* Improved: Replaced the browser confirm() popup on "Clear Dismissed" with a clean inline two-click confirmation button ("Confirm Clear?").

= 1.1.11 =
* Fixed: Hide Elementor's `<i class="e-notice__dismiss">` close icon and neutralize its double inner left accent bar inside Notice Hub cards while keeping native text dismiss links intact.
* Fixed: Removed Dashboard Widget interception from Aggressive Capture so interactive Dashboard widgets (such as WP Mail SMTP charts) stay on the Dashboard under WordPress's native Screen Options; previously captured dashboard-widget cards auto-clean on Hub load.
* Fixed: Aggressive Capture JS sweep now serializes notice HTML before setting `display: none`, attributes WordPress Core's Plugin Dependencies warning to WordPress Core, and collapses duplicate variants.
* Fixed: Low-priority promotional notices with live incrementing counters (e.g. spam-blocked counts) now deduplicate cleanly, and Themeisle `wpcf7_redirect` notices attribute to `wpcf7-redirect` instead of `contact-form-7`.

= 1.1.10 =
* UI/UX: Restored WordPress's standard native plugin update row on `plugins.php` with inline AJAX `Check for updates` (no page jump) and removed the redundant update button from Settings.
* UI/UX: Cleaned up the Admin Bar dropdown (renamed `All Notices` to `Notice Hub`, removed `Snoozed` & `Dismissed` links, fixed dropdown width and quick-dismiss `×` on both frontend and `wp-admin`, and preserved severity pill colors on the Settings tab).
* UI/UX: Fixed bulk `Snooze Selected` button contrast on dark bar, fixed dropdown `bottom: auto` positioning, removed jarring browser `confirm()` popups on reversible actions, and stripped Themeisle's inline `.dashicons-dismiss` links.
* Lifecycle: Increased default `Notice Retention` to 14 days and switched to a 2-stage lifecycle where expired unread non-critical notices move to `Dismissed` (labeled `Auto-dismissed X ago`) for one retention cycle before permanent deletion.
* Attribution: Added late-hook Reflection wrapping (`-999998`) and shared-SDK object introspection (Freemius / Themeisle) to minimize HTML fallback guessing, plus `filemtime()` cache-busting on plugin assets.

= 1.1.9 =
* Performance: Eliminated redundant `wp_options` writes on repeat admin page loads (`0` DB writes in Query Monitor when notices haven't changed) and preserved original capture timestamps.
* Performance: Cached `get_installed_plugins()` in a 1-hour transient keyed by `active_plugins` (eliminating per-request disk scans), skipped non-Quiet-Admin `admin-ajax.php`/Heartbeat requests completely, and guarded frontend initialization so logged-in non-admin users load zero classes.
* Performance: Added independent storage bucket caps (`150` Active + `100` History, never pruning Critical/Core/Snoozed alerts) so `wp_options` stays strictly bounded without active spam ever wiping out 7-day History, lowered GitHub check timeout to 4s, and excluded repo screenshots from the release ZIP (~46% smaller package).
* UI/UX: Consolidated Snoozed and Dismissed into quiet WordPress-native `.subsubsub` links (`| Snoozed (N)` when enabled, `| Dismissed (N)`, both hidden when 0) so the Hub stays at 2 clean tabs (`Notices` | `Settings & Modules`), made Per-Plugin Rules always-on core, updated the Admin Bar pill to reflect highest active severity (Red/Yellow/Blue/Green), and clarified the Collected Notices subtitle.

= 1.1.8 =
* UI/UX: Restored 4px per-notice left-edge urgency color strips (Red Critical, Yellow Warnings & Updates, Blue WordPress Core, Green Reviews & Promos) while keeping outer plugin boxes neutral.
* UI/UX: Inverted dismiss button hierarchy — promoted group "Dismiss All (N)" to a real WordPress secondary button and demoted per-row "Dismiss" to a quiet row-action link so chatty plugins stay calm.
* UI/UX: Stripped `is-dismissible` on rendered Hub cards and suppressed duplicate third-party native close `×` icons inside `.qa-raw-notice-wrapper`.
* Fix: Added normalized notice hashing (`generate_notice_id()`) and a one-time v1.1.8 migration to re-key and re-classify legacy stored notices, eliminating duplicate shared-SDK notices across Lite/Pro and stale Critical flags.
* Fix: Synced Admin Bar and sidebar badge counts on Hub page load so notices captured during the Hub page request never leave the toolbar count behind.
* Hardening: Added `wp_unslash()` across POST/GET sanitization, updated `uninstall.php` to clean up all migration options/transients using `get_sites()`, and fixed `build.ps1 -Publish` to read release notes from `readme.txt`.

= 1.1.7 =
* Safety: Added structural DOM guard to the optional Aggressive Capture script (`assets/js/admin-global.js`) so notices nested inside `<form>`, `<table>`, `<noscript>`, `.postbox`, `#application-passwords-section`, `.health-check-body`, or containing form inputs are never swept or hidden.
* Safety: Added server-side `is_protected_dom_notice()` guard in `ajax_capture_dom_notice()` so one-time Application Passwords, form-embedded alerts, and profile/Site Health screen alerts are never hidden or stored.
* Tests: Expanded CLI unit test suite to 55 passing assertions.

= 1.1.6 =
* UI/UX: Moved per-plugin permanent rules ("Show in Admin | Mute Non-Critical") out of the collapsible plugin header into the left side of the expanded box footer, cleanly separated from one-time "Dismiss All (N)" on the right. Collapsed plugin headers now show only the plugin name and notice count.

= 1.1.5 =
* Settings: Replaced the single WordPress Core Notices checkbox with a clear 3-way dropdown: Show Critical & Update Alerts Only (hide Welcome panel) [Default], Show All WordPress Core Notices (including Welcome panel), or Capture All in Quiet Admin.
* Fix: Stripped WordPress's hidden `.screen-reader-text` ("Dismiss this notice.") before checking core confirmations so `"Plugin activated."` and `"Profile updated."` are reliably exempted and purged from legacy storage.
* Fix: Exempted WordPress's one-time Application Password creation banner and `<noscript>` Site Health fallbacks so they are never captured or hidden.
* Fix: Improved shared SDK attribution (`/libs/`, `/vendor/`, ThemeIsle SDK) and Lite/Pro base-name matching so Feedzy Premium notices never get misattributed to Robin Image Optimizer, with a one-time `v1.1.5` storage cleanup.
* Tests: Expanded CLI unit test suite to 52 passing assertions.

= 1.1.4 =
* Fix: Stopped third-party plugin banners that reuse `id="message"` (such as Really Simple SSL's review nag) from leaking through `is_core_feedback_notice()` onto live admin screens and the Quiet Admin hub.
* Fix: Restricted `notice-error`/`error` classification in `WP_Quiet_Admin_Classifier` to actual `class="..."` attributes so words like `error` in URLs or attributes never falsely trigger Critical pass-through.
* Fix: Added shared vendor SDK awareness (`/vendor/`, ThemeIsle SDK, Freemius, Appsero) so notices emitted from shared PHP libraries are attributed to the plugin actually named in the notice instead of a sibling plugin.
* Fix: Added `really-simple-ssl` and `feedzy-rss-feeds` signatures plus a lightweight one-time cleanup migration to purge legacy stored `"Plugin activated."`/`"Plugin updated."` messages, re-attribute misassigned notices, and deduplicate.
* Tests: Added 6 new regression assertions covering `id="message"` nags, class-only error detection, and attribution accuracy (45 assertions total).

= 1.1.3 =
* UI: Made each plugin group box collapsible using native HTML `<details open>` (expanded by default, zero extra JavaScript).
* UX: Added a per-plugin "Dismiss All (N)" link inside the bottom footer of plugin boxes with 2 or more notices — hidden whenever a group is collapsed so you can never blind-dismiss a Critical alert, with full Ctrl+Z Undo support.

= 1.1.2 =
* UI: Grouped notices by plugin into clean, neutral WordPress boxes (ordered by each plugin's most urgent notice) with Show in Admin and Mute Non-Critical shown once in each plugin header.
* UI: Removed outer card colored borders and redundant colored text pills so each notice keeps its own native WordPress left stripe without visual clutter.
* Safety: Replaced "Mute Everywhere" with "Mute Non-Critical" — muting a plugin silences its promos, warnings, and info notices while never blocking genuine Critical/Fatal alerts.
* Tests: Added unit test coverage verifying Mute Non-Critical drops promos while preserving Critical alerts.

= 1.1.1 =
* Fix: Notices that were allowed through to the screen could be re-processed a second time, which could overwrite their exact plugin attribution with a keyword guess. Allowed notices are now tagged so they are processed once.
* Tests: Added real attribution tests against fixture plugin files (functions, object methods, static methods, closures, single-file plugins).
* UI: Removed the last non-WordPress purple/slate colors, decorative animations, heavy shadows, and inline styles. Show in Admin / Mute Plugin are now quiet text links on each card instead of buttons.

= 1.1.0 =
* Architecture: Introduced modular opt-in architecture (Separate Priority Tabs, Per-Plugin Rules, Snooze & Archive, Aggressive Capture, Agency & Governance Tools). Disabled modules register zero hooks and add zero UI clutter. Existing installs automatically preserve their full feature set on upgrade.
* UI: Added clean, flat WordPress Native theme (default for fresh installs) alongside the opt-in Color-Coded Modern theme, retiring mismatched settings cards and glowing toolbar orbs.
* UI: Default 1-tab Notices view sorts by urgency (Critical, Warnings & Updates, WordPress Core, Reviews & Promos) with native WordPress .subsubsub inline filter links.
* Branding: Renamed display name to Quiet Admin for WP (internal folder/slug and option keys preserved for seamless upgrades).
* UX: Added single Menu Location setting (Top Admin Bar default, or Dashboard Sidebar) to avoid duplicate badges.
* Bug Fix: Replaced broad HTML keyword guessing with PHP callback Reflection on admin_notices hooks for accurate plugin attribution.
* Bug Fix: Exempted native WordPress action confirmations (#message, "Plugin activated.", "Settings saved.") from capture and DOM sweeps.
* Performance: Zero PHP/CSS/JS overhead for logged-out public visitors; ~90% lighter assets on regular admin pages (4.2 KB admin-bar.css + 4.4 KB dependency-free vanilla admin-global.js); in-memory notice caching and per-request plugin list caching.

= 1.0.20 =
* Fix: Resolved plugin activation fatal error by ensuring standard archive folder hierarchy with UNIX forward slashes in release packages.
* Hardening: Guarded site_transient_update_plugins filter against empty or malformed transient structures to protect WordPress update checks.
* Hardening: Added array type-safety guards to plugin_row_meta and action_links hooks.
* Reliability: Added transient failure caching for GitHub release checks to prevent blocking API timeouts when rate-limited.
= 1.0.13 =
* Fix: Resolved a fatal parse error (unclosed brace) in the notice classifier that prevented activation on some sites.

= 1.0.11 =
* Fix: Prevented notice icon collisions where plugins using pseudo-element icons (such as LiteSpeed Cache's lightning bolt badge) overlapped notice body text.
* Fix: Enhanced plugin source detection engine with signature dictionaries, underscore normalization, base slug stems, and distinctive token matching, resolving LiteSpeed Cache and other utilities being categorized as "Unknown Plugin / System".
* Feature: Added automatic self-healing to stored notices so previously unclassified notices are upgraded to their verified plugin names on the next page view.

= 1.0.10 =
* Feature: Added interactive Sub-Filter Pill Bar to Archive tab (All Dismissed, Critical Alerts, Updates & Warnings, Reviews & Promos, WordPress Core) with real-time counters and zero-reload instant filtering.
* UI: Enhanced Archive cards with color-coded dashed borders reflecting original notice priorities (Red dashed for Critical, Yellow dashed for Warnings, Green dashed for Promos, Blue dashed for Core) to easily identify dismissed critical alerts.
* UI: Added distinct color priority pill badges alongside the [Dismissed] badge on each archived notice card.
* UI: Replaced glyph fallbacks in WordPress Admin Bar dropdown with pure CSS luminous circular status orbs for guaranteed rendering across all environments.
* Community: Added tasteful "Sponsor on GitHub" and "Donate via PayPal / Venmo" support links to the Plugins list table metadata and Rules & Settings panel.
* Refinement: "Clear All Notices" in the header safely archives all active notices rather than destroying them, making it accessible to all administrators without risk of data loss.
* Security: Strictly enforced backend Super Admin / Chief Administrator authorization on permanent database purge operations.

= 1.0.9 =
* Feature: User Action Audit Trail tracking all dismissals, tab sweeps, snoozes, unsnoozes, and purges with user attribution, timestamp, and event summaries.
* Feature: Configurable Audit Trail retention threshold (7 to 180 days, default 30 days) with a capped rolling array ensuring zero database table bloat.
* Feature: Export & Import Configuration tool allowing instant backup and cross-site migration of "Show in Admin" pass-through rules and "Mute Everywhere" blacklists via JSON.
* Feature: Super Admin / Chief Administrator Purge Governance toggle locking permanent notice clearing and archive purging to Network Super Admins (Multisite) or Chief Administrators with user deletion rights (Single Site).
* Security: Gated AJAX handlers and UI purge buttons with visual lock indicators and contextual permission tooltips.

= 1.0.19 =
* Feature: GitHub Release Integration. Seamlessly checks GitHub releases for updates with 12-hour transient caching.
* UX: Suppresses disruptive full-width yellow update banners on the Plugins screen, replacing them with a quiet inline update notification on the plugin info line.
* Feature: Automatic background updates toggle integrated with WordPress Core's native auto-update engine (WP-Cron).
* UI: Quiet update alert banner inside WordPress Core & Updates tab with release notes modal.
* Enhancement: Added UTM campaign tracking parameters to PayPal and GitHub Sponsors support links.

= 1.0.8 =
* Feature: Added dedicated "Snoozed" tab immediately before the Archive tab, separating active sleeper notices with wake-up countdowns from dismissed history.
* Feature: Introduced multi-select card checkboxes and a contextual sticky floating Bulk Actions bar supporting "Dismiss Selected" and "Snooze Selected".
* Feature: Added "Wake Up All" action in the Snoozed tab to instantly awaken all sleeping notices and return them to active views.
* UI: Unified indigo traffic-light theme for Snoozed notices in tab navigation, dropdowns, and toolbar nodes.
* Performance: Optimized batch AJAX handlers for multi-item snooze, dismiss, and atomic Ctrl+Z undo recovery.

= 1.0.7 =
* Feature: Added dedicated "Dismiss All" action button to each active tab header (WordPress Core, Critical, Warnings & Updates, and Reviews & Promos) matching the Archive tab's Purge button positioning.
* UX: Full batch undo support (Ctrl+Z / Cmd+Z and floating Undo toast) for tab-wide dismissals.
* Styling: Standardized tab header flex layouts with clean responsive alignment across all views.

= 1.0.6 =
* Feature: Full Snooze functionality (Tomorrow, 1 Week, 1 Month, and Custom Date Picker) with automatic wake-up and badge decrementing.
* UI: Renamed tab to "Reviews & Promos" for clear priority ergonomics.
* UX: Replaced confusing "Whitelist" terminology with "Show in Admin" live pass-through controls.
* Archive: Added sub-filters for Snoozed and Dismissed notices with one-click "Wake Up Now" restoration.
* Branding: Updated authorship and attribution for RemarkablePC / David Hewitt.

= 1.0.5 =
* Security: Exempt active Critical notices and WordPress Core alerts from the 7-day retention purge to permanently preserve site safety.
* UI: Unified green traffic-light theme across hub cards, sub-filter dots, tab badges, and toolbar pills.
* Enhancement: Blacklisting a plugin now immediately purges its stored notices and dynamically updates badge counts.
* Code Quality: Full code audit for robust input sanitization, nonces, and PHP 8.x compatibility.

= 1.0.4 =
* Streamlined navigation to 5 compact tabs eliminating horizontal scrolling.
* Relocated Rules & Settings to top header action area.

= 1.0.3 =
* Sizing and spacing refinements for left sidebar badges.
* Clean pill styling in top admin bar.

= 1.0.0 =
* Initial public release.
