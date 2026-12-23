<?php
/**
 * Archive (term taxonomy & CPT post-type archive) translation channel (v1.5.3).
 *
 * How it works:
 *  - Archive pages already RENDER translated today: `Router` output-buffer runs on `/<lang>/category/...`
 *    and `BundleStore::loadRenderMap( $lang, 0 )` returns the site-wide `global.php` dictionary, so every
 *    segment already translated elsewhere (post card titles, nav, footer) is replaced on archives too.
 *  - What was missing is a SCAN entry: only singular posts/pages enter the queue/pipeline, so segments
 *    unique to archives (term name, term description, archive template copy, Yoast/RankMath archive
 *    title/meta) never got translated. This class closes that gap WITHOUT touching the post-keyed queue.
 *  - Scans the FULL rendered archive HTML via `DomExtractor::extractBundle( 0, $url, ..., read-only )`
 *    (write_coverage=false so the homepage `postId=0` coverage slot is never polluted; seg-index/meta
 *    writes are skipped for post_id=0 by design), translates dirty segments through the same
 *    `LlmClient::translateUnits` engine as the Pipeline, and persists them into the global dictionary
 *    via `BundleStore::saveSegments( $lang, $items, 0 )`.
 *  - Per-archive indexability is tracked under NEGATIVE `coverage.php` keys so `BundleStore::stats()`
 *    keeps skipping them (`$pid < 0` guard):
 *      term archive      => `-(term_id)`
 *      CPT post archive  => `-(self::CPT_KEY_BASE + (crc32(post_type) % self::CPT_KEY_BASE))`
 *    A negative key that was never written means "never scanned" and stays gated (`noindex, follow`),
 *    preserving the v1.4.0 strict archive gate until the archive actually reaches the indexation gate.
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class ArchiveTranslator {

	/**
	 * Reserved base for negative CPT-archive coverage keys. Real `term_id`s never approach this value,
	 * so term keys (`-(term_id)`) and CPT keys never collide.
	 */
	const CPT_KEY_BASE = 100000000;

	/**
	 * Internal/navigational taxonomies never eligible for archive translation even when public.
	 */
	const BLOCKED_TAXONOMIES = array( 'post_format', 'product_shipping_class', 'wp_theme', 'wp_pattern_category' );

	/**
	 * Cron hook for single-term deferred rescan (fires after term save without blocking the admin request).
	 */
	const RESCAN_HOOK = 'evot_archive_rescan';

	/**
	 * Cron hook for the unattended "auto translate all archives" continuation chain (v1.5.3):
	 * each tick runs one `scanAll` leg and re-schedules itself while archives remain below the gate.
	 */
	const AUTO_HOOK = 'evot_archive_auto_tick';

	/**
	 * Option key holding the auto-run marker (`langs`, `force`, `started_at`, `rounds`, `deadline`,
	 * `stall_since`, `last_note`, and `finished_at` once the chain ends). Survives cache flushes.
	 */
	const AUTO_OPT = 'evot_archive_auto';

	/** Wall-clock budget of ONE auto leg (cron context — no HTTP timeout pressure). */
	const AUTO_LEG_BUDGET = 120;

	/** Wall-clock budget of the synchronous first leg inside HTTP `POST /archives/scan {auto:1}` (below Cloudflare 100s / PHP-FPM 60s). */
	const AUTO_FIRST_LEG_BUDGET = 35;

	/** Delay between auto legs in seconds. */
	const AUTO_TICK_DELAY = 60;

	/** Hard cap on total auto legs (guards against archives that never reach the gate). */
	const AUTO_MAX_ROUNDS = 50;

	/** Total wall-clock fuse for one auto run (6 hours). */
	const AUTO_MAX_AGE = 21600;

	/** Give up after the translation queue has been holding the lock for this long (30 min). */
	const AUTO_STALL_LIMIT = 1800;

	/**
	 * Register save hooks (deferred rescan via single cron event; never blocks term editing).
	 */
	public static function boot(): void {
		add_action( 'edited_term', array( __CLASS__, 'onTermSaved' ), 20, 3 );
		add_action( 'created_term', array( __CLASS__, 'onTermCreated' ), 20, 3 );
		add_action( self::RESCAN_HOOK, array( __CLASS__, 'onRescanEvent' ), 10, 2 );
		add_action( self::AUTO_HOOK, array( __CLASS__, 'autoTick' ) );
	}

	/**
	 * Clear all archive-channel cron events on plugin deactivation.
	 */
	public static function unschedule(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::RESCAN_HOOK );
			wp_clear_scheduled_hook( self::AUTO_HOOK );
		}
	}

	/**
	 * Whether the archive translation channel is switched on.
	 */
	public static function isEnabled(): bool {
		return (bool) Options::get( 'enabled', 1 ) && (bool) Options::get( 'translate_archives', 0 );
	}

	/* ---------------------------------------------------------------------------------------------
	 * Negative coverage-key identity
	 * ------------------------------------------------------------------------------------------- */

	/**
	 * Negative coverage.php key for a term archive.
	 */
	public static function termCoverageKey( int $term_id ): int {
		return $term_id > 0 ? -$term_id : 0;
	}

	/**
	 * Negative coverage.php key for a CPT post-type archive (32/64-bit deterministic `crc32`-derived,
	 * strictly inside `-(CPT_KEY_BASE + 1) .. -(2 * CPT_KEY_BASE - 1)` so it never collides with term IDs).
	 */
	public static function cptCoverageKey( string $post_type ): int {
		$pt = sanitize_key( $post_type );
		if ( '' === $pt ) {
			return 0;
		}
		return -( self::CPT_KEY_BASE + 1 + ( ( crc32( $pt ) & 0x7fffffff ) % ( self::CPT_KEY_BASE - 1 ) ) );
	}

	/**
	 * Resolve the negative coverage key of the current frontend view
	 * (term taxonomy archive or CPT post-type archive). `0` when not an eligible archive view.
	 */
	public static function currentArchiveCoverageKey(): int {
		if ( ! self::isEnabled() || is_admin() ) {
			return 0;
		}
		if ( ( function_exists( 'is_paged' ) && is_paged() )
			|| ( function_exists( 'is_search' ) && is_search() )
			|| ( function_exists( 'is_404' ) && is_404() )
		) {
			return 0;
		}
		$reqPath = Router::stripHomePath( (string) parse_url( Router::currentSourceUrl(), PHP_URL_PATH ) );
		if ( preg_match( '#^/([a-z]{2})(/.*|$)#i', $reqPath, $lm ) && in_array( strtolower( $lm[1] ), Options::targetLangs(), true ) ) {
			$reqPath = '' !== $lm[2] ? $lm[2] : '/';
		}
		if ( Router::isExcludedPath( $reqPath ) ) {
			return 0;
		}
		$obj = function_exists( 'get_queried_object' ) ? get_queried_object() : null;
		if ( ( function_exists( 'is_category' ) && is_category() )
			|| ( function_exists( 'is_tag' ) && is_tag() )
			|| ( function_exists( 'is_tax' ) && is_tax() )
		) {
			$tax = is_object( $obj ) ? (string) ( $obj->taxonomy ?? '' ) : '';
			if ( isset( $obj->term_id ) && self::termAllowedTaxonomy( $tax ) ) {
				return self::termCoverageKey( (int) $obj->term_id );
			}
			return 0;
		}
		if ( function_exists( 'is_post_type_archive' ) && is_post_type_archive() ) {
			$pt = is_object( $obj ) ? (string) ( $obj->name ?? '' ) : '';
			if ( '' !== $pt && self::cptAllowed( $pt ) ) {
				return self::cptCoverageKey( $pt );
			}
		}
		return 0;
	}

	/**
	 * Whether an archive view (`$key` from `currentArchiveCoverageKey()`) passes the 95% Indexation
	 * Gate for `$lang`. STRICTER than `BundleStore::isIndexable()`: a negative key that was never
	 * written means "never scanned" and MUST stay gated, even when `indexation_gate_pct` is 0.
	 *
	 * @param string $lang Target language code.
	 * @param int    $key  Negative archive coverage key (0 = not an archive view).
	 */
	public static function isArchiveIndexable( string $lang, int $key ): bool {
		if ( 0 === $key ) {
			return false;
		}
		$map = BundleStore::loadCoverageMap( $lang );
		if ( ! array_key_exists( $key, $map ) ) {
			return false;
		}
		return BundleStore::isIndexable( $lang, $key );
	}

	/* ---------------------------------------------------------------------------------------------
	 * Scope: whitelists
	 * ------------------------------------------------------------------------------------------- */

	/**
	 * Whether `$taxonomy` may be translated. Stored whitelist wins; empty stored whitelist = all
	 * public taxonomies minus blocked internals.
	 */
	public static function termAllowedTaxonomy( string $taxonomy ): bool {
		$taxonomy = sanitize_key( $taxonomy );
		if ( '' === $taxonomy || in_array( $taxonomy, self::BLOCKED_TAXONOMIES, true ) ) {
			return false;
		}
		$wl = self::archiveTaxonomies();
		return in_array( $taxonomy, $wl, true );
	}

	/**
	 * Whether a CPT post-type archive may be translated (public post type with a queryable archive,
	 * excluding the attachment pseudo type).
	 */
	public static function cptAllowed( string $post_type ): bool {
		return in_array( sanitize_key( $post_type ), self::cptTypes(), true );
	}

	/**
	 * Effective taxonomy whitelist. Manual `archive_taxonomies` entries first (validated against
	 * registered taxonomies); falls back to every public taxonomy minus blocked internals.
	 *
	 * @return array<int,string>
	 */
	public static function archiveTaxonomies(): array {
		$raw        = (array) Options::get( 'archive_taxonomies', array() );
		$out        = array();
		$hasRegistry = function_exists( 'taxonomy_exists' );
		foreach ( $raw as $tax ) {
			$t = sanitize_key( (string) $tax );
			if ( '' === $t || in_array( $t, self::BLOCKED_TAXONOMIES, true ) || in_array( $t, $out, true ) ) {
				continue;
			}
			if ( $hasRegistry && ! taxonomy_exists( $t ) ) {
				continue;
			}
			$out[] = $t;
		}
		// Manual whitelist wins verbatim (even when every entry was filtered out); empty = auto-detect.
		if ( ! empty( $raw ) ) {
			return $out;
		}
		if ( ! function_exists( 'get_taxonomies' ) ) {
			return array();
		}
		$all = (array) get_taxonomies( array( 'public' => true ), 'names' );
		foreach ( $all as $tax ) {
			$tax = (string) $tax;
			if ( '' !== $tax && ! in_array( $tax, self::BLOCKED_TAXONOMIES, true ) && ! in_array( $tax, $out, true ) ) {
				$out[] = $tax;
			}
		}
		return $out;
	}

	/**
	 * Newline-separated taxonomy whitelist pre-filled for the Admin editor: the stored whitelist when
	 * one exists, otherwise the auto-detected public taxonomy list — so users edit from a concrete
	 * list instead of having to collect slugs themselves. Saving the form materializes the list
	 * (newly registered taxonomies then require manual addition).
	 */
	public static function editorWhitelistLines(): string {
		return implode( "\n", self::archiveTaxonomies() );
	}

	/**
	 * Public post types with a queryable archive, minus attachments and `sitemap_exclude_cpts`.
	 *
	 * @return array<int,string>
	 */
	public static function cptTypes(): array {
		if ( ! function_exists( 'get_post_types' ) ) {
			return array();
		}
		$exRaw  = (string) Options::get( 'sitemap_exclude_cpts', 'ps_item' );
		$exCpts = (array) preg_split( '/[\s,]+/', strtolower( $exRaw ), -1, PREG_SPLIT_NO_EMPTY );
		$all    = (array) get_post_types( array( 'public' => true ), 'names' );
		$out    = array();
		foreach ( $all as $pt ) {
			$pt = sanitize_key( (string) $pt );
			if ( '' === $pt || 'attachment' === $pt || in_array( $pt, $exCpts, true ) || in_array( $pt, $out, true ) ) {
				continue;
			}
			$ptObj = function_exists( 'get_post_type_object' ) ? get_post_type_object( $pt ) : null;
			$hasArchive = ( is_object( $ptObj ) && ! empty( $ptObj->has_archive ) );
			if ( $hasArchive && function_exists( 'get_post_type_archive_link' ) ) {
				$link = get_post_type_archive_link( $pt );
				if ( ! is_string( $link ) || '' === $link ) {
					continue;
				}
			}
			if ( ! $hasArchive ) {
				continue;
			}
			$out[] = $pt;
		}
		return $out;
	}

	/* ---------------------------------------------------------------------------------------------
	 * Enumeration & scanning
	 * ------------------------------------------------------------------------------------------- */

	/**
	 * Enumerate every translatable archive view (excluding noindex & `exclude_paths` archives).
	 *
	 * @return array<int,array<string,mixed>> Entries: `key`, `url`, `label`, `kind` (`term`|`cpt`), `id`.
	 */
	public static function enumerate(): array {
		$out = array();
		if ( ! self::isEnabled() ) {
			return $out;
		}
		$hasSeo = class_exists( __NAMESPACE__ . '\\SeoHead' );
		if ( function_exists( 'get_terms' ) ) {
			$hideEmpty = function_exists( 'apply_filters' ) ? (bool) apply_filters( 'evot_archive_hide_empty', false ) : false;
			foreach ( self::archiveTaxonomies() as $tax ) {
				$terms = get_terms(
					array(
						'taxonomy'   => $tax,
						'hide_empty' => $hideEmpty,
						'number'     => 500,
					)
				);
				if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
					continue;
				}
				foreach ( $terms as $t ) {
					if ( ! is_object( $t ) || ! isset( $t->term_id ) || (int) $t->term_id <= 0 ) {
						continue;
					}
					$tid = (int) $t->term_id;
					if ( $hasSeo && SeoHead::isTermMarkedNoindex( $tid, $tax ) ) {
						continue;
					}
					$link = function_exists( 'get_term_link' ) ? get_term_link( $t ) : '';
					if ( is_wp_error( $link ) || ! is_string( $link ) || '' === $link ) {
						continue;
					}
					$linkPath = Router::stripHomePath( (string) parse_url( $link, PHP_URL_PATH ) );
					if ( Router::isExcludedPath( $linkPath ) ) {
						continue;
					}
					$out[] = array(
						'key'      => self::termCoverageKey( $tid ),
						'url'      => $link,
						'label'    => trim( (string) ( $t->name ?? '' ) ) . ' (' . $tax . ')',
						'kind'     => 'term',
						'id'       => $tid,
						'taxonomy' => $tax,
					);
				}
			}
		}
		if ( function_exists( 'get_post_type_archive_link' ) ) {
			foreach ( self::cptTypes() as $pt ) {
				if ( $hasSeo && SeoHead::isCptArchiveMarkedNoindex( $pt ) ) {
					continue;
				}
				$link = get_post_type_archive_link( $pt );
				if ( ! is_string( $link ) || '' === $link ) {
					continue;
				}
				$linkPath = Router::stripHomePath( (string) parse_url( $link, PHP_URL_PATH ) );
				if ( Router::isExcludedPath( $linkPath ) ) {
					continue;
				}
				$out[] = array(
					'key'   => self::cptCoverageKey( $pt ),
					'url'   => $link,
					'label' => $pt . ' archive',
					'kind'  => 'cpt',
					'id'    => $pt,
				);
			}
		}
		return $out;
	}

	/**
	 * Scan + translate every eligible archive within an optional wall-clock budget.
	 *
	 * @param array<int,string> $langs      Target languages (empty = all active target langs).
	 * @param int               $timeBudget Wall-clock budget in seconds (0 = unbounded).
	 * @param bool              $force      Rescan even when every target lang already passes the gate.
	 * @param array<int,int>    $skipKeys   Optional negative archive keys already processed in earlier forced auto legs.
	 * @return array<string,mixed>
	 */
	public static function scanAll( array $langs = array(), int $timeBudget = 0, bool $force = false, array $skipKeys = array() ): array {
		if ( ! self::isEnabled() ) {
			return array( 'ok' => false, 'message' => '归档页通道未启用，请先在后台勾选「启用归档页通道」并保存。' );
		}
		$targets = empty( $langs ) ? Options::targetLangs() : self::cleanLangs( $langs );
		if ( empty( $targets ) ) {
			return array( 'ok' => false, 'message' => '未启用任何目标语种，请先在「语种与前端切换器」勾选目标语言。' );
		}
		if ( ! LlmClient::isConfigured() ) {
			return array( 'ok' => false, 'message' => 'LLM API Key 未配置；请先在后台「模式 B」填写 API Key，或通过 AI 编程助手接管。' );
		}

		$hasTransients = function_exists( 'get_transient' ) && function_exists( 'set_transient' ) && function_exists( 'delete_transient' );
		if ( $hasTransients && get_transient( 'evot_queue_lock' ) ) {
			return array( 'ok' => false, 'message' => '翻译队列正在后台执行中，请稍候几秒再试。' );
		}
		if ( $hasTransients ) {
			set_transient( 'evot_queue_lock', 1, max( 120, $timeBudget + 60 ) );
		}

		try {
			$archives = self::enumerate();
			$deadline = $timeBudget > 0 ? microtime( true ) + (float) $timeBudget : 0.0;
			$skipSet  = array();
			foreach ( $skipKeys as $sk ) {
				$skipSet[ (int) $sk ] = true;
			}
			$stats    = array(
				'ok'               => true,
				'total'            => count( $archives ),
				'scanned'          => 0,
				'skipped_complete' => 0,
				'saved_segments'   => 0,
				'failed'           => 0,
				'remaining'        => 0,
				'budget_stopped'   => false,
				'done_keys'        => array(),
				'results'          => array(),
			);

			$touchedLangs      = array();
			$purgedArchiveUrls = array();
			foreach ( $archives as $arc ) {
				$arcKey = (int) $arc['key'];
				if ( isset( $skipSet[ $arcKey ] ) ) {
					++$stats['skipped_complete'];
					continue;
				}
				$wasComplete = self::archiveComplete( $arcKey, $targets );
				if ( ! $force && $wasComplete ) {
					++$stats['skipped_complete'];
					continue;
				}
				if ( $deadline > 0 && microtime( true ) >= $deadline ) {
					$stats['budget_stopped'] = true;
					++$stats['remaining'];
					continue;
				}
				$res = self::scanOne( $arc, $targets, false, $deadline );
				++$stats['scanned'];
				$arcSaved                 = (int) ( $res['saved'] ?? 0 );
				$stats['saved_segments'] += $arcSaved;
				$arcTouched               = (array) ( $res['touched_langs'] ?? array() );
				foreach ( $arcTouched as $tl ) {
					$touchedLangs[ (string) $tl ] = true;
				}
				$newlyUnlocked = ( ! $wasComplete && ! empty( $res['ok'] ) && empty( $res['remaining_langs'] ) );
				if ( $arcSaved > 0 || $newlyUnlocked ) {
					$pLangs = ! empty( $arcTouched ) ? $arcTouched : $targets;
					foreach ( self::archiveUrlsForLangs( (string) $arc['url'], $pLangs ) as $pu ) {
						$purgedArchiveUrls[ $pu ] = true;
					}
				}
				if ( ! empty( $res['budget_stopped'] ) ) {
					$stats['budget_stopped'] = true;
				}
				if ( empty( $res['ok'] ) ) {
					if ( ! empty( $res['budget_stopped'] ) ) {
						++$stats['remaining'];
					} else {
						++$stats['failed'];
					}
				} elseif ( ! empty( $res['remaining_langs'] ) ) {
					++$stats['remaining'];
				} else {
					$stats['done_keys'][] = $arcKey;
				}
				$stats['results'][] = $res;
			}

			// Compile global.php ONCE per affected language across the whole batch (eliminates O(N*L) write amplification).
			foreach ( array_keys( $touchedLangs ) as $lc ) {
				BundleStore::compileSnapshot( (string) $lc, 0 );
			}
			if ( ! empty( $purgedArchiveUrls ) ) {
				CacheBridge::purgeUrls( array_keys( $purgedArchiveUrls ), array_keys( $touchedLangs ) );
			}
			$stats['message'] = sprintf(
				'归档扫描完成：共 %d 个归档，本次扫描 %d 个（新译 %d 段，跳过已达标 %d 个，失败 %d，剩余 %d）。',
				$stats['total'],
				$stats['scanned'],
				$stats['saved_segments'],
				$stats['skipped_complete'],
				$stats['failed'],
				$stats['remaining']
			);
			return $stats;
		} finally {
			if ( $hasTransients ) {
				delete_transient( 'evot_queue_lock' );
			}
		}
	}

	/**
	 * Whether every target lang already passes the gate for an archive key.
	 *
	 * @param int               $key    Negative archive coverage key.
	 * @param array<int,string> $langs  Target languages.
	 */
	public static function archiveComplete( int $key, array $langs ): bool {
		if ( 0 === $key ) {
			return false;
		}
		foreach ( $langs as $lc ) {
			if ( ! self::isArchiveIndexable( (string) $lc, $key ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Scan + translate ONE archive: full-page fetch -> per-lang dirty vs global dictionary ->
	 * TM/verbatim autofill -> LLM engine (grouped by exact missing-lang subset) -> persist into `post_id=0`
	 * global dictionary -> recompute coverage negative key.
	 *
	 * @param array<string,mixed> $archive          Entry from `enumerate()`.
	 * @param array<int,string>   $langs            Target languages.
	 * @param bool                $compileSnapshots Whether to compile `global.php` immediately (false when batched by `scanAll`).
	 * @param float               $deadline         Optional microtime wall-clock deadline forwarded to `LlmClient::translateUnits`.
	 * @return array<string,mixed>
	 */
	public static function scanOne( array $archive, array $langs = array(), bool $compileSnapshots = true, float $deadline = 0.0 ): array {
		$langs   = $langs ? self::cleanLangs( $langs ) : Options::targetLangs();
		$key     = (int) ( $archive['key'] ?? 0 );
		$out     = array(
			'ok'            => false,
			'key'           => $key,
			'url'           => (string) ( $archive['url'] ?? '' ),
			'label'         => (string) ( $archive['label'] ?? '' ),
			'saved'         => 0,
			'total'         => 0,
			'touched_langs' => array(),
		);
		if ( 0 === $key || '' === trim( $out['url'] ) || empty( $langs ) ) {
			$out['error'] = 'invalid_archive_or_langs';
			return $out;
		}

		// 1) Whole rendered archive HTML, READ-ONLY (never touches homepage postId=0 coverage/meta or site-wide js_ui).
		$bundle = DomExtractor::extractBundle( 0, $out['url'], $langs, '', false, array( 'include_js' => false ) );
		if ( empty( $bundle['fetch_ok'] ) || ( (int) ( $bundle['segment_count'] ?? 0 ) ) <= 0 ) {
			$out['error'] = (string) ( ! empty( $bundle['fetch_error'] ) ? $bundle['fetch_error'] : 'archive_fetch_failed' );
			return $out;
		}
		$segments     = (array) ( $bundle['segments'] ?? array() );
		$out['total'] = count( $segments );

		// 2) Per-lang dirty segments against the global dictionary (archives render with global.php only).
		$segByHash   = array();
		$mapsByLang  = array();
		$dirtyByLang = array();
		foreach ( $segments as $seg ) {
			$h               = (string) ( $seg['seg_hash'] ?? '' );
			$segByHash[ $h ] = $seg;
		}
		foreach ( $langs as $lc ) {
			$lcStr                 = (string) $lc;
			$map                   = BundleStore::loadRenderMap( $lcStr, 0 );
			$mapsByLang[ $lcStr ]  = $map;
			$dirtyByLang[ $lcStr ] = array();
			foreach ( $segByHash as $h => $seg ) {
				if ( ! isset( $map[ $h ] ) || '' === trim( (string) $map[ $h ] ) ) {
					$dirtyByLang[ $lcStr ][ $h ] = true;
				}
			}
		}

		$needLangs = array();
		$union     = array();
		foreach ( $dirtyByLang as $lc => $hSet ) {
			if ( ! empty( $hSet ) ) {
				$needLangs[] = $lc;
				foreach ( array_keys( $hSet ) as $h ) {
					$union[ $h ] = true;
				}
			}
		}
		if ( empty( $union ) ) {
			foreach ( $langs as $lc ) {
				BundleStore::updateCoverage( (string) $lc, $key, 100.0 );
			}
			$out['ok']              = true;
			$out['coverage']        = array_fill_keys( array_map( 'strval', $langs ), 100.0 );
			$out['remaining_langs'] = array();
			return $out;
		}

		// 2b) Zero-token verbatim & TranslationMemory autofill before spending LLM calls (v1.5.3).
		$savedTotal    = 0;
		$compiledLangs = array();
		$tmHintsByLang = array();
		$tmItems       = array();
		foreach ( array_keys( $union ) as $h ) {
			$seg       = $segByHash[ $h ];
			$tmItems[] = array(
				'seg_hash' => (string) $seg['seg_hash'],
				'ctx'      => (string) $seg['ctx'],
				'source'   => (string) $seg['source'],
			);
		}
		$autoByLang = array();
		foreach ( $needLangs as $lc ) {
			foreach ( array_keys( $dirtyByLang[ $lc ] ) as $h ) {
				$s = (string) $segByHash[ $h ]['source'];
				$c = (string) $segByHash[ $h ]['ctx'];
				if ( Glossary::isNonTranslatableToken( $s ) ) {
					$chk = Glossary::validateIntegrity( $s, $s, $c );
					if ( ! empty( $chk['valid'] ) ) {
						$autoByLang[ $lc ][ $h ] = $s;
					}
				}
			}
		}
		if ( class_exists( __NAMESPACE__ . '\\TranslationMemory' ) && method_exists( __NAMESPACE__ . '\\TranslationMemory', 'autofillMulti' ) ) {
			$tmRes = TranslationMemory::autofillMulti( $needLangs, $tmItems );
			foreach ( $needLangs as $lc ) {
				$lr = (array) ( $tmRes[ $lc ] ?? array() );
				foreach ( (array) ( $lr['filled'] ?? array() ) as $fh => $fdst ) {
					if ( isset( $dirtyByLang[ $lc ][ $fh ] ) && ! isset( $autoByLang[ $lc ][ $fh ] ) && '' !== trim( (string) $fdst ) ) {
						$chk = Glossary::validateIntegrity( (string) $segByHash[ $fh ]['source'], (string) $fdst, (string) $segByHash[ $fh ]['ctx'] );
						if ( ! empty( $chk['valid'] ) ) {
							$autoByLang[ $lc ][ $fh ] = trim( (string) $fdst );
						}
					}
				}
				if ( ! empty( $lr['hints'] ) && is_array( $lr['hints'] ) ) {
					$tmHintsByLang[ $lc ] = $lr['hints'];
				}
			}
		}
		foreach ( $autoByLang as $lc => $hMap ) {
			$saveItems = array();
			foreach ( $hMap as $h => $tr ) {
				$saveItems[] = array(
					'seg_hash'   => (string) $h,
					'ctx'        => (string) $segByHash[ $h ]['ctx'],
					'source'     => (string) $segByHash[ $h ]['source'],
					'translated' => $tr,
				);
			}
			if ( ! empty( $saveItems ) ) {
				$sRes  = BundleStore::saveSegments( (string) $lc, $saveItems, 0, 1, false, false );
				$saved = (int) ( $sRes['saved'] ?? 0 );
				if ( $saved > 0 ) {
					$savedTotal += $saved;
					$compiledLangs[ (string) $lc ] = true;
					foreach ( $hMap as $h => $tr ) {
						$mapsByLang[ $lc ][ $h ] = $tr;
						unset( $dirtyByLang[ $lc ][ $h ] );
					}
				}
			}
		}

		// Rebuild remaining dirty langs after zero-token autofills.
		$remLangs = array();
		$remUnion = array();
		foreach ( $dirtyByLang as $lc => $hSet ) {
			if ( ! empty( $hSet ) ) {
				$remLangs[] = $lc;
				foreach ( array_keys( $hSet ) as $h ) {
					$remUnion[ $h ] = true;
				}
			}
		}

		// 3) LLM translation grouped strictly by each segment's exact missing-language subset (zero redundant per-lang work!).
		$units          = array();
		$llmRes         = array( 'ok' => true, 'units' => array(), 'errors' => array() );
		$failedLangs    = array();
		$llmSavedByLang = array();
		$firstErr       = '';
		if ( ! empty( $remUnion ) ) {
			$summary  = ( $out['label'] ? $out['label'] . ' — ' : '' ) . $out['url'];
			$useMulti = (bool) Options::get( 'multi_lang_requests', 1 );
			if ( $useMulti && count( $remLangs ) > 1 ) {
				$groups = array();
				foreach ( array_keys( $remUnion ) as $h ) {
					$hLangs = array();
					foreach ( $remLangs as $lc ) {
						if ( isset( $dirtyByLang[ $lc ][ $h ] ) ) {
							$hLangs[] = $lc;
						}
					}
					if ( empty( $hLangs ) ) {
						continue;
					}
					$gKey = implode( ',', $hLangs );
					if ( ! isset( $groups[ $gKey ] ) ) {
						$groups[ $gKey ] = array( 'langs' => $hLangs, 'items' => array() );
					}
					$seg  = $segByHash[ $h ];
					$item = array(
						'seg_hash' => (string) $seg['seg_hash'],
						'ctx'      => (string) $seg['ctx'],
						'source'   => (string) $seg['source'],
					);
					foreach ( $hLangs as $glc ) {
						if ( ! empty( $tmHintsByLang[ $glc ][ $h ] ) && is_array( $tmHintsByLang[ $glc ][ $h ] ) ) {
							$item['hints'][ $glc ] = $tmHintsByLang[ $glc ][ $h ];
						}
					}
					$groups[ $gKey ]['items'][] = $item;
				}
				foreach ( $groups as $grp ) {
					foreach ( LlmClient::chunkItems( $grp['items'], count( $grp['langs'] ) ) as $chunk ) {
						$units[] = array(
							'langs'   => $grp['langs'],
							'items'   => $chunk,
							'summary' => $summary,
						);
					}
				}
			} else {
				foreach ( $remLangs as $lc ) {
					$lcItems = array();
					foreach ( array_keys( $dirtyByLang[ $lc ] ) as $h ) {
						$seg  = $segByHash[ $h ];
						$item = array(
							'seg_hash' => (string) $seg['seg_hash'],
							'ctx'      => (string) $seg['ctx'],
							'source'   => (string) $seg['source'],
						);
						if ( ! empty( $tmHintsByLang[ $lc ][ $h ] ) && is_array( $tmHintsByLang[ $lc ][ $h ] ) ) {
							$item['hints'][ $lc ] = $tmHintsByLang[ $lc ][ $h ];
						}
						$lcItems[] = $item;
					}
					foreach ( LlmClient::chunkItems( $lcItems, 1 ) as $chunk ) {
						$units[] = array(
							'langs'   => array( $lc ),
							'items'   => $chunk,
							'summary' => $summary,
						);
					}
				}
			}

			if ( ! empty( $units ) ) {
				$exec = array( 'concurrency' => Options::pipelineInt( 'llm_concurrency' ) );
				if ( $deadline > 0 ) {
					$exec['deadline'] = $deadline;
				}
				$llmRes = LlmClient::translateUnits( $units, array(), $exec );

				// 4) Persist per lang into the global dictionary (`post_id=0`), protecting human locks & tracking per-lang failures.
				foreach ( (array) ( $llmRes['units'] ?? array() ) as $ui => $uOut ) {
					$uLangs = (array) ( $uOut['langs'] ?? ( $units[ $ui ]['langs'] ?? array() ) );
					$uTrans = (array) ( $uOut['translations'] ?? array() );
					if ( empty( $uOut['ok'] ) ) {
						if ( '' === $firstErr && ! empty( $uOut['error'] ) ) {
							$firstErr = (string) $uOut['error'];
						}
						foreach ( $uLangs as $ulc ) {
							$failedLangs[ (string) $ulc ] = true;
						}
					}
					$unitValidByLang = array();
					foreach ( $uTrans as $lc => $hashMap ) {
						$lcStr     = (string) $lc;
						$saveItems = array();
						foreach ( (array) $hashMap as $h => $tr ) {
							$tr = trim( (string) $tr );
							if ( '' === $tr || ! isset( $segByHash[ $h ] ) ) {
								continue;
							}
							$saveItems[] = array(
								'seg_hash'   => (string) $h,
								'ctx'        => (string) $segByHash[ $h ]['ctx'],
								'source'     => (string) $segByHash[ $h ]['source'],
								'translated' => $tr,
							);
						}
						if ( empty( $saveItems ) ) {
							continue;
						}
						$unitValidByLang[ $lcStr ] = count( $saveItems );
						$saveRes                   = BundleStore::saveSegments( $lcStr, $saveItems, 0, 1, false, false );
						$saved                     = (int) ( $saveRes['saved'] ?? 0 );
						if ( $saved > 0 ) {
							$savedTotal               += $saved;
							$llmSavedByLang[ $lcStr ]  = (int) ( $llmSavedByLang[ $lcStr ] ?? 0 ) + $saved;
							$compiledLangs[ $lcStr ]   = true;
							foreach ( $saveItems as $si ) {
								$mapsByLang[ $lcStr ][ $si['seg_hash'] ] = $si['translated'];
							}
						}
					}
					foreach ( $uLangs as $ulc ) {
						$ulcStr = (string) $ulc;
						if ( empty( $unitValidByLang[ $ulcStr ] ) ) {
							$failedLangs[ $ulcStr ] = true;
						}
					}
				}
			}
		}

		$out['budget_stopped'] = ! empty( $llmRes['stats']['budget_stopped'] );

		$out['touched_langs'] = array_keys( $compiledLangs );
		if ( $compileSnapshots ) {
			foreach ( $out['touched_langs'] as $lc ) {
				BundleStore::compileSnapshot( (string) $lc, 0 );
			}
		}
		$out['saved'] = $savedTotal;

		// 5) Recompute per-lang coverage from the refreshed dictionary and write negative keys.
		// NEVER write coverage for a language whose LLM unit failed with 0 LLM saves (prevents Mode A deindexation & fake 0.0 under gate=0).
		$remaining         = array();
		$coverage          = array();
		$failedNoSaveLangs = array();
		$completedAny      = false;
		$gate              = (float) Options::get( 'indexation_gate_pct', 95 );
		foreach ( $langs as $lc ) {
			$lcStr = (string) $lc;
			if ( ! empty( $failedLangs[ $lcStr ] ) && (int) ( $llmSavedByLang[ $lcStr ] ?? 0 ) === 0 ) {
				$failedNoSaveLangs[] = $lcStr;
				$remaining[]         = $lcStr;
				continue;
			}
			$map  = $compileSnapshots ? BundleStore::loadRenderMap( $lcStr, 0 ) : ( $mapsByLang[ $lcStr ] ?? array() );
			$done = 0;
			foreach ( $segByHash as $h => $seg ) {
				if ( isset( $map[ $h ] ) && '' !== trim( (string) $map[ $h ] ) ) {
					++$done;
				}
			}
			$pct = $out['total'] > 0 ? round( ( $done / $out['total'] ) * 100, 1 ) : 0.0;
			BundleStore::updateCoverage( $lcStr, $key, $pct );
			$coverage[ $lcStr ] = $pct;
			if ( $done < $out['total'] && ( $gate <= 0 || $pct < $gate ) ) {
				$remaining[] = $lcStr;
			} else {
				$completedAny = true;
			}
		}
		$out['coverage']        = $coverage;
		$out['remaining_langs'] = $remaining;
		if ( ! empty( $failedNoSaveLangs ) ) {
			$out['failed_langs'] = $failedNoSaveLangs;
		}
		if ( ! empty( $failedNoSaveLangs ) && ! $completedAny ) {
			$out['error'] = '' !== $firstErr ? $firstErr : 'archive_llm_failed';
			$out['ok']    = false;
			return $out;
		}
		$out['ok'] = true;
		return $out;
	}

	/* ---------------------------------------------------------------------------------------------
	 * Mode A (Zero-API-Key) Compact Archive Work Protocol (v1.5.3)
	 * ------------------------------------------------------------------------------------------- */

	/**
	 * Locate an eligible archive descriptor by its negative coverage key.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function findArchiveByKey( int $key ) {
		if ( $key >= 0 ) {
			return null;
		}
		foreach ( self::enumerate() as $arc ) {
			if ( (int) ( $arc['key'] ?? 0 ) === $key ) {
				return $arc;
			}
		}
		return null;
	}

	/**
	 * Mode A: Claim a compact dirty-only translation package for one archive (or auto-pick the first incomplete archive).
	 * Zero LLM API key required; runs TM/verbatim autofill server-side first and returns compact short IDs + rules once.
	 *
	 * @param int               $key         Negative archive coverage key (0 = auto-pick first incomplete archive).
	 * @param array<int,string> $langs       Target languages (empty = all active target langs).
	 * @param string            $rawHtml     Optional caller-provided rendered archive HTML.
	 * @param array<int,int>    $excludeKeys Negative keys to skip during `$key === 0` auto-pick (avoids head-of-line blocking).
	 * @return array<string,mixed>
	 */
	public static function extractArchiveWork( int $key = 0, array $langs = array(), string $rawHtml = '', array $excludeKeys = array() ): array {
		if ( ! self::isEnabled() ) {
			return array( 'ok' => false, 'error' => 'translate_archives_disabled', 'message' => '归档页通道未启用。' );
		}
		if ( $key > 0 ) {
			return array( 'ok' => false, 'key' => $key, 'error' => 'unknown_archive_key', 'message' => '无效的归档 key（必须为负数或 0）。' );
		}
		$targets = empty( $langs ) ? Options::targetLangs() : self::cleanLangs( $langs );
		if ( empty( $targets ) ) {
			return array( 'ok' => false, 'error' => 'no_target_langs', 'message' => '未启用任何目标语种。' );
		}

		$excludeSet = array();
		foreach ( $excludeKeys as $ek ) {
			$excludeSet[ (int) $ek ] = true;
		}

		$archives    = self::enumerate();
		$targetArc   = null;
		$wasComplete = false;
		$remaining   = 0;
		foreach ( $archives as $arc ) {
			$ak       = (int) $arc['key'];
			$complete = self::archiveComplete( $ak, $targets );
			if ( ! $complete ) {
				++$remaining;
			}
			if ( $key < 0 && $ak === $key ) {
				$targetArc   = $arc;
				$wasComplete = $complete;
			} elseif ( 0 === $key && null === $targetArc && ! $complete && ! isset( $excludeSet[ $ak ] ) ) {
				$targetArc   = $arc;
				$wasComplete = false;
			}
		}

		if ( null === $targetArc ) {
			if ( $key < 0 ) {
				return array( 'ok' => false, 'key' => $key, 'error' => 'unknown_archive_key', 'message' => '未找到对应的归档页 key。' );
			}
			return array(
				'ok'                 => true,
				'key'                => 0,
				'items'              => array(),
				'remaining_archives' => $remaining,
			);
		}

		$ak     = (int) $targetArc['key'];
		$bundle = DomExtractor::extractBundle( 0, (string) $targetArc['url'], $targets, $rawHtml, false, array( 'include_js' => false ) );
		if ( empty( $bundle['fetch_ok'] ) || (int) ( $bundle['segment_count'] ?? 0 ) <= 0 ) {
			return array(
				'ok'           => false,
				'key'          => $ak,
				'url'          => (string) $targetArc['url'],
				'fetch_source' => (string) ( $bundle['fetch_source'] ?? 'failed' ),
				'error'        => (string) ( ! empty( $bundle['fetch_error'] ) ? $bundle['fetch_error'] : 'archive_fetch_failed' ),
			);
		}

		$segByHash   = array();
		$dirtyByLang = array();
		foreach ( (array) ( $bundle['segments'] ?? array() ) as $seg ) {
			$h               = (string) ( $seg['seg_hash'] ?? '' );
			$segByHash[ $h ] = $seg;
		}
		foreach ( $targets as $lc ) {
			$map                = BundleStore::loadRenderMap( (string) $lc, 0 );
			$dirtyByLang[ $lc ] = array();
			foreach ( $segByHash as $h => $seg ) {
				if ( ! isset( $map[ $h ] ) || '' === trim( (string) $map[ $h ] ) ) {
					$dirtyByLang[ $lc ][ $h ] = true;
				}
			}
		}

		// Server-side zero-token verbatim & TM autofill first.
		$autofilled    = 0;
		$touchedAuto   = array();
		$tmHintsByLang = array();
		$unionHashes   = array();
		$needLangs     = array();
		foreach ( $dirtyByLang as $lc => $hSet ) {
			if ( ! empty( $hSet ) ) {
				$needLangs[] = $lc;
				foreach ( array_keys( $hSet ) as $h ) {
					$unionHashes[ $h ] = true;
				}
			}
		}
		if ( ! empty( $unionHashes ) ) {
			$tmItems = array();
			foreach ( array_keys( $unionHashes ) as $h ) {
				$tmItems[] = array(
					'seg_hash' => $h,
					'ctx'      => (string) $segByHash[ $h ]['ctx'],
					'source'   => (string) $segByHash[ $h ]['source'],
				);
			}
			$autoByLang = array();
			foreach ( $needLangs as $lc ) {
				foreach ( array_keys( $dirtyByLang[ $lc ] ) as $h ) {
					$s = (string) $segByHash[ $h ]['source'];
					$c = (string) $segByHash[ $h ]['ctx'];
					if ( Glossary::isNonTranslatableToken( $s ) && ! empty( Glossary::validateIntegrity( $s, $s, $c )['valid'] ) ) {
						$autoByLang[ $lc ][ $h ] = $s;
					}
				}
			}
			if ( class_exists( __NAMESPACE__ . '\\TranslationMemory' ) && method_exists( __NAMESPACE__ . '\\TranslationMemory', 'autofillMulti' ) ) {
				$tmRes = TranslationMemory::autofillMulti( $needLangs, $tmItems );
				foreach ( $needLangs as $lc ) {
					$lr = (array) ( $tmRes[ $lc ] ?? array() );
					foreach ( (array) ( $lr['filled'] ?? array() ) as $fh => $fdst ) {
						if ( isset( $dirtyByLang[ $lc ][ $fh ] ) && ! isset( $autoByLang[ $lc ][ $fh ] ) && '' !== trim( (string) $fdst ) ) {
							if ( ! empty( Glossary::validateIntegrity( (string) $segByHash[ $fh ]['source'], (string) $fdst, (string) $segByHash[ $fh ]['ctx'] )['valid'] ) ) {
								$autoByLang[ $lc ][ $fh ] = trim( (string) $fdst );
							}
						}
					}
					if ( ! empty( $lr['hints'] ) && is_array( $lr['hints'] ) ) {
						$tmHintsByLang[ $lc ] = $lr['hints'];
					}
				}
			}
			foreach ( $autoByLang as $lc => $hMap ) {
				$saveItems = array();
				foreach ( $hMap as $h => $tr ) {
					$saveItems[] = array(
						'seg_hash'   => $h,
						'ctx'        => (string) $segByHash[ $h ]['ctx'],
						'source'     => (string) $segByHash[ $h ]['source'],
						'translated' => $tr,
					);
				}
				if ( ! empty( $saveItems ) ) {
					$sRes = BundleStore::saveSegments( (string) $lc, $saveItems, 0, 1, false, false );
					if ( (int) ( $sRes['saved'] ?? 0 ) > 0 ) {
						$autofilled                 += (int) $sRes['saved'];
						$touchedAuto[ (string) $lc ] = true;
						foreach ( array_keys( $hMap ) as $h ) {
							unset( $dirtyByLang[ $lc ][ $h ] );
						}
					}
				}
			}
			foreach ( array_keys( $touchedAuto ) as $lc ) {
				BundleStore::compileSnapshot( (string) $lc, 0 );
			}
		}

		// Collect remaining dirty items for Mode A agent.
		$remHashes = array();
		$pkgLangs  = array();
		foreach ( $dirtyByLang as $lc => $hSet ) {
			if ( ! empty( $hSet ) ) {
				$pkgLangs[] = $lc;
				foreach ( array_keys( $hSet ) as $h ) {
					$remHashes[ $h ] = true;
				}
			}
		}

		if ( empty( $remHashes ) ) {
			$cov = array();
			foreach ( $targets as $lc ) {
				BundleStore::updateCoverage( (string) $lc, $ak, 100.0 );
				$cov[ $lc ] = 100.0;
			}
			if ( $autofilled > 0 || ! $wasComplete ) {
				$tLangs = ! empty( $touchedAuto ) ? array_keys( $touchedAuto ) : $targets;
				CacheBridge::purgeUrls( self::archiveUrlsForLangs( (string) $targetArc['url'], $tLangs ), $tLangs );
			}
			return array(
				'ok'                 => true,
				'key'                => $ak,
				'url'                => (string) $targetArc['url'],
				'label'              => (string) $targetArc['label'],
				'items'              => array(),
				'autofilled'         => $autofilled,
				'coverage'           => $cov,
				'complete'           => true,
				'remaining_archives' => $wasComplete ? $remaining : max( 0, $remaining - 1 ),
			);
		}

		// Generate short IDs collision-free against ALL archive segments (not just one lang subset).
		$allHashes = array_keys( $segByHash );
		$hashList  = array_keys( $remHashes );
		$shortMap  = class_exists( __NAMESPACE__ . '\\WorkPackages' ) && method_exists( __NAMESPACE__ . '\\WorkPackages', 'shortIds' )
			? WorkPackages::shortIds( $allHashes )
			: array();
		if ( empty( $shortMap ) ) {
			foreach ( $allHashes as $h ) {
				$shortMap[ $h ] = substr( $h, 0, 8 );
			}
		}

		$allSegments = array();
		$allIdMeta   = array();
		foreach ( $segByHash as $sh => $seg ) {
			$shStr                 = (string) $sh;
			$allSegments[ $shStr ] = array(
				'c' => (string) $seg['ctx'],
				's' => (string) $seg['source'],
			);
			$fullSid               = (string) ( $shortMap[ $shStr ] ?? substr( $shStr, 0, 8 ) );
			$allIdMeta[ $fullSid ] = array(
				'h' => $shStr,
				'c' => (string) $seg['ctx'],
				's' => (string) $seg['source'],
			);
		}

		$itemsOut  = array();
		$relChunks = array();
		foreach ( $hashList as $h ) {
			$sid    = (string) ( $shortMap[ $h ] ?? substr( $h, 0, 8 ) );
			$seg    = $segByHash[ $h ];
			$mLangs = array();
			foreach ( $pkgLangs as $lc ) {
				if ( isset( $dirtyByLang[ $lc ][ $h ] ) ) {
					$mLangs[] = $lc;
				}
			}
			$relChunks[] = (string) $seg['source'];
			$entry       = array(
				'id' => $sid,
				's'  => (string) $seg['source'],
			);
			if ( 'body' !== (string) $seg['ctx'] ) {
				$entry['c'] = (string) $seg['ctx'];
			}
			if ( count( $mLangs ) < count( $pkgLangs ) ) {
				$entry['l'] = $mLangs;
			}
			$tmHint = array();
			foreach ( $mLangs as $lc ) {
				if ( isset( $tmHintsByLang[ $lc ][ $h ]['dst'] ) && '' !== (string) $tmHintsByLang[ $lc ][ $h ]['dst'] ) {
					$tmHint['src'] = (string) ( $tmHintsByLang[ $lc ][ $h ]['src'] ?? '' );
					$tmHint[ $lc ] = (string) $tmHintsByLang[ $lc ][ $h ]['dst'];
				}
			}
			if ( ! empty( $tmHint ) ) {
				$entry['tm'] = $tmHint;
			}
			$itemsOut[] = $entry;
		}

		// Cache fresh full `all_segments` + deterministic archive-wide `id_map` in a 15-min transient so:
		//  - concurrent per-lang `/archives/work` calls never clobber each other's IDs, AND
		//  - edited archives never retain deleted ghost hashes in `all_hashes` that would cap coverage below 100%.
		if ( function_exists( 'set_transient' ) ) {
			$prevCache = function_exists( 'get_transient' ) ? get_transient( 'evot_arc_work_' . abs( $ak ) ) : null;
			$prevIdMap = is_array( $prevCache ) && isset( $prevCache['id_map'] ) && is_array( $prevCache['id_map'] ) ? $prevCache['id_map'] : array();
			$mergedIds = $allIdMeta;
			foreach ( $prevIdMap as $pSid => $pMeta ) {
				$pHash = is_array( $pMeta ) ? (string) ( $pMeta['h'] ?? '' ) : '';
				if ( '' !== $pHash && isset( $allSegments[ $pHash ] ) && ! isset( $mergedIds[ $pSid ] ) ) {
					$mergedIds[ $pSid ] = $pMeta;
				}
			}
			set_transient(
				'evot_arc_work_' . abs( $ak ),
				array(
					'key'          => $ak,
					'url'          => (string) $targetArc['url'],
					'label'        => (string) $targetArc['label'],
					'langs'        => $targets,
					'all_hashes'   => array_keys( $allSegments ),
					'all_segments' => $allSegments,
					'id_map'       => $mergedIds,
				),
				900
			);
		}

		return array(
			'ok'                 => true,
			'key'                => $ak,
			'url'                => (string) $targetArc['url'],
			'label'              => (string) $targetArc['label'],
			'langs'              => $pkgLangs,
			'rules'              => Glossary::buildMultiLangPromptRules( $pkgLangs, array(), implode( "\n", $relChunks ) ),
			'fmt'                => 'Submit: POST /archives/submit {"key":' . $ak . ',"t":{"<id>":{"<lang>":"<translation>"}}}',
			'items'              => $itemsOut,
			'autofilled'         => $autofilled,
			'remaining_archives' => $remaining,
		);
	}

	/**
	 * Mode A: Submit compact translations for an archive key, enforce 5D integrity checks, persist `status = 2`
	 * into `post_id = 0` global dictionary, compile snapshots ONCE per language, update negative coverage key, and purge cache.
	 *
	 * @param int                               $key          Negative archive coverage key.
	 * @param array<string,array<string,mixed>> $translations Map of `[short_id|seg_hash => [lang => translated]]`.
	 * @param array<int,string>                 $langs        Optional target language filter.
	 * @return array<string,mixed>
	 */
	public static function submitArchiveTranslations( int $key, array $translations, array $langs = array() ): array {
		if ( ! self::isEnabled() ) {
			return array( 'ok' => false, 'error' => 'translate_archives_disabled', 'message' => '归档页通道未启用。' );
		}
		if ( $key >= 0 || empty( $translations ) ) {
			return array( 'ok' => false, 'error' => 'invalid_archive_payload', 'message' => '缺少有效的归档 key 或译文 t。' );
		}

		$targets = empty( $langs ) ? Options::targetLangs() : self::cleanLangs( $langs );
		if ( empty( $targets ) ) {
			return array( 'ok' => false, 'key' => $key, 'error' => 'no_target_langs', 'message' => '未启用任何目标语种。' );
		}
		$cached      = function_exists( 'get_transient' ) ? get_transient( 'evot_arc_work_' . abs( $key ) ) : null;
		$idMap       = is_array( $cached ) && isset( $cached['id_map'] ) && is_array( $cached['id_map'] ) ? $cached['id_map'] : array();
		$allSegments = is_array( $cached ) && isset( $cached['all_segments'] ) && is_array( $cached['all_segments'] ) ? $cached['all_segments'] : array();
		$allH        = ! empty( $allSegments )
			? array_keys( $allSegments )
			: ( is_array( $cached ) && isset( $cached['all_hashes'] ) && is_array( $cached['all_hashes'] ) ? $cached['all_hashes'] : array() );
		$arcUrl      = is_array( $cached ) ? (string) ( $cached['url'] ?? '' ) : '';

		if ( empty( $allSegments ) ) {
			$arc = self::findArchiveByKey( $key );
			if ( null === $arc ) {
				return array( 'ok' => false, 'error' => 'unknown_archive_key', 'message' => '未找到对应的归档页 key。' );
			}
			$arcUrl = (string) $arc['url'];
			$bundle = DomExtractor::extractBundle( 0, $arcUrl, $targets, '', false, array( 'include_js' => false ) );
			if ( empty( $bundle['fetch_ok'] ) || empty( $bundle['segments'] ) ) {
				return array(
					'ok'           => false,
					'key'          => $key,
					'url'          => $arcUrl,
					'fetch_source' => (string) ( $bundle['fetch_source'] ?? 'failed' ),
					'error'        => (string) ( ! empty( $bundle['fetch_error'] ) ? $bundle['fetch_error'] : 'archive_fetch_failed' ),
				);
			}
			$allH = array();
			foreach ( (array) $bundle['segments'] as $seg ) {
				$sh                 = (string) $seg['seg_hash'];
				$allH[]             = $sh;
				$allSegments[ $sh ] = array( 'c' => (string) $seg['ctx'], 's' => (string) $seg['source'] );
			}
		}

		$hasResolver    = class_exists( __NAMESPACE__ . '\\WorkPackages' ) && method_exists( __NAMESPACE__ . '\\WorkPackages', 'resolveId' );
		$acceptedByLang = array();
		$rejected       = array();
		$acceptedCount  = 0;
		foreach ( $translations as $rawId => $langMap ) {
			$rid = trim( (string) $rawId );
			if ( ! is_array( $langMap ) ) {
				$rejected[ $rid ] = 'unknown_id';
				continue;
			}
			$meta = null;
			if ( isset( $idMap[ $rid ] ) ) {
				$meta = $idMap[ $rid ];
			} elseif ( isset( $allSegments[ $rid ] ) ) {
				$meta = array(
					'h' => $rid,
					'c' => (string) $allSegments[ $rid ]['c'],
					's' => (string) $allSegments[ $rid ]['s'],
				);
			} elseif ( ! empty( $allH ) ) {
				$resolved = '';
				if ( $hasResolver ) {
					$resolved = WorkPackages::resolveId( $rid, $allH );
				} elseif ( 1 === preg_match( '/^[a-f0-9]{6,40}$/', $rid ) ) {
					foreach ( $allH as $candH ) {
						if ( 0 === strncmp( (string) $candH, $rid, strlen( $rid ) ) ) {
							if ( '' !== $resolved ) {
								$resolved = '!ambiguous';
								break;
							}
							$resolved = (string) $candH;
						}
					}
				}
				if ( '!ambiguous' === $resolved ) {
					$rejected[ $rid ] = 'ambiguous_id';
					continue;
				}
				if ( '' !== $resolved && isset( $allSegments[ $resolved ] ) ) {
					$meta = array(
						'h' => $resolved,
						'c' => (string) $allSegments[ $resolved ]['c'],
						's' => (string) $allSegments[ $resolved ]['s'],
					);
				}
			}
			if ( null === $meta ) {
				$rejected[ $rid ] = 'unknown_id';
				continue;
			}
			foreach ( $langMap as $lc => $trRaw ) {
				$lc = sanitize_key( strtolower( (string) $lc ) );
				if ( '' === $lc || ! in_array( $lc, $targets, true ) ) {
					$rejected[ $rid . ':' . $lc ] = 'invalid_lang';
					continue;
				}
				if ( ! is_string( $trRaw ) || '' === trim( $trRaw ) ) {
					$rejected[ $rid . ':' . $lc ] = 'expected_non_empty_string';
					continue;
				}
				$tr  = trim( $trRaw );
				$chk = Glossary::validateIntegrity( (string) $meta['s'], $tr, (string) $meta['c'] );
				if ( empty( $chk['valid'] ) ) {
					$rejected[ $rid . ':' . $lc ] = implode( '; ', (array) ( $chk['reasons'] ?? array( 'integrity_failed' ) ) );
					continue;
				}
				$acceptedByLang[ $lc ][] = array(
					'seg_hash'   => (string) $meta['h'],
					'ctx'        => (string) $meta['c'],
					'source'     => (string) $meta['s'],
					'translated' => $tr,
				);
				++$acceptedCount;
			}
		}

		if ( 0 === $acceptedCount ) {
			return array(
				'ok'       => false,
				'key'      => $key,
				'error'    => 'all_rejected',
				'accepted' => 0,
				'saved'    => 0,
				'rejected' => $rejected,
			);
		}

		$savedTotal = 0;
		foreach ( $acceptedByLang as $lc => $rows ) {
			$sRes        = BundleStore::saveSegments( (string) $lc, $rows, 0, 2, true, false );
			$savedTotal += (int) ( $sRes['saved'] ?? 0 );
			BundleStore::compileSnapshot( (string) $lc, 0 );
		}

		$coverage = array();
		$complete = true;
		$totalSeg = count( $allH );
		if ( $totalSeg > 0 ) {
			$gate = (float) Options::get( 'indexation_gate_pct', 95 );
			foreach ( $targets as $lc ) {
				$map  = BundleStore::loadRenderMap( (string) $lc, 0 );
				$done = 0;
				foreach ( $allH as $sh ) {
					if ( isset( $map[ $sh ] ) && '' !== trim( (string) $map[ $sh ] ) ) {
						++$done;
					}
				}
				// Only persist coverage for languages touched by this submit OR with existing translations — NEVER write 0.0 for untouched langs.
				if ( isset( $acceptedByLang[ $lc ] ) || $done > 0 ) {
					$pct = round( ( $done / $totalSeg ) * 100, 1 );
					BundleStore::updateCoverage( (string) $lc, $key, $pct );
					$coverage[ $lc ] = $pct;
					if ( $done < $totalSeg && ( $gate <= 0 || $pct < $gate ) ) {
						$complete = false;
					}
				} else {
					$complete = false;
				}
			}
		}

		if ( $savedTotal > 0 && '' !== $arcUrl ) {
			$tLangs = array_keys( $acceptedByLang );
			CacheBridge::purgeUrls( self::archiveUrlsForLangs( $arcUrl, $tLangs ), $tLangs );
		}
		// Keep transient alive until ALL active target languages pass the gate so concurrent per-lang submits never lose ID resolution.
		$allTargets = Options::targetLangs();
		if ( $complete && ! empty( $allTargets ) && self::archiveComplete( $key, $allTargets ) && function_exists( 'delete_transient' ) ) {
			delete_transient( 'evot_arc_work_' . abs( $key ) );
		}

		$res = array(
			'ok'       => true,
			'key'      => $key,
			'url'      => $arcUrl,
			'accepted' => $acceptedCount,
			'saved'    => $savedTotal,
			'coverage' => $coverage,
			'complete' => $complete,
		);
		if ( ! empty( $rejected ) ) {
			$res['rejected'] = $rejected;
		}
		return $res;
	}

	/* ---------------------------------------------------------------------------------------------
	 * Unattended "auto translate all" continuation chain (WP-Cron single events)
	 * ------------------------------------------------------------------------------------------- */

	/**
	 * Start (or resume reporting for) the unattended auto run: writes the marker, runs the first
	 * `scanAll` leg immediately, and re-schedules `AUTO_HOOK` while archives remain below the gate.
	 * A marker that is still active makes repeated triggers no-ops; a finished/stale marker is replaced.
	 *
	 * @param array<int,string> $langs Target language subset (empty = all active target langs).
	 * @param bool              $force Rescan even when every target lang already passes the gate.
	 * @return array<string,mixed>
	 */
	public static function autoStart( array $langs = array(), bool $force = false ): array {
		if ( ! self::isEnabled() ) {
			return array( 'ok' => false, 'message' => '归档页通道未启用，请先在后台勾选「启用归档页通道」并保存。' );
		}
		if ( ! LlmClient::isConfigured() ) {
			return array( 'ok' => false, 'message' => 'LLM API Key 未配置；自动推进需要站内已配置模型（模式 B 卡片）。' );
		}
		$existing = self::autoReconcileStale( self::autoMarkerGet() );
		if ( is_array( $existing ) && empty( $existing['finished_at'] ) ) {
			return array(
				'ok'              => true,
				'auto'            => true,
				'already_running' => true,
				'state'           => $existing,
				'message'         => sprintf( '自动推进已在进行中（第 %d 轮），无需重复启动；可随时在后台停止。', (int) ( $existing['rounds'] ?? 0 ) ),
			);
		}
		$targets = empty( $langs ) ? Options::targetLangs() : self::cleanLangs( $langs );
		if ( empty( $targets ) ) {
			return array( 'ok' => false, 'message' => '未启用任何目标语种，请先在「语种与前端切换器」勾选目标语言。' );
		}
		$now    = time();
		$marker = array(
			'run_id'      => uniqid( 'arc_', true ),
			'langs'       => $targets,
			'force'       => $force,
			'started_at'  => $now,
			'updated_at'  => $now,
			'rounds'      => 0,
			'deadline'    => $now + self::AUTO_MAX_AGE,
			'stall_since' => 0,
			'done_keys'   => array(),
			'last_note'   => '已启动自动推进。',
		);
		self::autoMarkerSet( $marker );
		// First leg runs inside an HTTP request -> cap at AUTO_FIRST_LEG_BUDGET (35s) to avoid Cloudflare 524 / PHP-FPM timeouts.
		$leg = self::autoRunLeg( self::AUTO_FIRST_LEG_BUDGET );
		return array(
			'ok'              => true,
			'auto'            => true,
			'already_running' => false,
			'state'           => self::autoMarkerGet(),
			'leg'             => $leg,
			'message'         => isset( $leg['message'] ) ? (string) $leg['message'] : '自动推进已启动，后台将按轮次推进到全部达标。',
		);
	}

	/**
	 * Cron tick handler: run one auto leg, then re-arm or finish. Reads all parameters from the
	 * marker so the chain survives across processes without request context.
	 */
	public static function autoTick(): void {
		$marker = self::autoMarkerGet();
		if ( ! is_array( $marker ) || ! empty( $marker['finished_at'] ) ) {
			return;
		}
		self::autoRunLeg();
	}

	/**
	 * Run ONE auto leg with stall/caps handling. Never throws; failures are retried by re-arming
	 * until the round/time caps hit.
	 *
	 * @return array<string,mixed>
	 */
	private static function autoRunLeg( int $legBudget = self::AUTO_LEG_BUDGET ): array {
		$marker = self::autoMarkerGet();
		if ( ! is_array( $marker ) || ! empty( $marker['finished_at'] ) ) {
			return array( 'ok' => false, 'message' => '自动推进标记不存在或已结束。' );
		}
		if ( ! self::isEnabled() || ! LlmClient::isConfigured() ) {
			self::autoFinish( '归档页通道已关闭或 LLM API Key 已清空，自动推进已自动停止。' );
			return array( 'ok' => false, 'stopped' => 'disabled', 'message' => (string) ( self::autoMarkerGet()['last_note'] ?? '' ) );
		}

		// 1) Stall guard: the shared translation queue lock is held (post pipeline running) —
		//    defer politely instead of burning a leg; give up after the stall limit.
		if ( function_exists( 'get_transient' ) && get_transient( 'evot_queue_lock' ) ) {
			$stallSince = (int) ( $marker['stall_since'] ?? 0 );
			if ( $stallSince <= 0 ) {
				$marker['stall_since'] = time();
				self::autoMarkerSet( $marker );
			} elseif ( ( time() - $stallSince ) > self::AUTO_STALL_LIMIT ) {
				self::autoFinish( '推进停滞（翻译队列长期占用，超过 30 分钟），已自动停止；可稍后重新启动。' );
				return array( 'ok' => false, 'stopped' => 'stall', 'message' => (string) self::autoMarkerGet()['last_note'] );
			}
			self::autoScheduleNext();
			return array( 'ok' => true, 'deferred' => 'queue_busy', 'message' => '翻译队列正被占用，自动推进已延后重试。' );
		}

		// 2) One productive leg (scanAll acquires/releases the queue lock itself).
		$effBudget = max( 10, $legBudget );
		$isForce   = ! empty( $marker['force'] );
		$skipKeys  = $isForce ? array_map( 'intval', (array) ( $marker['done_keys'] ?? array() ) ) : array();
		$res       = self::scanAll( (array) ( $marker['langs'] ?? array() ), $effBudget, $isForce, $skipKeys );

		// Re-read marker in case another request cancelled or superseded this run while scanAll() was running.
		$fresh = self::autoMarkerGet();
		$runId = (string) ( $marker['run_id'] ?? '' );
		if ( ! is_array( $fresh )
			|| ! empty( $fresh['finished_at'] )
			|| (int) ( $fresh['started_at'] ?? 0 ) !== (int) ( $marker['started_at'] ?? 0 )
			|| ( '' !== $runId && (string) ( $fresh['run_id'] ?? '' ) !== $runId )
		) {
			return array( 'ok' => false, 'cancelled' => true, 'message' => '自动推进已被停止或替换，本轮结果未续派。' );
		}

		$marker['rounds']      = (int) ( $marker['rounds'] ?? 0 ) + 1;
		$marker['stall_since'] = 0;
		if ( $isForce && ! empty( $res['done_keys'] ) && is_array( $res['done_keys'] ) ) {
			$marker['done_keys'] = array_values( array_unique( array_map( 'intval', array_merge( $skipKeys, $res['done_keys'] ) ) ) );
		}
		$remaining = (int) ( $res['remaining'] ?? 0 ) + (int) ( $res['failed'] ?? 0 );
		if ( ! empty( $res['ok'] ) ) {
			$marker['last_note'] = sprintf( '已推进 %d 轮，剩余 %d 个归档待达标。', (int) $marker['rounds'], $remaining );
		} else {
			// e.g. lock raced between the check and scanAll's own acquire, or LLM hiccup — retry next tick.
			$marker['last_note'] = (string) ( ! empty( $res['message'] ) ? $res['message'] : '本轮推进未完成，将自动重试。' );
			$remaining           = max( 1, $remaining );
		}
		self::autoMarkerSet( $marker );

		// 3) Re-arm or finish (round cap + wall-clock fuse).
		if ( $remaining > 0 && (int) $marker['rounds'] < self::AUTO_MAX_ROUNDS && time() < (int) $marker['deadline'] ) {
			self::autoScheduleNext();
			return array( 'ok' => true, 'remaining' => $remaining, 'rounds' => (int) $marker['rounds'], 'finished' => false, 'message' => (string) $marker['last_note'] );
		}
		self::autoFinish(
			$remaining > 0
				? sprintf( '已达轮数/时间上限，自动推进停止（剩余 %d 个归档未达标）；可稍后重新启动继续。', $remaining )
				: '全部归档已推进完毕，自动推进结束。'
		);
		return array( 'ok' => true, 'remaining' => $remaining, 'rounds' => (int) $marker['rounds'], 'finished' => true, 'message' => (string) self::autoMarkerGet()['last_note'] );
	}

	/**
	 * Cancel the auto chain: delete the marker and clear any pending cron event.
	 */
	public static function autoCancel(): bool {
		$had = is_array( self::autoMarkerGet() );
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::AUTO_HOOK );
		}
		self::autoMarkerDelete();
		return $had;
	}

	/**
	 * Current auto-run marker (`null` when never started / cancelled; `finished_at` set once ended).
	 * Automatically reconciles expired or orphaned active markers so UI/autoStart never lock permanently.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function autoState() {
		$marker = self::autoReconcileStale( self::autoMarkerGet() );
		return is_array( $marker ) ? $marker : null;
	}

	/**
	 * Detect expired or orphaned active auto markers and close them with a readable note so
	 * `autoStart()` never sticks permanently at `already_running: true`.
	 *
	 * @param array<string,mixed>|null $marker Raw marker.
	 * @return array<string,mixed>|null
	 */
	private static function autoReconcileStale( $marker ) {
		if ( ! is_array( $marker ) || ! empty( $marker['finished_at'] ) ) {
			return is_array( $marker ) ? $marker : null;
		}
		$now = time();
		$dl  = (int) ( $marker['deadline'] ?? 0 );
		if ( $dl > 0 && $now >= $dl ) {
			self::autoFinish( '自动推进已超过时间上限，已自动结束；可随时重新启动。' );
			return self::autoMarkerGet();
		}
		$lockHeld = function_exists( 'get_transient' ) && (bool) get_transient( 'evot_queue_lock' );
		$lastTs   = (int) ( $marker['updated_at'] ?? $marker['started_at'] ?? 0 );
		if ( ! $lockHeld
			&& function_exists( 'wp_next_scheduled' )
			&& ! wp_next_scheduled( self::AUTO_HOOK )
			&& $lastTs > 0
			&& ( $now - $lastTs ) > 180
		) {
			self::autoFinish( '自动推进后台计划任务已中断（无活跃锁与续派任务），已自动重置状态；可重新启动。' );
			return self::autoMarkerGet();
		}
		return $marker;
	}

	/**
	 * Mark the chain finished: keep the marker (so the UI can show the final note) but flag it with
	 * `finished_at` so new starts may replace it.
	 *
	 * @param string $note Final human-readable note.
	 */
	private static function autoFinish( string $note ): void {
		$marker                = self::autoMarkerGet();
		$marker                = is_array( $marker ) ? $marker : array();
		$marker['finished_at'] = time();
		$marker['last_note']   = $note;
		self::autoMarkerSet( $marker );
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::AUTO_HOOK );
		}
	}

	/**
	 * Schedule the next auto tick (best effort: silently skips when WP-Cron is unavailable).
	 */
	private static function autoScheduleNext(): void {
		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time() + self::AUTO_TICK_DELAY, self::AUTO_HOOK );
		}
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private static function autoMarkerGet() {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::AUTO_OPT, 'options' );
		}
		$raw = function_exists( 'get_option' ) ? get_option( self::AUTO_OPT, null ) : null;
		return is_array( $raw ) ? $raw : null;
	}

	private static function autoMarkerSet( array $marker ): void {
		$marker['updated_at'] = time();
		if ( function_exists( 'update_option' ) ) {
			update_option( self::AUTO_OPT, $marker, false );
		}
	}

	private static function autoMarkerDelete(): void {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::AUTO_OPT );
			return;
		}
		if ( function_exists( 'update_option' ) ) {
			update_option( self::AUTO_OPT, null, false );
		}
	}

	/* ---------------------------------------------------------------------------------------------
	 * Save hooks (deferred single-term rescan)
	 * ------------------------------------------------------------------------------------------- */

	/**
	 * Term updated (`edited_term` 3-arg hook): schedule a deferred rescan (30 s) so admin term editing
	 * never blocks on LLM calls. Preserves 2-arg back-compat for legacy direct calls `onTermSaved($tt_id, $taxonomy)`.
	 *
	 * @param int        $term_id  Term id (or legacy `$tt_id` when called with 2 args).
	 * @param int|string $tt_id    Term-taxonomy id (or legacy `$taxonomy` string).
	 * @param string     $taxonomy Taxonomy slug.
	 */
	public static function onTermSaved( $term_id, $tt_id = 0, $taxonomy = '' ): void {
		if ( is_string( $tt_id ) && '' === $taxonomy ) {
			$taxonomy = $tt_id;
			$legacyTt = (int) $term_id;
			if ( ! self::isEnabled() || ! self::termAllowedTaxonomy( $taxonomy ) ) {
				return;
			}
			$term = function_exists( 'get_term_by' ) ? get_term_by( 'term_taxonomy_id', $legacyTt, $taxonomy ) : null;
			$tid  = ( is_object( $term ) && isset( $term->term_id ) ) ? (int) $term->term_id : 0;
		} else {
			$taxonomy = (string) $taxonomy;
			if ( ! self::isEnabled() || ! self::termAllowedTaxonomy( $taxonomy ) ) {
				return;
			}
			$tid = (int) $term_id;
		}
		if ( $tid <= 0 || ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}
		wp_schedule_single_event( time() + 30, self::RESCAN_HOOK, array( $tid, $taxonomy ) );
	}

	/**
	 * Term created: same deferred rescan path.
	 *
	 * @param int    $term_id  Term id.
	 * @param int    $tt_id    Term-taxonomy id.
	 * @param string $taxonomy Taxonomy slug.
	 */
	public static function onTermCreated( $term_id, $tt_id, $taxonomy = '' ): void {
		if ( ! self::isEnabled() || ! self::termAllowedTaxonomy( (string) $taxonomy ) ) {
			return;
		}
		if ( (int) $term_id <= 0 || ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}
		wp_schedule_single_event( time() + 30, self::RESCAN_HOOK, array( (int) $term_id, (string) $taxonomy ) );
	}

	/**
	 * Cron handler: rescan one term archive across all active target languages.
	 * Skips silently on Mode A sites (no LLM key) and defers +60s if the shared queue lock is busy.
	 *
	 * @param int    $term_id  Term id.
	 * @param string $taxonomy Taxonomy slug.
	 */
	public static function onRescanEvent( $term_id = 0, $taxonomy = '' ): void {
		$term_id = (int) $term_id;
		if ( ! self::isEnabled() || $term_id <= 0 || ! self::termAllowedTaxonomy( (string) $taxonomy ) ) {
			return;
		}
		if ( ! LlmClient::isConfigured() ) {
			return;
		}
		if ( class_exists( __NAMESPACE__ . '\\SeoHead' ) && SeoHead::isTermMarkedNoindex( $term_id, (string) $taxonomy ) ) {
			return;
		}
		$hasTransients = function_exists( 'get_transient' ) && function_exists( 'set_transient' ) && function_exists( 'delete_transient' );
		if ( $hasTransients && get_transient( 'evot_queue_lock' ) ) {
			if ( function_exists( 'wp_schedule_single_event' ) ) {
				wp_schedule_single_event( time() + 60, self::RESCAN_HOOK, array( $term_id, (string) $taxonomy ) );
			}
			return;
		}
		$term = function_exists( 'get_term' ) ? get_term( $term_id, (string) $taxonomy ) : null;
		if ( ! is_object( $term ) || ( function_exists( 'is_wp_error' ) && is_wp_error( $term ) ) || ! isset( $term->term_id ) ) {
			return;
		}
		$link = function_exists( 'get_term_link' ) ? get_term_link( $term ) : '';
		if ( is_wp_error( $link ) || ! is_string( $link ) || '' === $link ) {
			return;
		}
		$linkPath = Router::stripHomePath( (string) parse_url( $link, PHP_URL_PATH ) );
		if ( Router::isExcludedPath( $linkPath ) ) {
			return;
		}
		if ( $hasTransients ) {
			set_transient( 'evot_queue_lock', 1, 180 );
		}
		try {
			$termKey     = self::termCoverageKey( (int) $term->term_id );
			$wasComplete = self::archiveComplete( $termKey, Options::targetLangs() );
			$res         = self::scanOne(
				array(
					'key'      => $termKey,
					'url'      => $link,
					'label'    => trim( (string) ( $term->name ?? '' ) ) . ' (' . (string) $taxonomy . ')',
					'kind'     => 'term',
					'id'       => (int) $term->term_id,
					'taxonomy' => (string) $taxonomy,
				)
			);
			$newlyUnlocked = ( ! $wasComplete && ! empty( $res['ok'] ) && empty( $res['remaining_langs'] ) );
			if ( ! empty( $res['saved'] ) || $newlyUnlocked ) {
				$tLangs = ! empty( $res['touched_langs'] ) ? (array) $res['touched_langs'] : Options::targetLangs();
				CacheBridge::purgeUrls( self::archiveUrlsForLangs( $link, $tLangs ), $tLangs );
			}
		} finally {
			if ( $hasTransients ) {
				delete_transient( 'evot_queue_lock' );
			}
		}
	}

	/**
	 * Build source + localized URL list for targeted archive cache invalidation.
	 *
	 * @param string            $sourceUrl Archive source URL.
	 * @param array<int,string> $langs     Affected target language codes.
	 * @return array<int,string>
	 */
	private static function archiveUrlsForLangs( string $sourceUrl, array $langs ): array {
		$sourceUrl = trim( $sourceUrl );
		if ( '' === $sourceUrl ) {
			return array();
		}
		$urls = array( $sourceUrl );
		foreach ( $langs as $lc ) {
			$lc = sanitize_key( (string) $lc );
			if ( '' !== $lc ) {
				$urls[] = Router::urlForLang( $sourceUrl, $lc );
			}
		}
		return array_values( array_unique( $urls ) );
	}

	/**
	 * Sanitize a language subset against active target languages.
	 *
	 * @param array<int,string> $langs Raw language codes.
	 * @return array<int,string>
	 */
	private static function cleanLangs( array $langs ): array {
		$targets = Options::targetLangs();
		$out     = array();
		foreach ( $langs as $lc ) {
			$c = sanitize_key( strtolower( trim( (string) $lc ) ) );
			if ( '' !== $c && in_array( $c, $targets, true ) && ! in_array( $c, $out, true ) ) {
				$out[] = $c;
			}
		}
		return $out;
	}
}
