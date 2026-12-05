# Quiet Admin for WP

[![License: GPL v2](https://img.shields.io/badge/License-GPLv2-blue.svg)](https://www.gnu.org/licenses/gpl-2.0)
[![WordPress](https://img.shields.io/badge/WordPress-5.8%2B-21759b.svg?logo=wordpress)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-777bb4.svg?logo=php)](https://www.php.net/)
[![Release](https://img.shields.io/badge/version-1.1.9-green.svg)](https://github.com/remarkablepc/WP-Quiet-Admin/releases)
[![Sponsor @remarkablepc](https://img.shields.io/badge/Sponsor-GitHub%20Sponsors-ea4aaa?logo=githubsponsors)](https://github.com/sponsors/remarkablepc?utm_source=wp-quiet-admin&utm_medium=github-readme)
[![Donate PayPal](https://img.shields.io/badge/Donate-PayPal%20%2F%20Venmo-00457C?logo=paypal)](https://www.paypal.com/ncp/payment/EKH76RTYHH24S)

> **Quick Download**: [Download Latest wp-quiet-admin.zip (v1.1.9)](https://github.com/remarkablepc/WP-Quiet-Admin/releases/latest/download/wp-quiet-admin.zip)  
> *Always install using the official `wp-quiet-admin.zip` release asset. Do not use GitHub's green "Code → Download ZIP" button for WordPress installation, as GitHub names the inner folder `WP-Quiet-Admin-main`, which WordPress handles as an incompatible duplicate plugin.*

Tame the noisy WordPress dashboard. **Quiet Admin for WP** collects admin notices into one clean, WordPress-native screen sorted by urgency — with accurate plugin attribution, split lightweight assets, and optional power modules you only turn on when you want them.

![Quiet Admin for WP — WordPress Native Theme](assets/screenshot-1.png)

---

## Why Quiet Admin for WP?

Tired of *"Leave us a 5-star review"*, *"Upgrade to Pro for 40% off"*, and promotional banners cluttering every page of your WordPress admin?

Instead of crudely hiding notices with blunt CSS rules (which can dangerously bury vital security advisories or database errors), **Quiet Admin for WP** inspects each notice callback to identify the exact plugin that registered it, preserves WordPress's own action confirmations (`Plugin activated.`, `Settings saved.`), and organizes notices cleanly by urgency:

* **Core-Adjacent 2-Tab View (Grouped by Plugin):** Opens to a single **Notices** screen grouped into collapsible native WordPress boxes per plugin (ordered by highest urgency) with per-notice left urgency strips, native `.subsubsub` filter links (`All | Critical | Warnings & Updates | WordPress Core | Reviews & Promos`, plus quiet `| Snoozed` and `| Dismissed` links when populated), and **Show in Admin | Mute Non-Critical** rules built into every plugin group.
* **Admin Bar-First Workflow:** A single severity-colored count pill in the Top Admin Bar (Red → Yellow → Blue → Green) with top-5 urgency-sorted previews and a **quick `×` dismiss** right inside the dropdown.
* **Optional Modular Power Features:** Keep it ultra-lightweight out of the box, or enable only what you need in **Settings & Modules** — disabled modules register zero hooks and add zero UI clutter:
  * **Snooze Scheduler** — Snooze notices for Tomorrow, 1 Week, 1 Month, or a custom date with an inline `| Snoozed (N)` view.
  * **Aggressive Capture** — Optional interception of promotional Dashboard widgets and late React/Vue SPA notices (with structural DOM safety guards).
* **Flexible Placement & Native Update Checks:** Choose **Top Admin Bar (Default)** or **Dashboard Sidebar** with zero duplicate badges, and check for GitHub releases directly from **Plugins → Check for updates**.

<details>
<summary><b>💡 Click to Expand: Why Quiet Admin for WP Exists (The Creator's Story)</b></summary>

<br>

> *"I built Quiet Admin for WP because I was tired of having all these ads, reviews, upsell banners, and constant noise in my dashboard every single day. But at the same time, I needed my critical notices — database repairs, fatal errors, core security updates. Blunt CSS blockers out there were hiding the good with the bad, dangerously burying alerts that could crash a site. Quiet Admin for WP was born out of the need for an intelligent traffic controller that silences the junk while keeping what's essential."*  
> — **David @ RemarkablePC**

Managing multiple production WordPress sites shouldn't feel like navigating a Times Square billboard. Every time a plugin updates, a new sticky banner asks for a 5-star review, a discount code flashes, or a newsletter signup nag takes over the top 300 pixels of your screen. 

The traditional solution was crude: hide `#wpbody-content .notice` with CSS. But that approach is dangerous on client and production sites. When WooCommerce has an unmigrated database table, when a PHP version incompatibility triggers a fatal error, or when WordPress releases a critical zero-day security update, a blind CSS blocker hides it completely.

**Quiet Admin for WP was engineered as an intelligent priority inbox for WordPress notices**: it captures and suppresses promotional noise, but categorizes and preserves critical system alerts so you stay productive without flying blind.

</details>

---

## Key Features

### 🎯 Accurate Plugin Attribution
Uses PHP callback Reflection on registered notice hooks to map each notice directly to its owning plugin directory (`wp-content/plugins/<slug>/`) instead of relying on brittle keyword guessing.

### ⚡ Lightweight & Zero-Overhead by Default
* **0** classes, hooks, or assets on logged-out frontends, non-admin frontends, and non-plugin `admin-ajax.php` / Heartbeat requests.
* **0** repeat `wp_options` writes on admin page loads, 1-hour transient-cached `get_plugins()`, and separate bounded storage caps (`150` Active + `100` History).
* Regular admin screens load only a **3.0 KB** stylesheet and **4.8 KB** vanilla JS (no jQuery); the full Hub UI loads exclusively on the Quiet Admin screen, and the shipped ZIP is ~79 KB.

### 🧠 Urgency Classification & Safety Pass-Through
Distinguishes genuine critical/security errors from promotional banners disguised as alerts. Keeps Critical alerts and WordPress Core updates visible on live admin pages by default, and never swallows native `"Plugin activated."` or `"Settings saved."` confirmations.

### 🧩 Opt-In Modules
Start with a clean, flat **WordPress Native** interface (`Notices` | `Settings & Modules`) grouped by plugin, or flip on **Snooze Scheduler** or **Aggressive Capture** in one click.

### 📍 Flexible Menu Placement
Choose a single clean location for Quiet Admin: **Top Admin Bar (Default)** or **Dashboard Sidebar** — no duplicate badges.

### ↩️ Bulk Actions & Ctrl+Z Undo
Select multiple notices for batch dismiss (and batch snooze when enabled), or press **Ctrl+Z** (Cmd+Z on Mac) to immediately undo an accidental dismissal.

---

## Installation

### From WordPress Admin
1. Download `wp-quiet-admin.zip` from the latest release.
2. In your WordPress admin, navigate to **Plugins → Add New → Upload Plugin**.
3. Choose `wp-quiet-admin.zip` and click **Install Now**.
4. Activate the plugin.

### Manual Installation
1. Clone this repository into `/wp-content/plugins/wp-quiet-admin/`:
   ```bash
   git clone https://github.com/remarkablepc/WP-Quiet-Admin.git wp-quiet-admin
   ```
2. Activate **Quiet Admin for WP** from the WordPress **Plugins** screen.
3. Access the notice hub under **Dashboard → Quiet Admin** or from the top WordPress Admin Bar (configurable in **Settings & Modules**).

---

## Supporting Open Source Development

Quiet Admin for WP is 100% free and open-source software under the GPLv2 license. There are no paid feature paywalls, subscription nag screens, or telemetry tracking.

If this plugin saves you time and restores sanity to your WordPress workflow, please consider sponsoring development:

* [💖 Sponsor @remarkablepc on GitHub Sponsors](https://github.com/sponsors/remarkablepc?utm_source=wp-quiet-admin&utm_medium=github-readme)
* [☕ Donate via PayPal / Venmo](https://www.paypal.com/ncp/payment/EKH76RTYHH24S)

---

## ❓ Frequently Asked Questions

### Why Notice Managers Do Not Scrape Page Bodies (Why Quiet Admin for WP Doesn't Delete In-Page Sidebars)

It is tempting to think: *"If it looks like an ad or upsell box, why doesn't Quiet Admin for WP just delete it?"*

There is a vital architectural reason why reputable notice managers never blindly scrape or delete elements from inside other plugins' settings bodies.

If Quiet Admin for WP started injecting aggressive DOM scrapers or arbitrary CSS rules to delete sidebars, cards, or layout columns from third-party settings pages, it would inevitably cause catastrophic layout breakage: collapsing responsive grids, deleting license key activation boxes, removing legitimate support links, hiding save buttons, and breaking JavaScript event handlers.

Quiet Admin for WP is engineered as a safe, respectful traffic controller for the WordPress notification bus (`admin_notices`). It silences the floating banners that interrupt your workflow across the dashboard without tampering with the internal anatomy or page layouts of third-party plugin screens.

---

## 💬 Community & Peer Discussions

Have feedback, questions, or ideas to share with fellow WordPress administrators and site owners? You are warmly invited to join the peer-to-peer conversation on **[GitHub Discussions](https://github.com/remarkablepc/WP-Quiet-Admin/discussions)**.

*(Note: Quiet Admin for WP is independent, free and open-source software provided as-is without individual, one-on-one technical support. Community members are encouraged to help one another in the discussion forums).*

---

## License & Copyright

Copyright (c) 2026 RemarkablePC / David Hewitt.

Licensed under the [GNU General Public License v2.0 or later](LICENSE).
