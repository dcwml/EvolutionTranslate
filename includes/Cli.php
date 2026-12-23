<?php
/**
 * WP-CLI operations for EvolutionTranslate (`wp evolutiontranslate <subcommand>`).
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_CLI_Command' ) ) {
	return;
}

final class Cli extends \WP_CLI_Command {

	/**
	 * Show engine status, 95% gate coverage, and queue telemetry.
	 *
	 * ## EXAMPLES
	 *
	 *     wp evolutiontranslate status
	 */
	public function status(): void {
		$stats = BundleStore::stats();
		\WP_CLI::log( 'EvolutionTranslate v' . EVOT_VERSION . ' | Source: ' . Router::sourceLang() . ' | 95% Gate: ' . $stats['gate_pct'] . '%' );
		\WP_CLI::log( 'Snapshot Files: ' . $stats['snapshot_files'] . ' | Queue Pending: ' . $stats['queue']['pending'] );

		$rows = array();
		foreach ( $stats['languages'] as $code => $info ) {
			$rows[] = array(
				'lang'          => $code,
				'segments'      => $info['total'],
				'locked'        => $info['locked'],
				'indexed_pages' => $info['indexed_pages'],
				'guarded_pages' => $info['guarded_pages'],
				'avg_coverage'  => $info['avg_coverage'] . '%',
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'lang', 'segments', 'locked', 'indexed_pages', 'guarded_pages', 'avg_coverage' ) );
	}

	/**
	 * Scan published pages/posts and update 95% Indexation Gate coverage maps.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : Maximum posts to scan. Default 200.
	 */
	public function scan( array $args, array $assoc_args ): void {
		$limit   = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 200;
		$targets = Options::targetLangs();
		$ids     = get_posts(
			array(
				'post_type'      => array( 'page', 'post' ),
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'fields'         => 'ids',
			)
		);
		foreach ( $ids as $pid ) {
			DomExtractor::extractBundle( (int) $pid, '', $targets );
		}
		\WP_CLI::success( sprintf( 'Scanned %d published items across [%s].', count( $ids ), implode( ', ', $targets ) ) );
	}

	/**
	 * Recompile all O(1) PHP snapshot files and purge page caches.
	 */
	public function compile(): void {
		$flushed = BundleStore::flushCompiledSnapshots( '', false );
		foreach ( Options::targetLangs() as $lc ) {
			BundleStore::compileSnapshot( $lc, 0 );
			BundleStore::compileMediaSnapshot( $lc, 0 );
		}
		CacheBridge::purgeAll();
		\WP_CLI::success( sprintf( 'Flushed %d old snapshots and recompiled global dictionaries.', $flushed ) );
	}

	/**
	 * Process pending LLM queue items.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : Items to process. Default 5.
	 */
	public function queue( array $args, array $assoc_args ): void {
		$limit = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 5;
		$res   = QueueWorker::processTick( $limit );
		if ( ! empty( $res['ok'] ) ) {
			\WP_CLI::success( (string) $res['message'] );
		} else {
			\WP_CLI::warning( (string) $res['message'] );
		}
	}

	/**
	 * Run the v1.5.0 concurrent Mode B translation pipeline (unbounded time budget under WP-CLI).
	 *
	 * ## OPTIONS
	 *
	 * [--pages=<number>]
	 * : Maximum distinct pages to translate (omit or 0 to drain the entire queue).
	 *
	 * [--concurrency=<number>]
	 * : Override parallel LLM request concurrency (1..16).
	 *
	 * [--lang=<codes>]
	 * : Optional comma-separated target language subset (e.g. `es,fr`).
	 *
	 * ## EXAMPLES
	 *
	 *     wp evot translate
	 *     wp evot translate --pages=20 --concurrency=8
	 *     wp evot translate --pages=5 --lang=es,fr
	 */
	public function translate( array $args, array $assoc_args ): void {
		$t0   = microtime( true );
		$opts = array(
			'unbounded' => true,
		);
		if ( isset( $assoc_args['pages'] ) ) {
			$pages = max( 0, (int) $assoc_args['pages'] );
			if ( $pages > 0 ) {
				$opts['total_pages_cap'] = $pages;
			}
		}
		if ( isset( $assoc_args['concurrency'] ) ) {
			$opts['llm_concurrency'] = max( 1, min( 16, (int) $assoc_args['concurrency'] ) );
		}
		if ( isset( $assoc_args['lang'] ) && '' !== trim( (string) $assoc_args['lang'] ) ) {
			$requested = array_values( array_unique( array_filter( array_map( 'sanitize_key', explode( ',', (string) $assoc_args['lang'] ) ) ) ) );
			$active    = array_values( Options::targetLangs() );
			$matched   = array_values( array_intersect( $active, $requested ) );
			if ( empty( $matched ) ) {
				\WP_CLI::error(
					sprintf(
						'No active target languages matched --lang=%s (active: %s).',
						(string) $assoc_args['lang'],
						! empty( $active ) ? implode( ',', $active ) : 'none'
					)
				);
				return;
			}
			$opts['only_langs'] = $matched;
		}

		$batchNum         = 0;
		$opts['on_batch'] = static function ( array $b ) use ( &$batchNum ): void {
			++$batchNum;
			$bs = (array) ( $b['stats'] ?? array() );
			\WP_CLI::log(
				sprintf(
					'Batch #%d: processed=%d | llm_requests=%d | tm_filled=%d | deduped=%d | compiled=%d',
					$batchNum,
					(int) ( $b['processed'] ?? 0 ),
					(int) ( $bs['llm_requests'] ?? 0 ),
					(int) ( $bs['tm_filled'] ?? 0 ),
					(int) ( $bs['deduped_segments'] ?? 0 ),
					(int) ( $bs['snapshots_compiled'] ?? 0 )
				)
			);
		};

		$res     = Pipeline::run( $opts );
		$elapsed = round( microtime( true ) - $t0, 2 );
		$st      = (array) ( $res['stats'] ?? array() );
		$usage   = (array) ( $st['usage'] ?? array() );

		if ( empty( $res['ok'] ) ) {
			\WP_CLI::warning( (string) ( $res['message'] ?? 'Pipeline did not complete.' ) );
			return;
		}
		\WP_CLI::log(
			sprintf(
				'Elapsed: %.2fs | Pages: %d | LLM requests: %d (throttled %d) | TM autofilled: %d | Deduped: %d | Snapshots compiled: %d | Tokens: in=%d out=%d cached=%d',
				$elapsed,
				(int) ( $st['pages_claimed'] ?? 0 ),
				(int) ( $st['llm_requests'] ?? 0 ),
				(int) ( $st['throttled'] ?? 0 ),
				(int) ( $st['tm_filled'] ?? 0 ),
				(int) ( $st['deduped_segments'] ?? 0 ),
				(int) ( $st['snapshots_compiled'] ?? 0 ),
				(int) ( $usage['prompt_tokens'] ?? 0 ),
				(int) ( $usage['completion_tokens'] ?? 0 ),
				(int) ( $usage['cached_tokens'] ?? 0 )
			)
		);
		\WP_CLI::success( (string) $res['message'] );
	}

	/**
	 * Selectively import legacy TranslatePress translations (`status=2` human-only by default).
	 *
	 * ## OPTIONS
	 *
	 * [--mode=<mode>]
	 * : `human_only` (default) or `all`.
	 */
	public function import_trp( array $args, array $assoc_args ): void {
		$mode = ( isset( $assoc_args['mode'] ) && 'all' === $assoc_args['mode'] ) ? 'all' : 'human_only';
		$res  = MigratorTrp::import( $mode );
		\WP_CLI::success(
			sprintf(
				'Imported %d human (status=2) + %d machine strings across %d TRP tables (discarded %d machine-slop rows).',
				$res['imported_human'],
				$res['imported_machine'],
				$res['tables_found'],
				$res['discarded_slop']
			)
		);
	}

	/**
	 * Auto-detect brand context & protected terms from Home / About / Contact pages.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Save detected context and merged protected terms into options.
	 *
	 * [--llm]
	 * : Optionally polish brand context using the configured LLM provider.
	 */
	public function detect_profile( array $args, array $assoc_args ): void {
		$apply  = isset( $assoc_args['apply'] );
		$useLlm = isset( $assoc_args['llm'] );
		$res    = BrandProfiler::detect( $useLlm );
		$merged = BrandProfiler::mergeProtectedTerms( (string) Options::get( 'protected_terms', '' ), (array) ( $res['terms'] ?? array() ) );

		\WP_CLI::log( 'Scanned pages: ' . count( (array) ( $res['sources'] ?? array() ) ) );
		\WP_CLI::log( 'Brand Context: ' . (string) $res['brand_context'] );
		\WP_CLI::log( 'Protected Terms (' . count( (array) $res['terms'] ) . '): ' . implode( ', ', (array) $res['terms'] ) );

		if ( $apply && '' !== trim( (string) $res['brand_context'] ) ) {
			Options::patch(
				array(
					'brand_context'   => (string) $res['brand_context'],
					'protected_terms' => $merged,
				)
			);
			\WP_CLI::success( 'Applied auto-detected brand context and merged protected terms.' );
		}
	}

	/**
	 * Rebuild all O(1) compiled PHP snapshots, invalidate OPcache, and purge EvolutionCache (v1.4.0).
	 *
	 * ## OPTIONS
	 *
	 * [--lang=<code>]
	 * : Optional single target language code (default: all active target languages).
	 *
	 * ## EXAMPLES
	 *
	 *     wp evot rebuild-snapshots
	 *     wp evot rebuild-snapshots --lang=ar
	 *
	 * @subcommand rebuild-snapshots
	 */
	public function rebuild_snapshots( array $args, array $assoc_args ): void {
		$lang = isset( $assoc_args['lang'] ) ? sanitize_key( (string) $assoc_args['lang'] ) : '';
		$res  = BundleStore::rebuildSnapshots( $lang );
		if ( ! empty( $res['ok'] ) ) {
			\WP_CLI::success( sprintf( 'Rebuilt %d compiled snapshots (flushed %d stale files) across [%s] and purged page cache.', (int) $res['recompiled'], (int) $res['flushed'], implode( ',', (array) $res['langs'] ) ) );
		} else {
			\WP_CLI::error( (string) ( $res['error'] ?? 'Snapshot rebuild failed.' ) );
		}
	}

	/**
	 * Run full or representative site-wide missing-translation audit (Class A auto-enqueued + Class B data-* hints) (v1.4.0).
	 *
	 * ## OPTIONS
	 *
	 * [--full]
	 * : Raise scan caps for full-site coverage.
	 *
	 * [--notify]
	 * : Send summary email if issues are found.
	 *
	 * ## EXAMPLES
	 *
	 *     wp evot audit --full
	 */
	public function audit( array $args, array $assoc_args ): void {
		$full   = isset( $assoc_args['full'] );
		$notify = isset( $assoc_args['notify'] );
		$res    = UpgradeAuditor::startManualAudit( $full, true, $notify );
		if ( empty( $res['ok'] ) ) {
			\WP_CLI::error( (string) ( $res['message'] ?? 'Audit failed.' ) );
			return;
		}
		$st = (array) ( $res['state'] ?? array() );
		\WP_CLI::success(
			sprintf(
				'Audit complete: scanned %d URLs | Class-A missing pages: %d (%d dirty segments, %d queue jobs) | Class-B suspicious data-* hints: %d',
				(int) ( $st['scanned'] ?? 0 ),
				(int) ( $st['class_a_pages'] ?? 0 ),
				(int) ( $st['class_a_dirty_segments'] ?? 0 ),
				(int) ( $st['enqueued_jobs'] ?? 0 ),
				(int) ( $st['class_b_count'] ?? 0 )
			)
		);
	}

	/**
	 * Scan + translate archive pages (term taxonomy archives & CPT archives) into the global dictionary (v1.5.3).
	 *
	 * ## OPTIONS
	 *
	 * [--lang=<codes>]
	 * : Comma-separated target language subset (default: all active target languages).
	 *
	 * [--force]
	 * : Rescan archives even when every target language already passes the indexation gate.
	 *
	 * ## EXAMPLES
	 *
	 *     wp evot scan-archives
	 *     wp evot scan-archives --lang=ja,ko
	 *     wp evot scan-archives --force
	 *
	 * @subcommand scan-archives
	 */
	public function scan_archives( array $args, array $assoc_args ): void {
		$force = isset( $assoc_args['force'] );
		$langs = array();
		if ( ! empty( $assoc_args['lang'] ) ) {
			$langs = preg_split( '/[\s,]+/', (string) $assoc_args['lang'], -1, PREG_SPLIT_NO_EMPTY );
		}
		$res = ArchiveTranslator::scanAll( $langs, 0, $force );
		if ( empty( $res['ok'] ) ) {
			\WP_CLI::error( (string) ( $res['message'] ?? 'Archive scan failed.' ) );
			return;
		}
		foreach ( (array) ( $res['results'] ?? array() ) as $r ) {
			$coverage = array();
			foreach ( (array) ( $r['coverage'] ?? array() ) as $lc => $pct ) {
				$coverage[] = $lc . ':' . $pct . '%';
			}
			\WP_CLI::log( sprintf( '  [%s] %s — saved %d/%d segments %s %s', (string) ( $r['ok'] ? 'OK' : 'FAIL' ), (string) ( $r['label'] ?? '' ), (int) ( $r['saved'] ?? 0 ), (int) ( $r['total'] ?? 0 ), $coverage ? '(' . implode( ' ', $coverage ) . ')' : '', empty( $r['ok'] ) ? 'ERROR: ' . (string) ( $r['error'] ?? '' ) : '' ) );
		}
		\WP_CLI::success( (string) ( $res['message'] ?? 'Archive scan complete.' ) );
	}

	/**
	 * Rotate `X-EvolutionTranslate-Key`.
	 */
	public function rotate_key(): void {
		$key = Options::rotateKey();
		\WP_CLI::success( 'New X-EvolutionTranslate-Key: ' . $key );
	}
}

\WP_CLI::add_command( 'evolutiontranslate', Cli::class );
\WP_CLI::add_command( 'evot', Cli::class );
