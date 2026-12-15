# EvolutionTranslate — AI Agent Takeover & Engineering Guide (`AGENTS.md`)

`EvolutionTranslate` is an AI-native, zero-SQL-hot-path WordPress semantic localization engine built as the sister plugin to `EvolutionCache` (`Evolution Suite` VI 2.0: Leica Silver & Pure Monochrome `V5`).

---

## 1. Visual Identity & UI Rules (Mandatory)

Whenever modifying `includes/Admin.php`, `includes/Assets/admin.{css,js}`, or `includes/FrontendSwitcher.php`, strictly follow **`vi-system/EVOLUTION_SUITE_VI_SYSTEM.md`** and **`vi-system/tokens.css`**:
- **Palette (`V5` Leica Silver & Pure Monochrome)**: `#F4F4F5` outer silver canvas, `#FFFFFF` cards, `#09090B` / `#18181B` obsidian ink & primary buttons (`17.1:1 AAA`), `6px` micro-signal dots (`#0284C7` ok / `#D97706` guarded / `#E11D48` error). Never flood buttons, KPI numbers, or table cells with saturated green or purple gradients.
- **Navigation & Studio**: `V2` Apple Segmented Pill Track (`focusgroup="tablist nomemory"`, `hidden="until-found"` panels) + `V3` Three-Column Bilingual & Media/PDF Override Studio (zero frontend iframes).
- **Frontend Switcher**: `V1` (`0px` sharp border, inline vector `24×16` SVG flags, uppercase `EN / FR / ES` code dropdown) by default; compatible with `[evolution_lang_switcher]` and `[language-switcher]`.

---

## 2. Remote AI Agent Full-Site Takeover Workflow (`/wp-json/evolutiontranslate/v1`)

Authenticate every request with header `X-EvolutionTranslate-Key: <48-char key from WP Admin -> EvoTranslate -> Tab 5>`.

1. **Inspect Site Status & Languages**:
   `GET /wp-json/evolutiontranslate/v1/status`
2. **Configure Brand Context & Protected Terms (Once per Site)**:
   `POST /wp-json/evolutiontranslate/v1/settings` with `{"brand_context": "...", "protected_terms": "BrandName\nModelPrefix"}`
3. **Optional Clean Import from Legacy TranslatePress**:
   `POST /wp-json/evolutiontranslate/v1/import-trp` with `{"mode": "human_only"}` (imports `status=2` human strings only; rejects `status=1` machine slop).
4. **Preferred Takeover & Incremental Loop (`v1.5.0+` Compact `/work` Protocol — Token Diet + Parallel Leases)**:
   - Claim a compact site-wide package of dirty-only, deduplicated items across all queued pages (including `scheduled_prefetch` future posts) and all target languages:
     `GET /wp-json/evolutiontranslate/v1/work?lang=all&max_items=300&lease=1` (also accepts `POST /work` and optional `post_ids=...`).
     - Server automatically runs `TranslationMemory::autofillMulti` first (saving zero-risk fills server-side), strips non-translatable tokens, emits filtered multi-language rules once (`rules`), assigns collision-safe short IDs (`id`, `s`, optional `c` when not `body`, optional `l` when subset of package `langs`, optional `tm` fuzzy hint), and holds a 10-minute exclusive lease so multiple parallel sub-agents get disjoint items. When clean, returns a tiny `{"ok":true,"items":[],"remaining_posts":0}`.
   - Submit translations without echoing source text or 40-char hashes:
     `POST /wp-json/evolutiontranslate/v1/work/submit` with `{"pkg": "<pkg_id>", "t": {"<short_id>": {"es": "...", "fr": "..."}}}` (pass `"urls": 1` if you also want the full `purged_urls` array for edge/Cloudflare invalidation; by default it returns compact `"purged": <count>`).
     - Server resolves IDs from the lease record, enforces 5D `Glossary::validateIntegrity()` per item (rejecting broken `<b1>`/`<a1>` without persisting), saves `status = 2`, recomputes coverage via `_evot_seg_index` (no HTTP refetch), marks queue rows done only when `total > 0 && dirty == 0`, compiles `O(1)` OPcache PHP snapshots once per language, purges `EvolutionCache`, and returns `purged` (or `purged_urls` when `"urls": 1`) + any `rejected` IDs/reasons. Loop until `items` is empty.
5. **Translate via Dual-Track Rules**:
   - **Track A (`ctx` = `title` | `meta_desc` | `jsonld`)**: Perform native buyer keyword **Transcreation** (`title <= 65` chars, `meta_desc <= 158` chars).
   - **Track B (`ctx` = `block` | `body` | `alt` | `attr` | `js_ui`)**: Translate with full page awareness. Preserve `<b1>...</b1>`, `<a1>...</a1>`, `<em1>...</em1>`, `<span1>...</span1>` pairs intact while reordering phrases naturally for target grammar, and keep `{count}`-style JS placeholders inside `js_ui` strings intact. Keep all SKUs, certifications, and phone numbers verbatim. If an item carries a `tm` hint, do a minimal edit rather than retranslating from scratch.
6. **Legacy / Single-Page Fallback (`GET /batches` & `POST /push`)**:
   - Use only when `/work` is unavailable (pre-v1.5.0 sites) or when passing custom `raw_html`/`source_html` for slow Elementor/CDN pages (`POST /batches`, `POST /recheck`). On v1.5.0+, both `GET /batches?lang=all&only_dirty=1&format=compact` and `POST /push` (`{"post_id":12,"format":"compact","t":{"<id>":{"es":"..."}}}`) support the compact wire format while remaining 100% backward compatible with legacy full-segment payloads.
7. **Zero-API-Key Incremental Auto-Check, Theme Watcher & Post-Upgrade Audit (`v1.4.0+`)**:
   - `GET /wp-json/evolutiontranslate/v1/queue/pending` — millisecond-fast heartbeat (zero DOM scan, also runs `<5ms` throttled theme PHP template fingerprint check for `reason='theme_changed'`, includes lowest-priority `scheduled_prefetch` future posts, and exposes `upgrade_audit` summary). If `pending_posts === 0`, exit silently with zero wasted LLM work; otherwise claim via `/work` + `/work/submit` (falling back to `/batches` + `/push` on pre-v1.5.0 sites) to drain the queue (which also silences the fallback email digest & closes the upgrade audit notice automatically).
   - `POST /wp-json/evolutiontranslate/v1/audit/run`, `GET /wp-json/evolutiontranslate/v1/audit/status`, `POST /wp-json/evolutiontranslate/v1/audit/tick` (advance running audit synchronously until `done`), & `POST /wp-json/evolutiontranslate/v1/audit/ignore-attr` — manage chunked site-wide missing-translation audits (Class A auto-enqueued + Class B target-lang-verified read-only `data-*` hints).
   - `POST /wp-json/evolutiontranslate/v1/snapshots/rebuild` — rebuild all (or per-`lang`) `O(1)` compiled PHP snapshots, invalidate OPcache, and purge `EvolutionCache`.
   - WP-CLI Mode B runner (`v1.5.0+`): `wp evot translate [--pages=N] [--concurrency=N] [--lang=codes]` runs the concurrent multi-language pipeline without HTTP tick time limits.

---

## 3. Theme & Plugin Developer Hooks (`v1.4.0+`)

- **Safe `data-*` & Link Rewriting**: Prefer `data-evot-text` / `data-evot-title` / `data-evot-desc` / `data-evot-label` / `data-evot-caption` (translated by default) and `data-evot-url` / `data-evot-href` (auto-prefixed with `/<lang>/`, bypass with `data-evot-no-rewrite="1"`). Extend via filters `evot_translatable_attrs` and `evot_url_attrs`.
- **Server-Side Modal/Drawer Templates**: Add `data-evot-translate="1"` to `<template>` elements so their inner HTML is semantically translated server-side before JS `cloneNode()`.
- **0-SQL Dynamic JS Dictionary**: Register strings with `evot_register_js_strings( 'group', array( 'Selected {count} items' ) )` (or filter `evot_js_strings`), translate via `GET /batches` + `POST /push` (`ctx='js_ui'`), and read client-side via `window.EVOT_T( 'Selected {count} items', { count: 3 } )` or PHP-side via `evot_t( '...' )`.
