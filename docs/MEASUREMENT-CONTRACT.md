# Geo Optimise measurement contract

**Status:** Phase 7 implemented (keys + exposure + manifest + stamp write + GTM pack + blueprint + winner policy + live GTM push)  
**Owner:** `reactwoo-geo-optimise`

## Purpose

When an agent (or editor) instruments a variant, measurement must use **logical** targets that stay aligned across Control and Variant B — even when Elementor physical element IDs differ. Exposure must be a first-class event so conversion rates have a real denominator.

## Phase 1 — stable element keys

### Attribute

```html
data-rwgo-element-key="hero.primary_cta"
```

Stamped on Elementor widgets and Gutenberg blocks that are Geo Optimise goals.

### Resolution

1. Explicit **Element key** control / `rwgoElementKey` block attribute when set.
2. Otherwise derive from UI goal type prefix + goal label slug, e.g. `cta.primary-hero-cta`.

Helper: `RWGO_Element_Key` (`includes/class-rwgo-element-key.php`).

### Event / GTM

Goal events and `rwgo_goal_fired` dataLayer pushes include:

| Field | Role |
|-------|------|
| `element_key` / `rwgo_element_key` | Logical target (new) |
| `goal_id` / `handler_id` | Existing physical binding (unchanged) |
| `element_fingerprint` | Strict-binding / defined stamp |

Existing goal_id + handler_id matching remains the source of truth for conversion storage. Element keys are additive for cross-variant identity, blueprints, and GTM.

## Phase 2 — exposure + tracking manifest

### Assignment vs exposure vs conversion

| Signal | Meaning | Storage |
|--------|---------|---------|
| Assignment | Cookie / bucket decision | Assignment cookie |
| Served (legacy) | Page view served a variant | WP option `rwgo_experiment_variant_served` |
| **Exposure** | Rendered experience counted once per session+day | `wp_rwgo_events` `event_type=experiment_exposure` |
| Conversion | Goal fired | `wp_rwgo_events` goal rows + `rwgo_goal_fired` |

Helper: `RWGO_Exposure::record()` from `RWGO_Runtime::maybe_record_variant_served()`. Dedupes via `event_instance_id` (`exp_*` hash of experiment+variant+session+UTC day).

The assignment cookie is the stable arm. Exposure and conversions count the experience that was actually delivered. A signed preview (`rwgo_preview` plus `rwgo_preview_nonce`) does not write that cookie and does not record either event. When the WordPress Consent API is active, statistics consent is required before those events are stored. A refused consent does not fall back to an IP and user-agent hash. Setup, preview, and rollback for the site-wide test are in `docs/SITEWIDE-AB.md`.

### Client dataLayer

On page load (sessionStorage-deduped), `rwgo-tracking.js` pushes `rwgo_experiment_exposure`.

### Tracking manifest

`RWGO_Tracking_Manifest::build()` (schema `1.0`) is attached to each experiment in the front-end config as `trackingManifest`, including `tracked_elements[].elementor_id` when known.

## Phase 3 — Atomic / Elementor write path (stamp from blueprint)

### Writer

`RWGA_Elementor_Document_Writer` patches existing `_elementor_data` nodes:

- Loads / saves Elementor JSON
- `patch_widget_settings` / `patch_many` by element id
- Measurement keys (`rwgo_*`) stored as **plain** strings (compatible with Advanced controls)
- Other Atomic V4 content props can use `{ $$type, value }` wrappers when the node is detected as V4

Does **not** invent full Atomic style systems when only patching — use Phase 5 for construction.

### Stamper

`RWGO_Measurement_Stamper`:

- `apply_tracked_elements` / `apply_manifest` — write keys onto widgets by `elementor_id`
- `sync_keys_source_to_target` — pair Control → Variant B widgets of the same `widgetType` in document order
- Runs automatically on `rwgo_post_duplicate_variant`
- Developer Tools: **Sync Control → Variant B keys**

### Atomic goal support

Supported Elementor widget list includes Atomic types (`e-button`, `e-form`, …). Defined-goal collection and render stamping unwrap typed `{ $$type, value }` settings when present.

## Phase 4 — Tracking preflight + GTM provision pack

### Preflight

`RWGO_Tracking_Preflight::run()` checks Control/Variant pages, goal+handler, element keys, tracking JS, and status.

Shown on Tracking Tools per-test cards.

### Provision pack (offline)

`RWGO_GTM_Provisioner::build_pack()` downloads JSON (`Download GTM pack`) containing:

- Preflight summary + tracking manifest
- Recommended DLV variables
- Triggers for `rwgo_goal_fired` and `rwgo_experiment_exposure`
- GA4 event tag blueprints with parameter maps
- Example dataLayer object

This is **agency offline provisioning** — not a live Google Tag Manager API push (OAuth / container write is a later phase).

## Phase 5 — Blueprint page construction

`RWGA_Elementor_Blueprint_Builder` turns `RWGA_Page_Blueprint` (e.g. `lead_generation_landing()`) into a full Elementor tree:

| Mode | Structure |
|------|-----------|
| `v3` | section → column → classic widgets |
| `atomic` | `e-flexbox` shells → `e-heading` / `e-paragraph` / `e-button` / `e-image` / … |

Interactive CTAs (`primary_cta`, `button`) receive plain `rwgo_*` measurement settings with semantic keys like `hero.primary_cta`.

`RWGO_Blueprint_Page_Writer::create_draft_page()` / `apply_to_post()` persist via `RWGA_Elementor_Document_Writer::write_document()`. Developer Tools: **Create page from blueprint**.

## Phase 6 — Winner policy + promotion automation

`RWGO_Winner_Policy` gates promotion readiness:

| Gate | Default |
|------|---------|
| Min sample per variant | 100 (assignments, or exposures when both sides have exposure rows) |
| Min total conversions | 10 |
| Two-proportion z-test | α = 0.05 |
| Leader | Control or Variant B |

Config: `$cfg['winner_policy']` + filters (`rwgo_winner_min_sample`, `rwgo_winner_min_conversions`, `rwgo_winner_alpha`, `rwgo_winner_use_exposures`, `rwgo_winner_policy_enforce`).

- `ready_to_promote` — Variant B leads and all gates pass.
- `enforce` (off by default) — Promote Winner blocks unless “Promote anyway”.
- `RWGO_Promotion_Automation` — optional auto-promote via `rwgo_auto_promote_when_ready` (default false) on `rwgo_winner_policy_evaluated`.

Rates in `RWGO_Winner_Service::analyze()` prefer exposure denominators when available.

## Phase 7 — Live GTM API push (React Cloud)

OAuth tokens stay on **react-cloud**. Geo Optimise never stores Google secrets.

| Piece | Role |
|-------|------|
| `integration=google_tag_manager` | Cloud OAuth scope `tagmanager.edit.containers` |
| `GET /geo-api/v1/google/gtm/status\|accounts\|containers\|workspaces` | Discover targets |
| `POST /geo-api/v1/google/gtm/provision` | Dry-run or create DLVs, custom-event triggers, optional GA4 tags in a **workspace** (no publish) |
| `RWGO_GTM_Live` + `RWGO_Cloud_Client` | Connect, pick account/container/workspace from cloud lists, optional measurement ID, Preview / Push per test |

Requires a valid Optimise license JWT (same Bearer used for other cloud geo routes).

## Measurement integrity (0.5.15, D1, all plans)

### Delivered, not assigned

An arm counts only when it was **delivered**: the page rendered is that arm's page, no site-wide test took over the request, and the visitor's existing assignment equals the rendered arm (`RWGO_Delivery`). Exposure, the "served" counter and the tracking config use delivered arms only. Conversions are credited only to the arm in the signed `rwgo_dlv` cookie **for the current measurement epoch**. Pages from a full-page cache report exposure through `POST rwgo/v1/exposure`, which the server checks with the same rules.

### Time and interval semantics

- **Storage:** `created_at_gmt` holds UTC, as `Y-m-d H:i:s`.
- **Snapshot:** times are ISO 8601 UTC (`2026-12-24T09:00:00Z`).
- **Intervals:** every interval is **half-open** `[start, end)`. An event at exactly `end` is outside it.
- **When an event counts:** its time is `>= valid_since` (when not null) and outside **every** unreliable period. Periods may be given as a list; consumers use their union.

### States

| `status` | Meaning | Eligible |
|---|---|---|
| `valid` | No overlap with a site-wide test. | yes |
| `partial` | Overlapping periods flagged in `unreliable_periods`. | yes, outside them |
| `restart` | Validity couldn't be established. A new epoch starts at `valid_since`. | yes, from `valid_since`. With no data yet, treat as insufficient data. |
| `unassessed` | The one-off assessment hasn't run on this site (`reason: assessment_pending`), **or** this experiment has no integrity record (`reason: missing_record`, S21-4). An assessed site does not make an experiment's history reliable. | **no** (fail closed) |
| `unknown` | The stored record is malformed. | **no** (fail closed) |

Any `schema` value other than `rwgo.measurement/v1`, or a missing block, is treated like `unknown`.

### Snapshot block (`rwgo.measurement/v1`)

Each `geo_optimise.experiments[]` row carries `measurement`. Schema: `docs/contracts/rwgo-measurement.v1.schema.json`. When `eligible` is true, `aggregates.by_variant` holds **valid-only** exposure and conversion counts. They come from the same filtered queries the local winner uses. `aggregates.provenance` records the source, filter, epoch, revision and `computed_at`.

**Consumers must not derive valid results from lifetime totals.** When `aggregates` is missing, or its `provenance.epoch` or `revision` doesn't match the block's, suppress recommendations, winners and automatic promotion for that experiment.

### Epochs and cache invalidation

- **Epoch:** `epoch` starts at 1 and increments on a restart, or when a new epoch is started (for example, an allocation change in RG-4). Data from earlier epochs never counts.
- **Revision:** `revision` changes whenever status, epoch, `valid_since` or the unreliable periods change. Invalidate cached recommendations when it does, and re-check before applying one generated earlier.
- **Delivery cookie:** entries carry the epoch they were delivered in. After an epoch change, a conversion is credited only once the visitor has been delivered again in the new epoch.

### Shared fixtures

`docs/contracts/measurement/` has one fixture per case: `valid`, `partial`, `restart`, `new-epoch`, `missing` (site unassessed), `missing-record` (assessed site, no record for the experiment) and `malformed`.

### Explicit records (S21-4)

Every experiment gets an explicit record. Nothing is assumed:

- **No events yet:** valid from now.
- **All events after the site assessment** (so recorded with 0.5.15 delivery-based, per-browser counting): valid from the assessment.
- **Any older event:** `restart` (`history_unverified`), counting from now.

Records are written when a test is created, when the site-wide test is saved, and by an hourly admin sweep. An existing record, malformed or not, is never overwritten. Each holds the stored input and the exact `measurement` block. `tests/Plugin/RWGOMeasurementContractTest.php` checks the code still produces them byte for byte.

## Not in this phase

- Auto-publish GTM containers
- Replacing physical goal/handler mapping with element-key-only matching

## Next

Scheduled winner evaluation refinements; optional container publish.
