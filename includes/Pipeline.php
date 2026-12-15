<?php
/**
 * High-throughput concurrent Mode B translation pipeline (v1.5.0).
 *
 * Orchestrates multi-page, multi-language autonomous translation with minimal token burn:
 *  - Claims up to `pipeline_pages` queued posts together with ALL their pending target languages
 *    (strictly ordering live published posts before lowest-priority `scheduled_prefetch` rows).
 *  - Fetches source HTML concurrently via `DomExtractor::buildFetchRequest()` / `acceptFetchedHtml()`
 *    (C6) and piggybacks next-wave page prefetches on the same multi-request loop as LLM calls.
 *  - Pre-fills zero-risk segments via `TranslationMemory::autofillMulti()` (C2) and attaches fuzzy
 *    hints for minimal-edit prompting before touching the LLM.
 *  - Deduplicates identical segments across pages and languages, packs them into multi-language
 *    character-budget chunks, and dispatches them concurrently (`llm_concurrency`) via `LlmClient`.
 *  - Persists segments once per language (`BundleStore::saveSegments(..., false)`), compiles each
 *    language's O(1) `global.php` snapshot once, rechecks coverage from the already-fetched HTML
 *    (with `write_coverage = false` for scheduled `future` posts), and purges page caches.
 *  - Respects `tick_time_budget` for cron/HTTP ticks (persisting partial work and releasing unrun
 *    rows back to `pending` without burning attempts), while running unbounded under WP-CLI.
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class Pipeline {

	/**
	 * Execute one or more concurrent pipeline batches against `wp_evot_queue`.
	 *
	 * @param array<string,mixed> $opts Optional controls:
	 *   - `max_pages`        (int)      Distinct pages per batch (default `Options::pipelineInt('pipeline_pages')`).
	 *   - `total_pages_cap`  (int)      Total distinct pages across all iterations (0 = unbounded / queue drained).
	 *   - `max_rows`         (int)      Hard row cap for legacy `QueueWorker::processTick($limit)` compatibility (0 = page mode).
	 *   - `only_post_id`     (int)      Restrict to a single post ID (> 0).
	 *   - `only_langs`       (string[]) Restrict to a language subset.
	 *   - `fetch_concurrency`(int)      Parallel page fetches (1..8).
	 *   - `llm_concurrency`  (int)      Parallel LLM requests (1..16).
	 *   - `multi_lang`       (bool)     Combine languages into one LLM request (default `Options::get('multi_lang_requests', 1)`).
	 *   - `time_budget`      (int)      Wall-clock budget in seconds (default `Options::pipelineInt('tick_time_budget')`).
	 *   - `unbounded`        (bool)     Disable wall-clock time budget (default true under WP-CLI, false otherwise).
	 *   - `clock`            (callable) Optional `function(): float` clock for deterministic tests.
	 *   - `on_batch`         (callable) Optional `function(array $batchStats): void` progress hook (used by WP-CLI).
	 * @return array<string,mixed> Backward-compatible `processTick()` payload plus `stats`.
	 */
	public static function run( array $opts = array() ): array {
		global $wpdb;

		if ( ! LlmClient::isConfigured() ) {
			$rem = QueueWorker::getPendingSummary( 1 );
			return array(
				'ok'               => false,
				'processed'        => 0,
				'remaining_posts'  => (int) ( $rem['pending_posts'] ?? 0 ),
				'remaining_jobs'   => (int) ( $rem['pending_jobs'] ?? 0 ),
				'exhausted_failed' => (int) ( $rem['exhausted_failed'] ?? 0 ),
				'details'          => array(),
				'stats'            => self::emptyStats(),
				'message'          => 'LLM API Key 未配置；待译队列已就绪，可通过任意 AI 编程助手接管翻译或填写 API Key 自动运行。',
			);
		}

		$activeLangs = array_values( Options::targetLangs() );
		$onlyLangs   = isset( $opts['only_langs'] ) && is_array( $opts['only_langs'] ) ? $opts['only_langs'] : array();
		if ( ! empty( $onlyLangs ) ) {
			$reqLangs   = array_values( array_unique( array_filter( array_map( 'sanitize_key', $onlyLangs ) ) ) );
			$queryLangs = array_values( array_intersect( $activeLangs, $reqLangs ) );
		} else {
			$queryLangs = $activeLangs;
		}
		if ( empty( $queryLangs ) ) {
			$rem = QueueWorker::getPendingSummary( 1 );
			return array(
				'ok'               => true,
				'processed'        => 0,
				'remaining_posts'  => (int) ( $rem['pending_posts'] ?? 0 ),
				'remaining_jobs'   => (int) ( $rem['pending_jobs'] ?? 0 ),
				'exhausted_failed' => (int) ( $rem['exhausted_failed'] ?? 0 ),
				'details'          => array(),
				'stats'            => self::emptyStats(),
				'message'          => '未启用目标语种，跳过队列处理。',
			);
		}

		$isCli         = defined( 'WP_CLI' ) && WP_CLI;
		$unbounded     = array_key_exists( 'unbounded', $opts ) ? ! empty( $opts['unbounded'] ) : $isCli;
		$timeBudget    = array_key_exists( 'time_budget', $opts ) ? max( 0, (int) $opts['time_budget'] ) : Options::pipelineInt( 'tick_time_budget' );
		$lockTtl       = $unbounded ? 600 : max( 120, $timeBudget + 60 );
		$hasTransients = function_exists( 'get_transient' ) && function_exists( 'set_transient' ) && function_exists( 'delete_transient' );

		if ( $hasTransients && get_transient( 'evot_queue_lock' ) ) {
			$rem = QueueWorker::getPendingSummary( 1 );
			return array(
				'ok'               => false,
				'locked'           => true,
				'processed'        => 0,
				'remaining_posts'  => (int) ( $rem['pending_posts'] ?? 0 ),
				'remaining_jobs'   => (int) ( $rem['pending_jobs'] ?? 0 ),
				'exhausted_failed' => (int) ( $rem['exhausted_failed'] ?? 0 ),
				'details'          => array(),
				'stats'            => self::emptyStats(),
				'message'          => '队列正在后台执行中，请稍候几秒再试。',
			);
		}
		if ( $hasTransients ) {
			set_transient( 'evot_queue_lock', 1, $lockTtl );
		}

		try {
			self::reclaimStaleProcessing();

			$clock = isset( $opts['clock'] ) && is_callable( $opts['clock'] ) ? $opts['clock'] : null;
			$nowFn = static function () use ( $clock ): float {
				return null !== $clock ? (float) call_user_func( $clock ) : microtime( true );
			};

			$startTime     = $nowFn();
			$deadline      = ( $unbounded || $timeBudget <= 0 ) ? 0.0 : ( $startTime + (float) $timeBudget );
			$maxPages      = isset( $opts['max_pages'] ) ? max( 1, (int) $opts['max_pages'] ) : Options::pipelineInt( 'pipeline_pages' );
			$totalPagesCap = isset( $opts['total_pages_cap'] ) ? max( 0, (int) $opts['total_pages_cap'] ) : 0;
			$maxRows       = isset( $opts['max_rows'] ) ? max( 0, (int) $opts['max_rows'] ) : 0;
			$onlyPostId    = isset( $opts['only_post_id'] ) ? max( 0, (int) $opts['only_post_id'] ) : 0;
			$fetchConc     = isset( $opts['fetch_concurrency'] ) ? max( 1, min( 8, (int) $opts['fetch_concurrency'] ) ) : Options::pipelineInt( 'fetch_concurrency' );
			$llmConc       = isset( $opts['llm_concurrency'] ) ? max( 1, min( 16, (int) $opts['llm_concurrency'] ) ) : Options::pipelineInt( 'llm_concurrency' );
			$useMultiLang  = array_key_exists( 'multi_lang', $opts ) ? ! empty( $opts['multi_lang'] ) : (bool) Options::get( 'multi_lang_requests', 1 );
			$onBatch       = isset( $opts['on_batch'] ) && is_callable( $opts['on_batch'] ) ? $opts['on_batch'] : null;
			$maxIterations = $maxRows > 0 ? 1 : ( $unbounded ? 1000 : 20 );

			$processed      = 0;
			$details        = array();
			$stats          = self::emptyStats();
			$excludePostIds = array();
			$prefetched     = array();
			$curLlmConc     = $llmConc;
			$pagesDoneTotal = 0;

			for ( $iter = 0; $iter < $maxIterations; $iter++ ) {
				if ( $deadline > 0 && $nowFn() >= $deadline ) {
					$stats['budget_stopped'] = true;
					break;
				}
				if ( $totalPagesCap > 0 && $pagesDoneTotal >= $totalPagesCap ) {
					break;
				}

				$iterPages = $maxPages;
				if ( $totalPagesCap > 0 ) {
					$iterPages = min( $iterPages, max( 1, $totalPagesCap - $pagesDoneTotal ) );
				}

				$claimed = self::claimBatch( $queryLangs, $onlyPostId, $iterPages, $maxRows, $excludePostIds );
				if ( empty( $claimed['posts'] ) ) {
					if ( 0 === $iter && empty( $claimed['had_rows'] ) ) {
						$rem = QueueWorker::getPendingSummary( 1 );
						return array(
							'ok'               => true,
							'processed'        => 0,
							'remaining_posts'  => (int) ( $rem['pending_posts'] ?? 0 ),
							'remaining_jobs'   => (int) ( $rem['pending_jobs'] ?? 0 ),
							'exhausted_failed' => (int) ( $rem['exhausted_failed'] ?? 0 ),
							'details'          => array(),
							'stats'            => $stats,
							'message'          => '队列已全部处理完毕（0 待译任务）。',
						);
					}
					if ( empty( $claimed['had_rows'] ) ) {
						break;
					}
					// Only invalid/unpublished rows were cleaned up; check if more real rows exist.
					continue;
				}

				$pagesDoneTotal          += count( $claimed['posts'] );
				$stats['pages_claimed']  += count( $claimed['posts'] );
				$canLoopMore              = ( $iter + 1 < $maxIterations )
					&& ( 0 === $maxRows )
					&& ( 0 === $onlyPostId )
					&& ( 0 === $totalPagesCap || $pagesDoneTotal < $totalPagesCap );

				$batchResult = self::processBatch(
					$claimed['posts'],
					$queryLangs,
					array(
						'fetch_concurrency' => $fetchConc,
						'llm_concurrency'   => $curLlmConc,
						'multi_lang'        => $useMultiLang,
						'deadline'          => $deadline,
						'clock'             => $clock,
						'can_prefetch'      => $canLoopMore,
					),
					$excludePostIds,
					$prefetched
				);

				$processed                    += (int) $batchResult['processed'];
				$details                       = array_merge( $details, $batchResult['details'] );
				$stats['llm_requests']        += (int) $batchResult['stats']['llm_requests'];
				$stats['tm_filled']           += (int) $batchResult['stats']['tm_filled'];
				$stats['deduped_segments']    += (int) $batchResult['stats']['deduped_segments'];
				$stats['snapshots_compiled']  += (int) $batchResult['stats']['snapshots_compiled'];
				$stats['throttled']           += (int) $batchResult['stats']['throttled'];
				$stats['prefetch_hits']       += (int) $batchResult['stats']['prefetch_hits'];
				foreach ( $batchResult['stats']['usage'] as $uk => $uv ) {
					$stats['usage'][ $uk ] = (int) ( $stats['usage'][ $uk ] ?? 0 ) + (int) $uv;
				}
				if ( ! empty( $batchResult['stats']['concurrency'] ) ) {
					$curLlmConc = max( 1, (int) $batchResult['stats']['concurrency'] );
				}
				if ( ! empty( $batchResult['stats']['budget_stopped'] ) ) {
					$stats['budget_stopped'] = true;
				}

				if ( null !== $onBatch ) {
					$onBatch( $batchResult );
				}

				if ( $hasTransients && $unbounded ) {
					set_transient( 'evot_queue_lock', 1, $lockTtl );
				}

				if ( ! empty( $batchResult['stats']['budget_stopped'] ) ) {
					break;
				}
				if ( $maxRows > 0 || $onlyPostId > 0 ) {
					break;
				}
			}

			$remSummary   = QueueWorker::getPendingSummary( 1 );
			$remPosts     = (int) ( $remSummary['pending_posts'] ?? 0 );
			$remJobs      = (int) ( $remSummary['pending_jobs'] ?? 0 );
			$remExhausted = (int) ( $remSummary['exhausted_failed'] ?? 0 );
			if ( ( 0 === $remPosts || 0 === QueueWorker::countPublishedPendingPosts( true ) ) && class_exists( __NAMESPACE__ . '\\Notifier' ) ) {
				Notifier::onQueueDrained();
			}
			if ( 0 === $remPosts && class_exists( __NAMESPACE__ . '\\UpgradeAuditor' ) ) {
				UpgradeAuditor::markAutoRepairedIfClean();
			}

			return array(
				'ok'               => true,
				'processed'        => $processed,
				'remaining_posts'  => $remPosts,
				'remaining_jobs'   => $remJobs,
				'exhausted_failed' => $remExhausted,
				'details'          => $details,
				'stats'            => $stats,
				'message'          => sprintf( '本轮推进完成 %d 项，剩余待译 %d 项（%d 篇）。', $processed, $remJobs, $remPosts ),
			);
		} finally {
			if ( $hasTransients ) {
				delete_transient( 'evot_queue_lock' );
			}
		}
	}

	/**
	 * Empty telemetry counters for pipeline runs.
	 *
	 * @return array<string,mixed>
	 */
	private static function emptyStats(): array {
		return array(
			'pages_claimed'      => 0,
			'llm_requests'       => 0,
			'tm_filled'          => 0,
			'deduped_segments'   => 0,
			'snapshots_compiled' => 0,
			'throttled'          => 0,
			'prefetch_hits'      => 0,
			'budget_stopped'     => false,
			'usage'              => array(
				'prompt_tokens'     => 0,
				'completion_tokens' => 0,
				'cached_tokens'     => 0,
			),
		);
	}

	/**
	 * Reclaim stale `processing` locks (>10 min): exhausted (`attempts >= 3`) move to `failed`, others back to `pending`.
	 */
	private static function reclaimStaleProcessing(): void {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return;
		}
		$qTbl     = $wpdb->prefix . 'evot_queue';
		$nowMysql = current_time( 'mysql' );
		$nowTs    = strtotime( $nowMysql . ' UTC' );
		if ( false === $nowTs ) {
			return;
		}
		$staleCutoff = gmdate( 'Y-m-d H:i:s', $nowTs - 600 );
		$exhausted   = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$qTbl} SET status = 'failed', last_error = 'Timed out in processing (max attempts reached)', updated_at = %s WHERE status = 'processing' AND attempts >= 3 AND updated_at < %s",
				$nowMysql,
				$staleCutoff
			)
		);
		$reclaimed   = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$qTbl} SET status = 'pending', last_error = 'Reclaimed stale processing lock', updated_at = %s WHERE status = 'processing' AND attempts < 3 AND updated_at < %s",
				$nowMysql,
				$staleCutoff
			)
		);
		if ( $exhausted > 0 || $reclaimed > 0 ) {
			QueueWorker::resetPendingCache();
		}
	}

	/**
	 * Claim up to `$maxPages` posts (with all their pending languages) or up to `$maxRows` rows,
	 * strictly ordering live published rows before lowest-priority `scheduled_prefetch` rows, and `pending` before `failed`.
	 *
	 * @param array<int,string> $queryLangs     Active target languages to claim.
	 * @param int               $onlyPostId     Optional single post ID filter.
	 * @param int               $maxPages       Max distinct posts to claim when `$maxRows === 0`.
	 * @param int               $maxRows        Optional hard row cap (legacy `processTick($limit)`).
	 * @param array<int,bool>   $excludePostIds Posts already attempted/failed in this run.
	 * @return array{had_rows:bool,posts:array<int,array<string,mixed>>}
	 */
	private static function claimBatch( array $queryLangs, int $onlyPostId, int $maxPages, int $maxRows, array $excludePostIds ): array {
		global $wpdb;
		if ( ! is_object( $wpdb ) || empty( $queryLangs ) ) {
			return array( 'had_rows' => false, 'posts' => array() );
		}

		$qTbl         = $wpdb->prefix . 'evot_queue';
		$placeholders = implode( ',', array_fill( 0, count( $queryLangs ), '%s' ) );
		$fetchCap     = min( 1000, max( 100, $maxPages * max( 1, count( $queryLangs ) ) * 4 ) );
		$excludeIds   = array();
		foreach ( array_keys( $excludePostIds ) as $epid ) {
			$epid = (int) $epid;
			if ( $epid > 0 ) {
				$excludeIds[] = $epid;
			}
		}
		if ( $onlyPostId > 0 && in_array( $onlyPostId, $excludeIds, true ) ) {
			return array( 'had_rows' => false, 'posts' => array() );
		}

		$whereExtra = '';
		$extraArgs  = array();
		if ( $onlyPostId > 0 ) {
			$whereExtra  .= ' AND post_id = %d';
			$extraArgs[]  = $onlyPostId;
		} elseif ( ! empty( $excludeIds ) ) {
			$sqlExcl     = array_slice( $excludeIds, 0, 5000 );
			$exclPh      = implode( ',', array_fill( 0, count( $sqlExcl ), '%d' ) );
			$whereExtra .= " AND post_id NOT IN ({$exclPh})";
			$extraArgs   = array_merge( $extraArgs, $sqlExcl );
		}
		$queryArgs = array_merge( $queryLangs, $extraArgs, array( $fetchCap ) );
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$qTbl} WHERE status IN ('pending','failed') AND attempts < 3 AND lang IN ({$placeholders}){$whereExtra} ORDER BY (reason = 'scheduled_prefetch') ASC, (status = 'failed') ASC, updated_at ASC LIMIT %d",
				...$queryArgs
			),
			ARRAY_A
		);

		if ( empty( $rows ) || ! is_array( $rows ) ) {
			return array( 'had_rows' => false, 'posts' => array() );
		}

		// Mirror SQL priority order in PHP so standalone mock DBs honor identical ordering.
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$sa = ( 'scheduled_prefetch' === (string) ( $a['reason'] ?? '' ) ) ? 1 : 0;
				$sb = ( 'scheduled_prefetch' === (string) ( $b['reason'] ?? '' ) ) ? 1 : 0;
				if ( $sa !== $sb ) {
					return $sa <=> $sb;
				}
				$fa = ( 'failed' === (string) ( $a['status'] ?? '' ) ) ? 1 : 0;
				$fb = ( 'failed' === (string) ( $b['status'] ?? '' ) ) ? 1 : 0;
				if ( $fa !== $fb ) {
					return $fa <=> $fb;
				}
				$tc = strcmp( (string) ( $a['updated_at'] ?? '' ), (string) ( $b['updated_at'] ?? '' ) );
				if ( 0 !== $tc ) {
					return $tc;
				}
				return (int) ( $a['id'] ?? 0 ) <=> (int) ( $b['id'] ?? 0 );
			}
		);

		$selectedByPost = array();
		$rowCount       = 0;
		foreach ( $rows as $row ) {
			$pid = (int) ( $row['post_id'] ?? 0 );
			if ( $pid <= 0 || isset( $excludePostIds[ $pid ] ) ) {
				continue;
			}
			if ( $maxRows > 0 ) {
				if ( $rowCount >= $maxRows ) {
					break;
				}
				$selectedByPost[ $pid ][] = $row;
				++$rowCount;
			} else {
				if ( ! isset( $selectedByPost[ $pid ] ) ) {
					if ( count( $selectedByPost ) >= $maxPages ) {
						continue;
					}
					$selectedByPost[ $pid ] = array();
				}
				$selectedByPost[ $pid ][] = $row;
			}
		}

		if ( empty( $selectedByPost ) ) {
			return array( 'had_rows' => false, 'posts' => array() );
		}

		$posts = array();
		foreach ( $selectedByPost as $pid => $pRows ) {
			$post = function_exists( 'get_post' ) ? get_post( $pid ) : null;
			$st   = ( is_object( $post ) && isset( $post->post_status ) ) ? (string) $post->post_status : '';

			$validRows = array();
			foreach ( $pRows as $r ) {
				$qid    = (int) ( $r['id'] ?? 0 );
				$reason = (string) ( $r['reason'] ?? '' );
				$isPub  = ( 'publish' === $st );
				$isFut  = ( 'future' === $st && 'scheduled_prefetch' === $reason );
				if ( ! $post || ( ! $isPub && ! $isFut ) ) {
					$wpdb->update(
						$qTbl,
						array(
							'status'     => 'done',
							'last_error' => 'Post not published',
							'updated_at' => current_time( 'mysql' ),
						),
						array( 'id' => $qid )
					);
					QueueWorker::resetPendingCache();
					continue;
				}
				$origAttempts        = (int) ( $r['attempts'] ?? 0 );
				$r['_orig_attempts'] = $origAttempts;
				$r['_orig_status']   = (string) ( $r['status'] ?? 'pending' );
				$wpdb->update(
					$qTbl,
					array(
						'status'     => 'processing',
						'attempts'   => $origAttempts + 1,
						'updated_at' => current_time( 'mysql' ),
					),
					array( 'id' => $qid ),
					array( '%s', '%d', '%s' ),
					array( '%d' )
				);
				$validRows[ (string) $r['lang'] ] = $r;
			}

			if ( ! empty( $validRows ) ) {
				$posts[ $pid ] = array(
					'post_id'      => $pid,
					'post'         => $post,
					'is_scheduled' => ( 'future' === $st ),
					'rows'         => $validRows,
				);
			}
		}

		return array(
			'had_rows' => true,
			'posts'    => $posts,
		);
	}

	/**
	 * Process one claimed batch of pages end-to-end: fetch -> TM autofill -> dedupe -> concurrent LLM ->
	 * save once/lang -> compile once/lang -> recheck from cached HTML -> mark done/failed/deferred -> purge cache.
	 *
	 * @param array<int,array<string,mixed>> $posts          Claimed post entries keyed by `post_id`.
	 * @param array<int,string>              $queryLangs     Active query languages.
	 * @param array<string,mixed>            $cfg            Batch config.
	 * @param array<int,bool>                $excludePostIds Updated in place with failed/deferred post IDs.
	 * @param array<int,array<string,mixed>> $prefetched     Prefetched tier-0 HTTP responses carried across batches.
	 * @return array<string,mixed>
	 */
	private static function processBatch( array $posts, array $queryLangs, array $cfg, array &$excludePostIds, array &$prefetched ): array {
		global $wpdb;
		$qTbl        = $wpdb->prefix . 'evot_queue';
		$fetchConc   = (int) $cfg['fetch_concurrency'];
		$llmConc     = (int) $cfg['llm_concurrency'];
		$useMulti    = ! empty( $cfg['multi_lang'] );
		$deadline    = (float) $cfg['deadline'];
		$clock       = $cfg['clock'];
		$canPrefetch = ! empty( $cfg['can_prefetch'] );

		$processed = 0;
		$details   = array();
		$bStats    = array(
			'llm_requests'       => 0,
			'tm_filled'          => 0,
			'deduped_segments'   => 0,
			'snapshots_compiled' => 0,
			'throttled'          => 0,
			'prefetch_hits'      => 0,
			'concurrency'        => $llmConc,
			'budget_stopped'     => false,
			'usage'              => array( 'prompt_tokens' => 0, 'completion_tokens' => 0, 'cached_tokens' => 0 ),
		);

		// 1. Concurrent page fetch (or local HTML render for `future` scheduled posts).
		$fetchRes                = self::fetchPages( $posts, $fetchConc, $prefetched );
		$bundles                 = $fetchRes['bundles'];
		$bStats['prefetch_hits'] = (int) $fetchRes['prefetch_hits'];

		// 2. Partition rows into fetch-failed, already-100%, retranslate, and dirty-to-translate.
		$rowWork        = array(); // [post_id][lang] => meta & dirty hashes
		$tmItemsByHash  = array(); // unique non-retranslate dirty items for TM autofill
		$tmNeededLangs  = array();
		$allSegMeta     = array(); // [seg_hash] => ['seg_hash','ctx','source','post_id']
		$activePostList = array();

		foreach ( $posts as $pid => $pInfo ) {
			$bundle = $bundles[ $pid ] ?? array();
			$langs  = array_keys( $pInfo['rows'] );

			if ( empty( $bundle['fetch_ok'] ) || (int) ( $bundle['segment_count'] ?? 0 ) <= 0 ) {
				$fetchErrMsg = sprintf(
					'Source fetch failed (%s): %s',
					(string) ( $bundle['fetch_source'] ?? 'failed' ),
					'' !== (string) ( $bundle['fetch_error'] ?? '' ) ? (string) $bundle['fetch_error'] : 'No extractable segments'
				);
				foreach ( $pInfo['rows'] as $lang => $row ) {
					$wpdb->update(
						$qTbl,
						array(
							'status'     => 'failed',
							'last_error' => substr( $fetchErrMsg, 0, 500 ),
							'updated_at' => current_time( 'mysql' ),
						),
						array( 'id' => (int) $row['id'] )
					);
					QueueWorker::resetPendingCache();
					$details[] = array( 'post_id' => $pid, 'lang' => $lang, 'error' => $fetchErrMsg );
				}
				$excludePostIds[ $pid ] = true;
				continue;
			}

			$segByHash = array();
			foreach ( (array) ( $bundle['segments'] ?? array() ) as $seg ) {
				$h               = (string) $seg['seg_hash'];
				$segByHash[ $h ] = $seg;
				if ( ! isset( $allSegMeta[ $h ] ) ) {
					$allSegMeta[ $h ] = array(
						'seg_hash' => $h,
						'ctx'      => (string) $seg['ctx'],
						'source'   => (string) $seg['source'],
						'post_id'  => $pid,
					);
				}
			}

			foreach ( $pInfo['rows'] as $lang => $row ) {
				$qid    = (int) $row['id'];
				$reason = (string) ( $row['reason'] ?? '' );
				$isRetr = in_array( $reason, array( 'retranslate', 'retranslate_all' ), true );
				$forceL = ( 'retranslate_all' === $reason );
				$langSt = $bundle['lang_status'][ $lang ] ?? array();
				$dirtyH = (array) ( $langSt['dirty_hashes'] ?? array() );

				if ( empty( $dirtyH ) && ! $isRetr ) {
					QueueWorker::markPostLangDone( $pid, $lang, false );
					if ( empty( $pInfo['is_scheduled'] ) ) {
						CacheBridge::purgePost( $pid, array( $lang ) );
					}
					++$processed;
					$details[] = array( 'post_id' => $pid, 'lang' => $lang, 'saved' => 0, 'note' => 'already_100pct' );
					continue;
				}

				$dirtyItems = array();
				if ( $isRetr ) {
					$allHashes  = array_keys( $segByHash );
					$segDetails = $forceL ? array() : BundleStore::getSegmentsDetail( $lang, $allHashes );
					foreach ( $segByHash as $h => $seg ) {
						if ( ! $forceL && isset( $segDetails[ $h ] ) && (int) $segDetails[ $h ]['status'] >= 2 ) {
							continue;
						}
						$dirtyItems[ $h ] = $seg;
					}
					if ( empty( $dirtyItems ) ) {
						QueueWorker::markPostLangDone( $pid, $lang, true );
						++$processed;
						$details[] = array( 'post_id' => $pid, 'lang' => $lang, 'saved' => 0, 'note' => 'all_locked_protected' );
						continue;
					}
				} else {
					foreach ( $dirtyH as $dh ) {
						if ( isset( $segByHash[ $dh ] ) ) {
							$dirtyItems[ $dh ] = $segByHash[ $dh ];
						}
					}
				}

				$rowWork[ $pid ][ $lang ] = array(
					'row'          => $row,
					'is_retrans'   => $isRetr,
					'force_locked' => $forceL,
					'orig_hashes'  => array_keys( $dirtyItems ),
					'need_hashes'  => array_fill_keys( array_keys( $dirtyItems ), true ),
					'tm_filled'    => 0,
				);
				$activePostList[ $pid ] = true;

				if ( ! $isRetr ) {
					$tmNeededLangs[ $lang ] = true;
					foreach ( $dirtyItems as $h => $seg ) {
						if ( ! isset( $tmItemsByHash[ $h ] ) ) {
							$tmItemsByHash[ $h ] = array(
								'seg_hash' => $h,
								'ctx'      => (string) $seg['ctx'],
								'source'   => (string) $seg['source'],
								'post_id'  => $pid,
							);
						}
					}
				}
			}
		}

		if ( empty( $rowWork ) ) {
			return array( 'processed' => $processed, 'details' => $details, 'stats' => $bStats );
		}

		// 3. TranslationMemory autofill FIRST (zero-risk fills + minimal-edit fuzzy hints).
		//    Unified write accumulator `[lang][seg_hash] => [..., 'force' => bool]` guarantees at most ONE DB upsert per `(lang, seg_hash)`.
		$accum        = array();
		$hintsByHash  = array(); // [seg_hash][lang] => ['src','dst','score']
		$retransPairs = array(); // [lang][seg_hash] => true (pairs explicitly requiring fresh LLM retranslation in this batch)

		foreach ( $rowWork as $pid => $langMap ) {
			foreach ( $langMap as $lang => $rw ) {
				if ( empty( $rw['is_retrans'] ) ) {
					continue;
				}
				foreach ( array_keys( $rw['need_hashes'] ) as $nh ) {
					$retransPairs[ $lang ][ $nh ] = true;
				}
			}
		}

		if ( ! empty( $tmItemsByHash ) && ! empty( $tmNeededLangs ) && class_exists( __NAMESPACE__ . '\\TranslationMemory' ) ) {
			// Track exact `(lang, seg_hash)` pairs needed ONLY by non-retranslate rows so clean langs and
			// batch-shared retranslate pairs are never double-filled or double-upserted.
			$neededByLang = array();
			foreach ( $rowWork as $pid => $langMap ) {
				foreach ( $langMap as $lang => $rw ) {
					if ( $rw['is_retrans'] ) {
						continue;
					}
					foreach ( array_keys( $rw['need_hashes'] ) as $nh ) {
						if ( ! empty( $retransPairs[ $lang ][ $nh ] ) ) {
							continue;
						}
						$neededByLang[ $lang ][ $nh ] = true;
					}
				}
			}

			$tmLangs = array_values( array_intersect( array_keys( $tmNeededLangs ), array_keys( $neededByLang ) ) );
			if ( ! empty( $tmLangs ) ) {
				$tmMulti = method_exists( TranslationMemory::class, 'autofillMulti' )
					? TranslationMemory::autofillMulti( $tmLangs, array_values( $tmItemsByHash ) )
					: self::autofillMultiFallback( $tmLangs, array_values( $tmItemsByHash ) );

				foreach ( $tmLangs as $tl ) {
					$tRes   = (array) ( $tmMulti[ $tl ] ?? array() );
					$filled = (array) ( $tRes['filled'] ?? array() );
					$hints  = (array) ( $tRes['hints'] ?? array() );

					foreach ( $filled as $fh => $fDst ) {
						$fDst = trim( (string) $fDst );
						if ( '' === $fDst || ! isset( $allSegMeta[ $fh ] ) || empty( $neededByLang[ $tl ][ $fh ] ) ) {
							continue;
						}
						$meta  = $allSegMeta[ $fh ];
						$check = Glossary::validateIntegrity( (string) $meta['source'], $fDst, (string) $meta['ctx'] );
						if ( empty( $check['valid'] ) ) {
							continue;
						}
						$accum[ $tl ][ $fh ] = array(
							'seg_hash'   => $fh,
							'ctx'        => $meta['ctx'],
							'source'     => $meta['source'],
							'translated' => $fDst,
							'post_id'    => $meta['post_id'],
							'force'      => false,
						);
						++$bStats['tm_filled'];
					}
					foreach ( $hints as $hh => $hInfo ) {
						if ( ! empty( $neededByLang[ $tl ][ $hh ] ) && is_array( $hInfo ) && ! empty( $hInfo['src'] ) && ! empty( $hInfo['dst'] ) ) {
							$hintsByHash[ $hh ][ $tl ] = $hInfo;
						}
					}
				}

				// Remove TM-filled hashes from every non-retranslate row's LLM need list.
				foreach ( $rowWork as $pid => &$langMap ) {
					foreach ( $langMap as $lang => &$rw ) {
						if ( $rw['is_retrans'] || empty( $accum[ $lang ] ) ) {
							continue;
						}
						foreach ( array_keys( $rw['need_hashes'] ) as $nh ) {
							if ( isset( $accum[ $lang ][ $nh ] ) ) {
								unset( $rw['need_hashes'][ $nh ] );
								++$rw['tm_filled'];
							}
						}
					}
				}
				unset( $langMap, $rw );
			}
		}

		// 4. Cross-page & cross-language deduplication into LLM translation units.
		//    Deduplicate shared `(lang, seg_hash)` across normal AND retranslate rows so each `(lang, seg_hash)`
		//    is translated at most ONCE per batch (retranslate owns shared pairs and merges `force`).
		$normalNeed   = array(); // [seg_hash] => ['langs'=>[lang=>true], 'posts'=>[pid=>true]]
		$retransNeed  = array(); // [lang][seg_hash] => ['posts'=>[pid=>true], 'force'=>bool]
		$rawPairCount = 0;

		foreach ( $rowWork as $pid => $langMap ) {
			foreach ( $langMap as $lang => $rw ) {
				if ( empty( $rw['is_retrans'] ) ) {
					continue;
				}
				foreach ( array_keys( $rw['need_hashes'] ) as $nh ) {
					++$rawPairCount;
					if ( ! isset( $retransNeed[ $lang ][ $nh ] ) ) {
						$retransNeed[ $lang ][ $nh ] = array( 'posts' => array(), 'force' => false );
					}
					$retransNeed[ $lang ][ $nh ]['posts'][ $pid ] = true;
					if ( ! empty( $rw['force_locked'] ) ) {
						$retransNeed[ $lang ][ $nh ]['force'] = true;
					}
				}
			}
		}
		foreach ( $rowWork as $pid => $langMap ) {
			foreach ( $langMap as $lang => $rw ) {
				if ( ! empty( $rw['is_retrans'] ) ) {
					continue;
				}
				foreach ( array_keys( $rw['need_hashes'] ) as $nh ) {
					++$rawPairCount;
					if ( isset( $retransNeed[ $lang ][ $nh ] ) ) {
						// Already scheduled in `retransNeed` for this `(lang, seg_hash)` — reuse that single LLM call!
						$retransNeed[ $lang ][ $nh ]['posts'][ $pid ] = true;
						continue;
					}
					if ( ! isset( $normalNeed[ $nh ] ) ) {
						$normalNeed[ $nh ] = array( 'langs' => array(), 'posts' => array() );
					}
					$normalNeed[ $nh ]['langs'][ $lang ] = true;
					$normalNeed[ $nh ]['posts'][ $pid ]  = true;
				}
			}
		}

		$uniquePairCount = 0;
		foreach ( $normalNeed as $nInfo ) {
			$uniquePairCount += count( $nInfo['langs'] );
		}
		foreach ( $retransNeed as $lMap ) {
			$uniquePairCount += count( $lMap );
		}
		$bStats['deduped_segments'] = max( 0, $rawPairCount - $uniquePairCount );

		$units     = array();
		$unitMeta  = array(); // [ui] => ['is_retrans'=>bool, 'force_hashes'=>[hash=>true], 'langs'=>[], 'hashes'=>[]]

		// 4a. Normal & scheduled_prefetch segments: group by exact target-language subset for multi-lang batching.
		if ( ! empty( $normalNeed ) ) {
			$groups = array();
			if ( $useMulti ) {
				foreach ( $normalNeed as $h => $nInfo ) {
					$gLangs = array_keys( $nInfo['langs'] );
					sort( $gLangs );
					$gKey = implode( ',', $gLangs );
					if ( ! isset( $groups[ $gKey ] ) ) {
						$groups[ $gKey ] = array( 'langs' => $gLangs, 'hashes' => array(), 'posts' => array() );
					}
					$groups[ $gKey ]['hashes'][] = $h;
					foreach ( array_keys( $nInfo['posts'] ) as $pp ) {
						$groups[ $gKey ]['posts'][ $pp ] = true;
					}
				}
			} else {
				foreach ( $normalNeed as $h => $nInfo ) {
					foreach ( array_keys( $nInfo['langs'] ) as $l ) {
						if ( ! isset( $groups[ $l ] ) ) {
							$groups[ $l ] = array( 'langs' => array( $l ), 'hashes' => array(), 'posts' => array() );
						}
						$groups[ $l ]['hashes'][] = $h;
						foreach ( array_keys( $nInfo['posts'] ) as $pp ) {
							$groups[ $l ]['posts'][ $pp ] = true;
						}
					}
				}
			}

			foreach ( $groups as $g ) {
				$items = array();
				foreach ( $g['hashes'] as $h ) {
					$m    = $allSegMeta[ $h ];
					$item = array(
						'seg_hash' => $h,
						'ctx'      => $m['ctx'],
						'source'   => $m['source'],
					);
					if ( ! empty( $hintsByHash[ $h ] ) ) {
						$item['hints'] = $hintsByHash[ $h ];
					}
					$items[] = $item;
				}
				$summary = self::buildChunkSummary( array_keys( $g['posts'] ), $posts, $bundles );
				foreach ( LlmClient::chunkItems( $items, count( $g['langs'] ) ) as $chunk ) {
					$ui              = count( $units );
					$units[ $ui ]    = array(
						'langs'   => $g['langs'],
						'items'   => $chunk,
						'summary' => $summary,
					);
					$unitMeta[ $ui ] = array(
						'is_retrans'   => false,
						'force_hashes' => array(),
						'langs'        => $g['langs'],
						'hashes'       => array_column( $chunk, 'seg_hash' ),
					);
				}
			}
		}

		// 4b. Retranslate segments: per-language concurrent units (each lang has independent status=2 lock masks & rewrite gates).
		foreach ( $retransNeed as $l => $hMap ) {
			$items       = array();
			$forceHashes = array();
			$rPosts      = array();
			foreach ( $hMap as $h => $rInfo ) {
				$m       = $allSegMeta[ $h ];
				$items[] = array(
					'seg_hash' => $h,
					'ctx'      => $m['ctx'],
					'source'   => $m['source'],
				);
				if ( ! empty( $rInfo['force'] ) ) {
					$forceHashes[ $h ] = true;
				}
				foreach ( array_keys( $rInfo['posts'] ) as $pp ) {
					$rPosts[ $pp ] = true;
				}
			}
			$summary = self::buildChunkSummary( array_keys( $rPosts ), $posts, $bundles );
			foreach ( LlmClient::chunkItems( $items, 1 ) as $chunk ) {
				$ui              = count( $units );
				$units[ $ui ]    = array(
					'langs'   => array( $l ),
					'items'   => $chunk,
					'summary' => $summary,
				);
				$unitMeta[ $ui ] = array(
					'is_retrans'   => true,
					'force_hashes' => $forceHashes,
					'langs'        => array( $l ),
					'hashes'       => array_column( $chunk, 'seg_hash' ),
				);
			}
		}

		// 5. Optionally piggyback next-batch page prefetches while LLM calls are in flight.
		$prefetchPlan = array();
		$sideHttpReqs = array();
		if ( $canPrefetch && ! empty( $units ) && method_exists( DomExtractor::class, 'buildFetchRequest' ) ) {
			$skipPids = array_fill_keys( array_keys( $posts ), true ) + $excludePostIds + array_fill_keys( array_keys( $prefetched ), true );
			$nextPids = self::peekNextPublishedPosts( $queryLangs, $fetchConc, $skipPids );
			foreach ( $nextPids as $npid ) {
				$plan = DomExtractor::buildFetchRequest( $npid );
				if ( ! empty( $plan['ok'] ) && ! empty( $plan['tiers'][0] ) ) {
					$t0                           = $plan['tiers'][0];
					$sKey                         = 'pf:' . $npid;
					$prefetchPlan[ $sKey ]        = array( 'post_id' => $npid, 'url' => (string) $t0['url'], 'source' => (string) ( $t0['source'] ?? 'loopback' ) );
					$sideHttpReqs[ $sKey ]        = array(
						'url'             => (string) $t0['url'],
						'headers'         => (array) ( $t0['headers'] ?? array() ),
						'type'            => 'GET',
						'timeout'         => (int) ( $t0['timeout'] ?? 30 ),
						'connect_timeout' => (int) ( $t0['connect_timeout'] ?? 10 ),
						'redirection'     => max( 0, min( 2, (int) ( $t0['redirection'] ?? 0 ) ) ),
						'sslverify'       => array_key_exists( 'sslverify', $t0 ) ? (bool) $t0['sslverify'] : false,
					);
				}
			}
		}

		// 6. Dispatch all LLM units concurrently; accumulate every finalized wave immediately so partial work is never lost.
		$llmResult = array( 'units' => array(), 'stats' => array(), 'side' => array() );
		$runError  = null;

		if ( ! empty( $units ) ) {
			$onUnitDone = static function ( int $ui, array $byLang, array $unit ) use ( &$accum, $unitMeta, $allSegMeta ): void {
				$uForce = $unitMeta[ $ui ]['force_hashes'] ?? array();
				foreach ( $byLang as $lang => $hashMap ) {
					foreach ( $hashMap as $h => $tr ) {
						if ( ! isset( $allSegMeta[ $h ] ) ) {
							continue;
						}
						$m                   = $allSegMeta[ $h ];
						$force               = ! empty( $uForce[ $h ] ) || ! empty( $accum[ $lang ][ $h ]['force'] );
						$accum[ $lang ][ $h ] = array(
							'seg_hash'   => $h,
							'ctx'        => $m['ctx'],
							'source'     => $m['source'],
							'translated' => $tr,
							'post_id'    => $m['post_id'],
							'force'      => $force,
						);
					}
				}
			};

			try {
				$llmResult = LlmClient::translateUnits(
					$units,
					array(),
					array(
						'concurrency'      => $llmConc,
						'deadline'         => $deadline,
						'clock'            => $clock,
						'side'             => $sideHttpReqs,
						'side_concurrency' => $fetchConc,
					),
					$onUnitDone
				);
			} catch ( \Throwable $e ) {
				$runError = $e;
			}
		}

		// Store any prefetched next-batch responses for the following iteration.
		foreach ( (array) ( $llmResult['side'] ?? array() ) as $sKey => $sResp ) {
			if ( isset( $prefetchPlan[ $sKey ] ) ) {
				$pfMeta                            = $prefetchPlan[ $sKey ];
				$prefetched[ $pfMeta['post_id'] ]  = array(
					'url'    => $pfMeta['url'],
					'source' => $pfMeta['source'],
					'resp'   => $sResp,
				);
			}
		}

		$lStats = (array) ( $llmResult['stats'] ?? array() );
		if ( ! empty( $lStats ) ) {
			$bStats['llm_requests']   += (int) ( $lStats['requests'] ?? 0 );
			$bStats['throttled']      += (int) ( $lStats['throttled'] ?? 0 );
			$bStats['concurrency']     = max( 1, (int) ( $lStats['concurrency'] ?? $llmConc ) );
			$bStats['budget_stopped']  = ! empty( $lStats['budget_stopped'] );
			foreach ( (array) ( $lStats['usage'] ?? array() ) as $uk => $uv ) {
				$bStats['usage'][ $uk ] = (int) ( $bStats['usage'][ $uk ] ?? 0 ) + (int) $uv;
			}
		}

		// 7. Save grouped by `post_id` (`compileSnapshots = false`) so every segment keeps accurate post_id attribution
		//    for same-post TM hints & Admin Studio, with strictly ONE upsert per `(lang, seg_hash)`, then compile
		//    `global.php` ONCE per dirty language.
		$persistedHashes = array(); // [lang][seg_hash] => true
		$compiledLangs   = array();

		foreach ( $accum as $lang => $byHash ) {
			if ( empty( $byHash ) ) {
				continue;
			}
			$didSave    = false;
			$normalList = array();
			$forceList  = array();
			foreach ( $byHash as $rec ) {
				$item = array(
					'seg_hash'   => $rec['seg_hash'],
					'ctx'        => $rec['ctx'],
					'source'     => $rec['source'],
					'translated' => $rec['translated'],
					'post_id'    => $rec['post_id'],
				);
				if ( ! empty( $rec['force'] ) ) {
					$forceList[] = $item;
				} else {
					$normalList[] = $item;
				}
			}
			if ( ! empty( $normalList ) ) {
				foreach ( self::groupItemsByPostId( $normalList ) as $savePid => $postItems ) {
					$saveRes = BundleStore::saveSegments( $lang, $postItems, (int) $savePid, 1, false, false );
					if ( (int) ( $saveRes['saved'] ?? 0 ) > 0 ) {
						$didSave = true;
						foreach ( $postItems as $it ) {
							$persistedHashes[ $lang ][ $it['seg_hash'] ] = true;
						}
					}
				}
			}
			if ( ! empty( $forceList ) ) {
				foreach ( self::groupItemsByPostId( $forceList ) as $savePid => $postItems ) {
					$saveRes = BundleStore::saveSegments( $lang, $postItems, (int) $savePid, 1, true, false );
					if ( (int) ( $saveRes['saved'] ?? 0 ) > 0 ) {
						$didSave = true;
						foreach ( $postItems as $it ) {
							$persistedHashes[ $lang ][ $it['seg_hash'] ] = true;
						}
					}
				}
			}
			if ( $didSave ) {
				BundleStore::compileSnapshot( $lang, 0 );
				$compiledLangs[ $lang ] = true;
				++$bStats['snapshots_compiled'];
			}
		}

		if ( null !== $runError ) {
			// Release rows back to failed after persisting all completed waves, then rethrow.
			foreach ( $rowWork as $pid => $langMap ) {
				foreach ( $langMap as $lang => $rw ) {
					$wpdb->update(
						$qTbl,
						array(
							'status'     => 'failed',
							'last_error' => substr( $runError->getMessage(), 0, 500 ),
							'updated_at' => current_time( 'mysql' ),
						),
						array( 'id' => (int) $rw['row']['id'] )
					);
				}
			}
			QueueWorker::resetPendingCache();
			throw $runError;
		}

		// Map per-(lang, seg_hash) unit errors, budget flags, repaired/rejected stats back to rows.
		$hashError     = array(); // [lang][hash] => error string
		$hashBudget    = array(); // [lang][hash] => true
		$hashRepaired  = array(); // [lang][hash] => true
		$hashRejected  = array(); // [lang][hash] => true

		foreach ( (array) ( $llmResult['units'] ?? array() ) as $ui => $uOut ) {
			$uMeta = $unitMeta[ $ui ] ?? array();
			$uErr  = (string) ( $uOut['error'] ?? '' );
			$isBud = ! empty( $uOut['budget'] );
			foreach ( (array) ( $uMeta['langs'] ?? array() ) as $ul ) {
				$uTrans   = (array) ( $uOut['translations'][ $ul ] ?? array() );
				$uRepSet  = (array) ( $uOut['repaired_hashes'][ $ul ] ?? array() );
				foreach ( (array) ( $uMeta['hashes'] ?? array() ) as $uh ) {
					if ( isset( $uRepSet[ $uh ] ) ) {
						$hashRepaired[ $ul ][ $uh ] = true;
					}
					if ( ! isset( $uTrans[ $uh ] ) && ! isset( $persistedHashes[ $ul ][ $uh ] ) ) {
						if ( $isBud ) {
							$hashBudget[ $ul ][ $uh ] = true;
						} elseif ( '' !== $uErr ) {
							$hashError[ $ul ][ $uh ] = $uErr;
						} else {
							$hashRejected[ $ul ][ $uh ] = true;
						}
					}
				}
			}
		}

		// 8. Recheck coverage per page from ALREADY-FETCHED HTML (0 extra HTTP calls), update queue rows, purge cache.
		foreach ( $rowWork as $pid => $langMap ) {
			$pInfo       = $posts[ $pid ];
			$bundle      = $bundles[ $pid ];
			$isScheduled = ! empty( $pInfo['is_scheduled'] );
			$evalLangs   = array_keys( $langMap );
			$writeCov    = ! $isScheduled;

			$recheckOpts = array(
				'fetch_source'    => $isScheduled ? 'local_scheduled' : (string) ( $bundle['fetch_source'] ?? 'loopback' ),
				'fetch_http_code' => $isScheduled ? 200 : (int) ( $bundle['fetch_http_code'] ?? 200 ),
				'fetch_ok'        => true,
				'update_baseline' => ! $isScheduled,
			);
			$recheck     = DomExtractor::extractBundle(
				$pid,
				'',
				$evalLangs,
				(string) ( $bundle['raw_html'] ?? '' ),
				$writeCov,
				$recheckOpts
			);

			$purgeLangs = array();
			foreach ( $langMap as $lang => $rw ) {
				$qid        = (int) $rw['row']['id'];
				$isRetr     = ! empty( $rw['is_retrans'] );
				$origHashes = (array) $rw['orig_hashes'];
				$origTotal  = count( $origHashes );

				$savedForRow    = 0;
				$repairedForRow = 0;
				$rejectedForRow = 0;
				$rowErr         = '';
				$rowDeferred    = false;

				foreach ( $origHashes as $oh ) {
					if ( isset( $persistedHashes[ $lang ][ $oh ] ) ) {
						++$savedForRow;
					}
					if ( isset( $hashRepaired[ $lang ][ $oh ] ) ) {
						++$repairedForRow;
					}
					if ( isset( $hashRejected[ $lang ][ $oh ] ) ) {
						++$rejectedForRow;
					}
					if ( '' === $rowErr && isset( $hashError[ $lang ][ $oh ] ) ) {
						$rowErr = (string) $hashError[ $lang ][ $oh ];
					}
					if ( isset( $hashBudget[ $lang ][ $oh ] ) ) {
						$rowDeferred = true;
					}
				}

				if ( $savedForRow > 0 ) {
					$purgeLangs[] = $lang;
				}

				$recheckSt    = $recheck['lang_status'][ $lang ] ?? array();
				$recheckTotal = (int) ( $recheckSt['total'] ?? 0 );
				$recheckDirty = (int) ( $recheckSt['dirty_count'] ?? 0 );
				$recheckFetch = ! empty( $recheck['fetch_ok'] ) && $recheckTotal > 0;
				$recheckPct   = isset( $recheckSt['coverage_pct'] ) ? (float) $recheckSt['coverage_pct'] : 0.0;
				$isComplete   = $recheckFetch && 0 === $recheckDirty;
				$minRewrite   = (int) ceil( $origTotal * 0.95 );
				$retransOk    = ! $isRetr || ( 0 === $rejectedForRow && $savedForRow >= $minRewrite );

				if ( $isComplete && $retransOk ) {
					QueueWorker::markPostLangDone( $pid, $lang, $isRetr );
					++$processed;
					$details[] = array(
						'post_id'      => $pid,
						'lang'         => $lang,
						'saved'        => $savedForRow,
						'tm_filled'    => (int) $rw['tm_filled'],
						'repaired'     => $repairedForRow,
						'coverage_pct' => $recheckPct,
					);
				} elseif ( $rowDeferred && '' === $rowErr ) {
					// Clean time-budget stop: keep all already-saved progress, release row back to `pending` without burning an attempt.
					$wpdb->update(
						$qTbl,
						array(
							'status'     => 'pending',
							'attempts'   => (int) ( $rw['row']['_orig_attempts'] ?? 0 ),
							'last_error' => null,
							'updated_at' => current_time( 'mysql' ),
						),
						array( 'id' => $qid ),
						array( '%s', '%d', '%s', '%s' ),
						array( '%d' )
					);
					QueueWorker::resetPendingCache();
					$excludePostIds[ $pid ] = true;
					$details[]              = array(
						'post_id'      => $pid,
						'lang'         => $lang,
						'saved'        => $savedForRow,
						'tm_filled'    => (int) $rw['tm_filled'],
						'deferred'     => true,
						'coverage_pct' => $recheckPct,
					);
				} else {
					if ( '' !== $rowErr && 0 === $savedForRow ) {
						$errMsg = $rowErr;
					} elseif ( ! $recheckFetch ) {
						$errMsg = sprintf(
							'Recheck fetch failed (%s): %s',
							(string) ( $recheck['fetch_source'] ?? 'failed' ),
							(string) ( ! empty( $recheck['fetch_error'] ) ? $recheck['fetch_error'] : 'empty HTML' )
						);
					} elseif ( $isRetr && ! $retransOk ) {
						$errMsg = sprintf( 'Incomplete retranslation: saved %d/%d segments (%d rejected by integrity check)', $savedForRow, $origTotal, $rejectedForRow );
					} elseif ( '' !== $rowErr ) {
						$errMsg = $rowErr;
					} else {
						$errMsg = sprintf( 'Incomplete LLM translation: %d dirty segments remain (%.1f%%)', $recheckDirty, $recheckPct );
					}
					$wpdb->update(
						$qTbl,
						array(
							'status'     => 'failed',
							'last_error' => substr( $errMsg, 0, 500 ),
							'updated_at' => current_time( 'mysql' ),
						),
						array( 'id' => $qid )
					);
					QueueWorker::resetPendingCache();
					$excludePostIds[ $pid ] = true;
					$details[]              = array(
						'post_id' => $pid,
						'lang'    => $lang,
						'saved'   => $savedForRow,
						'error'   => $errMsg,
					);
				}
			}

			if ( ! $isScheduled && ! empty( $purgeLangs ) ) {
				CacheBridge::purgePost( $pid, array_values( array_unique( $purgeLangs ) ) );
			}
		}

		return array(
			'processed' => $processed,
			'details'   => $details,
			'stats'     => $bStats,
		);
	}

	/**
	 * Fetch source HTML concurrently for published posts (using C6 helpers + prefetched responses) and
	 * render locally with `write_coverage = false` for scheduled `future` posts.
	 *
	 * @param array<int,array<string,mixed>> $posts      Claimed posts.
	 * @param int                            $fetchConc  Max parallel page fetches.
	 * @param array<int,array<string,mixed>> $prefetched Prefetched responses from previous wave (consumed in place).
	 * @return array{bundles:array<int,array<string,mixed>>,prefetch_hits:int}
	 */
	private static function fetchPages( array $posts, int $fetchConc, array &$prefetched ): array {
		$bundles      = array();
		$prefetchHits = 0;
		$hasC6        = method_exists( DomExtractor::class, 'buildFetchRequest' ) && method_exists( DomExtractor::class, 'acceptFetchedHtml' );
		$pubPosts     = array();

		foreach ( $posts as $pid => $pInfo ) {
			$langs = array_keys( $pInfo['rows'] );
			if ( ! empty( $pInfo['is_scheduled'] ) ) {
				$localHtml = DomExtractor::buildLocalPostHtml( $pInfo['post'] );
				if ( '' === trim( $localHtml ) ) {
					$bundles[ $pid ] = array(
						'fetch_ok'      => false,
						'fetch_source'  => 'local_scheduled',
						'fetch_error'   => 'No locally extractable segments for scheduled post.',
						'segment_count' => 0,
						'segments'      => array(),
						'lang_status'   => array(),
					);
					continue;
				}
				$bundles[ $pid ] = DomExtractor::extractBundle(
					$pid,
					'',
					$langs,
					$localHtml,
					false,
					array(
						'fetch_source'    => 'local_scheduled',
						'fetch_http_code' => 200,
						'fetch_ok'        => true,
						'update_baseline' => false,
						'return_html'     => true,
					)
				);
				continue;
			}
			$pubPosts[ $pid ] = $pInfo;
		}

		if ( empty( $pubPosts ) ) {
			return array( 'bundles' => $bundles, 'prefetch_hits' => 0 );
		}

		if ( ! $hasC6 ) {
			foreach ( $pubPosts as $pid => $pInfo ) {
				$bundles[ $pid ] = DomExtractor::extractBundle(
					$pid,
					'',
					array_keys( $pInfo['rows'] ),
					'',
					true,
					array( 'return_html' => true )
				);
			}
			return array( 'bundles' => $bundles, 'prefetch_hits' => 0 );
		}

		// C6 concurrent tier-by-tier fetch across all published posts in the batch.
		$plans     = array();
		$accepted  = array();
		$lastError = array();
		$maxTiers  = 0;

		foreach ( $pubPosts as $pid => $pInfo ) {
			$plan = DomExtractor::buildFetchRequest( $pid );
			if ( empty( $plan['ok'] ) || empty( $plan['tiers'] ) ) {
				$lastError[ $pid ] = (string) ( $plan['error'] ?? 'Failed to build fetch request.' );
				continue;
			}
			$plans[ $pid ] = $plan;
			$maxTiers      = max( $maxTiers, count( $plan['tiers'] ) );
		}

		for ( $tIdx = 0; $tIdx < $maxTiers; $tIdx++ ) {
			$waveReqs  = array();
			$tierByPid = array();

			foreach ( $plans as $pid => $plan ) {
				if ( isset( $accepted[ $pid ] ) || empty( $plan['tiers'][ $tIdx ] ) ) {
					continue;
				}
				$tier              = $plan['tiers'][ $tIdx ];
				$tierByPid[ $pid ] = $tier;
				$tUrl              = (string) ( $tier['url'] ?? '' );

				if ( isset( $prefetched[ $pid ] ) && $prefetched[ $pid ]['url'] === $tUrl ) {
					$resp = (array) $prefetched[ $pid ]['resp'];
					unset( $prefetched[ $pid ] );
					++$prefetchHits;
					$acc = self::evaluateFetchedTier( $pid, $tier, $resp );
					if ( ! empty( $acc['ok'] ) ) {
						$accepted[ $pid ] = $acc;
					} else {
						$lastError[ $pid ] = (string) ( $acc['error'] ?? 'Fetch failed' );
					}
					continue;
				}

				$waveReqs[ $pid ] = array(
					'url'             => $tUrl,
					'headers'         => (array) ( $tier['headers'] ?? array() ),
					'type'            => 'GET',
					'timeout'         => (int) ( $tier['timeout'] ?? 30 ),
					'connect_timeout' => (int) ( $tier['connect_timeout'] ?? 10 ),
					'redirection'     => max( 0, min( 2, (int) ( $tier['redirection'] ?? 0 ) ) ),
					'sslverify'       => array_key_exists( 'sslverify', $tier ) ? (bool) $tier['sslverify'] : false,
				);
			}

			if ( ! empty( $waveReqs ) ) {
				$resps = LlmClient::sendRaw( $waveReqs, $fetchConc );
				foreach ( $waveReqs as $pid => $unused ) {
					$resp = (array) ( $resps[ $pid ] ?? array( 'code' => 0, 'body' => '', 'error' => 'Missing response.' ) );
					$acc  = self::evaluateFetchedTier( $pid, $tierByPid[ $pid ], $resp );
					if ( ! empty( $acc['ok'] ) ) {
						$accepted[ $pid ] = $acc;
					} else {
						$lastError[ $pid ] = (string) ( $acc['error'] ?? 'Fetch failed' );
					}
				}
			}
		}

		foreach ( $pubPosts as $pid => $pInfo ) {
			$langs = array_keys( $pInfo['rows'] );
			if ( isset( $accepted[ $pid ] ) ) {
				$acc             = $accepted[ $pid ];
				$bundles[ $pid ] = DomExtractor::extractBundle(
					$pid,
					'',
					$langs,
					(string) $acc['html'],
					true,
					array(
						'fetch_source'    => (string) $acc['source'],
						'fetch_http_code' => (int) ( $acc['http_code'] ?? 200 ),
						'fetch_ok'        => true,
						'return_html'     => true,
					)
				);
			} else {
				$rawErr          = (string) ( $lastError[ $pid ] ?? 'Source HTML fetch failed.' );
				$bundles[ $pid ] = array(
					'post_id'         => $pid,
					'fetch_ok'        => false,
					'fetch_source'    => 'failed',
					'fetch_http_code' => 0,
					'fetch_error'     => false === strpos( $rawErr, 'local_fallback' ) ? ( $rawErr . '; local_fallback refused' ) : $rawErr,
					'segment_count'   => 0,
					'segments'        => array(),
					'lang_status'     => array(),
				);
			}
		}

		return array(
			'bundles'       => $bundles,
			'prefetch_hits' => $prefetchHits,
		);
	}

	/**
	 * Validate one raw HTTP tier response via C6 `DomExtractor::acceptFetchedHtml()` and record loopback failures.
	 *
	 * @param int                 $post_id Post ID.
	 * @param array<string,mixed> $tier    Tier descriptor from `buildFetchRequest()`.
	 * @param array<string,mixed> $resp    Raw HTTP response `['code','body','error']`.
	 * @return array<string,mixed>
	 */
	private static function evaluateFetchedTier( int $post_id, array $tier, array $resp ): array {
		$err = (string) ( $resp['error'] ?? '' );
		if ( '' !== $err ) {
			if ( 'loopback' === (string) ( $tier['source'] ?? '' ) && method_exists( DomExtractor::class, 'noteLoopbackFailure' ) ) {
				DomExtractor::noteLoopbackFailure( $err );
			}
			return array(
				'ok'        => false,
				'html'      => '',
				'source'    => 'failed',
				'error'     => (string) ( $tier['source'] ?? 'fetch' ) . ': ' . $err,
				'http_code' => 0,
			);
		}
		$finalUrl = ( isset( $resp['url'] ) && is_string( $resp['url'] ) && '' !== trim( $resp['url'] ) )
			? (string) $resp['url']
			: (string) ( $tier['url'] ?? '' );
		return DomExtractor::acceptFetchedHtml(
			$post_id,
			$finalUrl,
			(int) ( $resp['code'] ?? 0 ),
			(string) ( $resp['body'] ?? '' )
		);
	}

	/**
	 * Peek up to `$limit` next pending published post IDs for background prefetching while LLM waves run.
	 *
	 * @param array<int,string> $queryLangs Active target languages.
	 * @param int               $limit      Max post IDs to peek.
	 * @param array<int,bool>   $skipPids   Post IDs to skip.
	 * @return array<int,int>
	 */
	private static function peekNextPublishedPosts( array $queryLangs, int $limit, array $skipPids ): array {
		global $wpdb;
		if ( ! is_object( $wpdb ) || empty( $queryLangs ) || $limit <= 0 ) {
			return array();
		}
		$qTbl         = $wpdb->prefix . 'evot_queue';
		$placeholders = implode( ',', array_fill( 0, count( $queryLangs ), '%s' ) );
		$fetchCap     = min( 200, max( 40, $limit * count( $queryLangs ) * 4 ) );
		$skipIds      = array();
		foreach ( array_keys( $skipPids ) as $spid ) {
			$spid = (int) $spid;
			if ( $spid > 0 ) {
				$skipIds[] = $spid;
			}
		}
		$whereSkip = '';
		$skipArgs  = array();
		if ( ! empty( $skipIds ) ) {
			$sqlSkip   = array_slice( $skipIds, 0, 5000 );
			$skipPh    = implode( ',', array_fill( 0, count( $sqlSkip ), '%d' ) );
			$whereSkip = " AND post_id NOT IN ({$skipPh})";
			$skipArgs  = $sqlSkip;
		}
		$args = array_merge( $queryLangs, $skipArgs, array( $fetchCap ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$qTbl} WHERE status IN ('pending','failed') AND attempts < 3 AND lang IN ({$placeholders}){$whereSkip} ORDER BY (reason = 'scheduled_prefetch') ASC, (status = 'failed') ASC, updated_at ASC LIMIT %d",
				...$args
			),
			ARRAY_A
		);
		$picked = array();
		foreach ( (array) $rows as $r ) {
			$pid = (int) ( $r['post_id'] ?? 0 );
			if ( $pid <= 0 || isset( $skipPids[ $pid ] ) || isset( $picked[ $pid ] ) ) {
				continue;
			}
			if ( 'scheduled_prefetch' === (string) ( $r['reason'] ?? '' ) ) {
				continue;
			}
			$p = function_exists( 'get_post' ) ? get_post( $pid ) : null;
			if ( is_object( $p ) && 'publish' === (string) ( $p->post_status ?? '' ) ) {
				$picked[ $pid ] = true;
				if ( count( $picked ) >= $limit ) {
					break;
				}
			}
		}
		return array_keys( $picked );
	}

	/**
	 * Fallback wrapper if a stub only provides `TranslationMemory::autofill()`.
	 *
	 * @param array<int,string>              $langs Target languages.
	 * @param array<int,array<string,mixed>> $items Dirty items.
	 * @return array<string,array<string,mixed>>
	 */
	private static function autofillMultiFallback( array $langs, array $items ): array {
		$out = array();
		foreach ( $langs as $l ) {
			if ( method_exists( TranslationMemory::class, 'autofill' ) ) {
				$out[ $l ] = TranslationMemory::autofill( $l, $items );
			} else {
				$out[ $l ] = array( 'filled' => array(), 'hints' => array(), 'remaining' => $items );
			}
		}
		return $out;
	}

	/**
	 * Build a concise page-context string for a chunk (single page title+URL or compact list for cross-page chunks).
	 *
	 * @param array<int,int>                 $pids    Post IDs represented in the chunk.
	 * @param array<int,array<string,mixed>> $posts   Claimed post records.
	 * @param array<int,array<string,mixed>> $bundles Extracted bundles.
	 */
	private static function buildChunkSummary( array $pids, array $posts, array $bundles ): string {
		$parts = array();
		foreach ( array_slice( $pids, 0, 3 ) as $pid ) {
			$title = isset( $posts[ $pid ]['post']->post_title ) ? trim( (string) $posts[ $pid ]['post']->post_title ) : '';
			$url   = (string) ( $bundles[ $pid ]['source_url'] ?? '' );
			if ( '' !== $title && '' !== $url ) {
				$parts[] = $title . ' (' . $url . ')';
			} elseif ( '' !== $title ) {
				$parts[] = $title;
			} elseif ( '' !== $url ) {
				$parts[] = $url;
			}
		}
		if ( count( $pids ) > 3 ) {
			$parts[] = sprintf( '+%d more pages', count( $pids ) - 3 );
		}
		return implode( ' | ', $parts );
	}

	/**
	 * Group prepared segment records by `post_id` so `BundleStore::saveSegments()` preserves accurate per-post attribution.
	 *
	 * @param array<int,array<string,mixed>> $items Prepared items with optional `post_id`.
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	private static function groupItemsByPostId( array $items ): array {
		$byPost = array();
		foreach ( $items as $it ) {
			$pid              = max( 0, (int) ( $it['post_id'] ?? 0 ) );
			$byPost[ $pid ][] = $it;
		}
		return $byPost;
	}
}
