# Changelog

All notable changes to **EvolutionTranslate** are documented in this file.

## [1.5.3] - 2026-12-17

### Fixed (Dashboard Stats Integrity)
- **Archive keys excluded from every page metric (`BundleStore`)**: `stats()` counted v1.5.3 archive negative coverage keys in `tracked_pages` and the `avg_coverage` denominator while skipping them in the numerator sum (and in `indexed_pages`/`guarded_pages`) — the Dashboard 平均完稿进度 ring would have been artificially depressed after the first archive scan (e.g. 100 pages at 100% + 50 archives at 100% would have displayed 66.7%). Negative keys are now skipped for ALL page metrics: the ring and per-language table stay page-scoped exactly as pre-v1.5.3, and archive telemetry lives in `ArchiveTranslator` / `GET /archives`.

### Added (Archive Translation & Indexation Channel)
- **Archive Channel Core (`ArchiveTranslator`, new class)**:
  - Opt-in `translate_archives` switch (default OFF — upgrading sites keep today's behavior exactly). Archives already RENDER translated today (the `/<lang>/` output buffer + `global.php` dictionary cover any segment translated elsewhere, e.g. post card titles); the missing piece was a scan entry for archive-only content. The channel scans the FULL rendered archive HTML via `DomExtractor::extractBundle( 0, $url, ..., write_coverage=false )` — term name, term description, archive template copy (hero/benefits/spec tables), Yoast/RankMath archive title/meta, JSON-LD — so whole-page extraction covers every archive string by design.
  - Dirty segments are translated through the shared `LlmClient::translateUnits` engine (integrity gate + repair + multi-lang chunking included) and persisted into the `post_id=0` global dictionary via `BundleStore::saveSegments()` with human-lock protection; rendering needs ZERO changes.
  - Per-archive indexability is tracked under NEGATIVE `coverage.php` keys — `-(term_id)` for term archives, a reserved `crc32` range beyond `-100000000` for CPT archives — skipped by `BundleStore::stats()` telemetry by design. A key that was never written means "never scanned" and stays gated even when `indexation_gate_pct` is 0 (stricter than `BundleStore::isIndexable()` on purpose).
  - Scope: public taxonomies (default, manual whitelist via `archive_taxonomies`; `post_format` & friends always blocked) + public CPT post-type archives. Author/date/search/404 are never archive-translation targets. The Admin whitelist textarea is PRE-FILLED with the auto-detected effective list (`ArchiveTranslator::editorWhitelistLines()` — stored list when materialized, auto-detected public taxonomies otherwise) so users edit from a concrete list instead of collecting slugs; the first save freezes the list and newly registered taxonomies then require a manual line.
  - Triggers: Admin Mode B one-click scan button (45 s budget per click, resumable via `remaining` counter), **the new unattended「自动全部翻译（后台推进）」button** (see below), `GET /archives` + `POST /archives/scan` REST endpoints (same 5-layer auth), `wp evot scan-archives [--lang=ja,ko] [--force]` (unbounded), and deferred `edited_term` / `created_term` rescan via a 30 s single cron event (never blocks term editing).
- **Unattended Auto Chain (`ArchiveTranslator`, `Rest`, `Admin`, `admin.js`)**:
  - New「自动全部翻译（后台推进）」card button: `POST /archives/scan {auto:1}` writes an `evot_archive_auto` marker, runs the first 35 s (`AUTO_FIRST_LEG_BUDGET`) `scanAll` leg immediately inside the HTTP request, then a WP-Cron single-event chain (`evot_archive_auto_tick`, 60 s apart, 120 s `AUTO_LEG_BUDGET` per cron leg) keeps advancing server-side until every archive passes the gate — closing the page or browser changes nothing.
  - Triple fuse against runaway LLM spend: 50-round cap, 6-hour wall-clock deadline, and a 30-minute stall guard when the shared translation queue lock is held by the post pipeline (the tick defers politely and re-arms instead of dying).
  - Lifecycle: duplicate starts are no-ops; `POST /archives/scan {cancel:1}` stops the chain and clears pending events (completed work is kept); `GET /archives` now returns the live `remaining` count plus the marker (`auto`) so the card polls progress every 12 s and shows「第 R 轮 · 剩余 M/N」with a stop button. Finished runs keep their final note visible until the next start.
- **SEO Gate Unlock for Scanned Archives (`SeoHead`)**:
  - `isCurrentRequestGated()` now resolves eligible archive views by their negative coverage key instead of unconditional `noindex`: never-scanned archives keep the strict `noindex, follow` gate (search/404/author/date still always gated), gate-passing archives unlock automatically across WP core / Rank Math / Yoast robots filters.
  - The hreflang matrix is archive-aware: the current view's per-target indexability reads `currentIndexableForLang()` (negative keys on archives, singular coverage otherwise), so gate-passing archives emit their hreflang cluster and gated ones never do.
  - Sitemap integration: `tagSitemapEntry()` now tags `term` entries (`_evot_id` + `_evot_tax`); `appendRankMathMultilangUrls()` (Rank Math + Yoast wire-compatible) injects localized `<url>` blocks for whitelisted, gate-passing term archives while `user`/unknown types remain strictly skipped; the standalone `/?evot_sitemap=1` sitemap emits archive URLs under the same gate.
- **Switcher Consistency (`FrontendSwitcher`)**: the language switcher's `rel="nofollow"` decision on archive views now reads the archive-aware `SeoHead::currentIndexableForLang()` instead of inheriting the homepage `postId=0` coverage.
- **Regression Coverage & Hardening (`SeoHead`, `ArchiveTranslator`, `Rest`, `Admin`, `admin.js`, `uninstall.php`)**:
  - Added Mode A (zero-API-key) compact archive endpoints `GET|POST /archives/work` + `POST /archives/submit` (5-layer auth, short IDs, TM/verbatim autofill, 5D integrity gate, once-per-lang snapshot compile).
  - Hardened archive SEO & lifecycle: fixed source-lang archive views never falling back to homepage `postId=0` for `hreflang`/`nofollow`, gated term sitemap injection strictly on `ArchiveTranslator::isEnabled()`, added Rank Math/Yoast term-level `noindex` detection (`SeoHead::isTermMarkedNoindex()`), capped HTTP `autoStart()` first leg to 35s (`AUTO_FIRST_LEG_BUDGET`) with Tab 5 auto-progress restoration in `admin.js`, grouped LLM archive units by exact missing-language subset with TM autofill & once-per-lang batch compile, prevented fake `0.0` coverage writes on total LLM failure (`gate=0` safety), prevented silent `archive_taxonomies` materialization when `translate_archives` is off, and cleaned archive cron hooks + `evot_archive_auto` on deactivation/uninstall.
  - Portable suite expanded to **970 assertions** (`tests/run-tests.php` Test 34 + `tests/v153-archives-hardening.php`).

## [1.5.2] - 2026-12-16

### Improved (Zero-Anxiety Queue Transparency & 301/302 Redirect Recognition)
- **Clean 301/302 Redirect Recognition in Audits (`DomExtractor`, `UpgradeAuditor`, `Admin`)**:
  - Added `DomExtractor::isDifferentRedirectTarget()` and updated `fetchInternalHtmlDetailed()` so legacy posts/pages configured with 301/302/307/308 redirects to a different URL or host return `source = 'redirected'` + `redirect_target` instead of logging false fetch failures.
  - `UpgradeAuditor::runTick()` tracks skipped redirected URLs under `redirected_count` / `redirected_urls` (never inflating `fetch_failed_count` or triggering yellow failure warnings); the Dashboard Audit Card displays skipped 301/302 pages inside a calm collapsed `<details>` list.
- **Transparent Pending Queue & Audit Change Breakdown (`QueueWorker`, `UpgradeAuditor`, `Admin`)**:
  - `QueueWorker::getPendingSummary()` now includes `post_modified`, `min_coverage`, `dirty_count`, `dirty_by_ctx`, and a zero-HTTP human-readable `change_summary` (derived from `_evot_seg_index` + compiled snapshots, e.g., `仅改了图片 alt（3 段）` vs `新发布待译` vs `定时发布预翻（未上线）`).
  - Added a V5 monochrome **「当前待补翻队列明细（变更透明溯源）」** card to the Dashboard Overview (shown whenever pending items exist) plus a **变动详情 / 最后修改** column on Audit Class-A rows so site owners instantly see why any post entered the queue.
  - Expanded portable regression suite (`tests/v152-ux.php`) to **814 assertions**.

## [1.5.1] - 2026-12-15

### Fixed & Hardened (Post-v1.5.0 Deep Audit Hotfix — P0/P1/P2)
- **Scheduled Publish Handoff & In-Flight Race (`QueueWorker`, `WorkPackages`, `DomExtractor`)**:
  - **P0-1**: On `future -> publish`, `QueueWorker::onTransitionPostStatus()` clears `_evot_prefetch_hash` / `_evot_content_hash`, bypasses `recalcPostCoverageLocal()`, unconditionally enqueues all active target languages with `reason = 'publish'`, and prevents immediate `save_post:99` ("Publish immediately") from overwriting queued rows with fake 100% local coverage.
  - **P1-9**: `WorkPackages::commit()` checks real-time `get_post_status()` before trusting a partial `local_scheduled` index: if a `future` post published while a `/work` package was in flight, segments/snapshots are still persisted, `coverage.php` is NOT written, and the published queue row stays `pending`.
  - **P1-10**: Full-page non-partial renders (`loopback`/`public`) now persist `_evot_last_total_segments` inside `DomExtractor::storeSegIndex()` (and backfill in `WorkPackages::commit()`), ensuring pages translated solely via `/work` + `/work/submit` retain baseline drop protection.
- **Explicit `retranslate` / `retranslate_all` Protection & Deduplication (`QueueWorker`, `WorkPackages`, `Rest`, `Pipeline`)**:
  - **P0-2**: `QueueWorker::markPostLangDone($post_id, $lang, $allowRetranslate = false)` guards `AND reason NOT IN ('retranslate', 'retranslate_all')` by default, and `QueueWorker::getPendingSummary()` exposes per-language `reasons_by_lang` alongside `reason`.
  - `/work`, `/batches`, and `/recheck` never auto-complete `retranslate` / `retranslate_all` rows when `dirty_count === 0`. `WorkPackages::claim()` supports sequential multi-package `retranslate_all` via versioned `_evot_rt_progress` post meta, resets `rt_partial` across multi-pass claims, and cleanly marks 100%-locked `retranslate` pages done.
  - **P1-8**: `Pipeline::processBatch()` deduplicates shared `(lang, seg_hash)` across normal and retranslate rows (single LLM call, unified merged-`force` DB upsert, isolated per-row errors).
- **Human-Lock Integrity, Translation Memory & `{placeholder}` Validation (`BundleStore`, `TranslationMemory`, `Glossary`, `WorkPackages`)**:
  - **P0-3**: `BundleStore::saveSegments()` now ALWAYS protects existing `status >= 2` human-locked rows in both the pre-check and `ON DUPLICATE KEY UPDATE` SQL whenever `$forceOverwriteLocked === false` (even when incoming `$rowStat === 2`), while still allowing brand-new inserts, `status = 1 -> 2` upgrades, and `force = true` overwrites. Mode A TM autofills now save with `status = 1, force = false`, and `compactPush()` strictly forwards `force_overwrite`.
  - **P1-1**: `TranslationMemory::fetchDonors()` eliminates global `LIMIT` starvation using batched `IN+LIMIT` + iterative peeling of saturated skeletons + bounded per-skeleton fallback (pure MySQL 5.7+ / MariaDB 10.3+ SQL, zero window functions).
  - **P1-2 & P1-11**: `TranslationMemory::countToken()` and `substitute()` split by `PROTECT_RE` first (never touching `<b1>`, `</a1>`, or `{var1}`) and enforce strict compound boundaries (refusing `10-20`, `2025/2026`, `v1:a`, `A_1`, `10.5.2`); `Glossary::validateIntegrity()` now enforces exact `{placeholder}` multiplicity for JS/template tokens.
  - **P2**: Added fail-open `tm_indexed` row count + `evot_tm` size in `BundleStore::stats()` and CJK character bigrams in `TranslationMemory::wordSet()` for accurate Chinese/Japanese/Korean fuzzy hints.
- **Mode A `/work` Concurrency, Multi-Pass Claims & Admin Queue UX (`WorkPackages`, `Rest`, `Admin`, `admin.js`)**:
  - **P0-4**: `WorkPackages::claim()` runs a bounded multi-pass scan/autofill loop (`MAX_CLAIM_PASSES = 3`, `MAX_CLAIM_SCAN_POSTS = 30`) and always returns `'more' => true` whenever unscanned queued posts remain with empty `items`.
  - **P1-3**: Scoped `GET_LOCK` to DB identity (`evot_wl_<sha1[0..24]>`), returned retryable HTTP `503` + `Retry-After: 2` (`evot_work_busy`) on explicit lock contention, acquired lock before `loadRecord()` in `submit()` to atomically block concurrent duplicate submits, and eliminated unlocked `evot_work_leases` mutations.
  - **P1-4 & P2**: Removed hardcoded `{ limit: 1 }` from Admin continuous queue buttons (`POST /queue/run` `{}` delegates to concurrent `Pipeline::run()`), clarified `queue_batch_size` copy, switched Admin Bar count to `QueueWorker::countPublishedPendingPosts()`, fixed array `lang`/`langs` parsing with zero PHP warnings, and standardized HTTP `422` `all_rejected`.
- **Mode B LLM Truncation Split, Loopback HTTPS & Operational Hygiene (`LlmClient`, `Pipeline`, `Notifier`, `QueueWorker`, `Cli`)**:
  - **P1-5**: Set `'verifyname' => $verify` alongside `'verify'` in `LlmClient::sendHttpBatch()` for loopback HTTPS.
  - **P1-6**: Scaled multi-language chunk budgets inversely with language count and tighter ceilings for 8192-output models (`deepseek-chat`, `anthropic`), exposed `'truncated' => bool` in `parseResponse()` (OpenAI/Anthropic/Gemini), and automatically split truncated chunks in half for recursive retry.
  - **P1-7**: Pushed `$excludePostIds` into SQL `AND post_id NOT IN (...)` in `Pipeline::claimBatch()` / `peekNextPublishedPosts()` so failed posts never starve subsequent batches.
  - **P2**: Excluded `scheduled_prefetch` from `Notifier` untranslated alert emails and upgraded digest/audit prompts to `/work` + `/work/submit`; wired `CURLOPT_CONNECTTIMEOUT` in `LlmClient::sendSingle()` and skipped final-wave backoff sleep; returned direct failed bundles in `Pipeline::fetchPages()` without triggering `buildLocalPostHtml()`; made `Cli::translate()` exit non-zero via `WP_CLI::error()` when `--lang` has zero active languages.
  - Expanded zero-dependency portable regression suite from 703 to **799 passing assertions** (`tests/v151-mem.php`, `tests/v151-api.php`, `tests/v151-eng.php`).

## [1.5.0] - 2026-12-15

### Added & Improved (Token Diet, Multi-Language Concurrency, Translation Memory & Scheduled Pre-Translation)
- **Compact Mode A `/work` & `/work/submit` Protocol (`WorkPackages`, `Rest`, `DomExtractor`, `Admin`)**:
  - Added `GET|POST /wp-json/evolutiontranslate/v1/work` and `POST /wp-json/evolutiontranslate/v1/work/submit` (all behind the 5-layer REST auth guard) plus `format=compact` on `GET /batches` and `POST /push` (100% backward compatible with legacy `/batches` & `/push`).
  - Site-wide deduplication of dirty segments across queued pages (including shared headers/footers) and target languages, compact 8-char collision-safe short IDs, zero source/hash echoing on submit, 128-bit package IDs with 10-minute exclusive leases for parallel AI sub-agents, per-item 5D `Glossary::validateIntegrity()` validation (never persisting broken `<b1>`/`<a1>` tags), and instant coverage recomputation from `_evot_seg_index` (tagged with `_evot_seg_index_source` to block partial-index coverage writes) with once-per-language snapshot compilation and per-page cache purge.
  - Updated WP Admin Tab 5 one-click AI takeover & incremental patrol prompts to prefer `/queue/pending -> /work -> /work/submit` with optional parallel sub-agents and legacy `/batches` fallback.
- **Mode B Concurrent Multi-Language Pipeline (`Pipeline`, `LlmClient`, `QueueWorker`, `Options`, `Cli`)**:
  - Split `LlmClient` request building and response parsing (`buildRequest` / `parseResponse`) to dispatch concurrent HTTP & LLM waves via `WpOrg\Requests\Requests::request_multiple` (preserving SSRF host checks and `follow_redirects=false` on LLM requests) with adaptive concurrency halving and deadline-aware backoff on HTTP 429/5xx.
  - Replaced fixed 25-segment single-language serial calls with character-budget (~6,000 chars / max 40 segments) multi-language requests (`{"1":{"es":"..","fr":".."}}`), static prefix-cache-friendly system prompts (page context moved to user messages), per-language targeted integrity repair, cross-page segment deduplication, per-post segment attribution, once-per-language snapshot compilation, and `tick_time_budget` partial persistence so timeouts never waste paid tokens.
  - Added configurable Tab 5 & `Options` pipeline controls (`pipeline_pages`, `fetch_concurrency`, `llm_concurrency`, `multi_lang_requests`, `prefetch_scheduled`, `tick_time_budget`) and WP-CLI `wp evot translate [--pages=N] [--concurrency=N] [--lang=codes]`.
- **Context-Filtered Prompt Rules & Zero-Risk Translation Memory (`Glossary`, `TranslationMemory`, `BundleStore`)**:
  - Added `$relevantText` filtering to `Glossary::buildPromptRules()` (byte-identical when empty) and deterministic `Glossary::buildMultiLangPromptRules()` emitting shared rules once followed by compact `[lang]` blocks with only relevant protected terms and glossary pairs.
  - Added `TranslationMemory` (`autofill` / `autofillMulti` / resumable `backfill`) backed by indexed `{prefix}evot_tm` skeleton table: zero-risk autofill for non-translatable tokens and number/SKU skeleton reuse (with CLDR plural safety, donor status preservation, and mandatory `Glossary::validateIntegrity()` check) plus same-post fuzzy `hints` for minimal-edit LLM prompting.
- **Scheduled-Post Pre-Translation (`QueueWorker`, `Pipeline`, `WorkPackages`)**:
  - Scheduled posts (`post_status = 'future'`) in `auto_translate_types` enqueue with lowest-priority `scheduled_prefetch` reason, appear in `QueueWorker::getPendingSummary()` without ghost pruning, translate from locally rendered HTML with `write_coverage = false`, and hand off cleanly on publish. Drafts are never pre-translated.
- **Uninstall & Regression Suite (`uninstall.php`, `tests/`)**:
  - Added cleanup for `{prefix}evot_tm`, `evot_tm_backfill_cursor`, `evot_work_leases`, `evot_work_lease_*` options, and `_evot_*` post meta (`_evot_seg_index*`, `_evot_prefetch_hash`) on explicit `wipe_on_uninstall`.
  - Expanded zero-dependency portable regression suite from 530 to **703 passing assertions** (`tests/v150-memory.php`, `tests/v150-api.php`, `tests/v150-engine.php`).

## [1.4.5] - 2026-12-15

### Added & Hardened (Yoast SEO Sitemap Integration & Production Hardening — PR #1 by `@dcwml`)
- **Native Yoast SEO XML Sitemap Injection (`SeoHead`)**:
  - Registered `SeoHead::tagSitemapEntry()` & `SeoHead::appendRankMathMultilangUrls()` on Yoast's `wpseo_sitemap_entry` and `wpseo_sitemap_url` filters (shared wire contract with Rank Math, strictly filtered by the 95% Indexation Gate and excluded CPTs), while keeping `filterRankMathSitemapEntry()` as a backward-compatible alias.
  - Suppressed the standalone `/?evot_sitemap=1` `robots.txt` fallback line when Yoast SEO (`WPSEO_VERSION`) is active.
  - Added `wpseo_opengraph_url` localization alongside `wpseo_canonical` and `wpseo_locale`.
- **Yoast Sitemap Production Hardening (`SeoHead`, `CacheBridge`, `Admin`)**:
  - Preserved W3C ISO-8601 `<lastmod>` dates already formatted in `$output` (and normalized raw MySQL space-separated `$url['mod']` fallback timestamps to UTC ISO-8601) so Yoast multilingual `<url>` entries never trigger Google Search Console `Invalid date` warnings.
  - Added unified `SeoHead::isPostMarkedNoindex()` checking both Rank Math `rank_math_robots` and Yoast `_yoast_wpseo_meta-robots-noindex = '1'` across `hreflang`, Rank Math/Yoast sitemaps, and the standalone `/?evot_sitemap=1` fallback; guarded empty suppressed `<url>` outputs.
  - Synced `WPSEO_Sitemaps_Cache` fail-open (`method_exists` + `try/catch`) across both `CacheBridge::purgePost()` (independent of `cache_synergy`) and `CacheBridge::flushAll()` / `purgeAll()` (without duplicate `clear()` calls).
  - Updated WP Admin Tab 4 Sitemap label to reflect Rank Math / Yoast SEO support and expanded portable test suite to **530 assertions**.

## [1.4.4] - 2026-12-12

### Fixed & Improved (Deep Reliability Audit, Concurrency Hardening & Performance)
- **Explicit Fetch Diagnostics & Zero Fake `0%` Coverage (`DomExtractor`, `Rest`, `QueueWorker`, `UpgradeAuditor`)**:
  - `DomExtractor::extractBundle()` and `lang_status[lang]` expose `fetch_ok` (now strictly `$fetchOk && $total > 0 && ! $suspiciousDrop`), `fetch_source` (`raw_html` | `loopback` | `public` | `local_fallback` | `failed`), `fetch_http_code`, `fetch_error`, `stale`, `stored_coverage_pct`, `total_segments`, and `translated_segments`.
  - When fetch yields `0` segments (or homepage fetch fails with registered `js_ui` strings), `coverage_pct` returns `null` (NEVER fabricating `0%`), `stale = true`, and `indexable` preserves the existing stored gate truth.
  - `QueueWorker::processTick()` checks `fetch_ok` before marking `already_100pct` or spending LLM tokens on a `local_fallback` stub; queue completion across `POST /push`, `POST /recheck`, and `processTick()` now strictly requires `fetch_ok && total > 0 && dirty_count === 0` (eliminating `indexation_gate_pct = 0` and 95%+ tail-dropping bugs).
- **Strictly Read-Only `/batches`, Pagination & Deterministic `POST /recheck` (`DomExtractor`, `Rest`, `UpgradeAuditor`)**:
  - `GET / POST /batches` defaults to `recheck=0` (read-only), supports `page` / `offset` / `post_ids` (paginated with `has_more`/`next_offset`) / `post_type` / `queue_first` pagination (`total_posts`, `has_more`, `next_offset`), fixes string boolean query parsing (`only_dirty=false`, `recheck=false`), honors JSON `include_js` (virtual `js_ui` bundles and pure `js_ui` `POST /push` expose `fetch_ok: true`, `fetch_source: 'js_registry'`), and exposes `reason` (`fetch_failed` | `window_clean_has_more` | `no_dirty`) + `failed_posts`.
  - Added `POST /wp-json/evolutiontranslate/v1/recheck` (`{post_id, lang?, raw_html?|source_html?, force?}`) with `force: true` to intentionally update `_evot_last_total_segments` after legitimate >50% page trims; `POST /push` now validates and rejects unknown `lang`, `lang === source_lang`, or empty `segments` with HTTP 400 and resolves static homepage `post_id = 0` cleanly.
  - `UpgradeAuditor` preserves `suspicious_drop` protection on internally fetched HTML, records `fetch_failed_count` & `failed_urls`, dynamically scales/renews its lock TTL against `fetch_timeout`, prevents sync-mode lock spin, and keeps blog-home (`post_id = 0`) findings open until 100% translated (even when `indexation_gate_pct = 0` or partial >=95%).
- **Two-Tier Fetch Identity Verification & Elementor / Save-Hook Protection (`DomExtractor`, `QueueWorker`, `Options`)**:
  - `DomExtractor::verifyFetchedIdentity()` rejects `error404`, Cloudflare challenge pages, and `wp-login.php` walls on BOTH loopback and public tiers, ignores fake `<body>` tags inside `<head>` `<script>`/comments, normalizes percent-encoded UTF-8 & subdirectory paths, and trusts explicit `postid-N` / `page-id-N` body classes even when Rank Math/Yoast sets a custom same-host canonical; added 3s loopback connect timeout and 5-min negative cache (`evot_loopback_down`).
  - `DomExtractor::recalcPostCoverageLocal()` skips Elementor builder pages and large full-page baselines so saves never clobber `_evot_last_total_segments` or `coverage.php`, while `buildLocalPostHtml()` reads Yoast & AIOSEO meta (skipping unresolved `%%var%%`/`#var` templates); `QueueWorker` hooks `elementor/document/after_save`, avoids false-clean suppression on `post_excerpt`-only edits, and fingerprints `post_excerpt`, Yoast/AIOSEO meta, `_elementor_data`, and filterable `evot_post_fingerprint_meta_keys`.
- **DOM Parser, Router, SEO, Security & Concurrency Hardening (`DomExtractor`, `Router`, `BundleStore`, `SeoHead`, `FormBridge`, `FrontendSwitcher`, `Rest`, `Options`, `Admin`, `admin.js`, `CacheBridge`, `uninstall.php`)**:
  - Fixed `$noTransStack` leak on both unclosed child tags and HTML5 implicitly-closed tags (`<p data-no-translate>` followed by `<p>`/`<div>`) inside `data-no-translate` / `.notranslate` / `.evot-switcher`, guarded compound blocks inside `data-no-translate`/`<pre>`/`<code>`/`<svg>`, fixed `<body` lookup skipping `<head>` `<script>`/`<style>`, switched image/PDF overrides to backreference-safe `preg_replace_callback()` covering `data-src`/`data-lazy-src`, and hardened JSON-LD encoding with `JSON_HEX_TAG` + `BreadcrumbList` `ListItem.item.name` support.
  - Fixed `Router::urlForLang()` to strip ONLY active `target_langs` (never stripping `/it/`, `/id/`, `/de/` when inactive), fixed `filterCanonicalRedirect()` 301 loops on `?utm_source=`/`?fbclid=`, and added full subdirectory install + query-param preservation support.
  - Protected `coverage.php` with `flock(LOCK_EX)` + in-lock disk reload & OPcache invalidation, invalidated OPcache in `flushCompiledSnapshots()`, switched segment/queue/media/TRP writes to atomic `INSERT ... ON DUPLICATE KEY UPDATE` using `wpdb::prepare()`-safe `LEFT(source_text, 6) = '[hash:'` (eliminating unescaped `%` in `LIKE '[hash:%'`), unified `global.php` as single authoritative snapshot (paginated without 100k cap), and recompiled per-post `media-{pid}.php` in both `rebuildSnapshots()` and `POST /snapshots/compile` (`Rest::postCompileSnapshots()`).
  - Fixed Admin Tab 4 missing `seo_translate_meta` checkbox, unchecked `target_langs`/`auto_translate_types` persistence, form-submit rollback snapshots, plain-text `&` preservation (`H&M`), `fetch_timeout` & `trust_cloudflare_ip` UI controls, `Rest::clientIp()` anti-spoofing default (`trust_cloudflare_ip = 0`), Arabic RTL CSS on `noindex` pages, Yoast `wpseo_locale`, same-origin `_evot_url` validation in `FormBridge`, `rel="nofollow"` in Switcher V2/V5, Cloudflare `purgeAll` in `CacheBridge::flushAll()`, Studio `coverage_pct: null` / `fetch_ok: false` diagnostics, clipboard fallback, and `evot_queue_lock` cleanup in `uninstall.php`.
- **Throughput & Durability Optimizations (O1–O4)**:
  - `POST /push` batches DB writes, compiles `global.php` once per language, and caches fetched HTML per `post_id` across languages (plus shared top-level `raw_html`).
  - `QueueWorker::processTick()` reuses fetched HTML for post-translation recheck (0 redundant HTTP calls) and persists LLM chunks incrementally (updating `coverage.php` immediately even on partial chunk failure) so later timeouts never discard earlier paid translations; `LlmClient` falls back to dropping `response_format` on HTTP 400.
  - Expanded portable test suite (with strict `wpdb::prepare()` unescaped-`%` & placeholder-count validation) to **519 assertions**.

## [1.4.3] - 2026-12-10

### Improved
- **Auto-Silent 2s Audit Poller (`Admin`, `admin.js`)**: Opening the Dashboard while a post-upgrade or manual audit is `running` now automatically polls `POST /audit/tick` every 2 seconds until completion (with pause/resume toggle), eliminating manual clicks on cached/Cloudflare sites.
- **Collapsible Neutral Class-B Hints & `has_b_hints` (`UpgradeAuditor`, `Admin`)**: Added `has_b_hints` to audit summary telemetry, switched Dashboard Class-B hints into a collapsed-by-default `<details>` developer note panel, displayed a clean green **「全站无未译内容」** badge when `class_a_pages === 0`, and archived cleared Class-A items into `resolved_history`.

## [1.4.2] - 2026-12-10

### Improved (UX Polish & False-Positive Elimination)
- **Zero Premature Copy & Browser-Assisted Audit Completion (`Rest`, `Admin`, `admin.js`)**:
  - Disabled the "Copy AI Agent Takeover Prompt" button while site-wide audit is `running`, showing `全站扫描中 (X/Y)，完成后生成完整接管指令`, and added a foreground browser AJAX poller (`POST /wp-json/evolutiontranslate/v1/audit/tick`) so sites behind Cloudflare or aggressive page caching never stall waiting for WP-Cron.
  - Added full `GET /batches?lang=all&only_dirty=1` support returning cross-language `dirty_hashes_union` and per-language `missing_by_lang` so AI agents pull all missing tails across every target language in one pass.
- **Class-B `data-*` False-Positive Elimination & 1-Click Ignore (`DomExtractor`, `UpgradeAuditor`, `Options`, `Rest`, `Admin`, `admin.js`)**:
  - Expanded built-in technical ignore rules with `data-item-title` and prefix ignores `data-select-*` & `data-prefill-*` (alongside `data-ari-sizes`, `data-sizes`, `data-search`, `data-filter`, `data-keywords`).
  - Added lazy target-language secondary verification: candidate Class-B attributes whose English value is already replaced on the target-language rendered page (e.g. `data-sw-name`) are automatically recognized as localized and suppressed.
  - Added per-row **「忽略此属性名」** button (`POST /audit/ignore-attr`, persisted in `ignored_data_attrs`), and changed `has_issues` / red alerts to trigger strictly on untranslated Class-A pages (never red-flagging read-only Class-B hints).
- **One-Shot Takeover Prompt Upgrade (`Admin`, `AGENTS.md`, Skill)**: Updated Mode A takeover prompts to first ensure `GET /audit/status` reaches `done` (advancing via `POST /audit/tick` if still `running`), then pull all missing segments across all languages via `GET /batches?lang=all&only_dirty=1`.
- **Clean Zero-State on Auto-Repair (`UpgradeAuditor`, `Admin`)**: Fixed contradictory UI where resolved audits (`resolved_at > 0`) still displayed stale Class-A pending tables; `markAutoRepairedIfClean()` now clears `findings_a`, `class_a_pages`, and `class_a_dirty_segments` while recording `resolved_pages`, and the dashboard strictly hides the Class-A table once resolved.

## [1.4.1] - 2026-12-10

### Fixed & Improved
- **Reduced Class-B Audit False Positives (`DomExtractor`)**: Added `data-ari-sizes` (alongside `data-sizes`), CSS media-query size patterns (`/(?:max|min)-width\s*:.*?(?:vw|px)\b/i`), and hidden frontend search-index attributes (`data-search`, `data-filter`, `data-keywords`) to `DomExtractor::detectSuspiciousDataAttrs()` ignore rules so post-upgrade audits never flag non-visible responsive-image or search-index attributes.

## [1.4.0] - 2026-12-10

### Added & Improved
- **Safe `data-*` Attribute Whitelist, Attribute URL Rewriting & `<template>` Opt-In (`DomExtractor`, `Options`, `Admin`)**:
  - Natively extracts and translates explicit `data-evot-text`, `data-evot-title`, `data-evot-desc`, `data-evot-label`, and `data-evot-caption` attributes, with an `evot_translatable_attrs` filter and Tab 4 opt-in checkboxes for common generic attributes (`data-title`, `data-desc`, `data-tooltip`, `data-caption`, `data-label`, `data-spec`, `title` — all off by default while hard-blocking technical attrs like `data-id`, `data-slug`, `data-sku`, `data-json`).
  - Automatically prefixes internal links inside `data-evot-url`, `data-evot-href` (and `evot_url_attrs` filter) with the active `/<lang>/` prefix via `Router::urlForLang()` (honoring `data-evot-no-rewrite`).
  - Supports `<template data-evot-translate="1">` for zero-JS-dictionary server-side modal/drawer localization while keeping ordinary `<template>` tags 100% untouched.
- **0-SQL Frontend JS Dictionary Bridge (`FormBridge`, `DomExtractor`, `Rest`, `evolution-translate.php`)**:
  - Added global helpers `evot_register_js_strings( $group, $strings )`, `evot_t( $text, $lang )`, and `evot_js_strings` filter so dynamic JS UIs (drawers, modals, filters) enter the same semantic translation lifecycle (`ctx = 'js_ui'`) and compile into `O(1)` OPcache snapshots.
  - Emits XSS-safe `window.EVOT_DICT` (`JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`) and ~10-line `window.EVOT_T(str, vars)` with `{placeholder}` interpolation in `<head>` (0 SQL, 0 AJAX, 0 MutationObserver).
- **Theme PHP Template Change Fingerprint Watcher (`QueueWorker`, `Rest`)**:
  - Ultra-fast (`<5ms`) mtime+size SHA-1 fingerprint of active theme/child-theme PHP templates (`header/footer/page/single/archive/inc/*.php`); upon template edits, enqueues Homepage + 1 representative URL per public post type (`reason = 'theme_changed'`) for Mode A / Mode B pickup.
- **Post-Upgrade Asynchronous Chunked Site-Wide Auditor & 4-Channel Alerts (`UpgradeAuditor`, `Notifier`, `Admin`, `Rest`, `Cli`)**:
  - On real plugin version upgrades (never on fresh installs), writes cursor state and schedules a non-blocking `+10s` async WP-Cron tick (`evot_upgrade_audit_tick`, 60s transient lock, `<= 8` URLs & `<= 8s` per batch, `+15s` continuation).
  - Separates **Class A (Auto-Repairable missing segments / `<95%` pages -> auto-enqueued with `reason = 'upgrade_audit'`)** from **Class B (Read-only heuristic hints for unwhitelisted prose-like `data-*` attributes)**.
  - 4-channel notification upon completion: V5 Leica-Silver WP Admin top notice & Admin Bar indicator, 1 version-deduplicated email via `Notifier::sendUpgradeAuditEmail()` (silent when 0 issues, zero plaintext API keys), REST `/status` & `/queue/pending` `upgrade_audit` summary, and automatic Mode B closure.
- **Operations APIs & WP-CLI (`BundleStore`, `Rest`, `Cli`)**:
  - Added `POST /wp-json/evolutiontranslate/v1/snapshots/rebuild` (optional `lang`), `POST /audit/run`, `GET /audit/status`, and WP-CLI `wp evot audit [--full] [--notify]` & `wp evot rebuild-snapshots [--lang=<code>]`.

## [1.3.0] - 2026-12-09

### Security Hardening (Open-Source Red-Team Audit)
- **Eliminated Reflective DOM XSS Risk (`FrontendSwitcher`)**: Replaced `innerHTML` string concatenation in the optional browser-language suggestion micro-bar with pure DOM node creation (`createElement` + `textContent` + protocol-checked `href`) and strict `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT` encoding.
- **5-Layer REST API Defense & Anti-Brute-Force (`Rest`, `Options`, `Admin`)**:
  - Added sliding-window IP brute-force rate limiting on `X-EvolutionTranslate-Key` authentication (15 failed attempts in 10 minutes → `HTTP 429` 15-minute lockout; resets on valid auth).
  - Added an explicit **「允许外部密钥远程接管」(`remote_api_enabled`)** toggle in Tab 5 (pure Mode B users can disable external key access completely) and an optional **IPv4/IPv6/CIDR Allowlist (`remote_api_ip_allowlist`)**.
  - Added `Cache-Control: no-store, no-cache, must-revalidate, private`, `X-Content-Type-Options: nosniff`, and `X-Robots-Tag: noindex, nofollow` headers to all `/wp-json/evolutiontranslate/v1/*` responses via `rest_post_dispatch`.
- **Same-Origin SSRF Lock (`DomExtractor`)**: Enforced `DomExtractor::isSameOriginUrl()` on `fetchSourceHtml()` so internal extraction strictly fetches this WordPress site's own host, with `redirection => 2`.
- **Snapshot Directory & File Hardening (`BundleStore`)**: Injected `defined( 'ABSPATH' ) || exit;` into every compiled PHP snapshot and auto-created protective `.htaccess` and `web.config` deny rules in `wp-content/cache/evolution-translate/`.
- **Defense-in-Depth Validation (`BundleStore`, `MigratorTrp`, `Notifier`)**: Restricted media/PDF override targets strictly to `http(s)://` or site-relative `/path` URLs, enforced `/^[A-Za-z0-9_]+$/` table-name whitelisting in `MigratorTrp`, and stripped CRLF control characters from email subjects in `Notifier::deliverMail()`.

## [1.2.0] - 2026-12-09

### Added & Improved
- **Mode B Pure-API Semantic Translation Engine 2.0 (`LlmClient`, `Glossary`, `Options`, `QueueWorker`, `Rest`, `Admin`, `admin.js`)**:
  - **Short Numeric Index Protocol**: Sends compact `"1".."25"` indices instead of 40-char SHA-1 hashes and maps back locally, cutting ~30% token overhead and eliminating hash transcription misses.
  - **5-Dimensional Integrity Gate + Targeted Repair Pass**: Verifies inline `<b1>/<a1>` pairs (with zero invented/dropped tags), SKU/container/certification codes (`M2059`, `40HQ`, `ISO 9001:2015`, `FSC-C...`, `BS 5852`, `CAL 117`), protected brand/entity terms, SEO length limits (`title <= 65`, `meta_desc <= 158`), and untranslated prose echoes. Automatically triggers a targeted repair call on failed items and **refuses to persist broken `<b1>/<a1>` tags** that could corrupt DOM layout.
  - **Reasoning-Model Speed & Cost Tuning (`llm_effort`)**: Raises output ceiling to `16384` tokens (eliminating empty-content truncation on reasoning models), sends `reasoning_effort` on DeepSeek/OpenAI, and sends `thinkingConfig: { thinkingBudget: 0 }` on Gemini Flash in `low` (fast/cost-saving) mode with graceful 400 fallback for legacy gateways.
  - **Quality Tuning Controls & Live Preview Sandbox (`POST /llm/preview`)**: Adds 4 editorial tone presets (`editorial` / `b2b_trade` / `conversion` / `literal`), 9-language anti-translationese register guides, custom correction notes (`llm_custom_prompt`), live 4-segment preview sandbox in Tab 5, foreground continuous queue runner with live progress & pause, and 1-click page re-translation (`POST /queue/retranslate`) in Tab 2 protecting human-locked (`status=2`) entries.
- **RTL Specificity Guard (`SeoHead`)**: Locks `letter-spacing: 0 !important` directly on `html[dir="rtl"] body` to override high-specificity theme body rules in Arabic/Hebrew/Persian views.

## [1.1.0] - 2026-12-09

### Added
- **Zero-API-Key Mode A Untranslated Change Email Digest (`Notifier`, `Options`, `Admin`, `Rest`, `admin.js`)**:
  - User-selectable trigger rhythm in Tab 5: **Daily Summary (`daily`, default)**, **30-Min Trailing Debounce (`debounce_30m`)**, or **Off (`off`)**.
  - Defaults to WordPress site `admin_email` when custom recipient field is empty (supports comma-separated multi-recipient lists) and adds a **「发送测试邮件」** live SMTP verification button (`POST /wp-json/evolutiontranslate/v1/notify/test`).
  - **Self-Healing Silence**: Re-checks `QueueWorker::getPendingSummary()` right before sending—if the user's local AI scheduled task already translated and drained the queue, no email is sent.
  - **Zero Secret Leakage**: HTML digest embeds a copy-ready incremental AI prompt pointing to `/queue/pending` without ever placing `X-EvolutionTranslate-Key` in plaintext email bodies.
- **Millisecond Incremental Heartbeat API (`Rest`, `QueueWorker`)**: Added `GET /wp-json/evolutiontranslate/v1/queue/pending` grouped by `post_id` (zero DOM scan) and updated Mode A takeover prompt so the first AI session can directly register a lightweight local recurring check.
- **WP Admin Visibility (`Admin`)**: Added O(1) **「多语言状态」** coverage column (`coverage.php` in memory, zero extra SQL) across Posts, Pages, and public CPT list screens, plus a live pending-count badge and quick submenu in the WP Top Admin Bar.

### Fixed & Improved
- **Real-Time Coverage Recalc on Edited Pages (`DomExtractor`, `QueueWorker`)**: `QueueWorker::onSavePost()` now calls `DomExtractor::recalcPostCoverageLocal()` (zero HTTP loopback, output-buffer isolated for Gutenberg REST safety) to immediately recompute per-language coverage into `coverage.php`—heavily edited pages (< 95%) immediately drop back behind `noindex, follow`, while minor edits (>= 95%) stay indexed without false de-indexation, and only dirty languages are queued and cache-purged. Custom PHP template empty-body pages, SKU-only titles (`total === 0`), GeneratePress/theme hidden-title pages, inline `<h1>` bodies, and unresolved Rank Math `%title%` template variables are handled safely without false `0%` or `100%` overwrites.
- **Ghost Alert Prevention & Upgrade Cron Sync (`QueueWorker`, `Plugin`, `uninstall.php`)**: Hooked `transition_post_status`, `wp_trash_post`, and `before_delete_post` (plus `LEFT JOIN` ghost pruning and true untruncated totals in `getPendingSummary()` filtered strictly by active `target_langs`), synced `QueueWorker::scheduleCron()` + `Notifier::syncSchedule()` on plugin upgrades, and cleaned up notify cron hooks/state in `uninstall.php`.
- **Precision Queue Draining & Edge Cache URL Reporting (`CacheBridge`, `Rest`, `QueueWorker`)**: `POST /push` now marks a `(post_id, lang)` queue row `done` only when coverage passes the gate or `total > 0 && dirty_count === 0` (preventing chunked/partial pushes from draining unfinished work), `GET /batches` self-heals pending rows when live extraction confirms `total > 0 && dirty_count === 0`, Mode B `processTick()` re-verifies full-page coverage via `extractBundle()`, and `CacheBridge::purgePost()` fires `evot_after_purge_urls`, bridges optional `FeatherCache\Cloudflare::purgeUrls()`, and returns exact `purged_urls` in `POST /push`.
- **Regression Coverage**: Expanded portable test suite to **223 assertions** covering real `bundle-{id}.php` snapshots, minor vs. heavy edits, empty-body custom templates, SKU-only 0-segment pages, hidden-title/Rank Math template variables, dynamic Gutenberg block exception/global-`$post`/OB isolation, revert-to-clean queue self-healing, Mode B active-language filtering & incomplete-LLM retry protection, invalid test email HTTP 400 validation (JSON & form-encoded), untruncated queue summaries, partial-push queue retention, and `GET /batches` queue self-healing.

## [1.0.10] - 2026-12-08

### Fixed
- **Language-Independent Mobile Header Auto-Mount (`FrontendSwitcher`)**: Added language-agnostic hamburger selectors (`.mobile-toggle`, `#mobileToggleBtn`, `.nv-menu-toggle`, `.site-menu-toggle`, `.nav-toggle`, `aria-controls*="nav|drawer"`) so `switcher_mobile_mode = 'header'` reliably mounts beside the burger across all 20 languages even when `aria-label` is translated into Arabic, Russian, or CJK; also added `data-ec-live="1"` for 0ms Click-1 under `EvolutionCache`.

## [1.0.9] - 2026-12-08

### Fixed
- **WP Admin Layout / `#wpfooter` Float Bug (`Admin`)**: Removed a stray closing `</div>` at the end of Tab 5 in `Admin::renderPage()` (introduced in `v1.0.8`) that prematurely closed WordPress `#wpbody-content` and caused `#wpfooter` (`Thank you for creating with WordPress.` / WP version) to overlap the middle of the console.
- **Stale Admin CSS/JS Cache Immunity (`Admin`)**: Appended `?evot_v=EVOT_VERSION` to `admin.css` and `admin.js` URLs in `Admin::enqueueAssets()` so themes or security filters that strip WordPress `?ver=` (e.g. `remove_query_arg('ver', $src)`) can never trap Cloudflare or browser caches on outdated admin CSS/JS after plugin upgrades.
- **Regression Coverage**: Added HTML tag-balance assertions (`<div>`, `<section>`, `<form>`, `<aside>`) and `evot_v` cache-busting checks on `includes/Admin.php` in `tests/run-tests.php`.

## [1.0.8] - 2026-12-08

### Added & Improved
- **Mode B Autonomous Full-Site Coverage (`Admin`, `Options`, `QueueWorker`, `Rest`, `admin.js`)**:
  - Added multi-select post-type checkboxes in Tab 5 (`post`, `page`, and all public custom post types such as `product` / `ps_item`) so autonomous Mode B listens to pages and product catalogs out of the box (defaults updated to `['post', 'page']`).
  - Added one-click **「一键存量未满 95% 入队」** backfill button (`POST /queue/enqueue` with `untranslated_only: true` + `post_types`) that scans existing published content using O(1) `BundleStore::isIndexable()` checks, automatically skipping completed pages (`>= 95%`) to avoid duplicate API billing.
- **Prompt Sanitization (`Glossary`)**: Replaced legacy example SKU/certification tokens in `Glossary::buildPromptRules()` with generic placeholders (`M205, B100, CT01, FSC-C000000`).

## [1.0.7] - 2026-12-08

### Improved
- **Evergreen LLM Presets & Docs (`Admin`, `README.md`, `README.zh-CN.md`)**: Replaced stale hardcoded version labels (`DeepSeek V3`, `GPT-4o`, `claude-3-5-sonnet-latest`) with clean evergreen provider presets (`DeepSeek`, `Google Gemini`, `OpenAI`, `Anthropic Claude`), updated DeepSeek preset default to `deepseek-flash`, and clarified that Model ID is fully open for any latest official or OpenAI-compatible model.

## [1.0.6] - 2026-12-08

### Improved
- **Tool-Agnostic AI Takeover UI (`Admin`, `admin.js`, `LlmClient`, `QueueWorker`, `Updater`)**: Replaced single-tool branding with neutral "AI 接管 & 自动队列" / "模式 A · AI 助手零 API 费全程接管" copy supporting Cursor, Claude Code, Codex, Antigravity, and any HTTP-capable AI coding agent.
- **Large-Catalog Snapshot Capacity (`BundleStore`)**: Raised `compileSnapshot()` global snapshot cap from `25,000` to `100,000` segments per language so 600+ page/product catalogs never truncate.

## [1.0.5] - 2026-12-08

### Added
- **Zero-API Auto Brand Profiler — Automatic + Manual Compatible (`BrandProfiler`, `Admin`, `Rest`, `Cli`)**:
  - Automatically reads site title/tagline, **Homepage**, **About / About Us**, and **Contact / Contact Us** (including embedded `Organization` / `LocalBusiness` JSON-LD, `<h1>` & lead prose, certifications like `ISO 9001:2015` / `FSC-C000000` / `BS 5852`, trade acronyms `OEM/ODM/MOQ/40HQ/FOB`, SKU codes, and contact emails) right from the local WordPress database in `< 50ms` with **zero external API cost**.
  - **First-Activation Auto-Seed**: On fresh installs (when `brand_context` is still the stock placeholder), safely seeds real site context and merges detected terms without touching customized settings.
  - **Admin Tab 4 One-Click Auto-Detect + Manual Fine-Tuning**: Adds **「从首页 / About / Contact 自动提取」** button (plus optional **「AI 深度润色」** when an LLM API key is configured) that populates the textareas and merges new terms non-destructively so users can review or manually edit before saving.
  - **REST API & WP-CLI**: Added `POST /wp-json/evolutiontranslate/v1/profile/detect` (`apply`, `merge_terms`, `use_llm`) and `wp evolutiontranslate detect_profile [--apply] [--llm]`.
- **Regression Coverage**: Expanded portable test suite from 138 to **154 assertions**.

## [1.0.4] - 2026-12-08

### Fixed & Improved
- **EvolutionCache (`v2.3+`) Sibling Synergy Hardening (`FrontendSwitcher`, `CacheBridge`, `Plugin`)**:
  - Added `data-ec-keep="1"` to inline `<style id="evot-switcher-css">` (matching `#evot-switcher-js`) so aggressive Critical CSS / style deferral never clips mobile header or bottom-left switcher styling.
  - Wired `CacheBridge::boot()` onto `update_option_evolution_translate_settings` and `add_option_evolution_translate_settings` so changing target languages in WP Admin Tab 3 immediately flushes runtime cache and refreshes EvolutionCache `config.json` (`Dropin::writeConfig()`).
  - Updated `CacheBridge::syncLangPrefixes()` to mirror `trp_settings` only when that legacy option already exists (clean WordPress sites running EvolutionTranslate + EvolutionCache v2.3+ stay free of orphan TranslatePress options).
- **Regression Coverage**: Expanded portable test suite from 135 to **138 assertions**.

## [1.0.3] - 2026-12-08

### Added
- **Dedicated Mobile Switcher Placement (`Options`, `FrontendSwitcher`, `Admin`)**: Decouples mobile language switcher placement from desktop so mobile visitors never have to dig inside collapsed hamburger menus:
  - **Mobile Header Slot (`header`)**: Auto-mounts a compact switcher immediately left of the theme's mobile hamburger button (supports `.nvh-burger`, `.evc-burger`, `.menu-toggle`, Astra, Elementor, Kadence/Blocksy, plus custom CSS selector override, with graceful fallback to bottom-left floating dock if no burger exists).
  - **Mobile-Only Corner Dock (`bottom-left` / `bottom-right`)**: Floats only at `<= switcher_mobile_breakpoint` (hidden on desktop to prevent duplication), supports configurable bottom safe offset (`8–160px`), iPhone `safe-area-inset-bottom`, RTL mirroring, and upward-opening dropdown menus that avoid bottom-right WhatsApp/back-to-top widgets.
  - **Live 390px Mobile Preview (`Admin` Tab 3)**: Added 4-way visual placement selector cards and a real-time 390px phone frame preview synced with preset, flags, label mode, radius, and bottom offset.
- **Regression Coverage**: Expanded portable test suite from 118 to **135 assertions** covering mobile placement option sanitization, HTML/CSS rendering, desktop media-query hiding, and zero bare `&&` inline JS hygiene.

## [1.0.2] - 2026-12-08

### Fixed & Improved
- **Raw-Text `<script>` / `<style>` & HTML Comment Isolation (`DomExtractor`)**: Single-pass tokenization now matches HTML comments (`<!--...-->`) and raw `<script>`/`<style>` blocks atomically before generic tag splitting, preventing `<` operators inside inline JavaScript (or commented-out `<script>` tags) from locking translation skip depth for the remainder of the page.
- **`<textarea>` Attribute Localization (`DomExtractor`)**: Extracts and translates `placeholder` and `aria-label` on `<textarea>` opening tags while keeping textarea body text untouched.
- **Strict 95% Gate for Untranslated Archives (`SeoHead`)**: Prevents non-singular archive views (category, tag, taxonomy, author, date, search, 404) from inheriting homepage/global `postId=0` indexability; enforces `noindex, follow`, omits `hreflang`, preserves associative keys in Rank Math robots filters (`max-snippet`, `max-image-preview`, etc.), and restricts Rank Math multilingual sitemap expansion to verified indexable posts/pages/CPTs.
- **Complete Contact Form 7 Validation Localization (`FormBridge`)**: Expanded built-in native fallback dictionaries (`fr/es/ru/ar/pt/de/it`) across all standard CF7 validation and submission states (`invalid_required`, `invalid_email`, `invalid_tel`, `invalid_number`, `invalid_too_long`, `invalid_too_short`, `mail_sent_ng`, `spam`, etc.) powering both client-side SWV schema notices and server responses.
- **Regression Coverage**: Expanded portable test suite from 34 to **118 assertions** covering raw-text scripts, HTML-commented scripts, `<textarea>` placeholders, archive gating, Rank Math robots associative key retention, and CF7 validation localization.

## [1.0.1] - 2026-12-07

### Fixed & Improved
- **EvolutionCache (`FeatherCache`) Full-Page Cache Key Isolation (`Router`)**: Scoped `$_SERVER['REQUEST_URI']` prefix stripping strictly inside `do_parse_request` / `parse_request` and immediately restored the localized `/<lang>/...` URI afterward so outer page caches and redirect MU-plugins always observe the true language path.
- **15ms Local Container Loopback Extractor (`DomExtractor`)**: Prioritized direct `127.0.0.1` loopback with `Host` + `X-Forwarded-Proto` headers to bypass Cloudflare round-trip latency and WAF during bulk page bundle extraction.
- **Directory Prefix Sync (`CacheBridge`)**: Automatically syncs active `EvolutionTranslate` target language slugs into `EvolutionCache` `config.json` when TranslatePress is deactivated.

## [1.0.0] - 2026-12-07

### Added
- **O(1) Compiled Snapshot Engine (`BundleStore`)**: Lightweight indexed `wp_evot_segments`, `wp_evot_queue`, and `wp_evot_media_map` tables paired with OPcache-resident PHP array snapshots (`0` SQL queries on frontend requests, `-95%+` DB footprint vs legacy translation plugins).
- **Whole-Sentence `<b1>` / `<a1>` Tag Reordering Protocol (`DomExtractor`)**: Non-destructive HTML5 lexical extractor that preserves modern attributes (`popover`, `focusgroup`, `hidden="until-found"`) while allowing inline bold/link phrases to reorder naturally in target languages, with zero-XSS whitelist reconstruction and legacy leaf-node fallback.
- **95% Readiness Indexation Gate (`SeoHead`)**: Automatically emits `noindex, follow` and excludes incomplete (`< 95%`) translations from `hreflang` clusters and XML Sitemaps until ready; auto-unlocks `index, follow` + `hreflang` + Rank Math / standalone Sitemap once `>= 95%`.
- **Dual-Track Transcreation & Daily Article Queue (`LlmClient`, `QueueWorker`)**: SHA-1 permanent lock for static pages + automatic background semantic translation for newly published posts (DeepSeek V3, Gemini 2.5 Flash, OpenAI GPT-4o, Claude Sonnet).
- **Antigravity AI Full-Takeover REST API (`Rest`, `Cli`)**: 15 REST endpoints (`/wp-json/evolutiontranslate/v1/*`) and `wp evolutiontranslate` CLI commands.
- **Full-Funnel Form & Lead Attribution (`FormBridge`)**: Injects `window.EVOT_LANG`, localizes Contact Form 7 AJAX feedback messages, and tags inquiries/emails with `Visitor Language`.
- **Clean Selective TranslatePress Importer (`MigratorTrp`)**: Imports `status=2` human-verified translations by default while discarding `status=1` machine-translated garbage.
- **Evolution Suite VI 2.0 UI (`Admin`, `FrontendSwitcher`)**: Leica Silver & Pure Monochrome (`V5`) WP Admin console with Apple Segmented Pill navigation (`V2`), Asymmetric Bento cockpit (`V1`), Three-Column Bilingual & Media/PDF Override Studio (`V3`), and 5 frontend language switchers (`V1` `0px` vector SVG flag + uppercase code dropdown default, compatible with `[language-switcher]`).
- **Native GitHub Releases Auto-Updater (`Updater`)**: License-free member distribution with 1-click WordPress native updates from `evolution301/EvolutionTranslate`.
