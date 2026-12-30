=== ReactWoo Geo Optimise ===
Contributors: reactwoo
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Stable tag: 0.6.1
AI-assisted conversion optimisation and experiments on ReactWoo Geo Core. Includes merged Geo AI (review, recommendations, drafts) in the Optimise hub.

== Description ==

**ReactWoo Geo Optimise** combines AI-assisted review, recommendations, implementation drafts, A/B experiments, goals, reports, and winner promotion. Requires **ReactWoo Geo Core**.

Standalone **ReactWoo Geo AI** is deprecated — deactivate it after verifying the Optimise hub (AI Review, Recommendations, Drafts, History tabs).

Generation uses your WordPress AI provider (bring your own key), then local deterministic execution. ReactWoo hosted AI comes with Decision Cloud. Elementor Atomic support includes goal stamps and blueprint page construction (Classic V3 or Atomic V4).

See Geo Core `docs/phases/phase-6.md` for the author checklist, `docs/MERGE-GEO-AI-INTO-OPTIMISE.md` for merge notes, `docs/GENERATION-TRANSPORTS.md` for transport modes, and `docs/MEASUREMENT-CONTRACT.md` for semantic element keys.

== Installation ==

1. Install and activate **ReactWoo Geo Core**.
2. Activate this plugin.

== Changelog ==

= 0.6.1 =
* **Optional shared LiteSpeed cache vary** (RG-110, off by default). Turn it on with the enable_lscache_shared_vary setting or the rwgo_lscache_shared_vary_enabled filter to drop the per-visitor rwgo_site cookie from the LiteSpeed vary, so visitors on the same test arm share cache entries. If the legacy rw-lscache-vary.php mu-plugin is loaded, it keeps control and the plugin skips its own shared-vary hooks.

= 0.6.0 =
* **Run a page test alongside a site-wide header and footer test** (paid plan). Each visitor gets a version of both, and reports show how they combine, with a check for whether they affect each other. No combined winner is declared.
* **Several tests on one page, without overlap** (paid plan). You choose and confirm how to split visitors; each visitor takes part in one test at most. Changing the split restarts those results.
* **Conflict checks before any test starts** (all plans), explained in plain language.
* **Reports show assigned and measured visitors** side by side.

= 0.5.15 =
* **Fixed: WooCommerce add-to-cart, checkout and purchase goals were never recorded** (since 0.2.0). They now are, once per checkout session and once per order, and only for visitors who actually saw the version. If you promoted a winner of a test with WooCommerce goals before this version, please review it: purchases were not counted.
* **Measurement fix for all plans.** Page tests are now measured by what each visitor actually saw. Previously, while a site-wide header or footer test was running, page tests were switched off but still counted visitors and conversions for the version each visitor was assigned. Affected earlier results are kept but left out of winner calculations, and the report says so.

= 0.5.14 =
* **Security:** updates are checked against their published SHA-256 checksum before installing; a mismatch or missing checksum stops the update.
* **Update details for ReactWoo-hosted updates.** The update row and "View details" now show the release's compatible WordPress and PHP versions, the changelog, and the plugin's icon and banner where they exist, the same as a WordPress.org update. With Geo Core 1.9.37, WordPress will not offer the update on a site whose PHP is too old.
* **Requires PHP 8.1**, matching Geo Core, which this plugin needs.

= 0.5.13 =
* **Fix:** A site-wide test no longer causes a 500 error on pages with no current post (empty archives, author pages, search, 404). Body templates are skipped on those requests. Header and footer templates are still rendered as themselves, and only their own CSS is enqueued. Any error while rendering template CSS is caught and the template is skipped.
* **Add:** When a template is skipped, an admin-only note on the Optimisation settings screen says which one and why. One rate-limited line per hour goes to the PHP error log when `WP_DEBUG_LOG` is on. Nothing is printed publicly.
* **Note:** 0.5.11 and 0.5.12 were never released. On a request with a current post, template CSS renders exactly as in 0.5.10.

= 0.5.10 =
* **Change:** The site-wide test screen is grouped into six sections. Pages, headers, footers, and product templates are chosen with search, not typed IDs. The saved experiment is the same option and format as before.
* **Change:** Experiments has a New test menu for a single page test or a site-wide test, including when the list is empty.
* **Fix:** A site-wide test is no longer marked Incomplete / Missing variant in the experiments list, Edit Test, and Reports when it has page map pairs, a variant header or footer, or product template pairs. Those screens name a mapped variant page or template only when that item is unpublished or missing. Single-page tests still need a publicly viewable Variant B page. Stored config and visitor delivery are unchanged.

= 0.5.9 =
* **Change:** AI generation uses your WordPress AI provider, then local execution. ReactWoo hosted AI is used only when the saved licence token is Decision Cloud Growth or Scale and that plan includes Geo Optimise. A saved hosted or legacy remote mode is kept, and behaves as automatic until that entitlement is present. Intelligence workflows and cloud snapshot sync show "Available with ReactWoo Decision Cloud" without calling the hosted AI API. Licence login and update checks are unchanged.

= 0.5.8 =
* **Fix:** License login sends `package_type` `reactwoo-geo-optimise`, which is the field the license server checks. A key for another product, including Geo Core Pro, is not saved as a valid Geo Optimise licence and is not used to check for updates. Decision Cloud Growth and Scale are accepted when the token's `product_slugs` includes Geo Optimise. The License screen explains a mismatched key.

= 0.5.7 =
* **Fix:** The variant arm of a site-wide test prints the variant Elementor header and footer. Elementor records a template's display rules against the ID returned by the location filter, so replacing the control template's ID copied its page excludes onto the variant and removed it. The theme then showed its own header while only the variant CSS was queued. The control template is skipped, and the variant template is added to the header and footer locations even when its own display conditions do not match the current URL. Control visitors are unchanged. Cart, checkout, and account keep their own templates.

= 0.5.6 =
* **Added:** A site-wide test can map Elementor single/product body templates from the template Elementor already matches to a variant template. The queried product stays in place, so price and add to cart are unchanged. Woo products are not copied. Cart, checkout, account, and wp-admin stay excluded. Unpublished variant templates fall back to the source and are not published by saving.
* **Added:** Read, validate, and save report the template map, publication, template type, and coverage. The site-wide screen edits the same map.
* **Fix:** The template that is actually printed enqueues its Elementor document CSS, including when the swap happens after the page head. Only that replaced Elementor document stylesheet is dequeued. The canonical page, the product post, and other plugin stylesheets stay queued.
* **Fix:** A variant product template with Elementor display conditions is rejected. Elementor selects conditioned templates before this plugin runs, including while a test is paused and while this plugin is off. The supported variant template is published and has no display conditions. While this plugin is active, a conditioned variant template is still sent back to its source on control, paused, and excluded pages.
* **Fix:** A paused test no longer redirects a variant URL when WordPress preview is active, the rwgo preview nonce matches this login session, or a `mosmcp_preview` token matches its stored hash. A token on its own does not reveal a draft. An rwgo nonce from another session, including the connector, shows a session notice and leaves the page unchanged.

= 0.5.5 =
* **Fix:** The WordPress.org Geo Core package does not check for Optimise updates, and it does not show an update-cache control. Optimise 0.5.5 checks the stable `reactwoo-geo-optimise` catalog itself in that case and sends the license token with the check. A ReactWoo-channel Geo Core still performs that check once. Sites already on 0.5.3 or 0.5.4 do not receive this through the update list. Install this zip from Plugins → Add New → Upload.

= 0.5.4 =
* **Added:** WordPress Abilities for the site-wide test: read, validate, save, set status, and a signed preview link. Names are `reactwoo-geo-optimise/sitewide-read`, `sitewide-validate`, `sitewide-save`, `sitewide-set-status`, and `sitewide-preview-link`. They appear when the Abilities API is present, including the miniOrange MCP gateway. Saving stays paused and does not publish drafts. Only set-status with confirm true can activate, and only when a variant is actually ready.
* **Fix:** The admin save uses the same page-map and template checks. A stale revision is not written over a newer save.

= 0.5.3 =
* **Added:** A site-wide test can name Elementor header and footer templates for control and variant B. The visitor arm selects them. Display conditions do not. Cart, checkout, and account keep the normal templates. Saving does not publish drafts.
* **Added:** The site-wide screen warns when a variant page or template is unpublished, when the control template is missing, or when a page is both an original and a variant.
* **Added:** Preview control and Preview variant B are signed links. They do not write the assignment cookie and they are not counted.
* **Fix:** An unpublished variant page stays on the original body and is not counted as a variant view. A paused or ended test sends a variant URL back to the original once.
* **Fix:** Exposure and conversions wait for statistics consent when the WordPress Consent API is active. A header or footer split is not stored as one shared cache entry. Those templates are printed only when Elementor Pro theme locations are active.
* **Staging:** This build is for a manual staging upload. It is not a tagged update. Install Geo Core 1.9.26 and Elementor 4.3.6 first. See the site-wide test screen and the repository doc `docs/SITEWIDE-AB.md`.

= 0.5.2 =
* **Fix:** Release packages put the plugin file and readme first, then the other non-JavaScript files, then JavaScript, in the same order on every build. Entries 1, 2, 4, and 11–24 are not JavaScript files, so ClamAV Sanesecurity Foxhole `JS_Zip_1`, `JS_Zip_2`, `JS_Zip_4`, and `JS_Zip_11`–`JS_Zip_24` do not flag the zip.
* **Fix:** The Plugins screen does not log in again when WordPress only updates the plugin-check time. A failed license login is skipped for 15 minutes (900 seconds). Logins outside an admin action wait 10 seconds.
* **Fix:** An invalid licence key does not log in on every front-end view or WP-CLI command. Every login caller shares that 15-minute failure and the saved token.

= 0.5.1 =
* **Added:** The experiment assignment cookies are part of the LiteSpeed vary list, so the control page and variant B are cached separately. A returning visitor is cacheable when LiteSpeed is the only page cache. New cookies, bots, and other cache plugins still bypass the cache.
* **Added:** Saving, starting, stopping, or promoting an experiment, its page map, or the site-wide experiment clears the original and variant URLs. LiteSpeed, WP Rocket, W3 Total Cache, WP Super Cache, and the Cloudflare plugin are used only when that plugin is active. Elementor CSS for those pages is regenerated when Elementor is active.
* **Added:** Settings includes a Clear Optimise cache button. It checks the Geo Optimise capability and a nonce.
* **Fix:** Front-end goal tracking no longer posts a nonce that was printed into cached HTML. The script fetches a fresh nonce from the tracking-nonce route, and that response is not cacheable.
* **Fix:** All-published site-wide tests skip variant pages and pages that are already the control of an active test.
* **Fix:** Elementor duplicates, including Atomic V4 pages, keep their `_elementor_data` and other `_elementor_*` document meta.
* **Fix:** Promoting a test or changing a page map clears each URL once. Saving a site-wide test clears its mapped originals and variants.
* **Fix:** The LiteSpeed cache-control header is sent only when LiteSpeed Cache is active.
* **Fix:** Forbidden admin actions return HTTP 403.
* **Fix:** Variant B stays a draft when a test is created. The screens say it receives no traffic until it is published.

= 0.5.0 =
* **Added:** Site-wide tests can cover all published pages, leaving out checkout, cart, my-account, and chosen page IDs. A bulk action copies the selected pages or every eligible page into variants and fills the page map. Pages published later can be included or skipped. Visitors still get one arm, the original URL, a redirect from the variant URL, and the control page for bots.
* **Fix:** The site-wide variant content filter runs once, before the normal content filters, instead of again after them.
* **Fix:** All published pages also skips the WooCommerce shop page, terms and refund pages, and the posts page.
* **Fix:** A failed variant copy is not published as an unmapped page and is not added to the map. A later run reuses the existing variant. Failures are listed on the site-wide screen.
* **Fix:** oEmbed discovery links and og:url stay on the original page when the variant arm is shown. A second og:url is removed.

= 0.4.98 =
* **Fix:** Split-test responses send `Vary: Cookie` once. A second cache pass no longer appends another copy of the header.
* **Fix:** Bot visitors on a mapped split-test page get `DONOTCACHEPAGE` and the same private, no-store headers as assigned visitors, so a page cache cannot store the bot response and serve it to someone else.
* **Fix:** A variant arm no longer prints the source page's more-marker or the text in front of it. Copied Elementor render cache is discarded instead of being served as the variant body.
* **Fix:** When the variant arm is served, the document title, meta description, Open Graph description, Twitter description, and JSON-LD description come from the variant page. Rank Math and Yoast fields are used when they are set. The canonical URL and og:url stay on the original page.

= 0.4.97 =
* **Fix:** Site-wide split tests send `Cache-Control: private, no-store` and `Vary: Cookie`, and define `DONOTCACHEPAGE`, whenever an arm is assigned or served. Returning visitors who already have an assignment cookie are included, so a page cache cannot store one arm and serve it to the next visitor.
* **Fix:** The product-editor weather suggest button loads `commerce-weather-suggest.js`, which posts to the suggest-weather-facets route and checks the matching Geo Commerce facet boxes. The script is enqueued only when the file is present.
* **Fix:** Deactivation clears the automation cron and the weather catalog audit cron, including follow-up single events.
* **Fix:** Admin screens wrap instead of overflowing a 390px-wide viewport.

= 0.4.96 =
* **Fix:** Geo AI admin screens register through `rwgc_register_app_route` on Geo Core 1.9.6+. The weather-facet suggest button uses `rwgc_product_tab_after_weather`.

= 0.4.95 =
* **Added:** Site-wide design test. One sticky arm per visitor, original URLs kept, variant URLs redirect back, LiteSpeed vary, and conversions reported per arm.

= 0.4.94 =
* **Fix:** Stop calling removed Geo Core `RWGC_Elementor_Ajax::is_heavy_elementor_ajax()` (fatal on admin/ajax when Core no longer classifies heavy Elementor AJAX).
* **Fix:** Compact AI snapshot UVP when the analyzer stores `{ text, confidence }` instead of a string.

= 0.4.93 =
* **Elementor:** Skip goal / page-goal control injection during heavy `elementor_ajax` (widgets-config LiteSpeed 503).

= 0.4.92 =
* **Release:** CI dual-uploads mutable R2 `latest/{slug}.zip` + `latest.json` for My Account store downloads.

= 0.4.91 =
* **Fix (Elementor 4 compatibility):** Page duplication and promote/replace now re-slash Elementor meta (`_elementor_data`, `_elementor_page_settings`) when copying between posts. Previously the copy stripped backslashes from the stored JSON, which could corrupt widget settings on variant pages and surface as `Controls_Stack::sanitize_settings()` type errors after switching between the Atomic and classic editors. Existing valid pages are unaffected; re-duplicate any variant created before this fix to repair it.

= 0.4.90 =
* **Local AI Review CTAs:** Deterministic review names the current button (when detected), proposes concrete primary/secondary labels from page + geo cues, and shows paste-ready copy on findings.

= 0.4.89 =
* **AI Review:** Execution mode control on the review screen (Local / Automatic / Remote). Automatic now falls through to local when remote returns Pro-tier gate. AI Connector panel moved to top of Settings.

= 0.4.88 =
* **AI Connector diagnostics:** Settings panel to test local deterministic review, remote API auth, remote workflow (Pro gate), and remote→local fallback separately; execution mode control restored after Advanced redirect into Optimise Settings.

= 0.4.76 =
* **AI Review workspace:** Fresh vs result modes — clean tab visits no longer reload the last transient; Recent activity sidebar from persisted analysis runs; Run another review resets chat/setup and clears result query params.

= 0.4.75 =
* **Atomic / Elementor construction:** Build draft pages from lead-gen blueprints (Classic V3 or Atomic V4) with CTA `rwgo_element_key` stamps; Developer Tools create action.

= 0.4.74 =
* **GTM provisioning:** Tracking preflight checklist + downloadable offline GTM provision pack (variables, triggers, GA4 tags, manifest) per test.

= 0.4.73 =
* **Measurement / Atomic write:** Elementor document writer + measurement stamper sync Control→Variant B element keys (V3/V4); auto on variant duplicate; Developer Tools sync action; Atomic widget goal support.

= 0.4.72 =
* **AI Review UX:** Chat-first hierarchy — review types before target controls, Refine setup collapsed by default, Full review as select-all, compact results summary, hidden target-field CSS fix, legacy Experiments/Reports removed from Experiences section strip.

= 0.4.71 =
* **Measurement:** First-class `experiment_exposure` events (session/day-deduped), tracking manifest on front-end config, and `rwgo_experiment_exposure` dataLayer push.

= 0.4.70 =
* **Generation router:** migrate remaining workflows (opportunity review, copy implement, competitor research, intelligence, weather facets) onto the shared transport router.

= 0.4.69 =
* **Measurement:** Stable `data-rwgo-element-key` on Elementor/Gutenberg goals; passed through tracking, REST payloads, and GTM dataLayer docs.

= 0.4.68 =
* **Generation transports:** WordPress AI / managed / local router for UX analysis and recommendations; BYOK separated from ReactWoo managed allowance; Advanced settings transport status.

= 0.4.67 =
* **Geo AI merge:** Optimise hub with AI Review, Recommendations, Drafts, History; embedded Geo AI module; legacy redirects; unified activity timeline; Elementor Atomic V4 read support in merged builders.

= 0.4.65 =
* **Saved rule targeting:** Audience-only evaluation strips page-version URL conditions for A/B test entry; in-wizard warnings, validation, save audience-only copy to library, and create-audience-rule handoff when rules include page-bound conditions.

= 0.4.64 =
* **Create Test wizard:** Geo AI “adapt copy” variant mode and saved-rule / create-rule targeting (parity with Geo Core Create Geo Rule), gated by Geo AI license and Geo Core visibility rules; saved rules evaluated at runtime via Core portable evaluator.

= 0.4.63 =
* **Geo AI snapshot:** Append `geo_optimise` experiment metadata and experiment→page relationships to Geo Core site intelligence snapshots.

= 0.4.62 =
* **Geo AI handoff:** Create Test reads `rwgo_prefill_*` query args from Geo AI intelligence runs; suite handoff banner on Create Test wizard.

= 0.4.61 =
* **i18n:** Queue textdomain via Geo Core `RWGC_I18n` on `plugins_loaded` priority 6 (WP 6.7 JIT fix with Geo Core 1.8.29).

= 0.4.60 =
* **Suite release:** Aligned with Geo Core 1.7.9 contextual admin shell (integration categories, scoped Experiences hub).

= 0.4.59 =
* **Admin IA:** Experiments and Reports under Experiences; Create test and legacy Tests hidden from section nav (`is_section_nav` false).

= 0.4.58 =
* **Platform shell:** Experiments screens use shell titles and skip duplicate inner nav when Geo Core platform UX is active.

= 0.4.57 =
* **Targeting:** Experiment reports route under Geo platform **Targeting** section (was Insights).

= 0.4.55 =
* **Admin hub:** Geo Optimise uses Geo Core shell helpers (`rw_geo_register_admin_submenu`, `rw_geo_render_inner_nav`, hub breadcrumb). Detail screens hidden from wp-admin sidebar under Geo Core. Filter: `rwgo_inner_nav_items`.

= 0.4.54 =
* **Admin:** Register Geo Optimise under **Geo Core** (`rwgc-dashboard`) instead of a separate top-level menu; submenu CSS that hides Edit Test / Promote Winner targets `#toplevel_page_rwgc-dashboard`. `?page=rwgo-*` URLs unchanged.

= 0.4.53 =
* **Repo:** Add `AGENTS.md` and `.cursor/rules` for satellite build/release alignment with Geo Commerce; ignore `.phpunit.result.cache` in `.gitignore`.

= 0.4.50 =
* **License login:** `RWGO_Platform_Client::get_access_token()` now applies `rwgc_auth_login_body` (same as Geo Core / Geo AI); `RWGO_Settings::filter_auth_login_body` registers on init so the license server and api.reactwoo.com proxy receive a consistent product body.

= 0.4.49 =
* **Independent licensing:** Geo Optimise now uses its own platform client, JWT cache, and update-auth callback. Automatic cross-plugin license migration and runtime fallback are removed; importing a key from another ReactWoo plugin is now an explicit one-time admin action.

= 0.4.25 =
* **Legacy page-binding resync:** `resolve_post_id()` now resolves stored `relative_path` and slug before trusting a still-existing stale `page_id`. `binding_signature()` includes snapshot/locator fields so `normalize_page_bindings()` persists snapshot upgrades (not only ID moves). Normalization backfills missing `source_page` / variant snapshots before resolve and treats root `relative_path` as front-page when `is_front_page` was unset.

= 0.4.24 =
* **Resync determinism:** adds a manual-resync-only forced front-page source repair pass for legacy homepage-clone tests when standard normalization makes no change, with guarded key/source checks and explicit resync counters in admin (`forced front-page repairs`).

= 0.4.23 =
* **Homepage resync hardening:** legacy fallback no longer bails when stale locator fields exist; it now evaluates binding-home signals (`is_front_page`, root/home relative paths, home-like slugs) alongside title/path checks so cloned-import homepage tests can heal to `page_on_front`.

= 0.4.22 =
* **Legacy homepage resync diagnostics:** broadened fallback matching for stale homepage-clone sources (same title / same path signals) and added explicit debug traces for selected vs skipped fallback decisions during normalization/resync.

= 0.4.21 =
* **Legacy homepage migration:** `normalize_page_bindings()` now applies a narrow fallback for old tests created before snapshot locators were stored. When `experiment_key` still encodes a stale home clone source and source locators are missing, it can resync `source_page_id` to the current `page_on_front`.
* **Resync reliability:** keeps existing resolver-first behavior, but adds this guarded legacy bridge so old homepage experiments can reattach to runtime control context after import/cloning.

= 0.4.20 =
* **Canonical page bindings:** Snapshots include **`is_front_page`**, **`is_posts_page`**, **`is_shop_page`**, and **`relative_path`** (front page uses `/`). **`RWGO_Experiment_Repository::build_page_binding_snapshot()`** wraps the resolver; **`resolve_post_id()`** applies special roles (front / posts / shop) before trusting stale IDs, so homepage tests align with Reading settings after import or front-page changes.
* **Normalization:** **`normalize_page_bindings()`** defaults to **no DB write** on read; use **Resync all tests** or explicit saves to persist. **`config_touches_page_id()`** normalizes first. **`[RWGO] Resynced experiment …`** debug lines when **`WP_DEBUG`** is on.
* **Create Test:** **`canonical_source_page_id_for_new_test()`** maps the chosen Control to the real front page when URLs match; experiment keys use the canonical source. Post-create **`binding_warnings`** and admin notices when bindings look unhealthy.
* **Defined goals:** After duplicating Variant B, **`match_defined_goal_on_variant_page()`** scans the variant for a matching Elementor/Gutenberg goal (label + UI type) so **`defined_goal_mapping`** can include both physical pairs and **`logicalPrimaryGoalId`** is set.
* **Variants:** Duplicate titles use **“— Variant 1”** (with increment when the title already ends with “— Variant N”); Elementor normalize can no longer leave Variant B with Control’s title (**`verify_variant_identity_after_save`** updates the title).
* **Admin:** Source picker labels show **Current Front Page** / **Posts Page** / **Shop**; Developer **Resync** shows scanned / updated / source vs variant repair counts.

= 0.4.19 =
* **Release zip:** `scripts/package_zip.py` now includes the **`assets/`** directory (e.g. `rwgo-tracking.js`) in the R2 build.
* **Page bindings:** Tests store **`source_page`** and per-variant **`post_name`**, **`post_type`**, **`relative_path`** (plus existing `page_id`). Runtime **`normalize_page_bindings()`** re-resolves IDs when stored IDs point at missing posts, using `url_to_postid` / `get_page_by_path` fallbacks; healed configs can persist. Used by active-test queries, **`build_frontend_config`**, redirects, REST goals, WooCommerce hooks, and promotion flows.
* **Maintenance:** Developer → **Resync all tests** (re-runs binding normalization for every experiment).

= 0.4.18 =
* **Debugging:** On the front end, open DevTools → Console and run **`rwgoInspectTracking()`** to compare **`data-rwgo-goal-id`** / **`handler_id`** on the page with the localized experiment config (explains missing **`POST /rwgo/v1/goal`** when pairs do not match). With **`WP_DEBUG`** or **`RWGO_TRACKING_DEBUG`**, ignored goal clicks also log a **`[RWGO]`** warning (wrong pair vs config, or strict binding without fingerprint).

= 0.4.17 =
* **Reports:** Do not show a “leading variant” on total conversions when **all variants have zero completions** (the previous logic treated 0% vs 0% as a win for whichever variant was ordered first).
* **Debugging goals:** In Chrome DevTools → **Network**, enable **Preserve log** so requests are kept across full page navigations (e.g. primary CTA links). `rwgo-tracking.js` already uses `fetch(..., { keepalive: true })` for goal POSTs.

= 0.4.16 =
* **CI:** Publish workflow preflights `GET /health` and retries the update API `POST` on transient 502/503 (aligned with ReactWoo Geo Core).

= 0.4.15 =
* **Diagnostics:** With **`WP_DEBUG`**, `trackClientDebug` is on in the browser (console shows successful goal POSTs and REST errors). **`error_log`** lines: **`[RWGO REST goal] accepted 201`** after a valid POST; **`[RWGO EventStore] row_id=…`** after DB insert; **`[RWGO EventStore] DB insert failed`** if `wp_rwgo_events` is missing or the insert errors (reactivate plugin or run DB upgrade).

= 0.4.14 =
* **Admin:** If `assets/js/rwgo-tracking.js` is missing on disk (incomplete upload), show a **persistent error notice** so staging/production deploys are not silent failures.

= 0.4.13 =
* **Tracking context:** Fallback to global `$post` when `is_singular()` but `get_queried_object_id()` is 0; blog posts index uses **`page_for_posts`** when applicable.
* **WP_DEBUG:** Log when enqueue is skipped — no resolved `post_id`, or resolved id but **no experiment** includes this page (so you can tell “no script” vs “script but empty goals”).

= 0.4.12 =
* **Diagnostics:** When **`WP_DEBUG`** is on, a single **`error_log`** line is written on front-end loads that enqueue tracking: `post_id` and count of localized experiments (confirms the test page actually loads `rwgo-tracking.js` with config — admin/report screens do not).

= 0.4.11 =
* **CTA binding:** `rwgo-tracking.js` runs **`stampMissingExperimentKeysFromDom()`** after `stampExperimentBindings()` so any element with builder `data-rwgo-goal-id` + `data-rwgo-handler-id` gets `data-rwgo-experiment-key` when that pair exists in localized config (covers Variant B when the first stamp pass missed).
* **Boot:** Documented that **`RWGO_Goal_Mapping`** is required before goal registry / REST (it was already loaded; clarified in code).
* **Debug (opt-in):** `RWGO_REST_GOAL_DEBUG` or filter `rwgo_log_rest_goal_rejections` logs each rejected `POST /rwgo/v1/goal`; `RWGO_FRONTEND_CONFIG_LOG` or `rwgo_log_frontend_goal_config` logs localized experiment pairs; **`RWGO_TRACKING_DEBUG`** also enables Elementor goal `error_log` lines and the frontend config summary (includes `experimentPostId`, pairs, `mappingActive`).
* Optional defines: **`RWGO_REST_GOAL_DEBUG`**, **`RWGO_FRONTEND_CONFIG_LOG`** (default false in `reactwoo-geo-optimise.php`).

= 0.4.10 =
* **REST referer:** Goal POST accepts the current request host (`HTTP_HOST`) in addition to `home_url` / `site_url`, so staging (or alternate front-end domains) no longer fails with `rwgo_invalid_referer` when WordPress URLs still point at production.
* **Filter:** `rwgo_goal_referer_allowed_hosts` to append extra allowed referer hostnames.
* **Tracking script:** Clicks resolve `data-rwgo-experiment-key` from localized goal+handler when the stamp step did not run; `persistToRest` warns when **`variant_id` is empty** (common cause of silent 400s).
* **Context post ID:** Static front page resolves via `page_on_front` when `is_singular()` does not yield an ID.

= 0.4.9 =
* **Staging / clones:** Optional rewrite of enqueued `style`/`script` URLs that point at another host but under `/wp-content/` to the current site (reduces cross-origin font/CSS issues on copied sites). Filters: `rwgo_fix_cross_origin_wp_content_urls`, `rwgo_rewritten_wp_content_asset_url`.
* **Tracking script URL:** Enqueue resolves `rwgo-tracking.js` via `plugins_url()` and skips registration when the file is missing (avoids broken script tags; logs when `WP_DEBUG`).

= 0.4.8 =
* **Tracking (visibility):** `rwgo-tracking.js` now checks **`fetch` HTTP status**. WordPress REST errors (403 nonce, 400 validation) no longer fail silently — the browser **console shows `[RWGO] Goal REST rejected`** with code and message. Optional **`trackClientDebug`** (via **`RWGO_TRACKING_DEBUG`** or filter `rwgo_tracking_client_debug`) logs successful saves and nonce-fetch issues. Stamping treats non–`page_view` goal types without `handler_type` as **click** so `data-rwgo-experiment-key` applies in edge cases.

= 0.4.7 =
* **Fix (tracking):** When `defined_goal_mapping` is active, localized experiment goals now merge every physical `(goal_id, handler_id)` from `targets.control` and `targets.var_b` into the config sent to `rwgo-tracking.js`, so `stampExperimentBindings()` can stamp `data-rwgo-experiment-key` on Variant B even if the saved `goals` meta row omits that pair. **`RWGO_TRACKING_DEBUG`** logs include `mappingActive`, `goalHandlerPairs`, and related fields.
* **REST:** `POST /rwgo/v1/goal` no longer returns “no conversion goals” solely because `goals` meta is empty when mapping still defines target pairs.
* **Reports:** Split diagnostics note clarifies assigned vs served measure different things (diagnostic only).

= 0.4.6 =
* **Split validation:** Traffic weights in assignment are read by `variant_id` (not array order). **Served** impressions per variant are counted on the front end (actual page rendered) and appear in Reports **Split diagnostics** alongside **Assigned** (first-time assignments) and **Conversion** (share of recorded conversions). Health notices when Variant B is not publicly viewable or configured weights do not sum to ~1. Optional **`RWGO_TRACKING_DEBUG`** (define in `wp-config.php`) logs REST goal reject reasons and a compact front-end tracking config summary.

= 0.4.5 =
* **Fix (tracking):** Full-page cache (and similar) often serves HTML with an **expired WP nonce**, so `POST /rwgo/v1/goal` returned 403 and no conversions were stored. On experiment pages the script now calls **`GET /rwgo/v1/tracking-nonce`** (uncached) before binding clicks, then uses the fresh nonce for persistence.
* **Front-end context:** Tracking script enqueue no longer requires `is_singular()` only — the context post ID also resolves for **WooCommerce shop** (`is_shop` + `wc_get_page_id('shop')`), with `rwgo_tracking_context_post_id` for themes that need a custom ID.

= 0.4.4 =
* **Fix (tracking):** REST validation for mapped tests now accepts physical `(goal_id, handler_id)` pairs from `defined_goal_mapping.targets`, so clicks still persist if the `goals` meta array is out of sync with the mapping. Referer checks allow both `home_url` and `site_url` hosts (common on Local / multisite). Front-end stamping treats missing `handler_type` as `click` / `form_submit` from `goal_type` so `data-rwgo-experiment-key` is applied. Clicks send optional `goal_label` from `data-rwgo-goal-label` (stored on the event payload as `client_goal_label`).
* **Reports:** Success-target labels prefer handler + goal labels and append **Control** / **Variant B** when `mapping_variant` is set so side-by-side mappings are distinguishable.

= 0.4.3 =
* **Fix (tracking):** Goal persistence used `sendBeacon` first; the browser reports success when the request is queued, not when WordPress returns 201, so REST errors (nonce, validation) were invisible and `fetch` never ran. Client goals now POST with `fetch` first so failures can succeed on retry paths and behaviour matches typical REST expectations.
* **Reports:** “By success target” lists configured `(goal_id, handler_id)` targets with zero counts until events exist, so you always see which CTAs are measured.

= 0.4.2 =
* **Reports:** Leading variant is chosen by **total conversions** summed across all configured measurement targets per variant (`goal_id` + `handler_id` mapping), not a single “primary” goal. Added **By success target** breakdown table (label × variant × count). Optional insight line names the top contributing goal for the leader. Admin copy favors “total conversions”, “winning metric”, and “selected success goals” over “primary goal” where it was user-facing.

= 0.4.1 =
* **UX:** When a mapped defined goal no longer exists in Control or Variant B content (e.g. CTA removed), Edit Test shows a prominent warning with the saved goal label, page name, and actions: open Control/Variant in the builder, jump to Goal & tracking to remap. Tests list shows **Incomplete** + **Goal not on page** for defined tests that fail validation. Legacy single-goal defined tests get a clearer message including the goal label.

= 0.4.0 =
* **Defined goals:** Builder-defined conversion tracking no longer relies on matching goal labels across Control and Variant B. New tests store an explicit per-variant mapping (`defined_goal_mapping`): logical primary goal id + physical `goal_id`/`handler_id` targets for Control and Variant B. Create/Edit Test shows two pickers (“Which marked goal counts as success on Control?” / “…on Variant B?”). REST persistence rewrites fired events to the logical `primary_goal_id` so winner reporting aggregates correctly; label-based cross-page expansion remains only for older tests without explicit mapping. `rwgo-tracking.js` pushes the logical `rwgo_goal_id` to the dataLayer when mapping is active.

= 0.3.9 =
* **Tracking:** Defined Elementor/Gutenberg goals on Control and Variant B used different `goal_id`/`handler_id` hashes per page, so `rwgo-tracking.js` only stamped the experiment on the page that matched the saved test config — usually Control. Clicks on Variant B did not record. The front-end config now expands matching defined goals across all experiment page IDs (same goal label + UI goal type), so both pages stamp `data-rwgo-experiment-key` and REST validation accepts either pair.

= 0.3.8 =
* **Fix:** `add_meta_boxes` callback `RWGO_Page_Goal_Meta::add_meta_box` now accepts an optional second parameter. WordPress (block editor / `register_and_do_post_meta_boxes`) sometimes passes only the post type name, which caused a fatal `ArgumentCountError` when exiting Elementor to the post edit screen.

= 0.3.7 =
* **Elementor:** Register goal controls on `elementor/init` so hooks run before control stacks initialize; keep `common` / `common-optimized` `_section_style` pattern; narrower default widget list; merged goal-type dropdown; section title **Geo Optimise**; optional `RWGO_ELEMENTOR_GOALS_DEBUG` logging.
* **Elementor:** Wrap destination-goal `before_get_config` meta sync in try/catch to avoid hard failures if document APIs throw.
* **Tests / Help:** Copy when no builder-defined goals exist yet; support doc line for Advanced → Geo Optimise.

= 0.3.6 =
* **Elementor:** Register widget goal controls on the merged `common` / `common-optimized` Layout section (`_section_style`), matching current Elementor and GeoElementor; fixes missing Advanced → Geo Optimise — goal panel.
* **Elementor:** Sync destination-goal document settings from RWGO post meta when opening the editor (`before_get_config`), so the page Settings toggle matches meta (e.g. after duplication or REST-only meta).

= 0.3.5 =
* **Builder goals UX:** Wider Elementor widget and Gutenberg block coverage; clearer Advanced/Settings copy vs GeoElementor routing; Help screen section `#rwgo-help-builder-goals`; Developer Support/Developer docs for defined goals; `RWGO_Admin::help_url()`.
* **Gutenberg:** Inspector and document (destination goal) panels link to Help and Support; localized `helpUrl` / `supportUrl`.
* **Tests:** Create Test redirects to Tests list with success + defined-goal next steps; Incomplete pill with reason tags (Missing goal / Missing variant / Invalid builder data).
* **Variants:** Detach offers keep page, Trash, or permanent delete; naming service and slug fixes from 0.3.4 retained.

= 0.3.4 =
* **Variant B naming:** Central `RWGO_Page_Naming_Service` for predictable titles and slugs; explicit uniqueness against published, draft, private, and trashed posts; optional trash slug reuse filter; post-insert slug verification after duplicate and Elementor normalize.
* **UX:** Success notices show created variant title and URL; hint that trashed variant pages keep URL slugs reserved.

= 0.3.3 =
* **Builder-defined goals:** Expanded Elementor and Gutenberg coverage (CTAs, forms, links, Woo blocks); goal types and filters; form-submit + Elementor AJAX success handling in front-end tracking.
* **Destination goals:** Elementor document settings + Gutenberg document sidebar panel (same meta as classic box); REST meta sync for stable goal IDs.
* **Tests:** Defined-goal pending state, create/edit notices, Tests list health when a defined goal is still expected.

= 0.3.2 =
* **Variant duplication:** Builder-aware Elementor duplicate path with validation, regeneration hooks, and extensibility filters; Variant B only attaches when validation passes; recovery UX and fidelity indicators on Tests / Edit Test.
* **Goals & tracking:** Defined goals REST, Gutenberg/Elementor goal wiring, GTM handoff and tracking tool refinements.

= 0.3.1 =
* **Tests / Edit Test UX:** Card-based Variants on the Tests screen; action toolbar (View Report, Edit, Pause/Resume, Delete); status strip and health; horizontal button groups; spacing aligned with Geo Core tokens.
* **Delete test:** Admin action removes the experiment; clears redirect rules and promotion log rows; optional permanent deletion of Variant B page; `rwgo_test_deleted` hook.
* **Edit Test:** Variant management moved above goal/targeting; form section order Goal → Audience → identity → Variant B advanced → Save.

= 0.2.0.2 =
* **Admin:** License and Settings forms post to `options.php` with capability aligned to Geo Optimise menu (`option_page_capability_rwgo_license_group` + `register_setting` capability) so WooCommerce shop managers can save without `manage_options`.

= 0.2.0.1 =
* **Admin:** Menu and screen access use the same capability model as Geo Elementor (`manage_options`, or `manage_woocommerce` when the user is a WooCommerce shop manager without `manage_options`). Filter: `rwgo_required_capability`.
* **REST:** JSON body fallback when `get_json_params()` is empty (e.g. some `sendBeacon` requests).
* **Diagnostics:** Raw counters include stored goal-event total; REST discovery shows the client goal endpoint URL.

= 0.2.0.0 =
* **Product UX:** Dashboard, Create Test wizard, Tests list, Reports, Tracking Tools, Advanced (diagnostics + PHP docs); managed experiments (`rwgo_experiment` CPT); activation creates `wp_rwgo_events`; legacy admin slugs redirect to new screens.

= 0.1.18.0 =
* **Updates:** Registers **`RWGC_Satellite_Updater`** (Geo Core 1.3.4+) — update checks use the ReactWoo API + license JWT; **`download_url`** is R2-signed.

= 0.1.17.0 =
* **License:** **Geo Optimise → License** screen to save a ReactWoo product key (`rwgo_settings`); filters `rwgc_reactwoo_license_key` / `rwgc_reactwoo_api_base` (priority 15) for Geo Core’s platform client; one-time migration from Geo AI / Geo Core keys; **License** link on Geo Core dashboard card.

= 0.1.16.2 =
* **Suite handoff:** Overview and Experiments show context when opened from Geo Suite; optional **Open page in editor** when `rwgc_variant_page_id` is present (Geo Core `rwgc_get_suite_handoff_request_context()`, 1.3.3+).

= 0.1.16.1 =
* **Release:** Patch bump for remote update pipeline (version-only).

= 0.1.16.0 =
* **Admin IA:** **Experiments**, **Results**, **Events & diagnostics** screens; **Overview** is experiments-first with assignment preview and quick links.
* **Help:** Suite header when Geo Core UI is available; copy updated for the new flow.

= 0.1.15.0 =
* **Admin:** **Top-level Geo Optimise menu** (Overview, Help). No longer nested under Geo Core.
* **Geo Core dashboard:** Summary card when Geo Optimise is active.
* **UX:** Hero steps, **Technical details** for hooks/CSV filters; **rwgo-admin.css** + Geo Core styles.

= 0.1.13.0 =
* **Admin UI:** **Geo Optimise** dashboard uses Geo Core shared layout (**`rwgc-wrap`**, **`rwgc-inner-nav`**, **`rwgc-card`**) so stats, CSV actions, and docs match Geo Core / Geo Elementor-style admin rhythm.
* **Navigation:** Registers on **`rwgc_inner_nav_items`** for quick jumps alongside other Geo Core tabs.

= 0.1.12.0 =
* **`assignment_per_route_resolved`** in **`rwgo_stats_snapshot`** (assignments divided by route events when routes exist); dashboard row.

= 0.1.11.0 =
* **CSV export telemetry:** **`csv_export_count`** (lifetime) and **`last_csv_export_gmt`** in **`rwgo_stats_snapshot`**; dashboard rows; incremented before each export download.

= 0.1.10.0 =
* CSV export filename includes **sanitized site host** (multi-site friendly). Filter **`rwgo_export_csv_filename`** (REST discovery in Geo Core **`integration.satellite_filters`**).

= 0.1.9.0 =
* CSV export: **`experiment_variant_counts`** flattened to **`experiment_variant.{slug}.{variant}`** rows (Excel-friendly). **`RWGO_Stats::flatten_for_csv()`**.

= 0.1.8.0 =
* **Reporting:** server-side per-experiment / per-variant assignment counts; dashboard table; included in **`rwgo_stats_snapshot`** as **`experiment_variant_counts`**. Cleared with **Reset counters**.

= 0.1.7.0 =
* **`rwgo_get_variant( $slug, $variants, $weights )`** — optional **weighted** first-time assignment (same length as variants).

= 0.1.6.0 =
* **`RWGO_Core_Event_Bridge`:** emits **`RWGC_Event`** (`assignment`) via **`rwgc_emit_geo_event`** when **`rwgo_variant_assigned`** runs. Filter **`rwgo_emit_assignment_geo_event`** (default true) to disable.

= 0.1.5.0 =
* **`rwgo_get_assignment_map()`** — read current cookie map (no admin).

= 0.1.4.0 =
* **`assignment_count`** in stats snapshot / CSV; incremented on each new `rwgo_get_variant` assignment; cleared with **Reset counters**.

= 0.1.3.0 =
* **`rwgo_get_variant()`** — sticky experiment assignment (cookie, 30 days); **`RWGO_Assignment`**; action **`rwgo_variant_assigned`**.

= 0.1.2.0 =
* `RWGO_Stats::get_snapshot()` and filter **`rwgo_stats_snapshot`** for dashboards and integrations. **Export CSV snapshot** (UTF-8 BOM) from the Optimise admin screen.

= 0.1.1.0 =
* **Geo Core → Geo Optimise** dashboard: counters for `rwgc_geo_event` / `rwgc_route_variant_resolved`; reset; re-emits `rwgo_*` hooks.
