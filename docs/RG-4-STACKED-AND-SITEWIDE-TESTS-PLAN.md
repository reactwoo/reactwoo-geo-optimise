# RG-4: Stacked page tests and site-wide test support — implementation plan

Status: **plan, not started.** Prepared 24 Dec 2026 against `main` @ `23f9060` (0.5.13; release PR #18 prepares 0.5.14). No code in this document has been written yet. Paul has queued RG-4 pending a go-ahead.

Owners: Claude (implementation), ChatGPT (customer journeys, experiment configuration and reporting requirements: section 8), Grok (QA, section 7).

## 1. What RG-4 means

The ticket title is the only written definition I could find. Nothing in the repo, the Geo Core docs or the project files describes it. This plan reads it as:

- **Stacked page tests:** more than one test affecting the same visitor on the same page at the same time. Two cases:
  - **S-A:** two or more page tests on the same original page.
  - **S-B:** a page test on a page that a site-wide test also covers, either through the site-wide header and footer or through its page map.
- **Site-wide test support:** page tests keep working, and keep being measured correctly, while a site-wide test is active.

ChatGPT should confirm this reading (section 8, Q1) before any code beyond phase 0.

## 2. How it works today (verified in code)

| Area | Behaviour | Where |
|---|---|---|
| Page tests | Redirect from the original page to a published variant URL. Assignment per test in the `rwgo_*` assignment map. | `RWGO_Page_Swapper::maybe_redirect()` (`template_redirect` priority 5) |
| Several page tests on one page | Processed in a stable order. The **first** test that assigns a non-control arm redirects and stops the loop. | same; filter `rwgo_page_swapper_experiments_for_control` |
| Site-wide test | One test only (option `rwgo_sitewide_experiment`). Body swap at the original URL for mapped pages; Elementor header and footer by arm on every public URL when template IDs are set. Assignment cookie `rwgo_site`. | `RWGO_Sitewide::maybe_apply()` (priority 1) |
| Page test on a site-wide request | `maybe_apply()` sets `$handled = true` for a mapped page, **and for every public page when a header or footer split is active**. The page swapper then returns without running any page test. | `class-rwgo-sitewide.php` ~line 770; `class-rwgo-page-swapper.php` line 30 |
| Exposure and conversions | Recorded for every active test touching the page, using `resolve_variant_for_context()`, which assigns the visitor if needed. **It does not check whether the test was actually delivered.** | `RWGO_Runtime::maybe_record_variant_served()` (priority 99); `RWGO_Goal_Registry::build_frontend_config()` |

### 2.1 Defect D1: page tests counted as delivered when they were not (fix first)

While a site-wide test with a header or footer split is active, every page test on the site is silently switched off. Yet each page test still:

- assigns the visitor;
- records exposure for the assigned arm, including variant B;
- credits conversions to that arm through the tracking script config.

Visitors in "variant B" of a page test therefore saw control. The page test's report compares control against control while showing it as a real result. The same happens on a page in the site-wide page map without a header or footer split.

This is independent of the RG-4 product decisions and should ship as a patch (0.5.15) before anything else: **phase 0**.

### 2.2 Limitation L1: stacked page tests on one page are not independent

With two page tests on one original page, test 2 only ever sees visitors that test 1 put in control. Test 1's variant visitors are redirected away before test 2 runs, and test 2 does not run on test 1's variant page. Test 2's result therefore applies only to that sub-population, and its traffic is lower than the admin screen implies. Nothing warns about this.

## 3. Design

### 3.1 Principle: one record of what was delivered

Add a per-request **delivery record**, a small `RWGO_Delivery` registry. Every code path that serves an arm writes to it: the page swapper, the site-wide body swap and the site-wide theme split. Exposure, the tracking script config and conversions read from that record, never from a fresh assignment. A test that did not deliver on this request records nothing. This fixes D1 at the root and is the base for everything else.

### 3.2 Stacking rules (proposal; ChatGPT to confirm the product rules, section 8)

Tests are compatible when they change **different surfaces**:

| Combination | Proposed rule |
|---|---|
| Site-wide **header/footer** split + page test on the body | **Allowed, stacked.** Independent assignment (hash per experiment, as now). The page swapper runs; the variant page renders with the visitor's site-wide theme arm. Reports show each test on its own and a 2×2 cross-tab. |
| Site-wide **page map** body swap + page test on the **same** page | **Not stacked.** Both change the same body. Admin refuses activation, or puts both in one exclusion layer (3.3). |
| Two page tests on the **same** original page | **Exclusion layer** (3.3) by default: each visitor is in at most one of them. Running them together is only possible as an explicit multi-variant test (one test, more arms). |
| Page tests on **different** pages | Unchanged: independent. |

### 3.3 Exclusion layers

- **Config:** add `layer` (string, default `''`, meaning no layer) and `traffic_share` (0–100) to the experiment config.
- **Assignment:** tests in the same layer split the layer's traffic. One stable hash, `hash(visitor_id | layer)`, gives a slot from 0 to 99, and each test owns a contiguous range of slots sized by its share. Inside its range, the test's own arm assignment is unchanged.
- **Stability:** visitors already assigned keep their assignment. A new layer only affects new visitors, and the admin screen says so.
- **Two page tests on one page:** they get an automatic layer suggestion, and the admin must choose the shares before activating the second test.

### 3.4 Caching

Page tests redirect to variant URLs, so variant pages stay cacheable. The site-wide theme split already sends `private, no-store` and `Vary: Cookie`. Stacking adds no new cache key: the variant page inherits the site-wide headers. QA must confirm that LiteSpeed's per-cookie vary still keys on `rwgo_site` only, and isn't fragmented by the page-test assignment cookie.

## 4. Implementation phases

| Phase | Work | Files (main ones) | Ships as |
|---|---|---|---|
| **0** | **D1 fix.** Add `RWGO_Delivery`. The swapper and site-wide code record what they deliver. `maybe_record_variant_served()` and `build_frontend_config()` use the delivery record. While a site-wide request is handled, page tests on that request record nothing. Regression tests for: header/footer split active + page test; page-map page + page test; normal page test unchanged. | `class-rwgo-runtime.php`, `class-rwgo-goal-registry.php`, `class-rwgo-page-swapper.php`, `class-rwgo-sitewide.php`, new `class-rwgo-delivery.php` | 0.5.15 patch (Paul's approval) |
| 1 | **Stack page tests under a header/footer split.** The swapper no longer stops on `request_handled()` when the site-wide request is theme-only (no body row for this page). The variant page gets the same theme arm (`apply_locked_theme`). The redirect target must not be a site-wide original or variant page (refuse, with a warning). | `class-rwgo-page-swapper.php`, `class-rwgo-sitewide.php` (`handled` split into `body_handled` / `theme_handled`) | with 2–3 |
| 2 | **Exclusion layers.** Config fields, assignment, migration (no layer = today's behaviour), and admin conflict detection at create and activate time: same page, or a page in the site-wide map. | `class-rwgo-assignment.php`, `class-rwgo-experiment-service.php`, `class-rwgo-experiment-repository.php`, admin wizard and edit screens | |
| 3 | **Reporting.** Per-test results use delivered exposure only. A stacked-test panel shows the other active tests on the same pages and a cross-tab of this test's arm by the other test's arm (exposure, conversions). An interaction warning appears when conversion rates differ by more than a threshold across the other test's arms (threshold: section 8, Q6). | `class-rwgo-experiment-measurements.php`, `class-rwgo-stats.php`, reports views | 0.6.0 with 1–2 |
| 4 | **Docs and QA.** Update `docs/SITEWIDE-AB.md` and `MEASUREMENT-CONTRACT.md`; staging script (section 7). | docs, `tests/` | |

Phases 1–3 are one minor release (0.6.0): stacking without layers and reports would be misleading.

## 5. Data and compatibility

- **No schema change for phase 0.** Exposure rows are unchanged; only which rows are written changes.
- **Historical data:** D1 already polluted the reports of page tests that ran during a site-wide header/footer test. Phase 0 can't fix history. The report screen should show a dated note on the affected tests (detectable: a page test active while the site-wide test was active with template IDs set). Section 8, Q7: whether to also offer "exclude exposure before the fix date".
- **Config:** new keys default to today's behaviour. Older Optimise ignores them.
- **Geo Core:** no Core change is needed. Assignment stays in Optimise, as the architecture plan §18 describes (`hash(experimentId + visitorId)`).

## 6. Risks

- **Interaction effects** between a header test and a body test can make both results misleading. The cross-tab and warning (phase 3) are the mitigation; they don't replace judgement.
- **Traffic:** layers divide traffic, so tests take longer. The admin should show an estimated duration.
- **Elementor theme locations:** stacking on variant pages depends on Elementor Pro 3.9+ locations, the same as today's split.

## 7. QA plan (Grok)

1. Phase 0 on staging:
   - Run a header/footer site-wide test and a page test at the same time.
   - For variant-B visitors of the page test: before the fix, exposure is recorded but the page served is control; after the fix, no page-test exposure on handled requests.
   - Confirm the normal page test (no site-wide test) is unchanged: same split, exposure and conversions.
2. Phases 1–3:
   - 2,000 simulated visitors per scenario: split within ±3% per test; independence of the two stacked tests (cross-tab cells within ±3% of expected).
   - Returning visitors keep both arms.
   - Layer exclusivity: zero visitors in two tests of one layer.
   - Cache headers on variant pages under a theme split.
   - Cart, checkout and account untouched.

## 8. Questions for ChatGPT (journeys, configuration, reporting)

1. **Scope:** is section 1's reading of "stacked page tests" right, or does RG-4 also mean sequential tests on one page (test B starting when test A ends) or multi-page funnels?
2. **Journeys:** which customer journeys must stacking support at launch? For example, "new header site-wide plus a pricing-page body test", or "two headline tests on the homepage".
3. **Default for two tests on one page:** an exclusion layer with a 50/50 split, or block activation until the user chooses?
4. **Page map + page test on the same page:** block, or offer to convert into one multi-variant test?
5. **Reporting:** is a cross-tab enough, or do customers need a combined winner ("best combination")? A combined winner needs a factorial design and much more traffic.
6. **Interaction warning:** what threshold and minimum sample size (the current minimum is 100 per variant)?
7. **Polluted history (D1):** show a note only, or also an "exclude data before fix" option?
8. **Plan gating:** are stacking and layers available on every plan, or only higher tiers or Decision Cloud?

## 9. Acceptance criteria

- Phase 0:
  - With a site-wide header/footer test active, a page test on the same request records **no** exposure and **no** conversions.
  - Without a site-wide test, page-test exposure and conversions are byte-identical to 0.5.14.
  - Regression tests cover both.
- Phases 1–3:
  - Each rule in 3.2 is enforced at activation, with a plain-language explanation.
  - Split and independence within ±3% over 2,000 simulated visitors.
  - Reports use delivered exposure only and show the cross-tab for stacked tests.
  - Existing tests without layers behave exactly as before.
