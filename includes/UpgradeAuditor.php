<?php
/**
 * Post-upgrade asynchronous chunked site-wide missing-translation auditor & immediate notifier (v1.4.0).
 *
 * Architecture guarantees:
 *  - Zero-blocking upgrade hook: `maybeScheduleOnUpgrade()` only writes cursor state and schedules a
 *    +10s single WP-Cron event (`evot_upgrade_audit_tick`); never runs slow scans inside `plugins_loaded`.
 *  - Only triggers automatically on real version upgrades of existing configured sites (fresh installs skipped).
 *  - Bounded batching: <= 8 URLs and <= 8 seconds wall time per tick with 60s transient concurrency lock.
 *  - Two-tier findings:
 *      Class A (Auto-Repairable): `dirty_count > 0` or `coverage_pct < gate` -> auto-enqueued to `wp_evot_queue` (`reason = 'upgrade_audit'`).
 *      Class B (Read-only Code Hints): non-whitelisted `data-*` attributes containing apparent English prose (>= 3 words) -> reported without mutating DOM.
 *  - 4-channel notification upon completion: WP Admin notice + Admin Bar badge, version-deduplicated email via `Notifier`,
 *    REST `/status` & `/queue/pending` summary, and Mode B automatic queue closure.
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class UpgradeAuditor {

	const STATE_OPT    = 'evot_upgrade_audit_state';
	const TICK_HOOK    = 'evot_upgrade_audit_tick';
	const LOCK_KEY     = 'evot_upgrade_audit_lock';
	const BATCH_SIZE   = 8;
	const MAX_TICK_SEC = 8.0;

	/**
	 * Register async chunked audit cron callback.
	 */
	public static function boot(): void {
		add_action( self::TICK_HOOK, array( __CLASS__, 'runTick' ) );
	}

	/**
	 * Unschedule pending audit tick and release lock (called on plugin deactivation).
	 */
	public static function unschedule(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::TICK_HOOK );
		} elseif ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_unschedule_event' ) ) {
			$ts = wp_next_scheduled( self::TICK_HOOK );
			while ( $ts ) {
				wp_unschedule_event( $ts, self::TICK_HOOK );
				$ts = wp_next_scheduled( self::TICK_HOOK );
			}
		}
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::LOCK_KEY );
		}
	}

	/**
	 * Read persisted upgrade audit state with typed defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function getState(): array {
		$raw = get_option( self::STATE_OPT, array() );
		return array_merge(
			array(
				'status'                 => 'idle', // idle | running | done
				'mode'                   => 'upgrade', // upgrade | manual
				'full_site'              => false,
				'from_version'           => '',
				'to_version'             => '',
				'cursor'                 => 0,
				'total_targets'          => 0,
				'scanned'                => 0,
				'queue_ids'              => array(),
				'class_a_pages'          => 0,
				'class_a_dirty_segments' => 0,
				'class_b_count'          => 0,
				'enqueued_jobs'          => 0,
				'fetch_failed_count'     => 0,
				'failed_urls'            => array(),
				'redirected_count'       => 0,
				'redirected_urls'        => array(),
				'findings_a'             => array(),
				'findings_b'             => array(),
				'email_sent_version'     => '',
				'dismissed_version'      => '',
				'notify_on_complete'     => true,
				'started_at'             => 0,
				'finished_at'            => 0,
				'resolved_at'            => 0,
				'resolved_pages'         => 0,
				'resolved_segments'      => 0,
				'resolved_history'       => array(),
			),
			is_array( $raw ) ? $raw : array()
		);
	}

	/**
	 * Compact summary suitable for `GET /status`, `GET /queue/pending`, and Admin Bar.
	 *
	 * @return array<string,mixed>
	 */
	public static function getSummary(): array {
		$s = self::getState();
		return array(
			'status'                 => (string) $s['status'],
			'mode'                   => (string) $s['mode'],
			'from_version'           => (string) $s['from_version'],
			'to_version'             => (string) $s['to_version'],
			'scanned'                => (int) $s['scanned'],
			'total_targets'          => (int) $s['total_targets'],
			'class_a_pages'          => (int) $s['class_a_pages'],
			'class_a_dirty_segments' => (int) $s['class_a_dirty_segments'],
			'class_b_count'          => (int) $s['class_b_count'],
			'enqueued_jobs'          => (int) $s['enqueued_jobs'],
			'fetch_failed_count'     => (int) ( $s['fetch_failed_count'] ?? 0 ),
			'redirected_count'       => (int) ( $s['redirected_count'] ?? 0 ),
			'started_at'             => (int) $s['started_at'],
			'finished_at'            => (int) $s['finished_at'],
			'resolved_at'            => (int) $s['resolved_at'],
			// v1.4.2+: Only real untranslated Class-A pages flag red `has_issues`; Class-B hints are surfaced separately.
			'has_issues'             => ( (int) $s['class_a_pages'] > 0 ) && empty( $s['resolved_at'] ),
			'has_b_hints'            => ( (int) $s['class_b_count'] > 0 ),
			'has_class_b_hints'      => ( (int) $s['class_b_count'] > 0 ),
		);
	}

	/**
	 * Persist a technical `data-*` attribute name into `ignored_data_attrs` and immediately prune it from current Class-B findings (v1.4.2).
	 *
	 * @return array<string,mixed>
	 */
	public static function ignoreDataAttr( string $attr ): array {
		$clean = strtolower( trim( $attr ) );
		if ( 1 !== preg_match( '/^data-[a-z0-9\-_]{1,48}$/', $clean ) ) {
			return array(
				'ok'    => false,
				'error' => '无效的 data-* 属性名。',
			);
		}
		$cur = (array) Options::get( 'ignored_data_attrs', array() );
		if ( ! in_array( $clean, $cur, true ) ) {
			$cur[] = $clean;
			Options::patch( array( 'ignored_data_attrs' => $cur ) );
		}

		$state    = self::getState();
		$origList = (array) ( $state['findings_b'] ?? array() );
		$kept     = array();
		$removed  = 0;
		foreach ( $origList as $fb ) {
			if ( strtolower( (string) ( $fb['attr'] ?? '' ) ) === $clean ) {
				++$removed;
				continue;
			}
			$kept[] = $fb;
		}
		$state['findings_b']    = $kept;
		$state['class_b_count'] = max( 0, (int) $state['class_b_count'] - $removed );
		update_option( self::STATE_OPT, $state, false );

		return array(
			'ok'                 => true,
			'attr'               => $clean,
			'removed'            => $removed,
			'ignored_data_attrs' => Options::get( 'ignored_data_attrs', array() ),
			'summary'            => self::getSummary(),
			'message'            => sprintf( '已永久忽略 %s（同时移除 %d 条同类提示）。', $clean, $removed ),
		);
	}

	/**
	 * Triggered strictly on real plugin version upgrades (NEVER on fresh installs with empty `$fromVersion`).
	 * Persists cursor state and schedules an async +10s tick without doing any heavy work in `boot()`.
	 */
	public static function maybeScheduleOnUpgrade( string $fromVersion, string $toVersion ): bool {
		$fromVersion = trim( $fromVersion );
		$toVersion   = trim( $toVersion );
		if ( '' === $fromVersion || '' === $toVersion || ! version_compare( $fromVersion, $toVersion, '<' ) ) {
			return false;
		}
		if ( empty( Options::targetLangs() ) ) {
			return false;
		}
		$prev = self::getState();
		if ( $toVersion === (string) $prev['to_version'] && in_array( (string) $prev['status'], array( 'running', 'done' ), true ) ) {
			return false;
		}

		$state = array(
			'status'                 => 'running',
			'mode'                   => 'upgrade',
			'full_site'              => false,
			'from_version'           => $fromVersion,
			'to_version'             => $toVersion,
			'cursor'                 => 0,
			'total_targets'          => 0,
			'scanned'                => 0,
			'queue_ids'              => array(),
			'class_a_pages'          => 0,
			'class_a_dirty_segments' => 0,
			'class_b_count'          => 0,
			'enqueued_jobs'          => 0,
			'fetch_failed_count'     => 0,
			'failed_urls'            => array(),
			'redirected_count'       => 0,
			'redirected_urls'        => array(),
			'findings_a'             => array(),
			'findings_b'             => array(),
			'email_sent_version'     => (string) ( $prev['email_sent_version'] ?? '' ),
			'dismissed_version'      => '',
			'notify_on_complete'     => true,
			'started_at'             => time(),
			'finished_at'            => 0,
			'resolved_at'            => 0,
		);
		update_option( self::STATE_OPT, $state, false );
		self::scheduleNextTick( 10 );
		return true;
	}

	/**
	 * Manually start (or restart) a site-wide missing-translation audit from WP Admin, REST API, or WP-CLI.
	 *
	 * @param bool $fullSite Whether to raise per-type scan caps for full-site coverage.
	 * @param bool $runSync  When true (CLI / small-site manual call), execute ticks synchronously up to completion.
	 * @param bool $notify   Whether to dispatch summary email if issues are found.
	 * @return array<string,mixed>
	 */
	public static function startManualAudit( bool $fullSite = false, bool $runSync = false, bool $notify = false ): array {
		if ( empty( Options::targetLangs() ) ) {
			return array(
				'ok'      => false,
				'message' => '尚未启用任何目标语种，请先在「语种与前端切换器」勾选目标语言。',
			);
		}
		$prev    = self::getState();
		$targets = self::collectTargets( $fullSite );
		$state   = array(
			'status'                 => 'running',
			'mode'                   => 'manual',
			'full_site'              => $fullSite,
			'from_version'           => (string) ( $prev['from_version'] ?? EVOT_VERSION ),
			'to_version'             => EVOT_VERSION,
			'cursor'                 => 0,
			'total_targets'          => count( $targets ),
			'scanned'                => 0,
			'queue_ids'              => $targets,
			'class_a_pages'          => 0,
			'class_a_dirty_segments' => 0,
			'class_b_count'          => 0,
			'enqueued_jobs'          => 0,
			'fetch_failed_count'     => 0,
			'failed_urls'            => array(),
			'redirected_count'       => 0,
			'redirected_urls'        => array(),
			'findings_a'             => array(),
			'findings_b'             => array(),
			'email_sent_version'     => (string) ( $prev['email_sent_version'] ?? '' ),
			'dismissed_version'      => '',
			'notify_on_complete'     => $notify,
			'started_at'             => time(),
			'finished_at'            => 0,
			'resolved_at'            => 0,
		);
		update_option( self::STATE_OPT, $state, false );

		if ( $runSync ) {
			$guard = 0;
			do {
				$prevCursor = (int) ( $state['cursor'] ?? 0 );
				$state      = self::runTick();
				++$guard;
				// Break cleanly if lock is held by another worker (no cursor progress) to prevent tight spin.
				if ( 'running' === (string) ( $state['status'] ?? '' ) && (int) ( $state['cursor'] ?? 0 ) <= $prevCursor ) {
					break;
				}
			} while ( 'running' === (string) ( $state['status'] ?? '' ) && $guard < 60 );
		} else {
			self::scheduleNextTick( 5 );
		}

		return array(
			'ok'      => true,
			'state'   => self::getState(),
			'summary' => self::getSummary(),
			'message' => 'running' === (string) ( self::getState()['status'] ?? '' )
				? sprintf( '已启动全站漏翻分片体检（共 %d 个目标页，后台自动分批扫描中）。', count( $targets ) )
				: sprintf( '全站漏翻体检已完成：扫描 %d 页，发现 %d 页待补翻（A 类）与 %d 条疑似 data-* 提示（B 类）。', (int) self::getState()['scanned'], (int) self::getState()['class_a_pages'], (int) self::getState()['class_b_count'] ),
		);
	}

	/**
	 * Dismiss current version's Admin notice banner cleanly.
	 */
	public static function dismissNotice(): void {
		$state                      = self::getState();
		$state['dismissed_version'] = (string) ( $state['to_version'] ?: EVOT_VERSION );
		update_option( self::STATE_OPT, $state, false );
	}

	/**
	 * Mark audit Class-A issues as resolved once the pending queue drains cleanly (Mode A or Mode B),
	 * clearing stale `findings_a` & Class-A counters so the dashboard never shows contradictory "pending" rows.
	 */
	public static function markAutoRepairedIfClean(): void {
		$state = self::getState();
		if ( 'done' !== (string) $state['status'] ) {
			return;
		}
		$hasStaleA = ( (int) $state['class_a_pages'] > 0 || (int) $state['class_a_dirty_segments'] > 0 || ! empty( $state['findings_a'] ) );
		if ( ! $hasStaleA ) {
			return;
		}

		// Blog-home (`post_id === 0` when `page_on_front = 0`) is not stored in `wp_evot_queue`;
		// keep it in `findings_a` until coverage actually reaches 100% (never clear on `indexation_gate_pct = 0` or partial 96%!).
		$remainingHome = array();
		foreach ( (array) $state['findings_a'] as $fa ) {
			if ( 0 === (int) ( $fa['post_id'] ?? -1 ) ) {
				$stillDirtyLangs = array();
				foreach ( (array) ( $fa['langs'] ?? array() ) as $lc ) {
					if ( BundleStore::getCoverage( (string) $lc, 0 ) < 100.0 ) {
						$stillDirtyLangs[] = (string) $lc;
					}
				}
				if ( ! empty( $stillDirtyLangs ) ) {
					$fa['langs']     = $stillDirtyLangs;
					$remainingHome[] = $fa;
				}
			}
		}

		if ( ! empty( $remainingHome ) ) {
			$state['findings_a']             = $remainingHome;
			$state['class_a_pages']          = count( $remainingHome );
			$state['class_a_dirty_segments'] = (int) ( $remainingHome[0]['dirty_count'] ?? 0 );
			$state['enqueued_jobs']          = 0;
			update_option( self::STATE_OPT, $state, false );
			return;
		}

		if ( empty( $state['resolved_at'] ) ) {
			$state['resolved_at']       = time();
			$state['resolved_pages']    = max( (int) $state['class_a_pages'], count( (array) $state['findings_a'] ) );
			$state['resolved_segments'] = (int) $state['class_a_dirty_segments'];
			$state['resolved_history']  = array_slice( (array) $state['findings_a'], 0, 20 );
		}
		$state['findings_a']             = array();
		$state['class_a_pages']          = 0;
		$state['class_a_dirty_segments'] = 0;
		$state['enqueued_jobs']          = 0;
		update_option( self::STATE_OPT, $state, false );
	}

	/**
	 * Schedule the next single async audit tick.
	 */
	private static function scheduleNextTick( int $delaySeconds ): void {
		if ( ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}
		if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::TICK_HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + max( 1, $delaySeconds ), self::TICK_HOOK );
	}

	/**
	 * Collect prioritized post/page targets with strict caps so large sites never exhaust CPU/memory:
	 *   1) Homepage (`page_on_front` or `0`)
	 *   2) All published Pages (cap 100 default / 500 full)
	 *   3) Representative 20 latest published items per public CPT (cap 100 full)
	 *   4) Latest 30 published Posts (cap 200 full)
	 *
	 * @return array<int,int>
	 */
	public static function collectTargets( bool $fullSite = false ): array {
		$targets = array();
		$seen    = array();
		$pushId  = static function ( int $pid ) use ( &$targets, &$seen ): void {
			if ( $pid >= 0 && ! isset( $seen[ $pid ] ) ) {
				$seen[ $pid ] = true;
				$targets[]    = $pid;
			}
		};

		$frontId = (int) get_option( 'page_on_front', 0 );
		$pushId( $frontId > 0 ? $frontId : 0 );

		if ( ! function_exists( 'get_posts' ) ) {
			return $targets;
		}

		// 2) Published Pages.
		$pageIds = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => $fullSite ? 500 : 100,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'menu_order ID',
				'order'          => 'ASC',
			)
		);
		foreach ( (array) $pageIds as $pid ) {
			$pushId( (int) $pid );
		}

		// 3) Representative items from each public CPT (excluding post/page/attachment).
		if ( function_exists( 'get_post_types' ) ) {
			$pubTypes = get_post_types( array( 'public' => true ), 'names' );
			foreach ( (array) $pubTypes as $pt ) {
				$pt = sanitize_key( (string) $pt );
				if ( '' === $pt || in_array( $pt, array( 'post', 'page', 'attachment' ), true ) ) {
					continue;
				}
				$cptIds = get_posts(
					array(
						'post_type'      => $pt,
						'post_status'    => 'publish',
						'posts_per_page' => $fullSite ? 100 : 20,
						'fields'         => 'ids',
						'no_found_rows'  => true,
						'orderby'        => 'modified',
						'order'          => 'DESC',
					)
				);
				foreach ( (array) $cptIds as $pid ) {
					$pushId( (int) $pid );
				}
			}
		}

		// 4) Latest Posts.
		$postIds = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'posts_per_page' => $fullSite ? 200 : 30,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		foreach ( (array) $postIds as $pid ) {
			$pushId( (int) $pid );
		}

		return $targets;
	}

	/**
	 * Execute a single bounded audit batch (<= 8 URLs, <= 8 seconds) with 60s transient concurrency lock.
	 *
	 * @param callable|null $htmlFetcher      Optional `function(int $postId, string $url): string` injector for unit tests.
	 * @param callable|null $localizedFetcher Optional `function(int $postId, string $lang, string $langUrl): string` injector for Class-B secondary verification.
	 * @return array<string,mixed> Updated state.
	 */
	public static function runTick( ?callable $htmlFetcher = null, ?callable $localizedFetcher = null ): array {
		$state = self::getState();
		if ( 'running' !== (string) $state['status'] ) {
			return $state;
		}

		$targetLangs = Options::targetLangs();
		if ( empty( $targetLangs ) ) {
			$state['status']      = 'done';
			$state['finished_at'] = time();
			update_option( self::STATE_OPT, $state, false );
			return $state;
		}

		// Dynamic lock TTL covering configured fetch_timeout prevents overlapping ticks on slow Elementor sites.
		$lockTtl = max( 90, (int) Options::get( 'fetch_timeout', 30 ) * 2 + 30 );
		if ( function_exists( 'get_transient' ) && get_transient( self::LOCK_KEY ) ) {
			self::scheduleNextTick( 20 );
			return $state;
		}
		if ( function_exists( 'set_transient' ) ) {
			set_transient( self::LOCK_KEY, 1, $lockTtl );
		}

		$t0 = microtime( true );
		try {
			if ( empty( $state['queue_ids'] ) && 0 === (int) $state['cursor'] ) {
				$state['queue_ids']     = self::collectTargets( ! empty( $state['full_site'] ) );
				$state['total_targets'] = count( $state['queue_ids'] );
			}

			$queueIds  = (array) $state['queue_ids'];
			$total     = count( $queueIds );
			$cursor    = (int) $state['cursor'];
			$gate      = (int) Options::get( 'indexation_gate_pct', 95 );
			$processed = 0;

			while ( $cursor < $total && $processed < self::BATCH_SIZE ) {
				if ( $processed > 0 && ( microtime( true ) - $t0 ) >= self::MAX_TICK_SEC ) {
					break;
				}
				if ( function_exists( 'set_transient' ) ) {
					set_transient( self::LOCK_KEY, 1, $lockTtl );
				}
				$pid    = (int) $queueIds[ $cursor ];
				$srcUrl = $pid > 0 && function_exists( 'get_permalink' ) ? (string) get_permalink( $pid ) : home_url( '/' );
				$title  = $pid > 0 && function_exists( 'get_the_title' ) ? (string) get_the_title( $pid ) : 'Homepage';
				if ( '' === trim( $title ) ) {
					$title = $pid > 0 ? ( 'Post #' . $pid ) : 'Homepage';
				}

				$rawHtml     = '';
				$canWriteCov = true;
				$extractOpts = array();
				if ( null !== $htmlFetcher ) {
					$rawHtml = (string) $htmlFetcher( $pid, $srcUrl );
				} else {
					$fetchDet = DomExtractor::fetchSourceHtmlDetailed( Router::urlForLang( $srcUrl, Router::sourceLang() ), $pid );
					if ( ! empty( $fetchDet['ok'] ) && '' !== (string) $fetchDet['html'] ) {
						$rawHtml     = (string) $fetchDet['html'];
						$extractOpts = array(
							'fetch_source'    => (string) ( $fetchDet['source'] ?? 'loopback' ),
							'fetch_http_code' => (int) ( $fetchDet['http_code'] ?? 200 ),
							'fetch_ok'        => true,
						);
					} elseif ( 'redirected' === (string) ( $fetchDet['source'] ?? '' ) ) {
						// v1.5.2: Redirected legacy posts (301/302 -> another URL) are skipped cleanly without triggering fetch-failure warnings.
						$canWriteCov               = false;
						$state['redirected_count'] = (int) ( $state['redirected_count'] ?? 0 ) + 1;
						if ( count( (array) ( $state['redirected_urls'] ?? array() ) ) < 50 ) {
							$state['redirected_urls'][] = array(
								'post_id'   => $pid,
								'title'     => mb_substr( $title, 0, 80, 'UTF-8' ),
								'url'       => $srcUrl,
								'http_code' => (int) ( $fetchDet['http_code'] ?? 301 ),
								'target'    => (string) ( $fetchDet['redirect_target'] ?? '' ),
							);
						}
					} else {
						// Slow/failed fetch during audit MUST NOT overwrite persisted coverage.php; record failure visibly!
						$canWriteCov                 = false;
						$state['fetch_failed_count'] = (int) ( $state['fetch_failed_count'] ?? 0 ) + 1;
						if ( count( (array) ( $state['failed_urls'] ?? array() ) ) < 50 ) {
							$state['failed_urls'][] = array(
								'post_id'   => $pid,
								'title'     => mb_substr( $title, 0, 80, 'UTF-8' ),
								'url'       => $srcUrl,
								'source'    => (string) ( $fetchDet['source'] ?? 'failed' ),
								'http_code' => (int) ( $fetchDet['http_code'] ?? 0 ),
								'error'     => (string) ( $fetchDet['error'] ?? 'Source fetch failed' ),
							);
						}
					}
				}

				if ( '' !== trim( $rawHtml ) ) {
					// Class A: Directly translatable dirty segments / sub-gate coverage (preserving suspicious_drop protection!).
					$bundle = DomExtractor::extractBundle( $pid, $srcUrl, $targetLangs, $rawHtml, $canWriteCov, $extractOpts );
					if ( ! empty( $bundle['suspicious_drop'] ) ) {
						$state['fetch_failed_count'] = (int) ( $state['fetch_failed_count'] ?? 0 ) + 1;
						if ( count( (array) ( $state['failed_urls'] ?? array() ) ) < 50 ) {
							$state['failed_urls'][] = array(
								'post_id'   => $pid,
								'title'     => mb_substr( $title, 0, 80, 'UTF-8' ),
								'url'       => $srcUrl,
								'source'    => (string) ( $bundle['fetch_source'] ?? 'loopback' ),
								'http_code' => (int) ( $bundle['fetch_http_code'] ?? 200 ),
								'error'     => (string) ( $bundle['fetch_error'] ?? 'Suspicious segment drop' ),
							);
						}
					}
					$dirtyLangs = array();
					$maxDirty   = 0;
					$minCov     = 100.0;
					foreach ( $targetLangs as $lc ) {
						$st    = $bundle['lang_status'][ $lc ] ?? array();
						$dCnt  = (int) ( $st['dirty_count'] ?? 0 );
						$cPct  = isset( $st['coverage_pct'] ) ? (float) $st['coverage_pct'] : 100.0;
						$tCnt  = (int) ( $st['total'] ?? 0 );
						if ( ! empty( $st['fetch_ok'] ) && $tCnt > 0 && ( $dCnt > 0 || ( $gate > 0 && $cPct < (float) $gate ) ) ) {
							$dirtyLangs[] = $lc;
							if ( $dCnt > $maxDirty ) {
								$maxDirty = $dCnt;
							}
							if ( $cPct < $minCov ) {
								$minCov = $cPct;
							}
						}
					}

					if ( ! empty( $dirtyLangs ) ) {
						$state['class_a_pages']          = (int) $state['class_a_pages'] + 1;
						$state['class_a_dirty_segments'] = (int) $state['class_a_dirty_segments'] + $maxDirty;
						if ( $pid > 0 ) {
							$added                  = QueueWorker::enqueuePost( $pid, $dirtyLangs, 'upgrade_audit' );
							$state['enqueued_jobs'] = (int) $state['enqueued_jobs'] + $added;
						}
						if ( count( (array) $state['findings_a'] ) < 100 ) {
							$byCtx     = array();
							$unionSet  = array_flip( (array) ( $bundle['dirty_hashes_union'] ?? array() ) );
							foreach ( (array) ( $bundle['segments'] ?? array() ) as $seg ) {
								$sh = (string) ( $seg['seg_hash'] ?? '' );
								if ( '' !== $sh && isset( $unionSet[ $sh ] ) ) {
									$sc           = (string) ( $seg['ctx'] ?? 'body' );
									$byCtx[ $sc ] = (int) ( $byCtx[ $sc ] ?? 0 ) + 1;
								}
							}
							$postMod = ( $pid > 0 && function_exists( 'get_post_field' ) ) ? (string) get_post_field( 'post_modified', $pid ) : '';
							$state['findings_a'][] = array(
								'post_id'        => $pid,
								'title'          => mb_substr( $title, 0, 100, 'UTF-8' ),
								'url'            => $srcUrl,
								'langs'          => $dirtyLangs,
								'dirty_count'    => $maxDirty,
								'dirty_by_ctx'   => $byCtx,
								'change_summary' => QueueWorker::formatChangeSummary( $byCtx, $maxDirty, 'upgrade_audit', $minCov ),
								'post_modified'  => $postMod,
								'min_coverage'   => $minCov,
								'enqueued'       => $pid > 0,
							);
						}
					}

					// Class B: Read-only heuristic check for unwhitelisted prose-like `data-*` attributes,
					// with lazy target-language secondary verification to suppress attributes already localized by themes/plugins (v1.4.2).
					$suspects = DomExtractor::detectSuspiciousDataAttrs( $rawHtml, 8 );
					if ( ! empty( $suspects ) && ! empty( $targetLangs ) ) {
						$sampleLang = (string) $targetLangs[0];
						$langUrl    = Router::urlForLang( $srcUrl, $sampleLang );
						$trHtml     = '';
						if ( null !== $localizedFetcher ) {
							$trHtml = (string) $localizedFetcher( $pid, $sampleLang, $langUrl );
						} elseif ( null === $htmlFetcher ) {
							$trHtml = DomExtractor::fetchLocalizedHtml( $langUrl );
						}
						if ( '' !== trim( $trHtml ) ) {
							$suspects = DomExtractor::detectSuspiciousDataAttrs( $rawHtml, 8, $trHtml );
						}
					}
					if ( ! empty( $suspects ) ) {
						$state['class_b_count'] = (int) $state['class_b_count'] + count( $suspects );
						foreach ( $suspects as $sp ) {
							if ( count( (array) $state['findings_b'] ) >= 50 ) {
								break;
							}
							$state['findings_b'][] = array(
								'post_id' => $pid,
								'title'   => mb_substr( $title, 0, 80, 'UTF-8' ),
								'url'     => $srcUrl,
								'attr'    => (string) $sp['attr'],
								'sample'  => (string) $sp['sample'],
							);
						}
					}
				}

				++$cursor;
				++$processed;
				$state['scanned'] = (int) $state['scanned'] + 1;
			}

			$state['cursor'] = $cursor;

			if ( $cursor < $total ) {
				update_option( self::STATE_OPT, $state, false );
				self::scheduleNextTick( 15 );
			} else {
				$state['status']      = 'done';
				$state['finished_at'] = time();
				$state['queue_ids']   = array(); // Free option space once completed.

				$hasClassA = ( (int) $state['class_a_pages'] > 0 );
				if ( $hasClassA && (int) $state['enqueued_jobs'] > 0 && LlmClient::isConfigured() ) {
					QueueWorker::scheduleCron();
				}

				// Channel 2: Send 1 immediate deduplicated email when Class-A untranslated pages exist (pure Class-B hints never spam alerts).
				$toVer       = (string) ( $state['to_version'] ?: EVOT_VERSION );
				$alreadySent = ( 'upgrade' === (string) $state['mode'] && $toVer === (string) ( $state['email_sent_version'] ?? '' ) );
				if ( $hasClassA && ! empty( $state['notify_on_complete'] ) && ! $alreadySent && class_exists( __NAMESPACE__ . '\\Notifier' ) ) {
					$mailRes = Notifier::sendUpgradeAuditEmail( $state );
					if ( ! empty( $mailRes['sent'] ) && 'upgrade' === (string) $state['mode'] ) {
						$state['email_sent_version'] = $toVer;
					}
				}

				update_option( self::STATE_OPT, $state, false );
			}
		} finally {
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( self::LOCK_KEY );
			}
		}

		return $state;
	}
}
