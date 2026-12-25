# WC21-6: WooCommerce server-side goals were never recorded (0.2.0 – 0.5.14)

Status: fixed in 0.5.15 (PR #21). Found by Grok's QA on 25 Dec 2026.

## Cause

`rwgo_boot()` runs on `plugins_loaded` at priority 20. Inside it, `RWGO_Plugin` added the WooCommerce goal registration as another `plugins_loaded` callback at **the same priority**. WordPress doesn't call a callback added to the priority it is currently running, so `RWGO_WooCommerce_Goals::register()` never ran, and `woocommerce_init` never attached the goal hooks.

## What was affected

| Goal type | Recorded by | Effect before 0.5.15 |
|---|---|---|
| Add to cart (`woocommerce_add_to_cart`) | server only (`handler_type: woocommerce`) | **never recorded** |
| Begin checkout (`woocommerce_before_checkout_form`) | server only | **never recorded** |
| Purchase (`woocommerce_thankyou`) | server only | **never recorded** |
| Clicks, forms, custom events | browser tracker | unaffected |

The browser tracker only handles `click` and `form_submit` handlers. Nothing else stores `goal_fired` events (the only listener is `RWGO_Event_Store`). So the loss was total for these three goal types; it was not partial or arm-dependent.

**Consequences for earlier results:**

- **Tests whose goals were all WooCommerce goals:** zero conversions on every arm. No leader is shown with zero conversions, so no false winner was declared, but the tests produced no result.
- **Tests that mixed WooCommerce goals with click or form goals:** their success metric silently excluded the WooCommerce part. The loss was the same on every arm, so it didn't bias one arm over another. But the test measured something other than what was configured. **A winner, or an automatic promotion, may have been decided without purchases.**
- **Site-wide tests with WooCommerce goals:** affected in the same way.

## Fix (0.5.15)

- **Registration:** `RWGO_WooCommerce_Goals::register()` is called directly during boot, and both it and `init()` are idempotent. If `woocommerce_init` has already fired, the hooks attach at once.
- **Attribution:** a server-side conversion is credited only when every condition holds:
  - the arm was **delivered** to this browser (the signed `rwgo_dlv` cookie);
  - the delivery is in the **current measurement epoch**;
  - the visitor has **measurement consent**;
  - no site-wide test is **suppressing** the arm's page.
- **Begin checkout on both checkouts (WC21-7):** the classic checkout fires `woocommerce_before_checkout_form`; the **Checkout block** never does. Begin checkout is now also counted on `template_redirect` when the checkout page is served (`is_checkout()`, cart not empty, not the order-received or order-pay endpoints). Both paths share the once-per-session marker, so a session counts once whichever checkout it uses. Before this fix, stores using the Checkout block would have recorded no begin-checkout conversions even with 0.5.15's registration fix.
- **Duplicates:** add to cart counts each add (`allow_multiple`, by design); begin checkout counts once per session; purchase counts once per order, even when the thank-you page reloads.
- **Markers only for recorded events (WC21-8):** the session and order markers are set only when the event was actually recorded. A refused attempt (no delivery, no consent, suppressed, old epoch) no longer blocks a later legitimate conversion in the same session or order. The order is saved only when its marker changes.
- **Exposure per epoch (E21-1):** an exposure's de-duplication id now includes the measurement epoch (from epoch 2; epoch 1 keeps the 0.5.14 id, so the upgrade day isn't double counted). A visitor re-delivered after a same-day restart gets a new exposure, so restart-day conversions are no longer counted against too few exposures.
- **Checkout and payment:** the handlers only read the cart and order, and write their own markers (`rwgo_begin_checkout_fired` in the session, `_rwgo_purchase_goals_fired` on the order). Nothing else changes.
- **Tests:**
  - `tests/Plugin/RWGOWooCommerceGoalsTest.php`: hooks registered once each; a regression guard against deferring to `plugins_loaded`; delivery, consent, epoch and suppression rules.
  - `tests/test-woocommerce-goal-events.php` (its own process): every event for delivered, undelivered, consent-refused, suppressed and old-epoch visitors, plus duplicates.

## Measurement policy (recommendation)

**No separate restart is needed.** 0.5.15 already starts every test's counted period at or after the upgrade:

- page tests with history restart on upgrade (O1, `exposure_undercount`);
- site-wide tests and any test without a record get an explicit record (S21-4): a restart when they have older history (`history_unverified`), or valid from the 0.5.15 assessment when all their data is newer;
- new tests start counting from creation.

So within the counted period, WooCommerce and other goals are measured together, and no counted period mixes "WooCommerce goals missing" with "WooCommerce goals recorded". Earlier data stays in the database and is excluded from winners, promotion and Cloud aggregates.

This holds with WC21-7 and E21-1 fixed (Grok's conditions, 5t).

**In the product:** an admin notice on Geo Optimise screens (`RWGO_WC_Goals_Notice`) lists tests that were **promoted before this site first ran 0.5.15** (`rwgo_wc_goals_recorded_since`, set on first admin load) and that had an add-to-cart, begin-checkout or purchase goal. It asks the admin to check each result. It shows only to `manage_options` users, links each test, and can be dismissed ("I have reviewed these", nonce-protected).

**Release notes and support:** customers who promoted the winner of a test with WooCommerce goals before 0.5.15 should review that decision, because it was made without add-to-cart, checkout or purchase conversions. Stores using the Checkout block should know that begin checkout is counted from 0.5.15 onwards.

## QA (Grok)

On isolated WordPress with WooCommerce, and on staging, using delivered, undelivered, consent-refused and suppressed visitors:

1. Add to cart twice gives 2 events. Begin checkout twice gives 1. Purchase, with a thank-you reload, gives 1.
2. All conversions are credited to the delivered arm. Undelivered, consent-refused and suppressed visitors give 0.
3. Checkout and payment complete normally, and the order and session carry only the markers above.
4. Exactly one callback per hook (`$wp_filter` inspection).
5. **Re-test (WC21-7, E21-1, WC21-8):**
   - Checkout block: begin checkout recorded once per session, and also once when classic and block are both visited.
   - Not recorded on order-received, order-pay or an empty cart.
   - A same-day epoch restart gives a re-delivered visitor a new exposure.
   - A consent-refused attempt followed by consent gives one begin checkout and one purchase.
   - The admin notice lists exactly the promoted tests with WooCommerce goals, and dismissal works.
