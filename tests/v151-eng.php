<?php
/**
 * v1.5.1 Engine Hotfix Regression Tests (`eng-fix` slice).
 *
 * Covers:
 *  - P0-1: `future -> publish` bypasses `recalcPostCoverageLocal()`, unconditionally enqueues all active target
 *          languages with `reason='publish'`, preserves `0.0` coverage until full-page fetch, and resists
 *          immediate follow-up `save_post:99` ("Publish immediately" with identical content OR updated SEO meta).
 *  - P0-2: `QueueWorker::markPostLangDone($pid, $lang, $allowRetranslate = false)` protects `retranslate` /
 *          `retranslate_all` rows unless `$allowRetranslate === true`; `getPendingSummary()` exposes `reasons_by_lang`;
 *          `Pipeline` passes `true` on retranslate completion.
 *  - P1-5: `LlmClient::sendHttpBatch()` sets `'verifyname' => $verify` alongside `'verify'` for `request_multiple`.
 *  - P1-6: `LlmClient::chunkItems()` scales char & segment budgets inversely with `$nLangs` and tighter for
 *          8192-max-output providers (`deepseek-chat`, `anthropic`); `parseResponse()` exposes `'truncated' => bool`
 *          across OpenAI/DeepSeek, Anthropic, and Gemini; `translateUnits()` splits truncated chunks in half and retries.
 *  - P1-7: `Pipeline::claimBatch()` pushes `$excludePostIds` into SQL `AND post_id NOT IN (...)` so queues with
 *          > `$fetchCap` failed posts still advance to subsequent healthy posts.
 *  - P1-8: `Pipeline::processBatch()` deduplicates shared `(lang, seg_hash)` across normal and `retranslate_all`
 *          rows (1 LLM call, 1 DB upsert with merged `force`, zero cross-row error/rejection pollution).
 *  - P2:   `Notifier` excludes `scheduled_prefetch` & upgrades digest/audit prompts to `/work` + `/work/submit`;
 *          `QueueWorker::countPublishedPendingPosts()`; `LlmClient::sendSingle()` `connect_timeout` curl hook &
 *          skip final-wave backoff sleep; `Pipeline::fetchPages()` direct failed bundle; `Cli::translate()` errors on
 *          invalid `--lang`.
 */

declare(strict_types=1);

namespace {
	require_once EVOT_DIR . 'includes/Pipeline.php';
	require_once EVOT_DIR . 'includes/Cli.php';

	use EvolutionTranslate\BundleStore;
	use EvolutionTranslate\Cli;
	use EvolutionTranslate\DomExtractor;
	use EvolutionTranslate\LlmClient;
	use EvolutionTranslate\Notifier;
	use EvolutionTranslate\Options;
	use EvolutionTranslate\Pipeline;
	use EvolutionTranslate\QueueWorker;

	// Save globals so this test file leaves zero state pollution.
	$v151SavedOpts       = $GLOBALS['_evot_mock_options'] ?? array();
	$v151SavedMeta       = $GLOBALS['_evot_mock_post_meta'] ?? array();
	$v151SavedPostObjs   = $GLOBALS['_evot_mock_post_objects'] ?? array();
	$v151SavedTransients = $GLOBALS['_evot_mock_transients'] ?? array();
	$v151SavedSkipSleep  = $GLOBALS['_evot_skip_retry_sleep'] ?? null;
	$v151SavedWpdb       = $GLOBALS['wpdb'] ?? null;
	$v151SavedHttpBody   = $GLOBALS['_evot_mock_http_body'] ?? '';
	$v151SavedHttpCalls  = $GLOBALS['_evot_mock_http_calls'] ?? array();
	$v151SavedHttpQueue  = $GLOBALS['_evot_mock_http_queue'] ?? array();
	$v151SavedMails      = $GLOBALS['_evot_mock_mails'] ?? array();
	$v151SavedCron       = $GLOBALS['_evot_mock_cron'] ?? array();

	$GLOBALS['_evot_skip_retry_sleep'] = true;

	// Strict in-memory wpdb enforcing SQL `reason NOT IN (...)`, `post_id NOT IN (...)`, `LIMIT`, and upsert counters.
	$v151Db = new class() {
		public $prefix            = 'wp_';
		public $posts             = 'wp_posts';
		public $queue             = array();
		public $segments          = array();
		public $tm                = array();
		public $postsMap          = array();
		public $claimSqlLog       = array();
		public $segmentUpsertLog  = array(); // [lang:hash] => count
		private $nextId           = 1;

		public function prepare( string $query, ...$args ): array {
			return evot_mock_wpdb_prepare( $query, $args );
		}

		public function get_var( $q ) {
			$sql  = is_array( $q ) ? $q['sql'] : (string) $q;
			$args = is_array( $q ) ? $q['args'] : array();
			if ( false !== strpos( $sql, 'COUNT(DISTINCT q.post_id)' ) ) {
				$publishedOnly = ( false !== strpos( $sql, "q.reason <> 'scheduled_prefetch'" ) );
				$pids          = array();
				foreach ( $this->queue as $r ) {
					$st       = $this->postsMap[ $r['post_id'] ]['post_status'] ?? '';
					$reason   = (string) ( $r['reason'] ?? '' );
					$attempts = (int) ( $r['attempts'] ?? 0 );
					$isActive = in_array( $r['status'], array( 'pending', 'failed' ), true ) && $attempts < 3;
					if ( $publishedOnly ) {
						$isAllowed = ( 'publish' === $st && 'scheduled_prefetch' !== $reason );
					} else {
						$isAllowed = ( 'publish' === $st ) || ( 'future' === $st && 'scheduled_prefetch' === $reason );
					}
					if ( $isActive && $isAllowed && in_array( $r['lang'], $args, true ) ) {
						$pids[ $r['post_id'] ] = true;
					}
				}
				return count( $pids );
			}
			return 0;
		}

		public function get_results( $q, $output = ARRAY_A ): array {
			$sql  = is_array( $q ) ? $q['sql'] : (string) $q;
			$args = is_array( $q ) ? $q['args'] : array();

			if ( false !== strpos( $sql, 'evot_tm' ) && false !== strpos( $sql, 'INNER JOIN' ) ) {
				return array();
			}

			if ( false !== strpos( $sql, 'evot_queue' ) ) {
				$isClaim = ( false !== strpos( $sql, 'attempts < 3' ) );
				if ( $isClaim ) {
					$this->claimSqlLog[] = $sql;
				}
				$limit      = $isClaim ? (int) array_pop( $args ) : 9999;
				$onlyPostId = 0;
				$excludeIds = array();
				if ( $isClaim && false !== strpos( $sql, 'AND post_id = %d' ) ) {
					$onlyPostId = (int) array_pop( $args );
				} elseif ( $isClaim && preg_match( '/AND post_id NOT IN \(([^)]+)\)/', $sql, $mEx ) ) {
					$nEx        = substr_count( $mEx[1], '%d' );
					$excludeIds = array_map( 'intval', array_splice( $args, -$nEx ) );
				}
				$langs = array_map( 'strval', $args );

				$out = array();
				foreach ( $this->queue as $idx => $r ) {
					$pid      = (int) $r['post_id'];
					$attempts = (int) ( $r['attempts'] ?? 0 );
					if ( $isClaim && $attempts >= 3 ) {
						continue;
					}
					if ( $onlyPostId > 0 && $pid !== $onlyPostId ) {
						continue;
					}
					if ( ! empty( $excludeIds ) && in_array( $pid, $excludeIds, true ) ) {
						continue;
					}
					if ( in_array( $r['status'], array( 'pending', 'failed' ), true ) && in_array( (string) $r['lang'], $langs, true ) ) {
						$p     = $this->postsMap[ $pid ] ?? array();
						$out[] = array(
							'id'          => (int) ( $r['id'] ?? ( $idx + 1 ) ),
							'post_id'     => $pid,
							'lang'        => (string) $r['lang'],
							'reason'      => (string) ( $r['reason'] ?? 'publish' ),
							'status'      => (string) $r['status'],
							'attempts'    => $attempts,
							'updated_at'  => (string) ( $r['updated_at'] ?? '2026-12-09 01:00:00' ),
							'post_status' => $p['post_status'] ?? null,
							'post_type'   => $p['post_type'] ?? null,
							'post_title'  => $p['post_title'] ?? null,
						);
					}
				}
				// Apply ORDER BY before LIMIT so LIMIT reflects real MySQL behavior!
				if ( $isClaim ) {
					usort(
						$out,
						static function ( array $a, array $b ): int {
							$sa = ( 'scheduled_prefetch' === $a['reason'] ) ? 1 : 0;
							$sb = ( 'scheduled_prefetch' === $b['reason'] ) ? 1 : 0;
							if ( $sa !== $sb ) {
								return $sa <=> $sb;
							}
							$fa = ( 'failed' === $a['status'] ) ? 1 : 0;
							$fb = ( 'failed' === $b['status'] ) ? 1 : 0;
							if ( $fa !== $fb ) {
								return $fa <=> $fb;
							}
							$tc = strcmp( $a['updated_at'], $b['updated_at'] );
							return 0 !== $tc ? $tc : ( $a['id'] <=> $b['id'] );
						}
					);
				}
				return array_slice( $out, 0, max( 1, $limit ) );
			}

			if ( false !== strpos( $sql, 'evot_segments' ) ) {
				$out = array();
				foreach ( $this->segments as $s ) {
					if ( $s['lang'] !== (string) ( $args[0] ?? '' ) ) {
						continue;
					}
					if ( false !== strpos( $sql, 'seg_hash IN' ) ) {
						$hashes = array_slice( $args, 1 );
						if ( in_array( $s['seg_hash'], $hashes, true ) ) {
							$out[] = array(
								'seg_hash'        => $s['seg_hash'],
								'translated_text' => $s['translated_text'],
								'status'          => (int) ( $s['status'] ?? 1 ),
							);
						}
						continue;
					}
					if ( false !== strpos( $sql, 'post_id IN' ) ) {
						continue;
					}
					if ( false !== strpos( $sql, 'AND id > %d' ) && (int) ( $s['id'] ?? 0 ) <= (int) ( $args[1] ?? 0 ) ) {
						continue;
					}
					$out[] = array(
						'id'              => (int) ( $s['id'] ?? 0 ),
						'seg_hash'        => $s['seg_hash'],
						'translated_text' => $s['translated_text'],
					);
				}
				return $out;
			}

			return array();
		}

		public function update( string $tbl, array $data, array $where ): int {
			$cnt = 0;
			if ( false !== strpos( $tbl, 'evot_queue' ) ) {
				foreach ( $this->queue as $idx => &$qRow ) {
					$rowId = (int) ( $qRow['id'] ?? ( $idx + 1 ) );
					if ( $rowId === (int) $where['id'] ) {
						$qRow = array_merge( $qRow, $data );
						++$cnt;
					}
				}
			}
			return $cnt;
		}

		public function query( $q ): int {
			$sql  = is_array( $q ) ? $q['sql'] : (string) $q;
			$args = is_array( $q ) ? $q['args'] : array();

			if ( false !== strpos( $sql, 'INSERT INTO wp_evot_tm' ) ) {
				return 0;
			}
			if ( false !== strpos( $sql, 'INSERT INTO wp_evot_segments' ) ) {
				$lang   = (string) ( $args[0] ?? '' );
				$hash   = (string) ( $args[1] ?? '' );
				$pid    = (int) ( $args[2] ?? 0 );
				$ctx    = (string) ( $args[3] ?? 'body' );
				$src    = (string) ( $args[4] ?? '' );
				$dst    = (string) ( $args[5] ?? '' );
				$stat   = (int) ( $args[6] ?? 1 );
				$nowStr = (string) ( $args[7] ?? '' );
				$prot   = ( false !== strpos( $sql, 'IF(status >= 2,' ) );
				$uKey   = $lang . ':' . $hash;
				$this->segmentUpsertLog[ $uKey ] = ( $this->segmentUpsertLog[ $uKey ] ?? 0 ) + 1;

				foreach ( $this->segments as &$s ) {
					if ( $s['lang'] === $lang && $s['seg_hash'] === $hash ) {
						if ( $prot && (int) ( $s['status'] ?? 1 ) >= 2 ) {
							return 0;
						}
						$s['translated_text'] = $dst;
						$s['status']          = $prot ? max( (int) ( $s['status'] ?? 1 ), $stat ) : $stat;
						$s['updated_at']      = $nowStr;
						return 2;
					}
				}
				$this->segments[] = array(
					'id'              => $this->nextId++,
					'lang'            => $lang,
					'seg_hash'        => $hash,
					'post_id'         => $pid,
					'ctx'             => $ctx,
					'source_text'     => $src,
					'translated_text' => $dst,
					'status'          => $stat,
					'updated_at'      => $nowStr,
				);
				return 1;
			}
			if ( false !== strpos( $sql, 'INSERT INTO wp_evot_queue' ) ) {
				$pid    = (int) ( $args[0] ?? 0 );
				$lang   = (string) ( $args[1] ?? '' );
				$reason = (string) ( $args[2] ?? 'manual' );
				$sHash  = (string) ( $args[3] ?? '' );
				$nowStr = (string) ( $args[4] ?? '' );
				foreach ( $this->queue as &$r ) {
					if ( (int) $r['post_id'] === $pid && $r['lang'] === $lang ) {
						$r['reason']      = $reason;
						$r['source_hash'] = $sHash;
						$r['status']      = 'pending';
						$r['attempts']    = 0;
						$r['last_error']  = null;
						$r['updated_at']  = $nowStr;
						return 2;
					}
				}
				$this->queue[] = array(
					'id'          => $this->nextId++,
					'post_id'     => $pid,
					'lang'        => $lang,
					'reason'      => $reason,
					'source_hash' => $sHash,
					'status'      => 'pending',
					'attempts'    => 0,
					'last_error'  => null,
					'created_at'  => $nowStr,
					'updated_at'  => $nowStr,
				);
				return 1;
			}
			if ( false !== strpos( $sql, 'DELETE FROM wp_evot_queue' ) ) {
				$pid = (int) $args[0];
				$cnt = 0;
				foreach ( $this->queue as $k => $r ) {
					if ( (int) $r['post_id'] === $pid && in_array( $r['status'], array( 'pending', 'failed', 'processing' ), true ) ) {
						unset( $this->queue[ $k ] );
						++$cnt;
					}
				}
				$this->queue = array_values( $this->queue );
				return $cnt;
			}
			if ( false !== strpos( $sql, "UPDATE wp_evot_queue SET status = 'done'" ) ) {
				$pid          = (int) ( $args[1] ?? 0 );
				$lang         = (string) ( $args[2] ?? '' );
				$guardRetrans = ( false !== strpos( $sql, "reason NOT IN ('retranslate','retranslate_all')" ) );
				$cnt          = 0;
				foreach ( $this->queue as &$r ) {
					if ( (int) $r['post_id'] !== $pid || $r['lang'] !== $lang || ! in_array( $r['status'], array( 'pending', 'failed', 'processing' ), true ) ) {
						continue;
					}
					if ( $guardRetrans && in_array( (string) ( $r['reason'] ?? '' ), array( 'retranslate', 'retranslate_all' ), true ) ) {
						continue;
					}
					$r['status']     = 'done';
					$r['last_error'] = null;
					++$cnt;
				}
				return $cnt;
			}
			return 0;
		}
	};

	$GLOBALS['wpdb'] = $v151Db;
	BundleStore::flushCompiledSnapshots( '', true );
	Options::patch(
		array(
			'target_langs'         => array( 'es', 'fr' ),
			'auto_translate_posts' => 1,
			'auto_translate_types' => array( 'post', 'page' ),
			'prefetch_scheduled'   => 1,
			'llm_preset'           => 'deepseek',
			'llm_base_url'         => 'https://api.deepseek.com/v1',
			'llm_model'            => 'deepseek-flash',
			'llm_api_key'          => 'evot-v151-eng-key',
			'notify_mode'          => 'debounce_30m',
			'notify_email'         => 'ops@example.com',
		)
	);

	// =========================================================================
	// 1. P0-1: future -> publish (full & partial pre-translated) + save_post:99
	// =========================================================================
	// 1a. Fully pre-translated scheduled post transitions future -> publish.
	$p01FullId   = 6101;
	$p01FullPost = (object) array(
		'ID'           => $p01FullId,
		'post_status'  => 'future',
		'post_type'    => 'post',
		'post_title'   => 'Scheduled Full Pretrans Launch',
		'post_content' => '<p>Scheduled article body ready before launch.</p>',
	);
	$GLOBALS['_evot_mock_post_objects'][ $p01FullId ] = $p01FullPost;
	$v151Db->postsMap[ $p01FullId ]                   = array( 'post_status' => 'future', 'post_type' => 'post', 'post_title' => $p01FullPost->post_title );
	// Pre-seed 100% local translations in BOTH es and fr!
	foreach ( array( 'es', 'fr' ) as $lc ) {
		BundleStore::saveSegments(
			$lc,
			array(
				array( 'seg_hash' => BundleStore::hash( 'Scheduled Full Pretrans Launch' ), 'ctx' => 'body', 'source' => 'Scheduled Full Pretrans Launch', 'translated' => strtoupper( $lc ) . ' Scheduled Full Pretrans Launch' ),
				array( 'seg_hash' => BundleStore::hash( 'Scheduled article body ready before launch.' ), 'ctx' => 'body', 'source' => 'Scheduled article body ready before launch.', 'translated' => strtoupper( $lc ) . ' Scheduled article body ready before launch.' ),
			),
			$p01FullId,
			2,
			true,
			true
		);
	}
	update_post_meta( $p01FullId, '_evot_prefetch_hash', 'old-prefetch-fp' );

	// Transition future -> publish: MUST bypass recalcPostCoverageLocal(), keep coverage 0.0, enqueue ALL active langs with reason='publish'.
	$p01FullPost->post_status                    = 'publish';
	$v151Db->postsMap[ $p01FullId ]['post_status'] = 'publish';
	QueueWorker::onTransitionPostStatus( 'publish', 'future', $p01FullPost );

	$p01Rows = array();
	foreach ( $v151Db->queue as $qr ) {
		if ( (int) $qr['post_id'] === $p01FullId ) {
			$p01Rows[ $qr['lang'] ] = $qr;
		}
	}
	evot_assert(
		0.0 === BundleStore::getCoverage( 'es', $p01FullId )
		&& 0.0 === BundleStore::getCoverage( 'fr', $p01FullId )
		&& '' === (string) get_post_meta( $p01FullId, '_evot_prefetch_hash', true )
		&& isset( $p01Rows['es'], $p01Rows['fr'] )
		&& 'publish' === $p01Rows['es']['reason'] && 'pending' === $p01Rows['es']['status']
		&& 'publish' === $p01Rows['fr']['reason'] && 'pending' === $p01Rows['fr']['status'],
		'v1.5.1 P0-1 full pre-translated future -> publish bypasses recalcPostCoverageLocal, keeps coverage 0.0, and enqueues all active langs with reason=publish'
	);

	// 1b. Manual "Publish immediately" fires save_post:99 right after transition_post_status (both unchanged AND with SEO meta updated at save_post:10!).
	QueueWorker::onSavePost( $p01FullId, $p01FullPost, true );
	$GLOBALS['_evot_mock_post_meta'][ $p01FullId ]['rank_math_title'] = 'SEO Title Saved at Priority 10';
	QueueWorker::onSavePost( $p01FullId, $p01FullPost, true );
	$p01RowsAfterSave = array();
	foreach ( $v151Db->queue as $qr ) {
		if ( (int) $qr['post_id'] === $p01FullId ) {
			$p01RowsAfterSave[ $qr['lang'] ] = $qr;
		}
	}
	evot_assert(
		0.0 === BundleStore::getCoverage( 'es', $p01FullId )
		&& 0.0 === BundleStore::getCoverage( 'fr', $p01FullId )
		&& 'publish' === $p01RowsAfterSave['es']['reason'] && 'pending' === $p01RowsAfterSave['es']['status']
		&& 'publish' === $p01RowsAfterSave['fr']['reason'] && 'pending' === $p01RowsAfterSave['fr']['status'],
		'v1.5.1 P0-1 immediate follow-up save_post:99 (with unchanged or SEO-modified meta) does NOT undo queued publish rows or write fake 100% coverage'
	);

	// 1c. Partially pre-translated future -> publish (es 100% local, fr 0% local): BOTH es and fr queue for full-page fetch, then full-page fetch translates theme chrome!
	$v151Db->queue = array();
	$p01PartId     = 6102;
	$p01PartPost   = (object) array(
		'ID'           => $p01PartId,
		'post_status'  => 'publish',
		'post_type'    => 'post',
		'post_title'   => 'Partial Pretrans Article',
		'post_content' => '<p>Body paragraph already translated in Spanish only.</p>',
	);
	$GLOBALS['_evot_mock_post_objects'][ $p01PartId ] = $p01PartPost;
	$v151Db->postsMap[ $p01PartId ]                   = array( 'post_status' => 'publish', 'post_type' => 'post', 'post_title' => $p01PartPost->post_title );
	BundleStore::saveSegments(
		'es',
		array(
			array( 'seg_hash' => BundleStore::hash( 'Partial Pretrans Article' ), 'ctx' => 'body', 'source' => 'Partial Pretrans Article', 'translated' => 'Artículo Pretraducido Parcial' ),
			array( 'seg_hash' => BundleStore::hash( 'Body paragraph already translated in Spanish only.' ), 'ctx' => 'body', 'source' => 'Body paragraph already translated in Spanish only.', 'translated' => 'Párrafo ya traducido solo en español.' ),
		),
		$p01PartId,
		2,
		true,
		true
	);
	QueueWorker::onTransitionPostStatus( 'publish', 'future', $p01PartPost );
	QueueWorker::onSavePost( $p01PartId, $p01PartPost, true );
	$p01PartRows = array();
	foreach ( $v151Db->queue as $qr ) {
		if ( (int) $qr['post_id'] === $p01PartId ) {
			$p01PartRows[ $qr['lang'] ] = $qr;
		}
	}
	evot_assert(
		isset( $p01PartRows['es'], $p01PartRows['fr'] )
		&& 'pending' === $p01PartRows['es']['status'] && 'publish' === $p01PartRows['es']['reason']
		&& 'pending' === $p01PartRows['fr']['status'] && 'publish' === $p01PartRows['fr']['reason']
		&& 0.0 === BundleStore::getCoverage( 'es', $p01PartId ),
		'v1.5.1 P0-1 partially pre-translated future -> publish queues BOTH es and fr for real full-page fetch'
	);

	// Full-page fetch adds theme chrome (<header>Global Showroom Nav</header>) not present in local HTML -> translated for es+fr!
	$fullChromeHtml = '<!doctype html><html><body><header><p>Global Showroom Nav</p></header><main><h1>Partial Pretrans Article</h1><p>Body paragraph already translated in Spanish only.</p></main></body></html>';
	LlmClient::setTransport(
		static function ( array $reqs ) use ( $fullChromeHtml ): array {
			$out = array();
			foreach ( $reqs as $i => $r ) {
				if ( 'GET' === strtoupper( (string) ( $r['type'] ?? 'POST' ) ) ) {
					$out[ $i ] = array( 'code' => 200, 'body' => $fullChromeHtml, 'error' => '' );
					continue;
				}
				$dec   = json_decode( (string) $r['body'], true );
				$usr   = (string) ( $dec['messages'][1]['content'] ?? '' );
				$multi = false !== strpos( $usr, 'Target languages (return EVERY code for EVERY id):' );
				$pos   = strpos( $usr, "Segments to localize (JSON):\n" );
				$arr   = false !== $pos ? json_decode( substr( $usr, $pos + strlen( "Segments to localize (JSON):\n" ) ), true ) : array();
				$ans   = array();
				if ( $multi ) {
					preg_match( '/Target languages \(return EVERY code for EVERY id\): ([^\n]+)/', $usr, $ml );
					$langs = array_map( 'trim', explode( ',', (string) ( $ml[1] ?? '' ) ) );
					foreach ( (array) $arr as $seg ) {
						foreach ( $langs as $lc ) {
							$ans[ (string) $seg['id'] ][ $lc ] = strtoupper( $lc ) . '_' . (string) $seg['text'];
						}
					}
				} else {
					preg_match( '/Target language code: ([a-z_-]+)/i', $usr, $sl );
					$lc = (string) ( $sl[1] ?? 'es' );
					foreach ( (array) $arr as $seg ) {
						$ans[ (string) $seg['id'] ] = strtoupper( $lc ) . '_' . (string) $seg['text'];
					}
				}
				$out[ $i ] = array(
					'code'  => 200,
					'body'  => (string) wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => wp_json_encode( $ans ) ) ) ) ) ),
					'error' => '',
				);
			}
			return $out;
		}
	);
	$p01PipeRes = Pipeline::run( array( 'max_pages' => 5 ) );
	$esMap6102  = BundleStore::loadRenderMap( 'es', $p01PartId );
	evot_assert(
		2 === (int) $p01PipeRes['processed']
		&& 100.0 === BundleStore::getCoverage( 'es', $p01PartId )
		&& 100.0 === BundleStore::getCoverage( 'fr', $p01PartId )
		&& isset( $esMap6102[ BundleStore::hash( 'Global Showroom Nav' ) ] ),
		'v1.5.1 P0-1 full-page pipeline after future -> publish translates theme chrome and writes accurate 100% coverage'
	);

	// =========================================================================
	// 2. P0-2: markPostLangDone retranslate guard + getPendingSummary reasons_by_lang
	// =========================================================================
	$v151Db->queue = array();
	Options::patch( array( 'target_langs' => array( 'es', 'fr', 'de' ) ) );
	$p02Id = 6201;
	$GLOBALS['_evot_mock_post_objects'][ $p02Id ] = (object) array(
		'ID'           => $p02Id,
		'post_status'  => 'publish',
		'post_type'    => 'page',
		'post_title'   => 'Mixed Reason Page',
		'post_content' => '<p>Mixed reason body copy.</p>',
	);
	$v151Db->postsMap[ $p02Id ] = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Mixed Reason Page' );
	QueueWorker::enqueuePost( $p02Id, array( 'es' ), 'retranslate' );
	QueueWorker::enqueuePost( $p02Id, array( 'fr' ), 'modified' );
	QueueWorker::enqueuePost( $p02Id, array( 'de' ), 'retranslate_all' );

	$sumP02  = QueueWorker::getPendingSummary( 20 );
	$itemP02 = $sumP02['items'][0] ?? array();
	evot_assert(
		isset( $itemP02['reasons_by_lang'] )
		&& 'retranslate' === ( $itemP02['reasons_by_lang']['es'] ?? '' )
		&& 'modified' === ( $itemP02['reasons_by_lang']['fr'] ?? '' )
		&& 'retranslate_all' === ( $itemP02['reasons_by_lang']['de'] ?? '' )
		&& '' !== (string) ( $itemP02['reason'] ?? '' ),
		'v1.5.1 P0-2 getPendingSummary() exposes per-language reasons_by_lang alongside back-compat reason'
	);

	// Default allowRetranslate=false protects retranslate & retranslate_all while completing normal modified row!
	$doneEsBlocked = QueueWorker::markPostLangDone( $p02Id, 'es' );
	$doneDeBlocked = QueueWorker::markPostLangDone( $p02Id, 'de', false );
	$doneFrOk      = QueueWorker::markPostLangDone( $p02Id, 'fr' );
	evot_assert(
		0 === $doneEsBlocked && 0 === $doneDeBlocked && 1 === $doneFrOk
		&& 'pending' === $v151Db->queue[0]['status']
		&& 'done' === $v151Db->queue[1]['status']
		&& 'pending' === $v151Db->queue[2]['status'],
		'v1.5.1 P0-2 markPostLangDone(default=false) never swallows retranslate/retranslate_all rows while completing modified rows'
	);

	// Explicit allowRetranslate=true completes retranslate and retranslate_all rows!
	$doneEsAllowed = QueueWorker::markPostLangDone( $p02Id, 'es', true );
	$doneDeAllowed = QueueWorker::markPostLangDone( $p02Id, 'de', true );
	evot_assert(
		1 === $doneEsAllowed && 1 === $doneDeAllowed
		&& 'done' === $v151Db->queue[0]['status']
		&& 'done' === $v151Db->queue[2]['status'],
		'v1.5.1 P0-2 markPostLangDone($pid, $lang, true) completes retranslate and retranslate_all rows'
	);

	// onSavePost self-healing (when local HTML is 100% translated) MUST NOT swallow an active retranslate row!
	$v151Db->queue = array();
	$p02SelfId     = 6202;
	$p02SelfPost   = (object) array(
		'ID'           => $p02SelfId,
		'post_status'  => 'publish',
		'post_type'    => 'page',
		'post_title'   => 'Already Translated Title',
		'post_content' => '<p>Already translated body text.</p>',
	);
	$GLOBALS['_evot_mock_post_objects'][ $p02SelfId ] = $p02SelfPost;
	$v151Db->postsMap[ $p02SelfId ]                   = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => $p02SelfPost->post_title );
	BundleStore::saveSegments(
		'es',
		array(
			array( 'seg_hash' => BundleStore::hash( 'Already Translated Title' ), 'ctx' => 'body', 'source' => 'Already Translated Title', 'translated' => 'Título Ya Traducido' ),
			array( 'seg_hash' => BundleStore::hash( 'Already translated body text.' ), 'ctx' => 'body', 'source' => 'Already translated body text.', 'translated' => 'Texto ya traducido.' ),
		),
		$p02SelfId,
		2,
		true,
		true
	);
	Options::patch( array( 'target_langs' => array( 'es' ) ) );
	QueueWorker::enqueuePost( $p02SelfId, array( 'es' ), 'retranslate' );
	update_post_meta( $p02SelfId, '_evot_content_hash', 'older-hash-triggering-save' );
	QueueWorker::onSavePost( $p02SelfId, $p02SelfPost, true );
	evot_assert(
		'pending' === $v151Db->queue[0]['status'] && 'retranslate' === $v151Db->queue[0]['reason'],
		'v1.5.1 P0-2 onSavePost() self-healing does NOT swallow active retranslate row even when local HTML is 100% translated'
	);

	// =========================================================================
	// 3. P1-5: LlmClient::sendHttpBatch() sets verifyname alongside verify
	// =========================================================================
	LlmClient::setTransport( null );
	$capturedMultiReqs                  = array();
	\WpOrg\Requests\Requests::$handler  = static function ( array $requests ) use ( &$capturedMultiReqs ): array {
		$capturedMultiReqs = $requests;
		$out               = array();
		foreach ( $requests as $k => $r ) {
			$out[ $k ] = new \WpOrg\Requests\Response( 200, 'ok', (string) $r['url'] );
		}
		return $out;
	};
	LlmClient::sendRaw(
		array(
			'loop' => array( 'url' => 'https://127.0.0.1/about/', 'type' => 'GET', 'sslverify' => false, 'connect_timeout' => 3 ),
			'pub'  => array( 'url' => 'https://example.com/about/', 'type' => 'GET', 'sslverify' => true, 'connect_timeout' => 10 ),
		),
		2
	);
	\WpOrg\Requests\Requests::$handler = null;
	evot_assert(
		2 === count( $capturedMultiReqs )
		&& false === ( $capturedMultiReqs[0]['options']['verify'] ?? null )
		&& false === ( $capturedMultiReqs[0]['options']['verifyname'] ?? null )
		&& true === ( $capturedMultiReqs[1]['options']['verifyname'] ?? null ),
		'v1.5.1 P1-5 sendHttpBatch() sets verifyname=false when sslverify=false and verifyname=true when sslverify=true'
	);

	// =========================================================================
	// 4. P1-6: chunkItems scaling + parseResponse truncation + split-in-half retry
	// =========================================================================
	$p16Segs = array();
	for ( $i = 1; $i <= 30; $i++ ) {
		$p16Segs[] = array( 'seg_hash' => sha1( 'p16-' . $i ), 'ctx' => 'body', 'source' => str_repeat( 'X', 150 ) . ' ' . $i );
	}
	$chFlash10 = LlmClient::chunkItems( $p16Segs, 10, 0, 40, array( 'llm_preset' => 'deepseek', 'llm_model' => 'deepseek-flash' ) );
	$chChat10  = LlmClient::chunkItems( $p16Segs, 10, 0, 40, array( 'llm_preset' => 'deepseek', 'llm_model' => 'deepseek-chat' ) );
	$chAnth10  = LlmClient::chunkItems( $p16Segs, 10, 0, 40, array( 'llm_preset' => 'anthropic', 'llm_model' => 'claude-sonnet-4-5' ) );
	$maxFlash  = max( array_map( 'count', $chFlash10 ) );
	$maxChat   = max( array_map( 'count', $chChat10 ) );
	$maxAnth   = max( array_map( 'count', $chAnth10 ) );
	evot_assert(
		$maxFlash <= 8 && $maxChat <= 4 && $maxAnth <= 4
		&& count( $chChat10 ) > count( $chFlash10 )
		&& count( $chAnth10 ) > count( $chFlash10 ),
		'v1.5.1 P1-6 chunkItems() scales segment & char budgets inversely with nLangs and tighter for 8192-out providers (deepseek-chat, anthropic)'
	);

	// parseResponse() truncation flags across OpenAI/DeepSeek, Anthropic, Gemini.
	$trOpenAi = LlmClient::parseResponse( 'openai', 200, (string) wp_json_encode( array( 'choices' => array( array( 'finish_reason' => 'length', 'message' => array( 'content' => '{"1":"cut' ) ) ) ) ) );
	$okOpenAi = LlmClient::parseResponse( 'openai', 200, (string) wp_json_encode( array( 'choices' => array( array( 'finish_reason' => 'stop', 'message' => array( 'content' => '{"1":"ok"}' ) ) ) ) ) );
	$trAnthro = LlmClient::parseResponse( 'anthropic', 200, (string) wp_json_encode( array( 'stop_reason' => 'max_tokens', 'content' => array( array( 'type' => 'text', 'text' => '{"1":"cut' ) ) ) ) );
	$okAnthro = LlmClient::parseResponse( 'anthropic', 200, (string) wp_json_encode( array( 'stop_reason' => 'end_turn', 'content' => array( array( 'type' => 'text', 'text' => '{"1":"ok"}' ) ) ) ) );
	$trGemini = LlmClient::parseResponse( 'gemini', 200, (string) wp_json_encode( array( 'candidates' => array( array( 'finishReason' => 'MAX_TOKENS', 'content' => array( 'parts' => array( array( 'text' => '{"1":"cut' ) ) ) ) ) ) ) );
	$okGemini = LlmClient::parseResponse( 'gemini', 200, (string) wp_json_encode( array( 'candidates' => array( array( 'finishReason' => 'STOP', 'content' => array( 'parts' => array( array( 'text' => '{"1":"ok"}' ) ) ) ) ) ) ) );
	evot_assert(
		true === ( $trOpenAi['truncated'] ?? false ) && false === ( $okOpenAi['truncated'] ?? true )
		&& true === ( $trAnthro['truncated'] ?? false ) && false === ( $okAnthro['truncated'] ?? true )
		&& true === ( $trGemini['truncated'] ?? false ) && false === ( $okGemini['truncated'] ?? true ),
		'v1.5.1 P1-6 parseResponse() detects truncation across OpenAI/DeepSeek (length), Anthropic (max_tokens), and Gemini (MAX_TOKENS)'
	);

	// Automatic split-in-half retry on output truncation (Case A: 4 items truncated -> splits 2+2 -> 2nd half truncates -> splits 1+1 -> all 4 succeed!).
	$splitItems = array(
		array( 'seg_hash' => sha1( 'Alpha line' ), 'ctx' => 'body', 'source' => 'Alpha line' ),
		array( 'seg_hash' => sha1( 'Beta line' ), 'ctx' => 'body', 'source' => 'Beta line' ),
		array( 'seg_hash' => sha1( 'Gamma line' ), 'ctx' => 'body', 'source' => 'Gamma line' ),
		array( 'seg_hash' => sha1( 'Delta line' ), 'ctx' => 'body', 'source' => 'Delta line' ),
	);
	$splitCallSizes = array();
	LlmClient::setTransport(
		static function ( array $reqs ) use ( &$splitCallSizes ): array {
			$out = array();
			foreach ( $reqs as $i => $r ) {
				$dec = json_decode( (string) $r['body'], true );
				$usr = (string) ( $dec['messages'][1]['content'] ?? '' );
				$pos = strpos( $usr, "Segments to localize (JSON):\n" );
				$arr = false !== $pos ? json_decode( substr( $usr, $pos + strlen( "Segments to localize (JSON):\n" ) ), true ) : array();
				$cnt = count( (array) $arr );
				$splitCallSizes[] = $cnt;
				$firstTxt = (string) ( $arr[0]['text'] ?? '' );
				// Truncate 4-item request AND truncate the 2-item second half ("Gamma line") to test recursive 2-level split!
				if ( $cnt >= 4 || ( 2 === $cnt && 'Gamma line' === $firstTxt ) ) {
					$out[ $i ] = array(
						'code'  => 200,
						'body'  => (string) wp_json_encode(
							array(
								'choices' => array(
									array(
										'finish_reason' => 'length',
										'message'       => array( 'content' => '{"1":{"es":"Cut mid-js' ),
									),
								),
							)
						),
						'error' => '',
					);
					continue;
				}
				$ans = array();
				foreach ( (array) $arr as $seg ) {
					$ans[ (string) $seg['id'] ] = array(
						'es' => 'ES_' . (string) $seg['text'],
						'fr' => 'FR_' . (string) $seg['text'],
					);
				}
				$out[ $i ] = array(
					'code'  => 200,
					'body'  => (string) wp_json_encode(
						array(
							'choices' => array(
								array(
									'finish_reason' => 'stop',
									'message'       => array( 'content' => wp_json_encode( $ans ) ),
								),
							),
						)
					),
					'error' => '',
				);
			}
			return $out;
		}
	);
	$splitRun = LlmClient::translateUnits(
		array( array( 'langs' => array( 'es', 'fr' ), 'items' => $splitItems, 'summary' => 'Split Test' ) ),
		array(),
		array( 'concurrency' => 4 )
	);
	$uSplit = $splitRun['units'][0] ?? array();
	evot_assert(
		true === ( $uSplit['ok'] ?? false )
		&& 4 === count( $uSplit['translations']['es'] ?? array() )
		&& 4 === count( $uSplit['translations']['fr'] ?? array() )
		&& 0 === (int) ( $uSplit['rejected']['es'] ?? -1 )
		&& 0 === (int) ( $uSplit['rejected']['fr'] ?? -1 )
		&& array( 4, 2, 2, 1, 1 ) === $splitCallSizes,
		'v1.5.1 P1-6 translateUnits() automatically splits truncated chunks recursively (4 -> 2+2 -> 1+1) without dropping tail items'
	);

	// Case C: Partial JSON truncation (items 1-2 parsed, items 3-4 dropped with finish_reason='length') splits ONLY missing tail items!
	$partialCallSizes = array();
	LlmClient::setTransport(
		static function ( array $reqs ) use ( &$partialCallSizes ): array {
			$out = array();
			foreach ( $reqs as $i => $r ) {
				$dec = json_decode( (string) $r['body'], true );
				$usr = (string) ( $dec['messages'][1]['content'] ?? '' );
				$pos = strpos( $usr, "Segments to localize (JSON):\n" );
				$arr = false !== $pos ? json_decode( substr( $usr, $pos + strlen( "Segments to localize (JSON):\n" ) ), true ) : array();
				$cnt = count( (array) $arr );
				$partialCallSizes[] = $cnt;
				if ( 4 === $cnt ) {
					$out[ $i ] = array(
						'code'  => 200,
						'body'  => (string) wp_json_encode(
							array(
								'choices' => array(
									array(
										'finish_reason' => 'length',
										'message'       => array(
											'content' => wp_json_encode(
												array(
													'1' => 'ES_Alpha line',
													'2' => 'ES_Beta line',
												)
											),
										),
									),
								),
							)
						),
						'error' => '',
					);
					continue;
				}
				$ans = array();
				foreach ( (array) $arr as $seg ) {
					$ans[ (string) $seg['id'] ] = 'ES_' . (string) $seg['text'];
				}
				$out[ $i ] = array(
					'code'  => 200,
					'body'  => (string) wp_json_encode( array( 'choices' => array( array( 'finish_reason' => 'stop', 'message' => array( 'content' => wp_json_encode( $ans ) ) ) ) ) ),
					'error' => '',
				);
			}
			return $out;
		}
	);
	$partialRun = LlmClient::translateUnits(
		array( array( 'langs' => array( 'es' ), 'items' => $splitItems, 'summary' => 'Partial Split' ) ),
		array(),
		array( 'concurrency' => 4 )
	);
	$uPartial = $partialRun['units'][0] ?? array();
	evot_assert(
		true === ( $uPartial['ok'] ?? false )
		&& 4 === count( $uPartial['translations']['es'] ?? array() )
		&& array( 4, 1, 1 ) === $partialCallSizes,
		'v1.5.1 P1-6 partial JSON truncation keeps valid head items and splits only missing tail items (4 -> 1+1)'
	);

	// =========================================================================
	// 5. P1-7: claimBatch() pushes $excludePostIds into SQL WHERE NOT IN (...)
	// =========================================================================
	$v151Db->queue       = array();
	$v151Db->segments    = array();
	$v151Db->claimSqlLog = array();
	Options::patch( array( 'target_langs' => array( 'es' ) ) );

	// 115 failing posts (> default fetchCap=100!) followed by 2 healthy posts (7116, 7117).
	for ( $p = 7001; $p <= 7117; $p++ ) {
		$v151Db->postsMap[ $p ] = array( 'post_status' => 'publish', 'post_type' => 'post', 'post_title' => 'Post ' . $p );
		$GLOBALS['_evot_mock_post_objects'][ $p ] = (object) array( 'ID' => $p, 'post_status' => 'publish', 'post_type' => 'post', 'post_title' => 'Post ' . $p );
		$v151Db->queue[] = array(
			'id'         => $p,
			'post_id'    => $p,
			'lang'       => 'es',
			'reason'     => 'publish',
			'status'     => 'pending',
			'attempts'   => 0,
			'updated_at' => sprintf( '2026-12-09 00:%02d:%02d', intdiv( $p - 7000, 60 ), ( $p - 7000 ) % 60 ),
		);
	}
	LlmClient::setTransport(
		static function ( array $reqs ): array {
			$out = array();
			foreach ( $reqs as $i => $r ) {
				if ( 'GET' === strtoupper( (string) ( $r['type'] ?? 'POST' ) ) ) {
					$u = (string) ( $r['url'] ?? '' );
					if ( false !== strpos( $u, 'post-7116' ) || false !== strpos( $u, 'post-7117' ) ) {
						$pid = false !== strpos( $u, 'post-7116' ) ? 7116 : 7117;
						$out[ $i ] = array( 'code' => 200, 'body' => '<!doctype html><html><body><h1>Healthy Post ' . $pid . '</h1><p>Valid body ' . $pid . '.</p></body></html>', 'error' => '' );
					} else {
						$out[ $i ] = array( 'code' => 500, 'body' => '', 'error' => 'Simulated 500 fetch failure' );
					}
					continue;
				}
				$dec = json_decode( (string) $r['body'], true );
				$usr = (string) ( $dec['messages'][1]['content'] ?? '' );
				$pos = strpos( $usr, "Segments to localize (JSON):\n" );
				$arr = false !== $pos ? json_decode( substr( $usr, $pos + strlen( "Segments to localize (JSON):\n" ) ), true ) : array();
				$ans = array();
				foreach ( (array) $arr as $seg ) {
					$ans[ (string) $seg['id'] ] = 'ES_' . (string) $seg['text'];
				}
				$out[ $i ] = array(
					'code'  => 200,
					'body'  => (string) wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => wp_json_encode( $ans ) ) ) ) ) ),
					'error' => '',
				);
			}
			return $out;
		}
	);
	$p17Res     = Pipeline::run( array( 'max_pages' => 20, 'unbounded' => true ) );
	$hasNotIn   = false;
	foreach ( $v151Db->claimSqlLog as $csql ) {
		if ( false !== strpos( $csql, 'AND post_id NOT IN (' ) ) {
			$hasNotIn = true;
			break;
		}
	}
	$st7116 = '';
	$st7117 = '';
	foreach ( $v151Db->queue as $qr ) {
		if ( 7116 === (int) $qr['post_id'] ) {
			$st7116 = (string) $qr['status'];
		} elseif ( 7117 === (int) $qr['post_id'] ) {
			$st7117 = (string) $qr['status'];
		}
	}
	evot_assert(
		$hasNotIn && 2 === (int) $p17Res['processed'] && 'done' === $st7116 && 'done' === $st7117,
		'v1.5.1 P1-7 claimBatch() pushes excludePostIds into SQL NOT IN (...) and advances past 115 (>fetchCap) failed posts'
	);

	// =========================================================================
	// 6. P1-8: Mixed normal + retranslate_all batch sharing a segment (1 LLM call, 1 DB upsert, no cross-row pollution)
	// =========================================================================
	$v151Db->queue            = array();
	$v151Db->segments         = array();
	$v151Db->segmentUpsertLog = array();
	BundleStore::flushCompiledSnapshots( '', true );
	Options::patch( array( 'target_langs' => array( 'es' ) ) );

	$postNormId = 8101;
	$postRetrId = 8102;
	$GLOBALS['_evot_mock_post_objects'][ $postNormId ] = (object) array( 'ID' => $postNormId, 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Normal Page' );
	$GLOBALS['_evot_mock_post_objects'][ $postRetrId ] = (object) array( 'ID' => $postRetrId, 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Retrans Page' );
	$v151Db->postsMap[ $postNormId ] = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Normal Page' );
	$v151Db->postsMap[ $postRetrId ] = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Retrans Page' );

	// Pre-seed locked status=2 segment ONLY on Post B ("Locked Hero Headline") to verify force=true overwrites it!
	$lockedHeroHash = BundleStore::hash( 'Locked Hero Headline' );
	$sharedSegHash  = BundleStore::hash( 'Shared Global Banner Copy' );
	BundleStore::saveSegments(
		'es',
		array( array( 'seg_hash' => $lockedHeroHash, 'ctx' => 'body', 'source' => 'Locked Hero Headline', 'translated' => 'OLD LOCKED ES' ) ),
		$postRetrId,
		2,
		true,
		true
	);
	$v151Db->segmentUpsertLog = array(); // Reset upsert counter after seeding.

	QueueWorker::enqueuePost( $postNormId, array( 'es' ), 'publish' );
	QueueWorker::enqueuePost( $postRetrId, array( 'es' ), 'retranslate_all' );

	$llmSeenTexts = array();
	LlmClient::setTransport(
		static function ( array $reqs ) use ( &$llmSeenTexts ): array {
			$out = array();
			foreach ( $reqs as $i => $r ) {
				if ( 'GET' === strtoupper( (string) ( $r['type'] ?? 'POST' ) ) ) {
					$u = (string) ( $r['url'] ?? '' );
					if ( false !== strpos( $u, 'post-8101' ) ) {
						$out[ $i ] = array( 'code' => 200, 'body' => '<!doctype html><html><body><p>Shared Global Banner Copy</p><p>Normal Unique Paragraph</p></body></html>', 'error' => '' );
					} else {
						$out[ $i ] = array( 'code' => 200, 'body' => '<!doctype html><html><body><p>Shared Global Banner Copy</p><h1>Locked Hero Headline</h1></body></html>', 'error' => '' );
					}
					continue;
				}
				$dec = json_decode( (string) $r['body'], true );
				$usr = (string) ( $dec['messages'][1]['content'] ?? '' );
				$pos = strpos( $usr, "Segments to localize (JSON):\n" );
				$arr = false !== $pos ? json_decode( substr( $usr, $pos + strlen( "Segments to localize (JSON):\n" ) ), true ) : array();
				$ans = array();
				foreach ( (array) $arr as $seg ) {
					$txt = (string) $seg['text'];
					$llmSeenTexts[ $txt ] = ( $llmSeenTexts[ $txt ] ?? 0 ) + 1;
					$ans[ (string) $seg['id'] ] = 'NEW_ES_' . $txt;
				}
				$out[ $i ] = array(
					'code'  => 200,
					'body'  => (string) wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => wp_json_encode( $ans ) ) ) ) ) ),
					'error' => '',
				);
			}
			return $out;
		}
	);
	$p18Res    = Pipeline::run( array( 'max_pages' => 5 ) );
	$esMap8102 = BundleStore::loadRenderMap( 'es', $postRetrId );
	evot_assert(
		2 === (int) $p18Res['processed']
		&& 1 === (int) ( $llmSeenTexts['Shared Global Banner Copy'] ?? 0 )
		&& 1 === (int) ( $v151Db->segmentUpsertLog[ 'es:' . $sharedSegHash ] ?? 0 )
		&& 'NEW_ES_Locked Hero Headline' === ( $esMap8102[ $lockedHeroHash ] ?? '' )
		&& 'done' === $v151Db->queue[0]['status']
		&& 'done' === $v151Db->queue[1]['status'],
		'v1.5.1 P1-8 mixed normal + retranslate_all batch sends shared segment to LLM ONCE, upserts DB ONCE, overwrites locked segment, and marks both done'
	);

	// 6b. No cross-row error/rejection pollution when retranslate_all rejects a non-shared segment while normal row succeeds.
	$v151Db->queue    = array();
	$v151Db->segments = array();
	BundleStore::flushCompiledSnapshots( '', true );
	QueueWorker::enqueuePost( $postNormId, array( 'es' ), 'publish' );
	QueueWorker::enqueuePost( $postRetrId, array( 'es' ), 'retranslate_all' );
	LlmClient::setTransport(
		static function ( array $reqs ): array {
			$out = array();
			foreach ( $reqs as $i => $r ) {
				if ( 'GET' === strtoupper( (string) ( $r['type'] ?? 'POST' ) ) ) {
					$u = (string) ( $r['url'] ?? '' );
					if ( false !== strpos( $u, 'post-8101' ) ) {
						$out[ $i ] = array( 'code' => 200, 'body' => '<!doctype html><html><body><p>Shared Clean Copy</p><p>Normal Clean Copy</p></body></html>', 'error' => '' );
					} else {
						$out[ $i ] = array( 'code' => 200, 'body' => '<!doctype html><html><body><p>Shared Clean Copy</p><p>Keep <strong>bold tag</strong> intact.</p></body></html>', 'error' => '' );
					}
					continue;
				}
				$dec = json_decode( (string) $r['body'], true );
				$usr = (string) ( $dec['messages'][1]['content'] ?? '' );
				$pos = strpos( $usr, "Segments to localize (JSON):\n" );
				$arr = false !== $pos ? json_decode( substr( $usr, $pos + strlen( "Segments to localize (JSON):\n" ) ), true ) : array();
				$ans = array();
				foreach ( (array) $arr as $seg ) {
					$txt = (string) ( $seg['text'] ?? ( $seg['source'] ?? '' ) );
					if ( false !== strpos( $txt, '<b1>' ) ) {
						$ans[ (string) $seg['id'] ] = 'Etiqueta rota <b1>sin cierre'; // Intentionally broken tag -> rejected!
					} else {
						$ans[ (string) $seg['id'] ] = 'ES_' . $txt;
					}
				}
				$out[ $i ] = array(
					'code'  => 200,
					'body'  => (string) wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => wp_json_encode( $ans ) ) ) ) ) ),
					'error' => '',
				);
			}
			return $out;
		}
	);
	$p18IsoRes = Pipeline::run( array( 'max_pages' => 5 ) );
	evot_assert(
		1 === (int) $p18IsoRes['processed']
		&& 'done' === $v151Db->queue[0]['status']
		&& 'failed' === $v151Db->queue[1]['status']
		&& false !== strpos( (string) ( $v151Db->queue[1]['last_error'] ?? '' ), 'Incomplete retranslation' ),
		'v1.5.1 P1-8 rejected segment on retranslate_all row fails ONLY that row with zero pollution to co-batched normal row'
	);

	// =========================================================================
	// 7. P2 Fixes: Notifier, countPublishedPendingPosts, sendSingle connect_timeout,
	//    skip final-wave backoff sleep, fetchPages direct failed bundle, Cli --lang error
	// =========================================================================
	// 7a. Notifier excludes scheduled_prefetch + upgrades prompt to /work + /work/submit (with /batches fallback).
	$v151Db->queue               = array();
	$GLOBALS['_evot_mock_mails'] = array();
	$futOnlyId                   = 8201;
	$v151Db->postsMap[ $futOnlyId ] = array( 'post_status' => 'future', 'post_type' => 'post', 'post_title' => 'Future Only Post' );
	QueueWorker::enqueuePost( $futOnlyId, array( 'es' ), 'scheduled_prefetch' );

	evot_assert(
		1 === QueueWorker::countPendingPosts( true )
		&& 0 === QueueWorker::countPublishedPendingPosts( true )
		&& 0 === (int) QueueWorker::getPendingSummary( 50, false )['pending_posts']
		&& 1 === count( $v151Db->queue ),
		'v1.5.1 P2 countPublishedPendingPosts() & getPendingSummary(limit, false) exclude scheduled_prefetch without purging future rows'
	);

	$notifSilent = Notifier::dispatchPendingDigest( 'daily', true );
	$notifMockScheduledOnly = Notifier::dispatchPendingDigest(
		'daily',
		true,
		array(
			'pending_posts' => 1,
			'pending_jobs'  => 1,
			'digest_hash'   => sha1( '8201:es' ),
			'items'         => array(
				array( 'post_id' => 8201, 'post_type' => 'post', 'post_status' => 'future', 'title' => 'Future Only Post', 'url' => 'https://example.com/future/', 'reason' => 'scheduled_prefetch', 'langs' => array( 'es' ) ),
			),
		)
	);
	evot_assert(
		false === $notifSilent['sent'] && 'queue_empty' === $notifSilent['reason']
		&& false === $notifMockScheduledOnly['sent'] && 'queue_empty' === $notifMockScheduledOnly['reason']
		&& 0 === count( $GLOBALS['_evot_mock_mails'] ),
		'v1.5.1 P2 Notifier never emails admins about unpublished scheduled_prefetch posts'
	);

	$digestEmail = Notifier::buildDigestEmail(
		array(
			'pending_posts' => 1,
			'pending_jobs'  => 1,
			'digest_hash'   => sha1( '9001:es' ),
			'items'         => array(
				array( 'post_id' => 9001, 'post_type' => 'post', 'post_status' => 'publish', 'title' => 'Published Post', 'url' => 'https://example.com/pub/', 'reason' => 'publish', 'langs' => array( 'es' ) ),
			),
		)
	);
	evot_assert(
		false !== strpos( $digestEmail['prompt'], '/work?lang=all' )
		&& false !== strpos( $digestEmail['prompt'], '/work/submit' )
		&& false !== strpos( $digestEmail['prompt'], '/batches' )
		&& false !== strpos( $digestEmail['prompt'], '/push' )
		&& false !== strpos( $digestEmail['prompt'], '/queue/pending' ),
		'v1.5.1 P2 Notifier digest email upgrades AI takeover prompt to /work + /work/submit with /batches + /push fallback'
	);
	$auditMailRes = Notifier::sendUpgradeAuditEmail(
		array(
			'from_version'           => '1.5.0',
			'to_version'             => '1.5.1',
			'scanned'                => 10,
			'class_a_pages'          => 2,
			'class_a_dirty_segments' => 5,
			'class_b_count'          => 0,
			'findings_a'             => array(
				array( 'title' => 'Audit Page', 'url' => 'https://example.com/audit/', 'langs' => array( 'es' ), 'dirty_count' => 5, 'min_coverage' => 80.0 ),
			),
		)
	);
	evot_assert(
		true === ( $auditMailRes['sent'] ?? false )
		&& false !== strpos( (string) ( $auditMailRes['html'] ?? '' ), '/work?lang=all' )
		&& false !== strpos( (string) ( $auditMailRes['html'] ?? '' ), '/work/submit' )
		&& false !== strpos( (string) ( $auditMailRes['html'] ?? '' ), '/batches' ),
		'v1.5.1 P2 Notifier upgrade audit email also uses /work + /work/submit with /batches fallback'
	);

	// 7b-pre. Verify LlmClient::sendSingle() honors connect_timeout via http_api_curl hook with finally cleanup.
	$llmSrcV151 = (string) file_get_contents( EVOT_DIR . 'includes/LlmClient.php' );
	evot_assert(
		false !== strpos( $llmSrcV151, "add_action( 'http_api_curl'" )
		&& false !== strpos( $llmSrcV151, 'CURLOPT_CONNECTTIMEOUT' )
		&& false !== strpos( $llmSrcV151, "remove_action( 'http_api_curl'" ),
		'v1.5.1 P2 LlmClient::sendSingle() wires and cleans up http_api_curl CURLOPT_CONNECTTIMEOUT hook'
	);
	LlmClient::setTransport( null );
	$GLOBALS['_evot_mock_http_body'] = '<html><body>ok</body></html>';
	$singleRawRes = LlmClient::sendRaw(
		array( 'one' => array( 'url' => 'https://127.0.0.1/about/', 'type' => 'GET', 'sslverify' => false, 'connect_timeout' => 3 ) ),
		1
	);
	evot_assert(
		200 === (int) ( $singleRawRes['one']['code'] ?? 0 ) && '' === (string) ( $singleRawRes['one']['error'] ?? '' ),
		'v1.5.1 P2 LlmClient::sendRaw() single-request path with connect_timeout executes cleanly'
	);

	// 7b. LlmClient::dispatchMany() skips backoff sleep on final wave when no retries remain.
	$GLOBALS['_evot_skip_retry_sleep'] = false;
	LlmClient::setTransport(
		static function ( array $reqs ): array {
			return array_fill( 0, count( $reqs ), array( 'code' => 503, 'body' => '{"error":{"message":"Overloaded"}}', 'error' => '' ) );
		}
	);
	// Two attempts happen (first -> transient sleep 0.6s -> final 503 should NOT sleep another 1.2s!).
	// Verify directly via a single-step non-retryable or final-wave check: pass a 502 on attempt 2 using a counter and time only attempt 2!
	$waveTimestamps = array();
	$waveNum        = 0;
	LlmClient::setTransport(
		static function ( array $reqs ) use ( &$waveNum, &$waveTimestamps ): array {
			++$waveNum;
			$waveTimestamps[ $waveNum ] = microtime( true );
			return array_fill( 0, count( $reqs ), array( 'code' => 502, 'body' => '{"error":{"message":"Bad Gateway"}}', 'error' => '' ) );
		}
	);
	$tAfterWave2Start = 0.0;
	LlmClient::dispatchMany(
		array( 'k1' => array( 'sys' => 'S', 'user' => 'U' ) ),
		array(),
		array( 'concurrency' => 1 )
	);
	$afterWave2Elapsed = microtime( true ) - ( $waveTimestamps[2] ?? microtime( true ) );
	$GLOBALS['_evot_skip_retry_sleep'] = true;
	evot_assert(
		2 === $waveNum && $afterWave2Elapsed < 0.35,
		'v1.5.1 P2 dispatchMany() skips backoff sleep on the final wave when no retries remain'
	);

	// 7c. Pipeline::fetchPages() builds direct failed bundle with fetch_source='failed' (no local_fallback rewrite).
	$v151Db->queue = array();
	$failPid       = 8301;
	$GLOBALS['_evot_mock_post_objects'][ $failPid ] = (object) array( 'ID' => $failPid, 'post_status' => 'publish', 'post_type' => 'post', 'post_title' => 'Fail Direct Post', 'post_content' => '<p>Local body must not rewrite fetch_source.</p>' );
	$v151Db->postsMap[ $failPid ]                   = array( 'post_status' => 'publish', 'post_type' => 'post', 'post_title' => 'Fail Direct Post' );
	QueueWorker::enqueuePost( $failPid, array( 'es' ), 'publish' );
	LlmClient::setTransport(
		static function ( array $reqs ): array {
			return array_fill( 0, count( $reqs ), array( 'code' => 0, 'body' => '', 'error' => 'Connection refused' ) );
		}
	);
	$failFetchRes = Pipeline::run( array( 'max_pages' => 1 ) );
	$failErrStr   = (string) ( $v151Db->queue[0]['last_error'] ?? '' );
	evot_assert(
		0 === (int) $failFetchRes['processed']
		&& 'failed' === $v151Db->queue[0]['status']
		&& false !== strpos( $failErrStr, 'Source fetch failed (failed):' ),
		'v1.5.1 P2 Pipeline::fetchPages() returns direct failed bundle with fetch_source=failed instead of invoking local_fallback'
	);

	// 7d. Cli::translate() calls WP_CLI::error() when --lang specifies only invalid/inactive languages.
	\WP_CLI::$logs = array();
	$cliV151       = new Cli();
	$cliV151->translate( array(), array( 'lang' => 'zz,xx' ) );
	$hasCliErr     = false;
	$hasCliSuccess = false;
	foreach ( \WP_CLI::$logs as $cl ) {
		if ( 'error' === $cl['type'] ) {
			$hasCliErr = true;
		}
		if ( 'success' === $cl['type'] ) {
			$hasCliSuccess = true;
		}
	}
	evot_assert(
		$hasCliErr && ! $hasCliSuccess,
		'v1.5.1 P2 Cli::translate() calls WP_CLI::error() when --lang has only invalid/inactive language codes'
	);

	// Restore globals cleanly so subsequent test files see pristine state.
	LlmClient::setTransport( null );
	if ( class_exists( '\WpOrg\Requests\Requests' ) && property_exists( '\WpOrg\Requests\Requests', 'handler' ) ) {
		\WpOrg\Requests\Requests::$handler = null;
	}
	$GLOBALS['_evot_mock_options']      = $v151SavedOpts;
	$GLOBALS['_evot_mock_post_meta']    = $v151SavedMeta;
	$GLOBALS['_evot_mock_post_objects'] = $v151SavedPostObjs;
	$GLOBALS['_evot_mock_transients']   = $v151SavedTransients;
	$GLOBALS['_evot_mock_http_body']    = $v151SavedHttpBody;
	$GLOBALS['_evot_mock_http_calls']   = $v151SavedHttpCalls;
	$GLOBALS['_evot_mock_http_queue']   = $v151SavedHttpQueue;
	$GLOBALS['_evot_mock_mails']        = $v151SavedMails;
	$GLOBALS['_evot_mock_cron']         = $v151SavedCron;
	if ( null === $v151SavedSkipSleep ) {
		unset( $GLOBALS['_evot_skip_retry_sleep'] );
	} else {
		$GLOBALS['_evot_skip_retry_sleep'] = $v151SavedSkipSleep;
	}
	if ( null === $v151SavedWpdb ) {
		unset( $GLOBALS['wpdb'] );
	} else {
		$GLOBALS['wpdb'] = $v151SavedWpdb;
	}
	Options::flushRuntimeCache();
	QueueWorker::resetPendingCache();
}
