=== Mangatica Art Studio ===
Tags: manga, comic, ai, drawing, artwork
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.3
Requires Plugins: mangatica-core
Stable tag: 0.17.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Paid drawing extension for Mangatica. It registers itself with the Mangatica Core extension API and checks its license before paid steps and publications.

== Description ==

Mangatica Art Studio is the drawing extension of the Mangatica family. It registers itself with the Core extension API (`mangatica_register_extensions`) and provides page, panel, and hybrid artwork features.

* Registers the features `manga.render.page`, `manga.render.panel`, and `manga.lettering.compose` with Core.
* Renders pages and panels from the episode storyboard: page-by-page rendering (mode B), panel-by-panel rendering with GD page composition (mode C), and hybrid rendering that overlays only regenerated panels on a page base image (mode D).
* Keeps panels independent: regenerating one panel leaves the other panels untouched and recomposes only the affected pages.
* Stores dialogues in a separate lettering model (vertical or horizontal). Speech bubbles and text are drawn during composition with the bundled Noto Sans JP Regular font (SIL Open Font License 1.1; the license text is included in `resources/fonts/OFL.txt`). Lettering can be turned off in the Mangatica Art Studio settings, and a font set through the `mangatica_art_studio_font_path` filter takes priority. Line wrapping follows Japanese kinsoku rules (line-start and line-end prohibited characters) and keeps explicit line breaks.
* Supports character sheets (turnaround, expressions, costumes, reference images) stored in the character extension data and used in drawing prompts.
* Passes the character reference images (the reference images of the characters appearing in the panel, page, or cover) to the image generation call as reference images (up to 2 images by default; can be disabled with the `mangatica_art_studio_reference_images_enabled` filter).
* AI quality evaluation (`artstudio.evaluate`): after pages are rendered or composed, the composed page images, storyboard, and dialogues are evaluated with the vision capability using the same criteria and weights as Core (character consistency 25, story coherence 20, dialogue 20, reading order 15, art style 10, image completeness 10). The result is stored per episode and shown on the Mangatica Art Studio screen. Evaluation uses the Core setting `ai_review_enabled`; when it cannot run (AI not connected, budget limit, no pages), the result is recorded as unverified and no failure is raised.
* Exports rendered page images: all composed pages of an episode as a ZIP archive (page images plus `manifest.json`) or one page at a time. Exporting reads existing data only (no AI calls, no billing) and remains available after the license expires.
* Creates standard WordPress posts from the composed pages: a button on the Mangatica Art Studio screen registers all page images as public Media attachments and creates a post (draft by default; publishing requires the publish capability and an explicit choice). The cover image becomes the featured image and the dialogues are listed in the post body. Posts created by Art Studio are independent from the Core publishing flow (Core post IDs and statuses are not changed) and are reused on repeat clicks; the attachments are rebuilt only when the pages change. Like export, creating posts reads existing data only and remains available after the license expires.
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

= Bundled font =

This plugin bundles the Yasashisa Antique font (`resources/fonts/07YasashisaAntique.otf`) for speech-bubble lettering.

* Font: 07 Yasashisa Antique, a Japanese manga dialogue font (antique style). The original file is bundled unmodified and its name is unchanged.
* Source: Fontna <https://www.fontna.com/blog/yasashisaAntique.html> (`YasashisaAntiqueFont2.zip`, <https://www.fontna.com/font/YasashisaAntiqueFont2.zip>).
* Copyright: (C) 2002-2013 M+ FONTS PROJECT, (c) Information-technology Promotion Agency, Japan (IPA) 2003-2013, (C) 2013 Fontna.com.
* License: IPA Font License Agreement v1.0 (`resources/fonts/IPA_Font_License_Agreement_v1.0.txt`) and the M+ FONTS LICENSE (`resources/fonts/LICENSE_J.txt`, `resources/fonts/LICENSE_E.txt`). The font is a derived program of M+ FONTS and IPAex; see `resources/fonts/ReadMe_07YasashisaAntique.txt` and `resources/fonts/README.md`.
* The font is not sold by itself. Keep the license texts and ReadMe together with the font file when redistributing.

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

= 0.17.0 =
* Changed: in the free layout, leaving "panels per row" empty now lays out the panels automatically as a 2-column grid based on the storyboard panel count (for example 8 panels -> 2x4 on one page, 4 -> 2x2, 5 -> 2,2,1). Setting rows explicitly is unchanged.
* No changes to drawing data, license checks, or update delivery.

= 0.16.0 =
* Added: the Render tab now has a "Page size" selector with a predefined `tankobon` size (Manga tankobon, 1088x1536 - close to a manga magazine / tankobon page). Choosing `default` keeps the layout's default size. The selected `page_size` is passed to the job options and used by `PageLayout::dimensions`.
* No changes to drawing data, license checks, or update delivery.

= 0.15.0 =
* Added: support for page-structured storyboards (`{ pages: [ { page_no, panels } ] }` from Core 0.18.0). Flat `panels` are read as a single page (unchanged). The panel renderer, page renderer, page composer, cover renderer, evaluation and visual editor now flatten pages and keep the storyboard page boundaries as the page plan (`PageLayout::planFromPages`). For page-structured storyboards, free/single layouts split each page into a 2-column grid, 4koma/vertical stack vertically.
* No changes to drawing data, license checks, or update delivery.

= 0.14.4 =
* Changed: page image composition (`ImageCanvas`) now uses the shared graphics library (`shared/src/Graphics`), which Core also uses for panel composition. Behaviour is unchanged.
* Changed: artwork prompts (panel, page, cover) now use the shared prompt blocks (`shared/src/Prompt`: art style, setting, originality rule, panel characters). Prompt wording is unchanged.
* No changes to drawing data, license checks, or update delivery.

= 0.14.3 =
* Changed: lettering now uses the shared library (`shared/src/Lettering`): font resolution, vertical ellipsis normalization ("..." / middle-dot runs to "…"), bubble shapes by text length and emotion (rounded rectangle for longer lines, jagged burst for short shouts with "!"), and shape-aware tails. The bundled font files, license texts and ReadMe are delivered by the same shared library import.
* Changed: the license client classes are now thin wrappers over the shared library (`shared/src/License`). Behaviour is unchanged.
* No changes to drawing data, license checks, or update delivery.

= 0.14.2 =
* Changed: the bundled font for speech-bubble lettering is now Yasashisa Antique (`resources/fonts/07YasashisaAntique.otf`, IPA Font License v1.0 and M+ FONTS LICENSE) instead of Noto Sans JP. The license texts and ReadMe of the font are bundled with it; the font file is unmodified and its name is unchanged.
* No changes to drawing data, the license checks, or update delivery.

= 0.14.1 =
* Fixed: the Character Sheet editor on the Mangatica Art Studio screen now shows one field per line (label and input aligned) instead of wrapping labels and inputs together.
* No changes to drawing, the license, or stored data.

= 0.14.0 =
* Added: the Mangatica Art Studio screen is now organized into four tabs (License, Settings, Assets and Characters, Render). A tab can be selected with the `mangatica_tab` query argument; switching happens in the browser, and all sections stay visible when JavaScript is disabled.
* Changed: the episode list in the Render tab now pages through all episodes of all works (10 per page with previous/next links) instead of only the latest 10 episodes, so older episodes can be reached again. Paging needs Mangatica-core 0.15.0 or later; with an older Core the list falls back to the latest episodes.
* Changed: the per-page export buttons of each episode are paged in the browser (10 per page) so the buttons no longer grow with the number of pages. The ZIP (all pages) button stays available.
* No changes to the drawing data, the license, or update delivery.

= 0.13.6 =
* Changed: the 4-panel layout now uses a newspaper-like panel aspect ratio. Each panel is a 3:2 wide rectangle on a 720x2048 page (3:8, was 800x1600). The 4-panel page size is now 720x2048 and the aspect ratio hint is 3:8.
* Changed: panel images for the 4-panel layout use a 3:2 aspect ratio hint (768x512 when explicit dimensions are enabled) instead of square 1:1, so artwork is no longer cropped when composed into the wide panels.
* Changed: Art Studio posts now include the work title in the post title (prepended with " - " when the episode title does not contain it) and show the work title (and episode title) at the top of the post content.
* No changes to the license, update delivery, or stored drawing data.

= 0.13.5 =
* Changed: the 4-panel layout now stacks the four panels vertically in one column (top to bottom), and each panel is a wide horizontal rectangle on a taller page (800x1600). The 4-panel page size is now 800x1600 (was 1024x1024) and the default reading order is top-to-bottom (was right-to-left).
* Changed: the 4-panel layout label in the admin screen now reads as 4-panel vertical (top to bottom).
* No changes to the license, update delivery, or stored drawing data.

= 0.13.4 =
* Changed: panel artwork prompts now explicitly ask for a single panel with no panel frames, gutters, dividers, or extra splits. Page artwork prompts now ask not to split each panel further or add extra frames.
* No changes to the license, update delivery, or stored drawing data.

= 0.13.3 =
* Bubble tail size halved: the tail root half-angle is now 9 degrees (was 18) and the maximum length is 22.5 percent of the shorter bubble side (was 45 percent; minimum 8 px).
* The line where the tail meets the bubble is removed: the tail fill now also covers the bubble outline inside the tail root, so no arc line remains across the junction.
* No changes to the license, update delivery, or stored drawing data.

= 0.13.2 =
* Bubble tail length is now capped relative to the bubble size (45 percent of the shorter bubble side, at least 16 px). The `tail_x` / `tail_y` point is used as the direction to point at, and the tail stops well before the target so it no longer reaches a speaker's face and covers the eyes or nose.
* No changes to the license, update delivery, or stored drawing data.

= 0.13.1 =
* AI quality evaluation now requests up to 4096 output tokens (previously the default 2048). The evaluation response sometimes ran past the 2048 token limit and was cut off, which made the JSON validation fail and recorded the evaluation as unverified.
* No changes to the license, update delivery, or stored drawing data.

= 0.13.0 =
* Speech bubble tails: storyboard panels may specify `tail_x` and `tail_y` (normalized 0-1 inside the panel) as the point the tail should aim at (for example the speaker's mouth). A white triangular tail with a black outline is drawn from the bubble edge toward that point; without the keys no tail is drawn.
* No changes to the license, update delivery, or stored drawing data.

= 0.12.0 =
* Speech bubbles can now be placed toward the speaker: storyboard panels may specify `bubble_x` and `bubble_y` (normalized 0-1 inside the panel) to place the bubble centered at that point. Without these keys the previous auto sizing and top-right placement are used; manual bubble overrides (visual editing) still take priority and the editor shows the same placement.
* Removed the speaker name labels added in 0.11.3 (bubbles are now positioned toward the speaker instead).
* No changes to the license, update delivery, or stored drawing data.

= 0.11.3 =
* Speaker name labels: each speech bubble now shows a small speaker label above the bubble so it is clear who is speaking even though bubbles are placed in the same corner of every panel. The speaker is taken from the storyboard panel `speaker` field when present, otherwise from the panel characters (up to two names joined with a middle dot).
* No changes to the license, update delivery, or stored drawing data.

= 0.11.2 =
* Speech bubbles without a manual override are now sized to the dialogue: the bubble dimensions are chosen from the text length and direction (vertical/horizontal) and the inside padding, so that short lines no longer leave a large empty area on the left. The bubble stays anchored to the same corner (top-right for right-to-left pages) and never exceeds the previous maximum (0.58w x 0.38h). Manual bubble overrides (visual editing) are unchanged.
* No changes to the license, update delivery, or stored drawing data.

= 0.11.1 =
* Lettering layout fix: the text area inside speech bubbles is now inset 18 percent per axis (4 px minimum) so that vertical and horizontal text stays inside the oval bubble. Previously 13 percent allowed text to spill outside the bubble outline near the top-right corner.
* Page rendering fix: a lettered page (mode B with lettering applied) is now recorded with the PNG mime type of the lettered image instead of the base image mime type.
* No changes to the license, update delivery, or stored drawing data.

= 0.11.0 =
* Bundled font for lettering: the plugin now bundles the Noto Sans JP Regular font (static TrueType instance, weight 400; SIL Open Font License 1.1, license text in `resources/fonts/OFL.txt`) and draws speech bubbles and dialogues with it during page composition by default.
* New "Lettering settings" section on the Mangatica Art Studio screen: turn image text composition on or off (on by default; turning it off leaves the dialogues in the post body) and see which font is used (bundled or a font set through the `mangatica_art_studio_font_path` filter).
* A font set through the `mangatica_art_studio_font_path` filter still takes priority; invalid font paths fall back to the bundled font. No changes to rendering prompts, the license, update delivery, or stored drawing data.

= 0.10.0 =
* Character reference images (image.reference): panel, page, and cover rendering now pass the character reference images (`character_reference` assets of the characters appearing in the artwork, up to 2 images, JPEG/PNG/WebP stored in the private storage) to the image generation call. The number of attached reference images is recorded in the asset metadata (`reference_count`). Disable with the `mangatica_art_studio_reference_images_enabled` filter; change the limit with `mangatica_art_studio_reference_images_limit` (1-4).
* AI quality evaluation (`artstudio.evaluate`, vision / `image.analyze`): after page rendering (mode B) or page composition (modes C/D), an evaluation job is queued automatically (unless `ai_review_enabled` is disabled or the `mangatica_art_studio_auto_evaluate` filter returns false). The composed pages (up to 4 images), storyboard, dialogues, and character sheets are evaluated with the Core criteria and weights. Results are stored in `production_data.artstudio.evaluation` and shown on the Mangatica Art Studio screen per episode; outdated results are marked as needing re-evaluation.
* A new "Run AI quality evaluation" button on the Mangatica Art Studio screen queues `artstudio.evaluate` manually (requires the `generate_mangatica_episodes` capability and a nonce). Evaluation can be overridden with the `mangatica_art_studio_evaluate_result` filter (for custom backends and tests; no AI call).
* Evaluation that cannot run (AI not connected, budget limit, no composed pages, evaluation disabled) is recorded as `unverified` or `skipped` instead of failing. AI call failures are recorded as job failures so they can be retried.

= 0.9.0 =
* Post and media integration (A-5): a new "post" action on the Mangatica Art Studio screen turns the composed pages of an episode into a standard WordPress post. All page images are registered as public Media attachments (page order preserved), the cover image becomes the featured image (or the first page when there is no cover), and the post body lists the page images, the summary and the dialogues from the Art Studio lettering data.
* Draft by default. Publishing requires the `publish_mangatica_episodes` capability and an explicit "publish" choice. The post is created with the `edit_mangatica_episodes` capability and a nonce.
* Art Studio posts are independent from the Core publishing flow: they use their own meta keys (`_mangatica_art_studio_episode_id`), never set Core post IDs or statuses, and are idempotent (the existing post is reused; the attachments and body are rebuilt only when the composed pages change).
* Creating posts reads existing data only (no AI calls, no billing) and remains available after the license expires. Existing posts, images and data are kept.
* No changes to drawing, the license, update delivery, or stored drawing data.

= 0.8.0 =
* Asset Library (EXT-A04): a new section on the Mangatica Art Studio screen lists the assets of the latest works (character references, panels, pages, covers) with type, character, visibility, size and creation time. Assets with image files can be reused as a character reference (`character_reference`) for a character of the same work: a new asset row points to the same private storage key and records `character_id` and `reused_from` in its metadata (files are not duplicated).
* Reuse requires the `edit_mangatica_work` capability and a nonce. Uploads, deletion, renaming and visibility changes are out of scope.
* No changes to drawing, the license, update delivery, or existing data.

= 0.7.1 =
* Japanese typesetting for lettering: line wrapping now applies kinsoku rules. Line-start prohibited characters (punctuation, closing brackets, prolonged sound marks, small kana) and line-end prohibited characters (opening brackets) are avoided by moving the preceding character(s) to the next line or column (push-out). Explicit line breaks now start a new line or column.
* Fonts are still not bundled: text is drawn only when a font path is set through the `mangatica_art_studio_font_path` filter.
* No changes to the license, update delivery, or stored data.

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
* Layout planning for 4-panel (vertical 1 column, top-to-bottom, wide panels), vertical (1 column), single, and free row layouts.
* Independent dialogue data (vertical/horizontal lettering). Text is drawn only when a font path is set through the `mangatica_art_studio_font_path` filter; otherwise the result is reported as `font_missing` and dialogues stay in the post body.
* Character sheets (turnaround, expressions, costumes, reference images) and asset library references used in prompts.
* Asset Library section on the Art Studio screen: lists the assets of the latest works and lets you reuse an existing image asset as a character reference (`character_reference`) of a character of the same work.
* Admin screen section to enqueue artwork jobs for the latest episodes.

= 0.2.0 =
* Update delivery through the standard WordPress plugin update screen: Update URI header, update check API (`POST /update/check.php`), plugin details, SHA-256 verification of the downloaded package, and product/version verification after unpacking. Updates are offered only with a valid license (critical security releases are an exception after expiry).

= 0.1.0 =
* Initial alpha release (skeleton): extension registration with the Core extension API, feature registration, license client (Client / Status / Store / Capabilities), and license settings screen. Actual page/panel rendering is not implemented yet.
* License checks before paid steps and before publication of Art Studio episodes (no grace period).
