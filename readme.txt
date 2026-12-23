=== EvolutionTranslate ===
Contributors: evolution301
Tags: translation, multilingual, seo, hreflang, ai-localization
Requires at least: 5.8
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.5.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-native whole-page semantic localization engine with O(1) compiled PHP snapshots, <b1>/<a1> tag reordering, 95% Google indexation gate, and open AI Agent REST API.

== Description ==

EvolutionTranslate replaces bloated legacy translation plugins with an O(1) zero-SQL compiled snapshot architecture, whole-sentence inline-tag reordering, a 95% Readiness Indexation Gate, Contact Form 7 inquiry language attribution, and native EvolutionCache synergy.

== Changelog ==

= 1.5.3 =
* Added the archive translation & indexation channel (`ArchiveTranslator`, `SeoHead`, `FrontendSwitcher`, `Rest`, `Cli`, `Admin`): opt-in `translate_archives` scans FULL rendered term-taxonomy / CPT archive HTML (term name, description, archive template copy, SEO title/meta) through the shared LLM engine and persists segments into the `post_id=0` global dictionary, so archives render translated with zero render-layer changes. Per-archive indexability is tracked under negative `coverage.php` keys (`-(term_id)` / reserved CPT range): never-scanned archives keep the strict `noindex, follow` gate, gate-passing archives unlock `index, follow`, join the hreflang cluster, and inject localized URLs into Rank Math/Yoast term sitemaps plus the standalone multilang sitemap. Manual taxonomy whitelist (`archive_taxonomies`, Admin textarea pre-filled with the auto-detected public taxonomies for direct add/remove editing; first save freezes the list), deferred `edited_term_taxonomy`/`created_term` rescan cron, `GET /archives`, `POST /archives/scan`, `wp evot scan-archives`, and an Admin Mode B settings card with a one-click scan button plus an unattended「自动全部翻译」chain (WP-Cron self-re-arming with round/time/stall fuses and a cancel button); archive coverage keys never distort Dashboard page stats (877 regression assertions).

= 1.5.2 =
* Recognized 301/302/307/308 redirected legacy posts cleanly (`DomExtractor`, `UpgradeAuditor`, `Admin`): `fetchInternalHtmlDetailed()` classifies cross-URL redirects as `source = 'redirected'` with `redirect_target`, and site-wide audits record them under calm `redirected_count` / `redirected_urls` instead of yellow `fetch_failed_count` alerts.
* Added transparent zero-HTTP change summaries (`QueueWorker`, `UpgradeAuditor`, `Admin`): `getPendingSummary()` and Audit Class-A rows now expose `post_modified`, `min_coverage`, `dirty_by_ctx`, and human-readable `change_summary` (e.g., alt-only image swaps vs new publishes vs scheduled pre-translations), rendered in a clean Dashboard Pending Queue Breakdown card (814 regression assertions).

= 1.5.1 =
* Fixed scheduled-post publish handoff (`QueueWorker`, `WorkPackages`): `future -> publish` now clears prefetch/content hashes, bypasses `recalcPostCoverageLocal()`, unconditionally queues all active languages with `reason = 'publish'` (resisting immediate `save_post:99` overwrites), and guards in-flight `scheduled_prefetch` `/work/submit` calls so partial local HTML never writes `coverage.php` or closes the published queue row.
* Fixed explicit `retranslate` / `retranslate_all` queue protection (`QueueWorker`, `WorkPackages`, `Rest`, `Pipeline`): `markPostLangDone()` guards `reason NOT IN ('retranslate','retranslate_all')` by default, `getPendingSummary()` exposes per-language `reasons_by_lang`, `/work` & `/batches` & `/recheck` never swallow retranslate jobs (with versioned `_evot_rt_progress` for sequential multi-package `retranslate_all` and auto-completion for 100%-locked `retranslate` pages), and `Pipeline` deduplicates shared `(lang, seg_hash)` across normal and retranslate rows.
* Fixed `status >= 2` human-lock protection & TranslationMemory safety (`BundleStore`, `TranslationMemory`, `Glossary`, `WorkPackages`): `saveSegments()` always protects existing `status >= 2` rows whenever `$forceOverwriteLocked === false` (even if incoming `$rowStat === 2`); Mode A TM autofills save as `status = 1, force = false`; `fetchDonors()` eliminates global `LIMIT` starvation without window functions (MySQL 5.7+ / MariaDB 10.3+); `TranslationMemory` skips `<b1>`/`{var}` spans and compound boundaries (`10-20`, `2025/2026`, `v1:a`, `A_1`); `Glossary::validateIntegrity()` validates `{placeholder}` JS tokens; added CJK bigram fuzzy matching and `tm_indexed` stats.
* Hardened Mode A `/work` concurrency, multi-pass scanning & baseline tracking (`WorkPackages`, `DomExtractor`, `Rest`, `Admin`, `admin.js`): multi-pass claim loop with explicit `more: true` when autofill empties `max_items`; DB-scoped `GET_LOCK` with retryable HTTP `503` (`evot_work_busy`) and atomic lock-guarded duplicate-submit rejection; persisted `_evot_last_total_segments` on full-page `/work` renders; removed hardcoded `{ limit: 1 }` from Admin continuous queue button so it uses concurrent `Pipeline::run()`; handled array `lang`/`langs` JSON params and consistent HTTP `422` `all_rejected`.
* Hardened Mode B LLM & pipeline reliability (`LlmClient`, `Pipeline`, `Notifier`, `Cli`): added `'verifyname' => $verify` for loopback HTTPS, scaled multi-language chunk budgets inversely with language count and 8192-output models with automatic half-split retry on output truncation, pushed `$excludePostIds` into SQL `NOT IN (...)`, wired `CURLOPT_CONNECTTIMEOUT` in `sendSingle()`, excluded `scheduled_prefetch` from alert emails (upgraded digest prompt to `/work`), returned non-zero `WP_CLI::error()` on invalid `--lang`, and expanded the portable regression suite to 799 assertions.

= 1.5.0 =
* Added compact Mode A `/work` + `/work/submit` REST protocol (and `format=compact` on `/batches` and `/push`): site-wide dirty-only deduplication across queued pages and languages, short 8-char IDs without source echoing, single deterministic multi-language rule block, 10-minute exclusive package leases for parallel AI sub-agents, server-side 5D integrity validation, and index-based coverage recomputation without HTTP refetches.
* Added concurrent multi-language Mode B pipeline (`Pipeline`, `LlmClient`, `QueueWorker`, `Options`, `Cli`): single-request multi-language chunks by character budget (~6,000 chars / 40 segments), static prefix-cache-friendly system prompts, concurrent page fetching + LLM waves via `WpOrg\Requests\Requests::request_multiple` with adaptive 429/5xx concurrency halving, cross-page segment deduplication, once-per-language snapshot compilation, `tick_time_budget` partial persistence, and `wp evot translate [--pages=N] [--concurrency=N]`.
* Added `TranslationMemory` (`{prefix}evot_tm` skeleton index + resumable backfill) and chunk-filtered `Glossary::buildPromptRules()` / `buildMultiLangPromptRules()`: zero-risk verbatim & skeleton number/SKU autofill (every fill verified by `Glossary::validateIntegrity`, preserving donor lock status) plus same-post fuzzy minimal-edit hints.
* Added scheduled-post pre-translation (`scheduled_prefetch` for `post_status = 'future'` only; drafts are never pre-translated; local HTML without writing premature `coverage.php`, seamless handoff on publish) and expanded the portable regression suite to 703 assertions.

= 1.4.5 =
* Added native Yoast SEO XML Sitemap integration (PR #1 by @dcwml): injects 95%-gate-verified multilingual URLs via `wpseo_sitemap_entry` / `wpseo_sitemap_url`, suppresses standalone `/?evot_sitemap=1` `robots.txt` fallback when Yoast is active, and syncs `WPSEO_Sitemaps_Cache` fail-open across both `CacheBridge::purgePost()` (cache_synergy-independent) and `CacheBridge::flushAll()`.
* Hardened Yoast SEO compatibility: preserved W3C ISO-8601 `<lastmod>` formatting (normalizing raw MySQL timestamps), respected Yoast `_yoast_wpseo_meta-robots-noindex` across `hreflang` and all sitemaps, localized `wpseo_opengraph_url`, kept backward-compatible `filterRankMathSitemapEntry()` alias, and expanded tests to 530 assertions.

= 1.4.4 =
* Fixed slow-site / Elementor coverage-0 noindex deadlock: `extractBundle()` exposes explicit `fetch_ok` (strictly excluding `total=0` and `suspicious_drop`), `fetch_source`, `fetch_error`, `stale`, `total_segments`/`translated_segments`, and returns `coverage_pct: null` (never fake `0` or injected `js_ui` on failed fetches).
* Made `/batches` strictly read-only by default (`recheck=0`) with full pagination (`page`/`offset`/`post_ids`/`post_type`/`queue_first`, `window_clean_has_more` reason, `fetch_ok: true`/`fetch_source: 'js_registry'` for `js_ui`), added `POST /recheck` (with `force: true` baseline override), strict `POST /push` validation, and strict `fetch_ok && total > 0 && dirty_count === 0` queue completion (preserving blog-home audit findings until 100%).
* Hardened `verifyFetchedIdentity()` across both loopback and public tiers (rejecting 404/Cloudflare/wp-login, ignoring fake `<body>` in `<head>` scripts/comments, trusting matching `postid`/`page-id` with custom canonicals, 3s loopback connect timeout + negative cache), hooked `elementor/document/after_save`, added Yoast/AIOSEO + excerpt-only save protection, and guarded Elementor/large-baseline local recalc.
* Fixed Admin Tab 4 `seo_translate_meta` checkbox, `$noTransStack` unclosed-child & HTML5 implicit-close (`<p data-no-translate>`) leaks, `Router` active-only prefix stripping & `?utm_source` 301 redirect loop + subdirectory support, `flock` atomic `coverage.php`, atomic SQL upserts (`wpdb::prepare()`-safe `LEFT(source_text, 6) = '[hash:'`), full `media-{pid}.php` rebuild in `POST /snapshots/compile`, `JSON_HEX_TAG` + `BreadcrumbList` `item.name`, `Rest::clientIp()` anti-spoofing, Arabic RTL on `noindex` pages, same-origin `_evot_url`, and O1-O4 batch/cache/incremental chunk optimizations (519 regression assertions).

= 1.4.3 =
* Added automatic 2-second silent AJAX polling (`POST /audit/tick`) whenever the Dashboard opens during a `running` audit, collapsed Class-B developer hints into a neutral `<details>` panel, exposed `has_b_hints`, and archived cleared Class-A items into `resolved_history`.

= 1.4.2 =
* Prevented copying incomplete AI takeover prompts while site-wide audit is `running`, added foreground browser AJAX tick poller (`POST /audit/tick`) for cached/Cloudflare sites, and added `GET /batches?lang=all&only_dirty=1` with `dirty_hashes_union` and `missing_by_lang`.
* Eliminated Class-B false positives via expanded ignores (`data-select-*`, `data-prefill-*`, `data-item-title`), target-language rendered secondary verification (auto-suppressing already-localized attributes like `data-sw-name`), per-row 1-click "Ignore Attribute" (`POST /audit/ignore-attr` -> `ignored_data_attrs`), and non-red read-only Class-B status.
* Upgraded Mode A takeover prompts to finish audit via `/audit/tick` before pulling `lang=all&only_dirty=1` in one shot.
* Fixed contradictory resolved audit UI: `UpgradeAuditor::markAutoRepairedIfClean()` now clears `findings_a`, `class_a_pages`, and `class_a_dirty_segments` when resolved (`resolved_at > 0`), and `Admin` strictly hides stale Class-A rows.

= 1.4.1 =
* Reduced Class-B `data-*` audit false positives by ignoring responsive image size attributes (`data-ari-sizes`, `data-sizes`, and CSS `max-width`/`min-width` + `vw`/`px` strings) and hidden frontend search-index attributes (`data-search`, `data-filter`, `data-keywords`).

= 1.4.0 =
* Added safe `data-evot-*` attribute extraction/translation, opt-in generic business attrs in Tab 4 (hard-blocking `data-id`/`data-slug`/`data-sku`/`data-json`), `data-evot-url`/`data-evot-href` language prefixing, and `<template data-evot-translate="1">` server-side translation.
* Added 0-SQL JS Dictionary Bridge (`evot_register_js_strings()`, `evot_t()`, `evot_js_strings`, `ctx='js_ui'`, XSS-safe `window.EVOT_DICT` + `window.EVOT_T(str, vars)`).
* Added `<5ms` theme PHP template fingerprint watcher (`reason='theme_changed'`) to auto-detect new theme buttons/headings.
* Added `UpgradeAuditor`: non-blocking post-upgrade chunked site-wide missing-translation audit (`<=8` URLs / `<=8s` per tick, 60s lock), separating Class-A auto-enqueued gaps from Class-B read-only `data-*` hints, with 4-channel alerts (WP Admin notice, version-deduplicated email, REST telemetry, Mode B closure).
* Added `POST /snapshots/rebuild`, `POST /audit/run`, `GET /audit/status`, and WP-CLI `wp evot audit` & `wp evot rebuild-snapshots`.

= 1.3.0 =
* Security hardening (red-team audit): replaced `innerHTML` with pure DOM API + `JSON_HEX_*` encoding in browser language hint bar to eliminate reflective DOM XSS.
* Added 5-layer REST API protection: IP sliding-window brute-force rate limit (15 failures / 10 min -> HTTP 429 lockout), Tab 5 toggle to disable external key takeover (`remote_api_enabled`), optional IPv4/IPv6/CIDR allowlist (`remote_api_ip_allowlist`), and `Cache-Control: no-store` / `X-Content-Type-Options: nosniff` headers.
* Enforced same-origin host lock in `DomExtractor::fetchSourceHtml()`, `ABSPATH` guard + `.htaccess`/`web.config` deny files in `wp-content/cache/evolution-translate/`, strict `http(s)` / relative URL validation for media overrides, `/^[A-Za-z0-9_]+$/` table whitelisting in `MigratorTrp`, and CRLF stripping in `Notifier`.

= 1.2.0 =
* Upgraded Mode B Pure-API semantic engine (`LlmClient`, `Glossary`): short numeric index protocol (`"1".."25"`), 5-dimensional integrity check (tags, SKUs/certs, protected brand terms, SEO character limits, untranslated echo), automatic targeted Repair Pass, and strict rejection of broken `<b1>/<a1>` tags.
* Added reasoning-model speed & cost tuning (`llm_effort`: `low` fast/cost-saving with Gemini `thinkingBudget: 0` & `max_tokens: 16384` vs `high` deep reasoning) plus 4 editorial tone presets (`editorial`, `b2b_trade`, `conversion`, `literal`), 9-language register guides, and custom correction notes (`llm_custom_prompt`).
* Added live semantic preview sandbox (`POST /llm/preview`), foreground continuous queue runner with progress/pause in Tab 5, and 1-click per-page AI re-translation (`POST /queue/retranslate`, protecting `status=2` human locks) in Tab 2.
* Strengthened RTL guard on `html[dir="rtl"] body` to keep `letter-spacing: 0 !important` against high-specificity theme rules.

= 1.1.0 =
* Fixed stale coverage on edited pages: `QueueWorker::onSavePost()` now recalculates real per-language coverage locally (0 HTTP loopback, <5ms, output-buffer isolated) via `DomExtractor::recalcPostCoverageLocal()`, immediately dropping heavily edited pages (<95%) back behind the 95% Indexation Gate while preserving indexation on minor edits (>=95%), safely guarding empty-body custom PHP templates, SKU-only (`total===0`) pages, hidden-title/inline-`<h1>` pages, and Rank Math `%title%` template variables.
* Added zero-API-key untranslated change email digest (`Notifier`): user-selectable schedule (`daily` default / `debounce_30m` trailing 30-min merge / `off`), defaults to WP site `admin_email` (supports multiple recipients), self-healing silence when local AI tasks already cleared the queue, live Test Email button (`POST /notify/test`, HTTP 400 on invalid override email), upgrade cron sync, clean uninstall teardown, and zero plaintext API key leakage in email bodies.
* Added millisecond-fast incremental heartbeat endpoint `GET /wp-json/evolutiontranslate/v1/queue/pending` (filtered by active `target_langs` with true untruncated totals/digest hash) and upgraded Mode A prompt to set up recurring local AI incremental checks in the first takeover session.
* Added automatic queue cleanup on post trash, deletion, or unpublish (`transition_post_status`, `wp_trash_post`, `before_delete_post`), partial-push queue protection in `POST /push`, and live `GET /batches` queue self-healing.
* Added O(1) "多语言状态" coverage column across WP Posts/Pages/CPT list tables and a live pending badge in WP Top Admin Bar.
* Enhanced `CacheBridge::purgePost()` and `POST /push` to return exact `purged_urls` and fire `evot_after_purge_urls` for seamless edge/Cloudflare invalidation (223 regression assertions).

= 1.0.10 =
* Fixed mobile header switcher auto-mount on non-English languages (Arabic/Russian/etc.) by adding language-independent burger selectors and `data-ec-live="1"`.

= 1.0.9 =
* Fixed stray closing `</div>` in `Admin::renderPage()` Tab 5 that prematurely closed WordPress `#wpbody-content` and caused `#wpfooter` (`Thank you for creating with WordPress.` / WP version) to float behind the console.
* Added `?evot_v=EVOT_VERSION` cache-busting query arg on `admin.css` and `admin.js` so themes or security plugins stripping WordPress `?ver=` can never serve stale cached admin stylesheets after upgrades.
* Added automated HTML tag-balance regression assertions (`<div>`, `<section>`, `<form>`, `<aside>`) for `Admin.php` in `tests/run-tests.php`.

= 1.0.8 =
* Added Mode B post-type checkboxes (posts, pages & custom product CPTs) and 1-click backfill enqueue for untranslated (<95%) content, plus sanitized Glossary prompt examples.

= 1.0.7 =
* Updated LLM provider presets and README documentation to remove outdated hardcoded model versions (now clean provider buttons for DeepSeek / Google Gemini / OpenAI / Anthropic Claude with open editable Model ID field supporting `deepseek-flash` and any latest model).

= 1.0.6 =
* Made WP Admin UI and plugin copy completely tool-agnostic ("AI 接管 & 自动队列", supporting Cursor / Claude Code / Codex / Antigravity and any AI coding agent) and raised global compiled snapshot cap from 25,000 to 100,000 segments/lang for large multi-hundred-product sites.

= 1.0.5 =
* Added automatic + manual-compatible `BrandProfiler` (`includes/BrandProfiler.php`): automatically scans Homepage, About / About Us, and Contact / Contact Us (including Organization JSON-LD, H1/lead prose, certifications, trade acronyms, SKU codes, and contact emails) with zero external API cost to pre-populate `brand_context` and merge `protected_terms` non-destructively. Adds 1-click "Auto-Detect from Home / About / Contact" (and optional LLM polish) in Admin Tab 4, `POST /wp-json/evolutiontranslate/v1/profile/detect`, and `wp evolutiontranslate detect_profile` (154 regression assertions).

= 1.0.4 =
* Deepened EvolutionCache (`v2.3+`) sibling synergy: added `data-ec-keep="1"` to inline `#evot-switcher-css` (preventing Critical CSS clipping of mobile header/dock switchers), hooked `update_option_evolution_translate_settings` so WP Admin language changes instantly sync into EvolutionCache `config.json`, and stopped creating orphan `trp_settings` on fresh installs (138 regression assertions).

= 1.0.3 =
* Added dedicated mobile language switcher placement decoupled from desktop (`header` auto-mounted left of burger with graceful fallback, `bottom-left` & `bottom-right` mobile-only floating dock with upward dropdown and safe-area support, configurable breakpoint & bottom offset, plus live 390px phone preview in Tab 3; 135 regression assertions).

= 1.0.2 =
* Fixed raw-text `<script>`/`<style>` and HTML comment tokenization lockups in `DomExtractor`, enabled `<textarea>` `placeholder`/`aria-label` localization, enforced strict 95% gate on untranslated archives while preserving Rank Math robots keys in `SeoHead`, and expanded full CF7 validation localization in `FormBridge` (118 regression assertions).

= 1.0.1 =
* Scoped `REQUEST_URI` prefix stripping to `parse_request` for EvolutionCache isolation, added 15ms loopback extractor, and synced language prefixes to EvolutionCache config.

= 1.0.0 =
* Initial public release with Evolution Suite VI 2.0 Leica Silver UI, 15 REST takeover endpoints, 95% Indexation Gate, and native GitHub Releases updater.
