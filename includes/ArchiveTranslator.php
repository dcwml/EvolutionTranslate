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
		add_action( 'edited_term_taxonomy', array( __CLASS__, 'onTermSaved' ), 20, 2 );
		add_action( 'created_term', array( __CLASS__, 'onTermCreated' ), 20, 3 );
		add_action( self::RESCAN_HOOK, array( __CLASS__, 'onRescanEvent' ), 10, 2 );
		add_action( self::AUTO_HOOK, array( __CLASS__, 'autoTick' ) );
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
	 * Negative coverage.php key for a CPT post-type archive (stable `crc32`-derived, collision-free
	 * against term keys because real term_ids never reach `CPT_KEY_BASE`).
	 */
	public static function cptCoverageKey( string $post_type ): int {
		$pt = sanitize_key( $post_type );
		if ( '' === $pt ) {
			return 0;
		}
		$crc = (int) sprintf( '%u', (string) crc32( $pt ) );
		return -( self::CPT_KEY_BASE + ( $crc % self::CPT_KEY_BASE ) );
	}

	/**
	 * Resolve the negative coverage key of the current frontend view
	 * (term taxonomy archive or CPT post-type archive). `0` when not an eligible archive view.
	 */
	public static function currentArchiveCoverageKey(): int {
		if ( ! self::isEnabled() || is_admin() ) {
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
	 * Public post types with a queryable archive, minus attachments.
	 *
	 * @return array<int,string>
	 */
	public static function cptTypes(): array {
		if ( ! function_exists( 'get_post_types' ) ) {
			return array();
		}
		$all = (array) get_post_types( array( 'public' => true ), 'names' );
		$out = array();
		foreach ( $all as $pt ) {
			$pt = sanitize_key( (string) $pt );
			if ( '' === $pt || 'attachment' === $pt || in_array( $pt, $out, true ) ) {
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
	 * Enumerate every translatable archive view.
	 *
	 * @return array<int,array<string,mixed>> Entries: `key`, `url`, `label`, `kind` (`term`|`cpt`), `id`.
	 */
	public static function enumerate(): array {
		$out = array();
		if ( ! self::isEnabled() ) {
			return $out;
		}
		if ( function_exists( 'get_terms' ) ) {
			foreach ( self::archiveTaxonomies() as $tax ) {
				$terms = get_terms(
					array(
						'taxonomy'   => $tax,
						'hide_empty' => false,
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
					$link = function_exists( 'get_term_link' ) ? get_term_link( $t ) : '';
					if ( is_wp_error( $link ) || ! is_string( $link ) || '' === $link ) {
						continue;
					}
					$out[] = array(
						'key'   => self::termCoverageKey( (int) $t->term_id ),
						'url'   => $link,
						'label' => trim( (string) ( $t->name ?? '' ) ) . ' (' . $tax . ')',
						'kind'  => 'term',
						'id'    => (int) $t->term_id,
					);
				}
			}
		}
		if ( function_exists( 'get_post_type_archive_link' ) ) {
			foreach ( self::cptTypes() as $pt ) {
				$link = get_post_type_archive_link( $pt );
				if ( ! is_string( $link ) || '' === $link ) {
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
	 * @return array<string,mixed>
	 */
	public static function scanAll( array $langs = array(), int $timeBudget = 0, bool $force = false ): array {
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
			$stats    = array(
				'ok'               => true,
				'total'            => count( $archives ),
				'scanned'          => 0,
				'skipped_complete' => 0,
				'saved_segments'   => 0,
				'failed'           => 0,
				'remaining'        => 0,
				'budget_stopped'   => false,
				'results'          => array(),
			);

			foreach ( $archives as $arc ) {
				if ( ! $force && self::archiveComplete( $arc['key'], $targets ) ) {
					++$stats['skipped_complete'];
					continue;
				}
				if ( $deadline > 0 && microtime( true ) >= $deadline ) {
					$stats['budget_stopped'] = true;
					++$stats['remaining'];
					continue;
				}
				$res = self::scanOne( $arc, $targets );
				++$stats['scanned'];
				$stats['saved_segments'] += (int) ( $res['saved'] ?? 0 );
				if ( empty( $res['ok'] ) ) {
					++$stats['failed'];
				} elseif ( ! empty( $res['remaining_langs'] ) ) {
					++$stats['remaining'];
				}
				$stats['results'][] = $res;
			}

			if ( $stats['saved_segments'] > 0 ) {
				CacheBridge::purgeAll();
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
	 * LLM engine -> persist into `post_id=0` global dictionary -> recompute coverage negative key.
	 *
	 * @param array<string,mixed> $archive Entry from `enumerate()`.
	 * @param array<int,string>   $langs   Target languages.
	 * @return array<string,mixed>
	 */
	public static function scanOne( array $archive, array $langs = array() ): array {
		$langs   = $langs ? self::cleanLangs( $langs ) : Options::targetLangs();
		$key     = (int) ( $archive['key'] ?? 0 );
		$out     = array(
			'ok'     => false,
			'key'    => $key,
			'url'    => (string) ( $archive['url'] ?? '' ),
			'label'  => (string) ( $archive['label'] ?? '' ),
			'saved'  => 0,
			'total'  => 0,
		);
		if ( 0 === $key || empty( $langs ) ) {
			$out['error'] = 'invalid_archive_or_langs';
			return $out;
		}

		// 1) Whole rendered archive HTML, READ-ONLY (never touches homepage postId=0 coverage/meta).
		$bundle = DomExtractor::extractBundle( 0, (string) $archive['url'], $langs, '', false );
		if ( empty( $bundle['fetch_ok'] ) || ( (int) ( $bundle['segment_count'] ?? 0 ) ) <= 0 ) {
			$out['error'] = (string) ( ! empty( $bundle['fetch_error'] ) ? $bundle['fetch_error'] : 'archive_fetch_failed' );
			return $out;
		}
		$segments = (array) ( $bundle['segments'] ?? array() );
		$out['total'] = count( $segments );

		// 2) Per-lang dirty segments against the global dictionary (archives render with global.php only).
		$dirtyByLang = array();
		$segByHash   = array();
		foreach ( $segments as $seg ) {
			$h               = (string) ( $seg['seg_hash'] ?? '' );
			$segByHash[ $h ] = $seg;
		}
		foreach ( $langs as $lc ) {
			$map           = BundleStore::loadRenderMap( (string) $lc, 0 );
			$dirtyByLang[ $lc ] = array();
			foreach ( $segByHash as $h => $seg ) {
				if ( ! isset( $map[ $h ] ) || '' === trim( (string) $map[ $h ] ) ) {
					$dirtyByLang[ $lc ][] = $h;
				}
			}
		}

		$needLangs = array();
		$union     = array();
		foreach ( $dirtyByLang as $lc => $hashes ) {
			if ( ! empty( $hashes ) ) {
				$needLangs[] = $lc;
			}
			foreach ( $hashes as $h ) {
				$union[ $h ] = true;
			}
		}
		if ( empty( $union ) ) {
			// Everything already dictionary-covered: just refresh coverage keys so the gate unlocks.
			foreach ( $langs as $lc ) {
				BundleStore::updateCoverage( (string) $lc, $key, 100.0 );
			}
			$out['ok']             = true;
			$out['coverage']       = array_fill_keys( array_map( 'strval', $langs ), 100.0 );
			$out['remaining_langs'] = array();
			return $out;
		}

		// 3) LLM translation through the shared engine (integrity gate + repair included).
		$items = array();
		foreach ( array_keys( $union ) as $h ) {
			$seg     = $segByHash[ $h ];
			$items[] = array(
				'seg_hash' => (string) $seg['seg_hash'],
				'ctx'      => (string) $seg['ctx'],
				'source'   => (string) $seg['source'],
			);
		}
		$units    = array();
		$useMulti = (bool) Options::get( 'multi_lang_requests', 1 );
		if ( $useMulti && count( $needLangs ) > 1 ) {
			foreach ( LlmClient::chunkItems( $items, count( $needLangs ) ) as $chunk ) {
				$units[] = array(
					'langs'   => $needLangs,
					'items'   => $chunk,
					'summary' => ( $out['label'] ? $out['label'] . ' — ' : '' ) . (string) $archive['url'],
				);
			}
		} else {
			foreach ( $needLangs as $lc ) {
				foreach ( LlmClient::chunkItems( $items, 1 ) as $chunk ) {
					$units[] = array(
						'langs'   => array( $lc ),
						'items'   => $chunk,
						'summary' => ( $out['label'] ? $out['label'] . ' — ' : '' ) . (string) $archive['url'],
					);
				}
			}
		}
		if ( empty( $units ) ) {
			$out['error'] = 'no_units_built';
			return $out;
		}
		$llmRes = LlmClient::translateUnits(
			$units,
			array(),
			array( 'concurrency' => Options::pipelineInt( 'llm_concurrency' ) )
		);

		// 4) Persist per lang into the global dictionary (`post_id=0`), protecting human locks.
		$compiledLangs = array();
		$savedTotal    = 0;
		foreach ( (array) ( $llmRes['units'] ?? array() ) as $uOut ) {
			foreach ( (array) ( $uOut['translations'] ?? array() ) as $lc => $hashMap ) {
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
				$saveRes = BundleStore::saveSegments( (string) $lc, $saveItems, 0, 1, false );
				$saved   = (int) ( $saveRes['saved'] ?? 0 );
				if ( $saved > 0 ) {
					$savedTotal += $saved;
					$compiledLangs[ (string) $lc ] = true;
				}
			}
		}
		foreach ( array_keys( $compiledLangs ) as $lc ) {
			BundleStore::compileSnapshot( (string) $lc, 0 );
		}
		$out['saved'] = $savedTotal;

		// 5) Recompute per-lang coverage from the refreshed dictionary and write negative keys.
		$remaining = array();
		$coverage  = array();
		foreach ( $langs as $lc ) {
			$map      = BundleStore::loadRenderMap( (string) $lc, 0 );
			$done     = 0;
			foreach ( $segByHash as $h => $seg ) {
				if ( isset( $map[ $h ] ) && '' !== trim( (string) $map[ $h ] ) ) {
					++$done;
				}
			}
			$pct = $out['total'] > 0 ? round( ( $done / $out['total'] ) * 100, 1 ) : 0.0;
			BundleStore::updateCoverage( (string) $lc, $key, $pct );
			$coverage[ (string) $lc ] = $pct;
			if ( $pct < (float) Options::get( 'indexation_gate_pct', 95 ) && (float) Options::get( 'indexation_gate_pct', 95 ) > 0 ) {
				$remaining[] = (string) $lc;
			}
		}
		$out['coverage']        = $coverage;
		$out['remaining_langs'] = $remaining;
		$out['ok']              = true;
		return $out;
	}

	/* ---------------------------------------------------------------------------------------------
	 * Unattended "auto translate all" continuation chain (WP-Cron single events)
	 * ------------------------------------------------------------------------------------------- */

	/**
	 * Start (or resume reporting for) the unattended auto run: writes the marker, runs the first
	 * `scanAll` leg immediately, and re-schedules `AUTO_HOOK` while archives remain below the gate.
	 * A marker that is still active makes repeated triggers no-ops; a finished marker is replaced.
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
		$existing = self::autoMarkerGet();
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
		$marker = array(
			'langs'       => $targets,
			'force'       => $force,
			'started_at'  => time(),
			'rounds'      => 0,
			'deadline'    => time() + self::AUTO_MAX_AGE,
			'stall_since' => 0,
			'last_note'   => '已启动自动推进。',
		);
		self::autoMarkerSet( $marker );
		$leg = self::autoRunLeg();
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
	private static function autoRunLeg(): array {
		$marker = self::autoMarkerGet();
		if ( ! is_array( $marker ) || ! empty( $marker['finished_at'] ) ) {
			return array( 'ok' => false, 'message' => '自动推进标记不存在或已结束。' );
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
		$res             = self::scanAll( (array) ( $marker['langs'] ?? array() ), self::AUTO_LEG_BUDGET, ! empty( $marker['force'] ) );
		$marker['rounds'] = (int) ( $marker['rounds'] ?? 0 ) + 1;
		$marker['stall_since'] = 0;
		$remaining       = (int) ( $res['remaining'] ?? 0 );
		if ( ! empty( $res['ok'] ) ) {
			$marker['last_note'] = sprintf( '已推进 %d 轮，剩余 %d 个归档待达标。', (int) $marker['rounds'], $remaining );
		} else {
			// e.g. lock raced between the check and scanAll's own acquire, or LLM hiccup — retry next tick.
			$marker['last_note'] = (string) ( ! empty( $res['message'] ) ? $res['message'] : '本轮推进未完成，将自动重试。' );
			$remaining = max( 1, $remaining );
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
	 *
	 * @return array<string,mixed>|null
	 */
	public static function autoState() {
		$marker = self::autoMarkerGet();
		return is_array( $marker ) ? $marker : null;
	}

	/**
	 * Mark the chain finished: keep the marker (so the UI can show the final note) but flag it with
	 * `finished_at` so new starts may replace it.
	 *
	 * @param string $note Final human-readable note.
	 */
	private static function autoFinish( string $note ): void {
		$marker            = self::autoMarkerGet();
		$marker            = is_array( $marker ) ? $marker : array();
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
		$raw = function_exists( 'get_option' ) ? get_option( self::AUTO_OPT, null ) : null;
		return is_array( $raw ) ? $raw : null;
	}

	private static function autoMarkerSet( array $marker ): void {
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
	 * Term updated: schedule a deferred rescan (30 s) so admin term editing never blocks on LLM calls.
	 *
	 * @param int    $tt_id    Term-taxonomy id.
	 * @param string $taxonomy Taxonomy slug.
	 */
	public static function onTermSaved( $tt_id, $taxonomy = '' ): void {
		if ( ! self::isEnabled() || ! self::termAllowedTaxonomy( (string) $taxonomy ) ) {
			return;
		}
		$term = function_exists( 'get_term_by' ) ? get_term_by( 'term_taxonomy_id', (int) $tt_id, (string) $taxonomy ) : null;
		$tid  = ( is_object( $term ) && isset( $term->term_id ) ) ? (int) $term->term_id : 0;
		if ( $tid <= 0 || ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}
		wp_schedule_single_event( time() + 30, self::RESCAN_HOOK, array( $tid, (string) $taxonomy ) );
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
	 *
	 * @param int    $term_id  Term id.
	 * @param string $taxonomy Taxonomy slug.
	 */
	public static function onRescanEvent( $term_id = 0, $taxonomy = '' ): void {
		$term_id = (int) $term_id;
		if ( $term_id <= 0 || ! self::termAllowedTaxonomy( (string) $taxonomy ) ) {
			return;
		}
		$term = function_exists( 'get_term' ) ? get_term( $term_id, (string) $taxonomy ) : null;
		if ( ! is_object( $term ) || ! isset( $term->term_id ) ) {
			return;
		}
		$link = function_exists( 'get_term_link' ) ? get_term_link( $term ) : '';
		if ( is_wp_error( $link ) || ! is_string( $link ) || '' === $link ) {
			return;
		}
		self::scanOne(
			array(
				'key'   => self::termCoverageKey( (int) $term->term_id ),
				'url'   => $link,
				'label' => trim( (string) ( $term->name ?? '' ) ) . ' (' . (string) $taxonomy . ')',
				'kind'  => 'term',
				'id'    => (int) $term->term_id,
			)
		);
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
