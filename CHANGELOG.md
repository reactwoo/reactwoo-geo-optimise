# Changelog

All notable changes to **reactwoo-geo-optimise** are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.6.1] - 2026-12-30

### Added
- Optional shared LiteSpeed vary (off by default), enabled through the `enable_lscache_shared_vary` key of `rwgo_settings` or the `rwgo_lscache_shared_vary_enabled` filter.

## [0.6.0] - 2026-12-25

### Added
- **Run tests together (paid Geo Optimise).**
  - A page test now runs alongside a site-wide header and footer test instead of standing aside. Each visitor gets a version of both, chosen separately.
  - Without the paid plan, page tests stand aside as before and record nothing while a site-wide header and footer test runs.
- **Several tests on one page, without overlap (paid).**
  - Each visitor takes part in one test at most, using a traffic split the admin chooses and confirms on the new "Split visitors" screen. Unallocated traffic sees the original page.
  - Returning visitors stay in the same test while the split is unchanged.
  - Splits never change silently. Confirming a new split restarts results for those tests: earlier results are kept but not used to pick a winner.
- **Conflict checks before a test starts (all plans).** Creating, resuming, editing or saving a site-wide test now checks every running test first, and blocks:
  - two tests on one page without a confirmed split;
  - a page test on a page the site-wide test replaces;
  - two tests using the same page;
  - a second site-wide test.

  Each reason is explained in plain language. A blocked new test is saved paused, never briefly live. The edit screen lists which tests run together, which share traffic and which cannot run together.
- **How stacked tests combine (paid).** Reports show each combination of this page's version and the header and footer version:
  - measured visitors, visitors who converted, and the rate with its 95% range;
  - an interaction check, at least 100 visitors and 20 conversions per combination (otherwise "not enough reliable data", with what is missing);
  - "affect each other" is reported only when the 95% range excludes zero and the size is at least 20% of the baseline rate.

  The check is made once, when every combination first has enough data, and kept until either test's results restart. There is no combined winner.
- **Assigned and measured visitors** are shown side by side in reports, with what the difference means. The results table names the count the rate uses ("visitors measured" or "visitors assigned").
- Conversions now carry the visitor's per-browser hash (read-only; no new cookie), so reports can link conversions to the versions the visitor saw of other tests.

### Changed
- Page tests on a request whose header and footer only were changed by a site-wide test are no longer treated as taken over when stacking is allowed. A body takeover still always wins.
- Ending a test in a split hands its share back as "not in any test". The other tests' visitors stay where they are.

### Fixed
- **Unpaid plans no longer serve page-test variants during a header/footer split (P22-1).** On real Elementor Pro, a page test could still redirect visitors to variant B, unmeasured. The pause is now decided from the site-wide test's settings, not from request timing.
- **"Together with" reports show the tests this one actually ran with (P22-2).** Finished or paused site-wide tests keep their table, and site-wide tests it never ran with no longer show an empty one.
- **Visitor counters no longer lose counts under heavy traffic (P22-3).** The "assigned" and "served" counts per version are now updated atomically. Existing totals are kept.
- **Clearer wording** when a test has no measurement record yet (P22-4), and **stronger text contrast** for secondary text on Geo Optimise screens, from 4.3:1 to 6.6:1 (P22-5).

## [0.5.15] - 2026-12-24

### Fixed
- **WooCommerce conversions were never recorded (since 0.2.0, WC21-6).** The add-to-cart, begin-checkout and purchase goals were registered from inside the hook that was already running, so WordPress never called them. They are now registered directly, exactly once. A server-side conversion is credited only for a real delivery in the current measurement epoch, with measurement consent and no site-wide suppression. Duplicates are prevented: once per session for checkout, once per order for purchase. Earlier results lacked these conversions entirely; they are excluded by the 0.5.15 restart. Begin checkout is also counted on the WooCommerce **Checkout block**, which never fires the classic hook (WC21-7). The session and order markers are set only when the conversion was recorded, so a refused attempt no longer blocks a later legitimate one (WC21-8). Promotions of tests that had WooCommerce goals should be reviewed, and an admin notice now lists them, including on Geo Core's app-shell screens (N21-1). See `docs/WC21-6-WOOCOMMERCE-GOALS-IMPACT.md`.
- **Same-day restarts under-counted exposures (E21-1).** An exposure's de-duplication id now includes the measurement epoch, so a visitor re-delivered after a restart on the same day is counted again. Epoch 1 keeps the previous id, so the upgrade itself doesn't double count.
- **Tests without a measurement record no longer count as reliable (S21-4).** A test with no integrity record now fails closed even on a site that was assessed: no results, no winner, no automatic promotion, and `eligible: false` with no aggregates for Decision Cloud. Records are created explicitly:
  - valid from the assessment when all of a test's data is newer;
  - otherwise a restart from now;
  - new tests get one when they are created.
- **Measurement integrity (D1, all plans).** Page tests were measured by assignment instead of by what visitors saw. While a site-wide test with a header or footer split was active, every page test was switched off, yet each still recorded exposure and conversions for the visitor's assigned arm, including variant B, though the visitor saw control. The same happened on pages in a site-wide test's page map. Now:
  - A per-request delivery record (`RWGO_Delivery`) decides what was delivered. An arm counts only on its own page, when no site-wide test took over the request, and when the visitor's existing assignment equals that arm. Recording never creates an assignment.
  - Exposure, the "served" counter and the tracking script use the delivered arm only.
  - Pages served from a full-page cache report their exposure through a new `POST rwgo/v1/exposure` endpoint. The server checks it against the same rules, including whether a site-wide test would take over that page.
  - A conversion is credited only to the arm this browser was shown, using a signed `rwgo_dlv` cookie set on delivery. Other conversions return `recorded: false, reason: not_delivered`.
- **Unreliable history is flagged, not deleted.** On first load, each page test's history is assessed against the site-wide tests' event history:
  - **valid:** no overlap, so nothing changes;
  - **partial:** the overlapping periods, padded a day each side, are flagged;
  - **restart:** events from a deleted test overlap, so validity can't be established and a new measurement epoch starts.

  Flagged periods are kept as raw data but left out of winner calculations and automatic promotion. Those tests are judged on valid-period exposures only. Reports show a plain-language notice, and the AI/Cloud snapshot gets an additive `measurement` field so recommendations ignore the same periods.
- **Measurement contract `rwgo.measurement/v1` (additive).** Each snapshot experiment row carries `measurement`:
  - `status`, `epoch` and `revision`;
  - `valid_since` and `unreliable_periods`, as ISO 8601 UTC, half-open `[start, end)` intervals;
  - valid-only exposure and conversion `aggregates` with provenance, so Decision Cloud never derives valid results from lifetime totals.

  Unassessed or unreadable records fail closed: `eligible: false`, no aggregates, no winner. Schema and shared fixtures (valid, partial, restart, new epoch, missing, malformed) are in `docs/contracts/`; documented in `docs/MEASUREMENT-CONTRACT.md`.
- **Returning visitors (P21-1).** A conversion is no longer credited while a site-wide test is switching the page test off, even when an earlier delivery cookie names the arm. Applies to REST goals (`recorded: false, reason: suppressed`) and to WooCommerce server-side goals, which now also require a delivery rather than just an assignment.
- **Exposure under-count (O1).** Exposures were de-duplicated on the assignment cookie, which holds only the experiment-to-arm map and is the same for many visitors. Forty visitors could record two exposures, which inflated conversion rates (for example 2,200%). Exposures are now de-duplicated per browser, using a random first-party `rwgo_vid` cookie set only when measurement is allowed. Site-wide goal de-duplication uses the same id.
- **Under-counted history is set aside.** Once, on upgrade, every page test that has recorded data starts a new measurement epoch (`exposure_undercount`). Earlier data is kept but no longer used for winners, promotion or Cloud recommendations. Reports explain why and when counting restarted.
- **Epochs.** The delivery cookie records the measurement epoch. After a restart or new epoch, an older delivery no longer credits conversions until the visitor is delivered again.

## [0.5.14] - 2026-12-24

### Security
- Updates from ReactWoo are checked against the SHA-256 checksum published with the release before they are installed. A tampered download, a malformed checksum or a missing checksum stops the update, and the downloaded file is deleted. WordPress.org updates are not affected. (Decisions 417b, 420a; PR #20.)

### Changed
- Updates delivered by ReactWoo now show the same details as a WordPress.org update. The publish workflow sends the release's compatible WordPress versions ("Requires at least" and "Tested up to"), the changelog, and the icon and banner images that exist in the repository. The update row and the "View details" window show them. Missing images are left out rather than published as broken links. (PR #17, Decision 415a.)
- The minimum PHP version (already published from the plugin header, or the readme when the header has none) now reaches WordPress's update row through Geo Core 1.9.37, so WordPress disables "Update now" and auto-updates on sites whose PHP is too old.
- The published changelog is limited to the 15 most recent releases, because the update API refuses a changelog over 100,000 characters (and with it the whole publish). The full history stays in `readme.txt`.
- "Requires PHP" is now 8.1 in the readme and the plugin header, matching Geo Core, which this plugin needs. Sites below PHP 8.1 could not run Geo Core already, so nothing changes for working sites.


### Changed
- **Slug-swap promotion (Mode B):** Scaffold present (`RWGO_Promotion_Slug_Scaffold`); UI not exposed until ordering and redirects are fully validated.

## [0.5.13] - 2026-12-03

### Fixed
- A site-wide test no longer causes a 500 error on pages that have no current post, such as an empty archive, an author page, a search, or a 404. Elementor Pro asks Optimise about the templates of every location on every page, and Optimise rendered each one's CSS. A body template with a dynamic tag (for example ACPT) needs a current post and threw a TypeError when there was none. Optimise now skips body templates on a request with no current post. Header and footer templates are still rendered, as themselves, and only their own CSS is enqueued.
- Rendering a template's CSS can no longer take the page down. Any error while rendering is caught and the template is skipped.

### Added
- When Optimise skips a template it says so and why: an admin-only note on the Optimisation settings screen, and one rate-limited line per hour in the PHP error log when `WP_DEBUG_LOG` is on. Nothing is printed on the public page.

### Notes
- Versions 0.5.11 and 0.5.12 were built and tested on staging but never released. 0.5.11 skipped every template on a no-post request, which dropped the variant header and footer styles. 0.5.12 registered Elementor's per-template styles for every template Elementor Pro asked about, which printed the styles of unrelated templates and changed the layout. 0.5.13 does neither. On a request with a current post, Optimise renders template CSS exactly as 0.5.10 did.

## [0.5.10] - 2026-11-10

### Changed
- The site-wide test screen is grouped into six sections with searchable page and template selectors. Page matches, headers, footers, and product templates are rows. The stored experiment option and its format are unchanged.
- Experiments shows a New test menu for a single page test or a site-wide test, including when no tests exist yet.

### Fixed
- A site-wide test is no longer marked Incomplete / Missing variant in the experiments list, Edit Test, and Reports when it has page map pairs, a variant header or footer, or product template pairs. Those screens name a mapped variant page or template only when that item is unpublished or missing. Single-page tests still need a publicly viewable Variant B page. Stored config and visitor delivery are unchanged.

## [0.5.9] - 2026-11-09

### Changed
- AI generation uses the site WordPress AI provider, then local execution. ReactWoo hosted AI runs only for an active Decision Cloud Growth or Scale token whose `product_slugs` include Geo Optimise. Saved `managed`, `remote`, and `remote_fallback` values are kept and behave as automatic until that entitlement is present.
- Intelligence workflows and cloud snapshot sync stay visible with the notice "Available with ReactWoo Decision Cloud" and do not call hosted AI endpoints, including the usage probe, without that entitlement. Licence login and update checks are unchanged.

## [0.5.8] - 2026-11-09

### Fixed
- License login sends `package_type` `reactwoo-geo-optimise`. The license server compares the key's package only when that field is present. A Geo Core Pro key, or any other key whose token does not cover Geo Optimise, is not treated as licensed and is not used for update checks. Decision Cloud Growth and Scale are accepted when `product_slugs` includes `reactwoo-geo-optimise`. The License screen shows a clear message when the key is for a different product.

## [0.5.7] - 2026-11-09

### Fixed
- The variant arm of a site-wide test prints the variant Elementor header and footer. Elementor records a template's display rules against the ID returned by the location filter, so replacing the control template's ID copied its page excludes onto the variant and removed it. The theme then showed its own header while only the variant CSS was queued. The control template is skipped, and the variant template is added to the header and footer locations even when its own display conditions do not match the current URL. Control visitors are unchanged. Cart, checkout, and account keep their own templates.

## [0.5.5] - 2026-11-06

### Fixed
- The WordPress.org Geo Core 1.9.26 package does not check for Optimise updates, and its settings screen does not include an update-cache control. Optimise 0.5.5 checks catalog slug `reactwoo-geo-optimise` on the stable channel in that case and sends the license token with the check. A ReactWoo-channel Geo Core still performs the check once. Installed 0.5.3 and 0.5.4 cannot discover this through the update list. Install the published zip from Plugins → Add New → Upload.

## [0.5.4] - 2026-11-06

Staging upload only. Not tagged and not published to the ReactWoo update catalog.

### Added
- WordPress Abilities API integration for the site-wide test: `reactwoo-geo-optimise/sitewide-read`, `sitewide-validate`, `sitewide-save`, `sitewide-set-status`, and `sitewide-preview-link`. Abilities are public to REST and MCP when WordPress provides the API. They are skipped when the API is absent.
- Save writes a typed page map and header and footer IDs, stays paused for a new test, and does not change status. Activation is only `sitewide-set-status` with `confirm` true, and it refuses to go active while every variant page and template is unpublished or empty.
- A revision from the last read is required. A stale revision does not overwrite a newer save.
- The admin screen uses the same checks for malformed IDs, duplicate originals, and redirect loops.

### Fixed
- Header and footer IDs are validated as Elementor library posts. Empty draft templates are reported and are not published or copied.

## [0.5.3] - 2026-11-06

Staging upload only. Not tagged and not published to the ReactWoo update catalog.

### Added
- Site-wide tests can name an Elementor header and footer for control and for variant B. The visitor’s arm selects them. Elementor display conditions do not. Cart, checkout, and account keep the normal templates. Saving the test does not publish pages or templates.
- The site-wide screen warns when a variant page or template is unpublished, when the control template is missing, or when a page is both an original and a variant.
- Managers get a signed preview link for control and variant B. The link does not write the assignment cookie and is not counted as exposure or a conversion.

### Fixed
- An unpublished variant page no longer counts as a variant view. The original body stays in place. A published variant header or footer can still be the delivered experience.
- A paused or ended site-wide test sends a direct variant URL back to the original page once. Pairs that would redirect in a circle are ignored.
- Exposure and conversions wait for statistics consent when the WordPress Consent API is active. A refused consent is not turned into an IP and user-agent hash. Preview and bot traffic are not measured.
- A configured header or footer split is not stored as one shared cache entry, including on URLs that are not in the page map. LiteSpeed can still vary a stable assignment when it is the only page cache. Header and footer IDs are printed only when Elementor Pro theme locations are active. Without that, a published library template is not counted as variant B.

## [0.5.2] - 2026-11-03

### Fixed
- Release packages place `reactwoo-geo-optimise.php` and `readme.txt` first, then the other non-JavaScript files, then JavaScript, in a stable order. Entries 1, 2, 4, and 11–24 are not JavaScript files, so ClamAV Sanesecurity Foxhole `JS_Zip_1`, `JS_Zip_2`, `JS_Zip_4`, and `JS_Zip_11` through `JS_Zip_24` do not flag the zip.
- The Plugins screen does not log in when WordPress saves `update_plugins` and only `last_checked` changed. A failed login is remembered for 15 minutes (900 seconds), and that window is also stored as an option so a short object-cache TTL cannot drop it. Logins outside an admin action time out after 10 seconds. An admin-post or admin-ajax action can still wait 30 seconds.
- An invalid licence key does not log in on an ordinary front-end view or on WP-CLI. The Geo AI intelligence sync that runs on `init` uses the same saved token and the same 900-second failure window as every other login caller.

## [0.5.1] - 2026-10-29

### Added
- The experiment assignment cookies (`rwgo_ab` and `rwgo_site`) are added to the LiteSpeed vary list (`litespeed_vary_cookies` and `X-LiteSpeed-Vary`), so the control page and variant B are stored as separate cache entries. When LiteSpeed Cache is the only page cache, a returning visitor with a stable assignment is cacheable. A new or repaired cookie, a bot, a QA override, and any other page-cache plugin still bypass the cache. With no cache plugin active, the existing private no-store behaviour is unchanged.
- Saving, starting, stopping, or promoting an experiment, its page map, or the site-wide experiment (`rwgo_sitewide_experiment`) purges the original and variant URLs. Adapters run only when LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache, or the Cloudflare plugin is present. Elementor CSS for those pages is regenerated when Elementor is active.
- Settings includes a Clear Optimise cache button. It checks the Geo Optimise capability and a nonce.

### Fixed
- Front-end goal and conversion requests no longer use a nonce baked into cached HTML. `rwgo-tracking.js` fetches a fresh nonce from `GET /rwgo/v1/tracking-nonce` before it posts, and that response is marked uncacheable. If the fresh nonce cannot be loaded, the goal is not sent with a stale token.
- All-published site-wide coverage skips every variant page (including another test's Variant B) and every page that is already the control of an active test, so a variant is not copied again and visitors are not given both assignment cookies.
- Elementor duplicates keep `_elementor_data` as JSON, including Atomic V4 nodes (`e-*` widgets, `$$type`, styles). Those documents are not run back through Elementor's document save, which was dropping the atomic tree and failing the duplicate check.
- A promotion or page-map change purges each original and variant URL once per request. Saving the site-wide experiment purges the mapped originals and variants even when the stored option did not change.
- `X-LiteSpeed-Cache-Control` is sent only when LiteSpeed Cache is active.
- Admin actions that refuse the current user return HTTP 403.
- A new test leaves Variant B as a draft so it can be reviewed before it is public. The create form, the Tests list, and Edit Test say that every visitor stays on Control until Variant B is published.

## [0.5.0] - 2026-10-29

### Added
- Site-wide tests can cover all published pages. Checkout, cart, my-account, and chosen page IDs stay out. A bulk action copies the selected pages, or every eligible published page, with the page duplicator and writes those pairs into the page map. Pages published after that choice can be included or skipped. The public request still reads the stored map: one arm per visitor, original URLs unchanged, variant URLs redirect back, and bots receive the control page.

### Fixed
- The swapped variant content filter is registered once, at priority 0, so it does not run again after formatting filters.
- All-published coverage also leaves out the WooCommerce shop page, terms and refund pages, and the posts page. A shop page already in the map is not served as a variant.
- A duplicate that fails, including `invalid_page_template`, is not added to the page map. A published partial is trashed. Running the bulk action again reuses one existing variant for that source instead of creating another, and the screen lists the pages that failed.
- While a variant arm is shown at the original URL, oEmbed discovery links and `og:url` use that original URL, and a second `og:url` is removed.

## [0.4.98] - 2026-10-23

### Fixed
- Split-test responses send a single `Vary: Cookie` header. The early cache hook and the later template hook no longer each append `Cookie`.
- Bot visitors excluded from split tests still receive `DONOTCACHEPAGE` and `Cache-Control: private, no-store` on mapped pages, matching assigned visitors. A page cache cannot store the bot response and replay it.
- Variant HTML no longer includes the source page's `<!--more-->` marker, its `more-{sourceId}` anchor, or the teaser that belongs only to the source. Elementor's copied `_elementor_element_cache` is not reused as the variant body.
- A variant arm uses that variant page's title and SEO description in the document title, meta description, Open Graph description, Twitter description, and JSON-LD description. Rank Math and Yoast meta are used when present, then the variant title and excerpt. The canonical URL and `og:url` stay on the original page.

## [0.4.97] - 2026-10-22

### Fixed
- Site-wide split tests send `Cache-Control: private, no-store` and `Vary: Cookie`, and define `DONOTCACHEPAGE`, when an arm is assigned or served. Returning visitors with an assignment cookie get the same bypass, so a page cache cannot replay one arm to another visitor.
- The product-editor weather suggest control now ships `commerce-weather-suggest.js`. It calls `POST /geo-ai/v1/products/{id}/suggest-weather-facets` and checks the Geo Commerce facet boxes for the merchant to review and save. The enqueue is skipped when the file is missing.
- Deactivation clears `rwga_automation_cron_tick` and `rwga_weather_catalog_audit_tick` with `wp_clear_scheduled_hook`.
- Admin layout wraps license actions, preflight rows, and review summaries on a 390px-wide viewport.

## [0.4.96] - 2026-10-21

### Fixed
- Geo AI admin navigation and screen registration prefer the `rwgc_*` Geo Core APIs. The product-editor weather suggest button hooks `rwgc_product_tab_after_weather` on current Geo Core, and the deprecated `geocore_product_tab_after_weather` hook only on older Core.

## [0.4.95] - 2026-10-20

### Added
- Site-wide design test: one assignment per visitor across a page map, served at the original URL, with a 90-day `rwgo_site` cookie, LiteSpeed vary, bot and editor exclusions, and a `manage_options` QA override.

## [0.4.63] - 2026-06-08

### Added
- **Geo AI snapshot:** `RWGO_AI_Snapshot` appends `geo_optimise` metadata and experiment→page edges for cloud intelligence graphs.

## [0.4.62] - 2026-06-08

### Added
- **Geo AI handoff:** Create Test wizard accepts `rwgo_prefill_*` query args from intelligence actions.

## [0.4.61] - 2026-06-06

### Fixed
- **i18n:** Queue textdomain via Geo Core `RWGC_I18n` on `plugins_loaded` priority 6 (WP 6.7 JIT fix with Geo Core 1.8.29).

## [0.4.60] - 2026-06-06

### Changed
- **Suite release:** Aligned with Geo Core 1.7.9 contextual admin shell.

## [0.4.59] - 2026-06-06

### Changed
- **Admin IA:** Experiments and Reports under Experiences; Create test and legacy Tests hidden from section nav.

## [0.4.57] - 2026-06-06

### Changed
- **Targeting:** Experiment reports route under Geo platform Targeting section.

## [0.4.54] - 2026-06-06

### Changed
- **Admin:** Register Geo Optimise under Geo Core (`rwgc-dashboard`) instead of separate top-level menu.

## [0.4.50] - 2026-06-06

### Fixed
- **License login:** `RWGO_Platform_Client` applies `rwgc_auth_login_body` filter for consistent product metadata.

## [0.4.49] - 2026-06-06

### Changed
- **Independent licensing:** Own platform client, JWT cache, update-auth callback; explicit import only.

## [0.4.20] - 2026-06-06

### Added
- **Canonical page bindings:** Snapshots with `is_front_page`, `relative_path`; `normalize_page_bindings()`; Resync all tests.
- **Defined goals:** Per-variant `defined_goal_mapping` with logical primary goal id.

## [0.4.5] - 2026-06-06

### Fixed
- **Tracking:** Fresh nonce via `GET /rwgo/v1/tracking-nonce` before goal POST (fixes cached HTML expired nonce).

## [0.4.0] - 2026-06-06

### Added
- **Defined goals:** Explicit Control/Variant B goal mapping; REST rewrites to logical `primary_goal_id`.

## [0.3.0] - 2026-06-06

### Added
- **Builder-defined goals:** Expanded Elementor/Gutenberg coverage; destination goals; form-submit handling.

## [0.2.0.0] - 2026-06-06

### Added
- **Product UX:** Dashboard, Create Test wizard, Tests list, Reports, Tracking Tools; `rwgo_experiment` CPT; `wp_rwgo_events` table.

## [0.1.3.0] - 2026-06-06

### Added
- **`rwgo_get_variant()`** — sticky experiment assignment (cookie, 30 days).

## [0.1.2.0] - 2026-06-06

### Added
- **`rwgo_stats_snapshot`** filter and CSV export.

---

Full history: `readme.txt`.
