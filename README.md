# Quiet Admin for WordPress

[![License: GPL v2](https://img.shields.io/badge/License-GPLv2-blue.svg)](https://www.gnu.org/licenses/gpl-2.0)
[![WordPress](https://img.shields.io/badge/WordPress-5.8%2B-21759b.svg?logo=wordpress)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-777bb4.svg?logo=php)](https://www.php.net/)
[![Release](https://img.shields.io/badge/version-1.1.12-green.svg)](https://github.com/remarkablepc/WP-Quiet-Admin/releases)
[![Sponsor @remarkablepc](https://img.shields.io/badge/Sponsor-GitHub%20Sponsors-ea4aaa?logo=githubsponsors)](https://github.com/sponsors/remarkablepc?utm_source=wp-quiet-admin&utm_medium=github-readme)
[![Donate PayPal](https://img.shields.io/badge/Donate-PayPal%20%2F%20Venmo-00457C?logo=paypal)](https://www.paypal.com/ncp/payment/EKH76RTYHH24S)

> **Download:** [wp-quiet-admin.zip (v1.1.12)](https://github.com/remarkablepc/WP-Quiet-Admin/releases/latest/download/wp-quiet-admin.zip)  
> *Install using the `wp-quiet-admin.zip` release asset rather than GitHub's "Code -> Download ZIP" button, which extracts into `WP-Quiet-Admin-main` instead of `wp-quiet-admin`.*

**Quiet Admin for WordPress** moves WordPress admin notices off your regular screens and into a single, native WordPress inbox grouped by plugin and sorted by urgency. Critical errors and core updates still pass through by default so nothing important gets hidden.

![Quiet Admin for WordPress — Notices Screen](assets/screenshot-1.png)

---

## What It Does

Instead of hiding everything with a blanket CSS rule (which also buries fatal errors, database updates, and security alerts), Quiet Admin for WordPress wraps notice callbacks via PHP Reflection to identify which plugin fired each notice, keeps WordPress's own action confirmations (`Plugin activated.`, `Settings saved.`) visible, and triages the rest:

- **2-tab WordPress-native UI:** `Notices` and `Settings & Modules`. Notices are grouped into collapsible boxes by plugin, ordered by highest urgency, with standard `.subsubsub` filter links (`All | Critical | Warnings & Updates | WordPress Core | Reviews & Promos`, plus `| Snoozed` and `| Dismissed` only when populated).
- **Admin Bar dropdown:** A single urgency-colored count pill (`Red -> Yellow -> Blue -> Green`) with the top 5 active notices and a quick `×` dismiss directly inside the menu.
- **Per-plugin rules:** Built into every plugin group footer: `Show in Admin` (let a trusted plugin's notices appear on regular screens) and `Mute Non-Critical` (silence promos and warnings while never blocking Critical errors).
- **Optional modules (off by default):** Disabled modules register zero hooks and add no UI:
  - **Snooze Scheduler:** Snooze notices for Tomorrow, 1 Week, 1 Month, or a custom date.
  - **Aggressive Capture:** Captures header promotional banners and late React/Vue DOM notices (with structural guards so core form/status notices aren't touched).
- **Flexible placement & standard updates:** Put the indicator in the **Top Admin Bar (default)** or **Dashboard Sidebar** (never both), and check for GitHub updates directly from **Plugins -> Check for updates**.

---

## Performance & Architecture

- **Zero frontend overhead:** Bails early for logged-out visitors, non-admin users, and unrelated `admin-ajax.php` / Heartbeat requests.
- **Minimal admin payload:** Regular admin pages load a ~4 KB stylesheet and ~6 KB vanilla JS (no jQuery). Full Hub assets load only on the Quiet Admin screen, and the packaged ZIP is ~80 KB.
- **Bounded database storage:** Uses `autoload = false`, skips repeat `wp_options` writes on unchanged page loads, caches `get_plugins()` in a 1-hour transient, and caps Active (150) and Dismissed (100) buckets separately.
- **14-day 2-stage retention:** Unread non-critical notices move into `Dismissed` (tagged `Auto-dismissed`) after 14 days, then delete after one more cycle. Active Critical, Core, and Snoozed notices are never auto-dismissed.
- **Accurate plugin attribution:** Uses PHP callback Reflection on `admin_notices` hooks plus shared-SDK object inspection (Freemius, Themeisle) before falling back to HTML heuristics.
- **Undo & recovery:** `Ctrl+Z` / `Cmd+Z` undo toast on dismissals, plus restore from the `Dismissed` view.

---

## Installation

### From WordPress Admin
1. Download `wp-quiet-admin.zip` from the [latest release](https://github.com/remarkablepc/WP-Quiet-Admin/releases/latest).
2. Go to **Plugins -> Add New -> Upload Plugin** and upload `wp-quiet-admin.zip`.
3. Activate **Quiet Admin for WordPress**.

### Manual / Git
```bash
git clone https://github.com/remarkablepc/WP-Quiet-Admin.git wp-quiet-admin
```
Place the `wp-quiet-admin` directory in `/wp-content/plugins/` and activate it from the **Plugins** screen.

---

## FAQ

### Why doesn't Quiet Admin remove ads inside plugin settings pages?
Quiet Admin only intercepts notices on WordPress's notice hooks (`admin_notices`, etc.) rather than scraping third-party plugin page bodies. Scraping inner settings layouts breaks responsive grids, license forms, save buttons, and plugin JS. Keeping interception strictly to the notice bus avoids breaking other plugins.

### Where can I report bugs or ask questions?
Open an issue or join the community discussion on [GitHub Discussions](https://github.com/remarkablepc/WP-Quiet-Admin/discussions). This is a free, open-source project maintained in spare time and provided as-is.

---

## Support Development

Quiet Admin for WordPress is 100% free and open-source (GPLv2) with no Pro paywall, upsells, or telemetry. If it helps keep your sites sane:

- [Sponsor @remarkablepc on GitHub Sponsors](https://github.com/sponsors/remarkablepc?utm_source=wp-quiet-admin&utm_medium=github-readme)
- [Donate via PayPal / Venmo](https://www.paypal.com/ncp/payment/EKH76RTYHH24S)

---

## License

Copyright (c) 2026 RemarkablePC / David Hewitt.  
Licensed under the [GNU General Public License v2.0 or later](LICENSE).
