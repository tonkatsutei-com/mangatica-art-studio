=== Mangatica Art Studio ===
Tags: manga, comic, ai, drawing, artwork
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.3
Requires Plugins: mangatica-core
Stable tag: 0.7.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Paid drawing extension for Mangatica. It registers itself with the Mangatica Core extension API and checks its license before paid steps and publications.

== Description ==

Mangatica Art Studio is the drawing extension of the Mangatica family. It registers itself with the Core extension API (`mangatica_register_extensions`) and provides page, panel, and hybrid artwork features.

* Registers the features `manga.render.page`, `manga.render.panel`, and `manga.lettering.compose` with Core.
* Renders pages and panels from the episode storyboard: page-by-page rendering (mode B), panel-by-panel rendering with GD page composition (mode C), and hybrid rendering that overlays only regenerated panels on a page base image (mode D).
* Keeps panels independent: regenerating one panel leaves the other panels untouched and recomposes only the affected pages.
* Stores dialogues in a separate lettering model (vertical or horizontal). Speech bubbles are drawn during composition only when a font is configured with the `mangatica_art_studio_font_path` filter (no fonts are bundled).
* Supports character sheets (turnaround, expressions, costumes, reference images) stored in the character extension data and used in drawing prompts.
* Exports rendered page images: all composed pages of an episode as a ZIP archive (page images plus `manifest.json`) or one page at a time. Exporting reads existing data only (no AI calls, no billing) and remains available after the license expires.
* Renders episode covers (EXT-A02): one cover image per episode, stored separately from panels and pages (title text is not drawn into the image).
* Character sheet editor on the Mangatica Art Studio screen (expressions, costumes, turnaround, forbidden items, notes) and per-panel regenerate buttons for each episode.
* Visual editing: adjust panel positions and sizes, and speech bubble positions, on a canvas (drag or numeric input) and save to recompose the affected pages. Overrides are stored separately from the computed layout, so the default layout can be restored at any time.
* Verifies the license against the official store before paid steps run and before Art Studio episodes are published.
* When the license is expired or does not match this product, new paid steps stop and existing data is kept. There is no grace period: an expired license stops immediately.
* Adds a license settings screen (Mangatica Art Studio) to enter the license key and check the state.
* Delivers updates through the standard WordPress plugin update screen using Plugin Update Checker (bundled under `lib/plugin-update-checker/`; no Composer required at runtime) and the public GitHub release repository (`tonkatsutei-com/mangatica-art-studio`). Update availability does not depend on the license state.

= Requirements =

* WordPress 7.0 or later
* PHP 8.3 or later
* Mangatica-core 0.13.0 or later (active)
* A license key for Art Studio issued by the official store

= External services and privacy =

The plugin sends the following data to the license verification API (`https://tonkatsutei.com/tools_api/mangatica/license/verify.php`):

* the license key you entered
* your site URL (used for logging; the number of sites is not limited)

The response contains only the product name and the expiry date. No other production data is sent. The license key is stored in the site options of the network and is never written to logs. TLS certificate verification is always enabled.

For update checks, the plugin uses Plugin Update Checker with the public GitHub release repository (`https://github.com/tonkatsutei-com/mangatica-art-studio`). The plugin asks the GitHub API for the latest commit of the `main` branch and downloads the GitHub-generated ZIP archive when a newer version is available. No license key or site URL is sent to GitHub. TLS certificate verification is always enabled. The development repository (`tonkatsutei-com/mangatica-dev`) is private and is not contacted.

== Installation ==

1. Install and activate Mangatica-core and this extension.
2. Open Mangatica Art Studio in the admin menu.
3. Enter the license key issued by the official store and save. The license is verified immediately.
4. Paid steps and publication of Art Studio episodes are available while the license is valid.

== Frequently Asked Questions ==

= What happens when the license expires? =

There is no grace period. When the license is expired or does not match this product, Art Studio steps and publications of Art Studio episodes are blocked with `capability_denied`. Existing works, episodes, images, posts, and settings are kept.

= How often is the license verified? =

After a valid verification, at most once a day. After a failed verification, at most once an hour. If the store cannot be reached, the last successful result is kept, and the known expiry date is still checked against the current date.

= Why is my license rejected? =

The license is valid only when the returned product is `art-studio` and today's date (UTC) is on or before the expiry date. A license for another product or an unknown key is rejected.

= How are updates delivered? =

Updates are shown on the standard WordPress Plugins screen through Plugin Update Checker (bundled under `lib/plugin-update-checker/`, v5.7). The plugin checks the public GitHub release repository (`tonkatsutei-com/mangatica-art-studio`, `main` branch) at most once every 12 hours and installs the GitHub-generated ZIP archive. The version is read from the plugin header (`Version:`) in the repository. Updates are offered regardless of the license state.

== Changelog ==

= 0.7.0 =
* Update delivery now uses Plugin Update Checker v5.7 (bundled under `lib/plugin-update-checker/`; no Composer required at runtime) with the public GitHub release repository (`tonkatsutei-com/mangatica-art-studio`, `main` branch) instead of the custom update API. The `Update URI` header was removed. Updates are offered regardless of the license state.
* No changes to drawing, license verification, or existing data.

= 0.6.0 =
* Visual editing (EXT-A05): edit panel positions and sizes and speech bubble positions per episode. Positions are normalized coordinates (0-1); panel overrides are page-relative and bubble overrides are panel-relative. Saving stores the overrides in `production_data.artstudio.overrides` and queues page recomposition. Edited pages can be restored to the default layout. Visual edits require an active license.
* Preview of composed pages in the editor (inline image served through an authenticated admin-post action with nonce).
* Drag and resize support with numeric fallback inputs (keyboard accessible; no HTML string construction in JavaScript).

= 0.5.0 =
* Episode covers: render a cover image per episode (`artstudio.render.cover`, stored as `artstudio_cover`; no text or titles are drawn into the image).
* Character sheet editor on the Art Studio screen: edit expressions, costumes, turnaround, forbidden items and notes for characters (values are used in drawing prompts).
* Per-panel regenerate buttons for each episode (regenerates only the selected panel and recomposes its page).

= 0.4.0 =
* Page image export: download all composed pages of an episode as a ZIP archive (`episode-<ID>-page-<NN>.png` and `manifest.json`) or one page at a time from the Mangatica Art Studio screen. Exporting reads existing data only, uses no AI or budget, and stays available after the license expires.

= 0.3.0 =
* Actual artwork rendering (alpha): page rendering (`artstudio.render.page`, mode B and hybrid base), panel rendering (`artstudio.render.panel`, mode C, partial regeneration), and page composition (`artstudio.compose.page`, GD composition and hybrid overlay).
* Layout planning for 4-panel (2x2, right-to-left), vertical (1 column), single, and free row layouts.
* Independent dialogue data (vertical/horizontal lettering). Text is drawn only when a font path is set through the `mangatica_art_studio_font_path` filter; otherwise the result is reported as `font_missing` and dialogues stay in the post body.
* Character sheets (turnaround, expressions, costumes, reference images) and asset library references used in prompts.
* Admin screen section to enqueue artwork jobs for the latest episodes.

= 0.2.0 =
* Update delivery through the standard WordPress plugin update screen: Update URI header, update check API (`POST /update/check.php`), plugin details, SHA-256 verification of the downloaded package, and product/version verification after unpacking. Updates are offered only with a valid license (critical security releases are an exception after expiry).

= 0.1.0 =
* Initial alpha release (skeleton): extension registration with the Core extension API, feature registration, license client (Client / Status / Store / Capabilities), and license settings screen. Actual page/panel rendering is not implemented yet.
* License checks before paid steps and before publication of Art Studio episodes (no grace period).
