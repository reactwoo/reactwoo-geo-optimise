# RG-4: Geo Optimise 0.6.0, implementation notes

- **Branch:** `feat/rg-4-stacked-tests`, rebased on PR #21 at `79ad54f` (0.5.15 with the P21-3, S21-4 and WC21-6 fixes), which it reuses. Tests without a reliable measurement record (S21-4) show "not enough reliable data" in the cross-tab, and WooCommerce conversions (WC21-6) carry the per-browser hash, so they join correctly.
- **Spec:** `docs/RG-4-STACKED-AND-SITEWIDE-TESTS-PLAN.md`, PR #19, with ChatGPT's product decisions as approved.
- **Out of scope:** sequential tests, multi-page funnels and a combined winner.

## Rules

| Combination | Result | Plan |
|---|---|---|
| Page tests on different pages | Independent | all |
| Page test + site-wide **header/footer** split | **Run together.** Each is assigned independently, with a cross-tab and an interaction check in reports. | paid |
| The same, without the paid plan | The page test stands aside while the site-wide test runs (0.5.15 behaviour). Shown as a warning. | — |
| Two page tests on the **same page** | **Mutually exclusive.** Each visitor is in one at most, using a split the admin confirms. | paid |
| Page test on a page the site-wide test **replaces** (page map) | Blocked | all |
| Two tests sharing any page (source or variant) | Blocked | all |
| Two site-wide tests | Blocked | all |

- **Gating:** paid means `RWGC_Entitlements::allows('cloud.optimise')`, the same answer for a standalone licence or a Cloud plan. Without Core's entitlements it falls back to the Optimise licence. Filter: `rwgo_stacking_allowed`.
- **Plans:** integrity and conflict prevention apply on every plan.

## Data

- **Layers:** option `rwgo_layers` holds `{id, label, surface, allocations:[{key, share}], revision, confirmed_at, confirmed_by}`. Shares are 1–100 and sum to at most 100; the remainder is a holdout. A test belongs to at most one layer. The experiment config gains `layer` (the layer id).
- **Visitor slot:** one random slot per layer (0–99), stored once in the `rwgo_ab` cookie under the reserved key `_l_<layer>`. It is hidden from `rwgo_get_assignment_map()`, and kept for the request even when the cookie can't be written. Each test owns a contiguous slot range in allocation order.
- **Allocation changes:**
  - they need explicit confirmation (`RWGO_Layers::save(..., true, ...)`);
  - the revision goes up, and every test whose share changed starts a new measurement epoch (`allocation_changed`);
  - through the #21 contract, earlier data is excluded, the Cloud `revision` changes and old delivery cookies stop attributing.
- **Ending a test in a layer** turns its range into a holdout (`_released_…`). The other tests' ranges are unchanged.
- **Conversion events** now carry the per-browser `session_hash` (from `rwgo_vid`, read-only, no new cookie), so conversions can be joined to the versions a visitor saw of other tests.
- **Interaction checkpoints:** option `rwgo_interaction_checkpoints`, keyed by test pair and by both tests' measurement revisions.

## Runtime

- **Unpaid plans (P22-1):** while a site-wide test that changes the header or footer is active, every page test shows the original page and records nothing. This is decided from the site-wide configuration alone (`RWGO_Sitewide::unpaid_split_pauses_page_tests()`), the same way the conflict matrix decides `paused_by_sitewide`. It therefore no longer depends on hook order, on Elementor Pro having loaded its theme builder, or on a page being excluded from the split. The page redirect, delivery, exposure and conversion paths all use it.

- `RWGO_Sitewide` records whether the **body** was taken over (page map swap, variant-URL redirect, shared preview) separately from a header/footer-only split.
- **Suppression:**
  - `request_suppresses_page_tests()` and `would_suppress_page_test()` decide when page tests stand aside: always for a body takeover, and for a header/footer split only without the paid plan.
  - `RWGO_Delivery` (decide, reported-exposure check, conversion suppression) and the page swapper use these.
- **The page swapper** only lets the test that owns the visitor's layer slot assign them.
- **`RWGO_Delivery`** refuses delivery (`outside_layer_allocation`) when the visitor's slot belongs to another test, even with a stale arm cookie.
- **Variant pages under a header/footer split** keep the visitor's site-wide header and footer. This was already how `maybe_apply()` behaved; only the swapper's early exit changed.

## Admin

- **Every activation path is guarded:** create (checked *before* insert, so a blocked test is saved paused and is never live), resume, edit of a running test, and site-wide save.
- **Blocked activations** say why in plain language, and go either to the **Split visitors** screen (`rwgo-traffic-split`) or to the edit screen.
- **Split visitors screen:**
  - suggested equal shares, a live "not in any test" total, and 0% to leave a test out (it is paused);
  - a list of what confirming does, and a required confirmation tick.
- **Edit screen:** an "Other tests on these pages" panel, grouped into "can run together", "worth knowing" and "cannot run together", with the split if there is one.

## Reporting

- **Assigned and measured visitors** side by side, with what the difference means. The results table names the count the rate uses.
- **Together with "…" (paid):**
  - a 2×2 table for each header/footer partner **this test actually ran with**: a site-wide test (running, paused or finished) with visitors measured in both tests' valid periods (P22-2). A finished pair keeps its table, marked "(no longer running)". A site-wide test it never ran with gets no table, rather than an empty "0 of 0";
  - each table shows measured visitors, converting visitors, and the rate with a Wilson 95% range;
  - an interaction check (difference of differences, with a 95% interval) under these rules:
    - at least 100 visitors and 20 converting visitors per cell, otherwise "not enough reliable data", with what is missing;
    - "affect each other" only when the interval excludes zero **and** the size is at least 20% of the pooled baseline;
    - smaller but clear differences are reported as not mattering in practice.
  - **Fixed horizon:** the verdict is computed once, when every cell first meets the minimum, and kept until either test's measurement revision changes. Later data is shown but not re-tested.
  - **No combined winner.**
- **Why history is excluded:** the #21 measurement notices, unchanged.

- **Assigned and served counters (P22-3, all plans):** each experiment and arm now has its own option row (`rwgo_cnt_a:{key}:{arm}`, `rwgo_cnt_s:{key}:{arm}`, not autoloaded). Each is incremented by one atomic `INSERT … ON DUPLICATE KEY UPDATE`, so concurrent visitors no longer overwrite each other. Totals stored in the old options are kept and added on read. "Reset counts" clears both. Winners never used these counters.

## Migration and compatibility

- **No schema change.** New option keys only, plus a `layer` key in experiment configs.
- **Existing tests behave exactly as before.** Tests without a layer are unaffected. Legacy same-page pairs keep their old behaviour at runtime, but are flagged, and a confirmed split is needed before either can be re-activated. That is the explicit transition, and it starts a new epoch.
- **Downgrade to 0.5.15:**
  - layers are ignored, so same-page tests would overlap again (the old behaviour);
  - stacked page tests stand aside again under a header/footer split;
  - data is intact.

## Rollback

- Reinstall 0.5.15 (above).
- Alternatively, to turn stacking off without a downgrade: `add_filter( 'rwgo_stacking_allowed', '__return_false' );`. Layers keep exclusivity.

## Tests

- `RWGOStackingTest` (17):
  - layer maths, confirmation, revision and restart, a test in one layer only;
  - 2,000 returning visitors exactly at the 50/30/20 allocation, with zero in two tests;
  - 2,000 new visitors at 50/50 within 4 standard deviations, stable within a request;
  - fail-closed for a missing layer, read-only checks never assign;
  - release keeps other ranges, the slot is hidden from the public map;
  - every rule combination from both sides, plain-language messages;
  - suppression and delivery under a header/footer split, paid and unpaid;
  - delivery refused outside the layer allocation.
- Fix commit (Grok's 5u):
  - `RWGOStackingTest` adds `test_p22_1_unpaid_split_pauses_page_tests_from_config_alone`, which covers a request not yet marked by the site-wide test, delivery refused, paid stacking, a paused site-wide test and page-map-only tests;
  - it also adds `test_p22_2_cross_tabs_show_only_partners_that_ran_together_whatever_their_status`;
  - `RWGOCountersTest` (4): one atomic statement, legacy totals added, bounded names, no-database fallback.
  - Mutation-checked: removing the config rule fails the P22-1 test.
- `RWGOInteractionTest` (6): Wilson reference values, missing-data reporting, no interaction, a clear practical interaction, a clear but tiny one, and fixed-horizon checkpoints.
- #21's suites still pass (`RWGODeliveryIntegrityTest` 12, `RWGOMeasurementContractTest` 13).

## QA acceptance criteria (Grok)

1. **Combination matrix:** on staging, each rule row above, paid and unpaid. Activation is blocked or allowed as stated, the message is shown, and a blocked new test is saved **paused**.
2. **Stacked delivery:** with a header/footer split plus a page test, simulate 2,000 visitors.
   - Each test's split is within ±3%, and the cross-tab cells are within ±3% of what independence predicts.
   - Variant pages show the visitor's site-wide header and footer.
   - Page-test exposure and conversions are recorded (they were not in 0.5.15).
3. **Exclusivity:** two tests on one page split 50/50.
   - No visitor has exposure rows in both.
   - Returning visitors keep their test.
   - A legacy visitor holding an arm cookie for the other test is not credited (`outside_layer_allocation`).
4. **Reallocation:** change 50/50 to 70/30. Confirmation is required, both tests' `_rwgo_measurement_integrity.epoch` goes up, the Cloud snapshot `revision` changes, and earlier rows are excluded.
5. **Sample ratio:** check assigned against measured per arm for sample-ratio mismatch, under consent on and off.
6. **Cache:** variant pages under a theme split keep `private, no-store` and `Vary: Cookie`. LiteSpeed doesn't fragment on `rwgo_ab` layer keys.
7. **Reports:**
   - assigned and measured visitors are shown;
   - the cross-tab shows "not enough reliable data" below the minimums;
   - with seeded data above the minimums the verdict appears once and doesn't change on later reloads, until an epoch change.
8. **Untouched:** cart, checkout and account. No regressions for single tests.
