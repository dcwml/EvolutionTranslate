<?php
/**
 * v1.5.0 compact Mode A "token diet" protocol (C7):
 *  - `GET|POST /work`        site-wide package of dirty items only, deduped by hash across queued pages + languages,
 *                            short ids, TM autofill first, rules once, 10-minute lease so parallel agents get disjoint items.
 *  - `POST /work/submit`     ids + translations only (server resolves source/ctx), per-item integrity validation,
 *                            status=2 save, coverage recompute from `_evot_seg_index` (no refetch), snapshot once per lang.
 *  - `format=compact` helpers for `GET /batches` and `POST /push`.
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class WorkPackages {

	const LEASE_TTL         = 600;  // 10 minutes of exclusive claim.
	const RECORD_TTL        = 2400; // Package stays resolvable for late submits (40 minutes).
	const INDEX_OPT         = 'evot_work_leases';
	const LEASE_PREFIX      = 'evot_work_lease_';
	const DEFAULT_MAX_ITEMS = 300;
	const DEFAULT_MAX_CHARS = 60000;
	const FORMAT_LEGEND     = 'items[]: id=short id, s=source, c=ctx (omitted=body), l=missing langs (omitted=all package langs), tm=memory hint {src,<lang>:dst} (minimal-edit it). Submit: POST /work/submit {"pkg":"<pkg>","t":{"<id>":{"<lang>":"<translation>"}}}';

	/**
	 * Normalize raw request arguments for `/work`.
	 *
	 * @param callable $getArg `function (string $key, $default = null)`.
	 * @return array<string,mixed>
	 */
	public static function parseClaimArgs( callable $getArg ): array {
		$langReq = sanitize_key( (string) $getArg( 'lang', 'all' ) );
		$langs   = array();
		if ( '' !== $langReq && 'all' !== $langReq ) {
			foreach ( preg_split( '/[\s,]+/', (string) $getArg( 'lang', '' ), -1, PREG_SPLIT_NO_EMPTY ) as $lc ) {
				$lc = sanitize_key( (string) $lc );
				if ( '' !== $lc ) {
					$langs[] = $lc;
				}
			}
		}
		return array(
			'langs'       => $langs,
			'max_items'   => max( 1, min( 1000, (int) ( $getArg( 'max_items', self::DEFAULT_MAX_ITEMS ) ?: self::DEFAULT_MAX_ITEMS ) ) ),
			'max_chars'   => max( 2000, min( 200000, (int) ( $getArg( 'max_chars', self::DEFAULT_MAX_CHARS ) ?: self::DEFAULT_MAX_CHARS ) ) ),
			'post_ids'    => self::parseIdList( $getArg( 'post_ids', null ) ),
			'lease'       => self::bool( $getArg( 'lease', 1 ), true ),
			'rules'       => self::bool( $getArg( 'rules', 1 ), true ),
			'include_js'  => self::bool( $getArg( 'include_js', 1 ), true ),
			'time_budget' => max( 5, min( 60, (int) ( $getArg( 'time_budget', 20 ) ?: 20 ) ) ),
		);
	}

	/**
	 * Claim a compact site-wide work package.
	 *
	 * @param array<string,mixed> $args Normalized args from `parseClaimArgs()`.
	 * @return array<string,mixed> Response body.
	 */
	public static function claim( array $args ): array {
		$t0       = microtime( true );
		$targets  = Options::targetLangs();
		$reqLangs = ! empty( $args['langs'] ) ? (array) $args['langs'] : $targets;
		$langs    = array_values( array_intersect( $targets, $reqLangs ) );
		$maxItems = (int) ( $args['max_items'] ?? self::DEFAULT_MAX_ITEMS );
		$maxChars = (int) ( $args['max_chars'] ?? self::DEFAULT_MAX_CHARS );
		$budget   = (int) ( $args['time_budget'] ?? 20 );
		$explicit = (array) ( $args['post_ids'] ?? array() );
		if ( empty( $langs ) ) {
			return array( 'ok' => true, 'items' => array(), 'remaining_posts' => 0 );
		}

		// 1) Work list: explicit post_ids, else pending queue rows (scheduled_prefetch last = lowest priority).
		$work = array();
		if ( ! empty( $explicit ) ) {
			foreach ( $explicit as $pid ) {
				$work[ (int) $pid ] = array( 'langs' => $langs, 'reason' => 'manual', 'updated' => '', 'explicit' => true );
			}
		} else {
			$sum   = QueueWorker::getPendingSummary( 500 );
			$sched = array();
			foreach ( (array) ( $sum['items'] ?? array() ) as $it ) {
				$pid = (int) ( $it['post_id'] ?? 0 );
				$pl  = array_values( array_intersect( $langs, (array) ( $it['langs'] ?? array() ) ) );
				if ( $pid <= 0 || empty( $pl ) ) {
					continue;
				}
				$row = array(
					'langs'    => $pl,
					'reason'   => (string) ( $it['reason'] ?? '' ),
					'updated'  => (string) ( $it['updated_at'] ?? '' ),
					'explicit' => false,
				);
				if ( 'scheduled_prefetch' === $row['reason'] ) {
					$sched[ $pid ] = $row;
				} else {
					$work[ $pid ] = $row;
				}
			}
			foreach ( $sched as $pid => $row ) {
				if ( ! isset( $work[ $pid ] ) ) {
					$work[ $pid ] = $row;
				}
			}
		}

		// 2) Scan posts (index-first, fetch only when stale) and collect deduped dirty candidates.
		$leased     = self::activeLeasedPairs();
		$cand       = array();
		$chars      = 0;
		$failed     = array();
		$postMeta   = array();
		$more        = false;
		$skipLeased  = 0;
		$full        = false;
		$drainedAny  = false;
		foreach ( $work as $pid => $w ) {
			if ( $full ) {
				$more = true;
				break;
			}
			if ( ! empty( $postMeta ) && ( microtime( true ) - $t0 ) > $budget ) {
				$more = true;
				break;
			}
			$scan = self::scanPost( (int) $pid, $w );
			if ( empty( $scan['ok'] ) ) {
				$failed[] = array(
					'post_id' => (int) $pid,
					'error'   => (string) ( $scan['error'] ?? 'fetch_failed' ),
				);
				continue;
			}
			$cleanLangs = array();
			foreach ( $w['langs'] as $lc ) {
				if ( $scan['total'] > 0 && empty( $scan['dirty'][ $lc ] ) ) {
					if ( QueueWorker::markPostLangDone( (int) $pid, (string) $lc ) > 0 ) {
						$drainedAny = true;
					}
					$cleanLangs[] = $lc;
				}
			}
			if ( ! empty( $cleanLangs ) && empty( $scan['scheduled'] ) ) {
				DomExtractor::updateCoverageFromIndex( (int) $pid, $cleanLangs );
				CacheBridge::purgePost( (int) $pid, $cleanLangs );
			}
			$postMeta[ (int) $pid ] = array( 'sch' => ! empty( $scan['scheduled'] ) );
			foreach ( $w['langs'] as $lc ) {
				foreach ( (array) ( $scan['dirty'][ $lc ] ?? array() ) as $h ) {
					if ( isset( $leased[ $h ][ $lc ] ) ) {
						++$skipLeased;
						continue;
					}
					if ( ! isset( $cand[ $h ] ) ) {
						if ( count( $cand ) >= $maxItems || $chars >= $maxChars ) {
							$full = true;
							continue;
						}
						$seg        = $scan['segs'][ $h ] ?? null;
						if ( ! is_array( $seg ) ) {
							continue;
						}
						$cand[ $h ] = array(
							'c' => (string) ( $seg[0] ?? 'body' ),
							's' => (string) ( $seg[1] ?? '' ),
							'l' => array(),
							'p' => array(),
						);
						$chars     += strlen( $cand[ $h ]['s'] );
					}
					$cand[ $h ]['l'][ $lc ]  = true;
					$cand[ $h ]['p'][ $pid ] = true;
				}
			}
		}

		// 2b) Registered 0-SQL JS dictionary strings (virtual post 0), only for queue-driven claims.
		if ( empty( $explicit ) && ! empty( $args['include_js'] ) && ! $full && class_exists( __NAMESPACE__ . '\\FormBridge' ) ) {
			$jsSegs = array();
			foreach ( FormBridge::allRegisteredStrings() as $jsText ) {
				$norm = BundleStore::normalize( (string) $jsText );
				if ( '' === $norm || Glossary::isNonTranslatableToken( $norm ) ) {
					continue;
				}
				$jsSegs[ sha1( $norm ) ] = $norm;
			}
			if ( ! empty( $jsSegs ) ) {
				foreach ( $langs as $lc ) {
					$map = BundleStore::loadRenderMap( $lc, 0 );
					foreach ( $jsSegs as $h => $norm ) {
						if ( ( isset( $map[ $h ] ) && '' !== trim( (string) $map[ $h ] ) ) || isset( $leased[ $h ][ $lc ] ) ) {
							continue;
						}
						if ( ! isset( $cand[ $h ] ) ) {
							if ( count( $cand ) >= $maxItems ) {
								$more = true;
								break 2;
							}
							$cand[ $h ] = array( 'c' => 'js_ui', 's' => $norm, 'l' => array(), 'p' => array() );
						}
						$cand[ $h ]['l'][ $lc ] = true;
						$cand[ $h ]['p'][0]     = true;
					}
				}
			}
		}
		if ( $full ) {
			$more = true;
		}

		// 3) Zero-risk autofill: non-translatable tokens verbatim + TranslationMemory (C2) fills; keep fuzzy hints.
		$fills = array();
		foreach ( $cand as $h => $c ) {
			if ( Glossary::isNonTranslatableToken( $c['s'] ) ) {
				$vChk = Glossary::validateIntegrity( $c['s'], $c['s'], $c['c'] );
				if ( ! empty( $vChk['valid'] ) ) {
					foreach ( array_keys( $c['l'] ) as $lc ) {
						$fills[] = self::entry( $h, $c, (string) $lc, $c['s'], 1 );
					}
					unset( $cand[ $h ] );
				}
			}
		}
		if ( ! empty( $cand ) && class_exists( __NAMESPACE__ . '\\TranslationMemory' ) && method_exists( __NAMESPACE__ . '\\TranslationMemory', 'autofillMulti' ) ) {
			$tmItems = array();
			foreach ( $cand as $h => $c ) {
				$tmItems[] = array(
					'seg_hash' => (string) $h,
					'ctx'      => $c['c'],
					'source'   => $c['s'],
					'post_id'  => (int) array_key_first( $c['p'] ),
				);
			}
			$tmLangs = array();
			foreach ( $cand as $c ) {
				foreach ( array_keys( $c['l'] ) as $lc ) {
					$tmLangs[ $lc ] = true;
				}
			}
			$tmRes = array();
			try {
				$tmRes = (array) TranslationMemory::autofillMulti( array_values( array_intersect( $langs, array_keys( $tmLangs ) ) ), $tmItems );
			} catch ( \Throwable $e ) {
				self::log( 'TranslationMemory::autofillMulti failed: ' . $e->getMessage() );
			}
			foreach ( $tmRes as $lc => $r ) {
				$lc = (string) $lc;
				foreach ( (array) ( $r['filled'] ?? array() ) as $h => $dst ) {
					if ( ! isset( $cand[ $h ]['l'][ $lc ] ) || '' === trim( (string) $dst ) ) {
						continue;
					}
					$chk = Glossary::validateIntegrity( $cand[ $h ]['s'], (string) $dst, $cand[ $h ]['c'] );
					if ( empty( $chk['valid'] ) ) {
						continue;
					}
					$donorSt = (int) ( $r['filled_from'][ $h ]['donor_status'] ?? 1 );
					$fills[] = self::entry( (string) $h, $cand[ $h ], $lc, (string) $dst, max( 1, min( 2, $donorSt ) ) );
					unset( $cand[ $h ]['l'][ $lc ] );
				}
				foreach ( (array) ( $r['hints'] ?? array() ) as $h => $hint ) {
					if ( ! isset( $cand[ $h ]['l'][ $lc ] ) || ! is_array( $hint ) || '' === (string) ( $hint['dst'] ?? '' ) ) {
						continue;
					}
					$hSrc = (string) ( $hint['src'] ?? '' );
					$hDst = (string) $hint['dst'];
					if ( ! isset( $cand[ $h ]['tm'] ) ) {
						$cand[ $h ]['tm'] = array( 'src' => $hSrc, $lc => $hDst );
					} elseif ( $hSrc === (string) ( $cand[ $h ]['tm']['src'] ?? '' ) ) {
						$cand[ $h ]['tm'][ $lc ] = $hDst;
					} else {
						$cand[ $h ]['tm'][ $lc ] = array( 'src' => $hSrc, 'dst' => $hDst );
					}
				}
			}
			foreach ( $cand as $h => $c ) {
				if ( empty( $c['l'] ) ) {
					unset( $cand[ $h ] );
				}
			}
		}
		$autofilled = count( $fills );
		if ( ! empty( $fills ) ) {
			$fillRes = self::commit( $fills, $postMeta, true, false );
			if ( (int) ( $fillRes['saved'] ?? 0 ) > 0 ) {
				$drainedAny = false;
			}
		}
		if ( $drainedAny && 0 === QueueWorker::countPendingPosts( true ) ) {
			if ( class_exists( __NAMESPACE__ . '\\Notifier' ) ) {
				Notifier::onQueueDrained();
			}
			if ( class_exists( __NAMESPACE__ . '\\UpgradeAuditor' ) ) {
				UpgradeAuditor::markAutoRepairedIfClean();
			}
		}

		// 4) Lock, re-check active leases (parallel claimers), assign short ids and persist the package record.
		$locked = self::lock();
		try {
			if ( ! empty( $cand ) ) {
				$leased = self::activeLeasedPairs();
				foreach ( $cand as $h => $c ) {
					foreach ( array_keys( $c['l'] ) as $lc ) {
						if ( isset( $leased[ $h ][ $lc ] ) ) {
							unset( $cand[ $h ]['l'][ $lc ] );
							++$skipLeased;
						}
					}
					if ( empty( $cand[ $h ]['l'] ) ) {
						unset( $cand[ $h ] );
					}
				}
			}
			$remaining = QueueWorker::countPendingPosts( true );
			if ( empty( $cand ) ) {
				$out = array( 'ok' => true, 'items' => array(), 'remaining_posts' => $remaining );
				if ( $autofilled > 0 ) {
					$out['autofilled'] = $autofilled;
				}
				if ( $skipLeased > 0 ) {
					$out['reason'] = 'leased';
				} elseif ( ! empty( $failed ) ) {
					$out['reason'] = 'fetch_failed';
				}
				if ( ! empty( $failed ) ) {
					$out['failed_posts'] = $failed;
				}
				return $out;
			}

			$pkgLangs = array();
			foreach ( $cand as $c ) {
				foreach ( array_keys( $c['l'] ) as $lc ) {
					$pkgLangs[ $lc ] = true;
				}
			}
			$pkgLangs = array_values( array_intersect( $langs, array_keys( $pkgLangs ) ) );
			$ids      = self::shortIds( array_keys( $cand ) );
			$now      = time();
			$pkg      = self::newPackageId();
			$rec      = array(
				'id'       => $pkg,
				'created'  => $now,
				'exp'      => ! empty( $args['lease'] ) ? $now + self::LEASE_TTL : $now,
				'purge_at' => $now + self::RECORD_TTL,
				'langs'    => $pkgLangs,
				'items'    => array(),
				'posts'    => $postMeta,
			);
			$items   = array();
			$sources = array();
			foreach ( $cand as $h => $c ) {
				$sid  = $ids[ $h ];
				$l    = array_values( array_intersect( $pkgLangs, array_keys( $c['l'] ) ) );
				$rec['items'][ $sid ] = array(
					'h' => (string) $h,
					'c' => $c['c'],
					's' => $c['s'],
					'l' => $l,
					'p' => array_map( 'intval', array_keys( $c['p'] ) ),
				);
				$item = array( 'id' => $sid, 's' => $c['s'] );
				if ( 'body' !== $c['c'] ) {
					$item['c'] = $c['c'];
				}
				if ( count( $l ) < count( $pkgLangs ) ) {
					$item['l'] = $l;
				}
				if ( ! empty( $c['tm'] ) ) {
					$item['tm'] = $c['tm'];
				}
				$items[]   = $item;
				$sources[] = $c['s'];
			}
			self::saveRecord( $rec );
		} finally {
			if ( $locked ) {
				self::unlock();
			}
		}

		$out = array(
			'ok'    => true,
			'pkg'   => $pkg,
			'langs' => $pkgLangs,
		);
		if ( ! empty( $args['lease'] ) ) {
			$out['lease_s'] = self::LEASE_TTL;
		}
		if ( ! empty( $args['rules'] ) ) {
			$out['rules'] = self::buildRules( $pkgLangs, implode( "\n", $sources ) );
		}
		$out['fmt']             = self::FORMAT_LEGEND;
		$out['items']           = $items;
		$out['remaining_posts'] = $remaining;
		if ( $more ) {
			$out['more'] = true;
		}
		if ( $autofilled > 0 ) {
			$out['autofilled'] = $autofilled;
		}
		if ( ! empty( $failed ) ) {
			$out['failed_posts'] = $failed;
		}
		return $out;
	}

	/**
	 * Submit translations for a claimed package: `{"pkg":"..","t":{"<id>":{"es":"..","fr":".."}}}`.
	 *
	 * @param array<string,mixed> $data Request JSON.
	 * @return array{status:int,body:array<string,mixed>}
	 */
	public static function submit( array $data ): array {
		$pkg = strtolower( preg_replace( '/[^a-f0-9]/i', '', (string) ( $data['pkg'] ?? '' ) ) );
		$t   = isset( $data['t'] ) && is_array( $data['t'] ) ? $data['t'] : array();
		if ( '' === $pkg || empty( $t ) ) {
			return array(
				'status' => 400,
				'body'   => array( 'ok' => false, 'error' => 'Expected {"pkg":"<id>","t":{"<id>":{"<lang>":"<translation>"}}}.' ),
			);
		}
		$rec = self::loadRecord( $pkg );
		if ( null === $rec ) {
			return array(
				'status' => 404,
				'body'   => array( 'ok' => false, 'error' => 'unknown_or_expired_pkg', 'hint' => 'Claim a new package via GET /work.' ),
			);
		}

		$entries  = array();
		$rejected = array();
		$accepted = array();
		foreach ( $t as $sidRaw => $langMap ) {
			$sid  = strtolower( trim( (string) $sidRaw ) );
			$item = $rec['items'][ $sid ] ?? null;
			if ( ! is_array( $item ) ) {
				$rejected[ (string) $sidRaw ] = 'unknown_id';
				continue;
			}
			if ( ! is_array( $langMap ) ) {
				$rejected[ $sid ] = 'expected_object_lang_to_text';
				continue;
			}
			foreach ( $langMap as $lcRaw => $text ) {
				$lc = sanitize_key( (string) $lcRaw );
				if ( ! in_array( $lc, (array) $item['l'], true ) ) {
					$rejected[ $sid ][ (string) $lcRaw ] = 'lang_not_requested';
					continue;
				}
				$reason = self::rejectReason( (string) $item['s'], $text, (string) $item['c'] );
				if ( '' !== $reason ) {
					$rejected[ $sid ][ $lc ] = $reason;
					continue;
				}
				$entries[]               = self::entry( (string) $item['h'], $item, $lc, trim( (string) $text ), 2 );
				$accepted[ $sid ][ $lc ] = true;
			}
		}

		$res = empty( $entries )
			? array( 'saved' => 0, 'coverage' => array(), 'completed' => array(), 'purged_urls' => array() )
			: self::commit( $entries, (array) ( $rec['posts'] ?? array() ), true );

		// Release accepted (id, lang) pairs; rejected ones stay leased in this package for a cheap retry.
		$left   = 0;
		$locked = self::lock();
		try {
			$fresh = self::loadRecord( $pkg );
			if ( null !== $fresh ) {
				foreach ( $accepted as $sid => $lcs ) {
					if ( ! isset( $fresh['items'][ $sid ] ) ) {
						continue;
					}
					$fresh['items'][ $sid ]['l'] = array_values( array_diff( (array) $fresh['items'][ $sid ]['l'], array_keys( $lcs ) ) );
					if ( empty( $fresh['items'][ $sid ]['l'] ) ) {
						unset( $fresh['items'][ $sid ] );
					}
				}
				$left = count( $fresh['items'] );
				if ( 0 === $left ) {
					self::deleteRecord( $pkg );
				} else {
					self::saveRecord( $fresh );
				}
			}
		} finally {
			if ( $locked ) {
				self::unlock();
			}
		}

		$body = array(
			'ok'       => ! empty( $entries ) || empty( $rejected ),
			'pkg'      => $pkg,
			'accepted' => count( $entries ),
			'saved'    => (int) $res['saved'],
		);
		if ( ! empty( $rejected ) ) {
			$body['rejected'] = $rejected;
			if ( empty( $entries ) ) {
				$body['error'] = 'all_rejected';
			}
		}
		if ( $left > 0 ) {
			$body['left'] = $left;
		}
		$body['coverage']        = $res['coverage'];
		$body['completed']       = $res['completed'];
		$body['purged']          = count( $res['purged_urls'] );
		$body['remaining_posts'] = QueueWorker::countPendingPosts( true );
		if ( self::bool( $data['urls'] ?? 0, false ) ) {
			$body['purged_urls'] = $res['purged_urls'];
		}
		return array( 'status' => 200, 'body' => $body );
	}

	/**
	 * Build the compact `GET /batches?format=compact` response from already extracted bundles.
	 *
	 * @param array<int,array<string,mixed>> $bundles Extracted bundles (legacy shape).
	 * @param array<int,string>              $targets Target languages.
	 * @param array<string,mixed>            $meta    Pagination & diagnostics (`has_more`, `next_offset`, `failed_posts`, `reason`).
	 * @return array<string,mixed>
	 */
	public static function compactBatches( array $bundles, array $targets, array $meta ): array {
		$pages   = array();
		$sources = array();
		foreach ( $bundles as $b ) {
			$segs   = array();
			foreach ( (array) ( $b['segments'] ?? array() ) as $s ) {
				$segs[ (string) $s['seg_hash'] ] = $s;
			}
			$ids     = self::shortIds( array_keys( $segs ) );
			$missing = array();
			foreach ( $targets as $lc ) {
				$missing[ $lc ] = array_flip( (array) ( $b['missing_by_lang'][ $lc ] ?? array() ) );
			}
			$items = array();
			foreach ( (array) ( $b['dirty_hashes_union'] ?? array() ) as $h ) {
				if ( ! isset( $segs[ $h ] ) ) {
					continue;
				}
				$l = array();
				foreach ( $targets as $lc ) {
					if ( isset( $missing[ $lc ][ $h ] ) ) {
						$l[] = $lc;
					}
				}
				if ( empty( $l ) ) {
					continue;
				}
				$item = array( 'id' => $ids[ $h ], 's' => (string) $segs[ $h ]['source'] );
				$ctx  = (string) ( $segs[ $h ]['ctx'] ?? 'body' );
				if ( 'body' !== $ctx ) {
					$item['c'] = $ctx;
				}
				if ( count( $l ) < count( $targets ) ) {
					$item['l'] = $l;
				}
				$items[]   = $item;
				$sources[] = $item['s'];
			}
			$page = array(
				'post_id' => (int) ( $b['post_id'] ?? 0 ),
				'total'   => (int) ( $b['segment_count'] ?? count( $segs ) ),
				'dirty'   => count( $items ),
			);
			if ( empty( $b['fetch_ok'] ) ) {
				$page['fetch_ok'] = false;
				$page['error']    = (string) ( $b['fetch_error'] ?? '' );
			}
			if ( ! empty( $items ) ) {
				$page['items'] = $items;
			}
			$pages[] = $page;
		}

		$out = array(
			'ok'     => true,
			'format' => 'compact',
			'langs'  => array_values( $targets ),
		);
		if ( ! empty( $sources ) ) {
			$out['rules'] = self::buildRules( $targets, implode( "\n", $sources ) );
			$out['fmt']   = 'pages[].items[]: id=short id, s=source, c=ctx (omitted=body), l=missing langs (omitted=all). Push: POST /push {"post_id":N,"format":"compact","t":{"<id>":{"<lang>":"<translation>"}}}';
		}
		$out['pages'] = $pages;
		if ( ! empty( $meta['has_more'] ) ) {
			$out['has_more']    = true;
			$out['next_offset'] = $meta['next_offset'] ?? null;
		}
		if ( ! empty( $meta['failed_posts'] ) ) {
			$out['failed_posts'] = $meta['failed_posts'];
		}
		if ( empty( $pages ) && ! empty( $meta['reason'] ) ) {
			$out['reason'] = (string) $meta['reason'];
		}
		return $out;
	}

	/**
	 * Compact `POST /push` (`{"post_id":N,"format":"compact","t":{"<id>":{"es":".."}}}`) resolved via `_evot_seg_index`.
	 *
	 * @param array<string,mixed> $data Request JSON.
	 * @return array{status:int,body:array<string,mixed>}
	 */
	public static function compactPush( array $data ): array {
		$postId  = (int) ( $data['post_id'] ?? 0 );
		$frontId = (int) get_option( 'page_on_front', 0 );
		$resId   = ( 0 === $postId && $frontId > 0 ) ? $frontId : max( 0, $postId );
		$t       = isset( $data['t'] ) && is_array( $data['t'] ) ? $data['t'] : array();
		$status  = isset( $data['status'] ) ? max( 1, min( 2, (int) $data['status'] ) ) : 2;
		$force   = ! isset( $data['force_overwrite'] ) || self::bool( $data['force_overwrite'], true );
		if ( empty( $t ) ) {
			return array(
				'status' => 400,
				'body'   => array( 'ok' => false, 'error' => 'Expected {"post_id":N,"format":"compact","t":{"<id>":{"<lang>":"<translation>"}}}.' ),
			);
		}

		$index = $resId > 0 ? DomExtractor::loadSegIndex( $resId ) : array();
		if ( $resId > 0 && empty( $index ) ) {
			// Never indexed yet (pre-1.5.0 page): one read-only fetch builds the index.
			DomExtractor::extractBundle( $resId, '', Options::targetLangs(), '', false );
			$index = DomExtractor::loadSegIndex( $resId );
		}
		if ( ( 0 === $resId || $resId === $frontId ) && class_exists( __NAMESPACE__ . '\\FormBridge' ) ) {
			foreach ( FormBridge::allRegisteredStrings() as $jsText ) {
				$norm = BundleStore::normalize( (string) $jsText );
				if ( '' !== $norm && ! Glossary::isNonTranslatableToken( $norm ) ) {
					$jh = sha1( $norm );
					if ( ! isset( $index[ $jh ] ) ) {
						$index[ $jh ] = array( 'js_ui', $norm );
					}
				}
			}
		}
		if ( empty( $index ) ) {
			return array(
				'status' => 409,
				'body'   => array( 'ok' => false, 'error' => 'no_segment_index', 'hint' => 'GET /batches?post_id=' . $resId . '&format=compact first.' ),
			);
		}

		$targets    = Options::targetLangs();
		$sourceLang = Router::sourceLang();
		$keys       = array_keys( $index );
		$entries    = array();
		$rejected   = array();
		foreach ( $t as $idRaw => $langMap ) {
			$id = strtolower( trim( (string) $idRaw ) );
			$h  = self::resolveId( $id, $keys );
			if ( '' === $h || '!' === $h[0] ) {
				$rejected[ (string) $idRaw ] = '' === $h ? 'unknown_id' : 'ambiguous_id';
				continue;
			}
			if ( ! is_array( $langMap ) ) {
				$rejected[ $id ] = 'expected_object_lang_to_text';
				continue;
			}
			$row  = $index[ $h ];
			$item = array( 'c' => (string) ( $row[0] ?? 'body' ), 's' => (string) ( $row[1] ?? '' ), 'p' => array( $resId ) );
			foreach ( $langMap as $lcRaw => $text ) {
				$lc = sanitize_key( (string) $lcRaw );
				if ( $lc === $sourceLang || ! in_array( $lc, $targets, true ) ) {
					$rejected[ $id ][ (string) $lcRaw ] = 'unknown_lang';
					continue;
				}
				$reason = self::rejectReason( $item['s'], $text, $item['c'] );
				if ( '' !== $reason ) {
					$rejected[ $id ][ $lc ] = $reason;
					continue;
				}
				$entries[] = self::entry( (string) $h, $item, $lc, trim( (string) $text ), $status );
			}
		}

		$postMeta = array( $resId => array( 'sch' => ( $resId > 0 && function_exists( 'get_post_status' ) && 'future' === get_post_status( $resId ) ) ) );
		$res      = empty( $entries )
			? array( 'saved' => 0, 'coverage' => array(), 'completed' => array(), 'purged_urls' => array() )
			: self::commit( $entries, $postMeta, true, $force );

		$body = array(
			'ok'       => ! empty( $entries ) || empty( $rejected ),
			'format'   => 'compact',
			'post_id'  => $resId,
			'accepted' => count( $entries ),
			'saved'    => (int) $res['saved'],
		);
		if ( ! empty( $rejected ) ) {
			$body['rejected'] = $rejected;
		}
		$body['coverage']  = $res['coverage'][ $resId ] ?? array();
		$body['completed'] = $res['completed'][ $resId ] ?? array();
		$body['purged']    = count( $res['purged_urls'] );
		if ( self::bool( $data['urls'] ?? 0, false ) ) {
			$body['purged_urls'] = $res['purged_urls'];
		}
		return array( 'status' => ! empty( $entries ) || empty( $rejected ) ? 200 : 422, 'body' => $body );
	}

	/**
	 * Persist translation entries: save per (lang, post), compile snapshot ONCE per lang, recompute coverage from
	 * `_evot_seg_index` (no refetch), mark queue rows done only when total > 0 && dirty === 0, purge cache per page.
	 *
	 * @param array<int,array<string,mixed>> $entries  List of `entry()` arrays.
	 * @param array<int,array<string,mixed>> $postMeta `[post_id => ['sch' => bool]]` (scheduled posts never write coverage).
	 * @param bool                           $finalize Whether to run queue-drained hooks.
	 * @return array{saved:int,coverage:array<int,array<string,float>>,completed:array<int,array<int,string>>,purged_urls:array<int,string>}
	 */
	public static function commit( array $entries, array $postMeta = array(), bool $finalize = true, bool $forceOverwriteLocked = true ): array {
		$groups = array();
		foreach ( $entries as $e ) {
			$pid0 = 0;
			foreach ( (array) $e['p'] as $p ) {
				if ( (int) $p > 0 ) {
					$pid0 = (int) $p;
					break;
				}
			}
			$groups[ $e['lang'] ][ $pid0 ][] = array(
				'seg_hash'   => $e['h'],
				'ctx'        => $e['c'],
				'source'     => $e['s'],
				'translated' => $e['t'],
				'status'     => (int) $e['status'],
			);
		}
		$saved       = 0;
		$touched     = array();
		$defaultStat = $forceOverwriteLocked ? 2 : 1;
		foreach ( $groups as $lc => $byPost ) {
			foreach ( $byPost as $pid0 => $items ) {
				$r      = BundleStore::saveSegments( (string) $lc, $items, (int) $pid0, $defaultStat, $forceOverwriteLocked, false );
				$saved += (int) ( $r['saved'] ?? 0 );
				if ( (int) ( $r['saved'] ?? 0 ) > 0 ) {
					$touched[ (string) $lc ] = true;
				}
			}
		}
		foreach ( array_keys( $touched ) as $lc ) {
			BundleStore::compileSnapshot( (string) $lc, 0 );
		}

		$postLangs = array();
		$hasJs     = false;
		foreach ( $entries as $e ) {
			if ( ! isset( $touched[ $e['lang'] ] ) ) {
				continue;
			}
			if ( 'js_ui' === $e['c'] ) {
				$hasJs = true;
			}
			foreach ( (array) $e['p'] as $p ) {
				$postLangs[ (int) $p ][ $e['lang'] ] = true;
			}
		}

		$coverage  = array();
		$completed = array();
		$purged    = array();
		$purgedAll = false;
		foreach ( $postLangs as $pid => $lcSet ) {
			if ( $pid <= 0 ) {
				if ( ! $purgedAll ) {
					CacheBridge::purgeAll();
					$purgedAll = true;
				}
				continue;
			}
			$sched      = isset( $postMeta[ $pid ]['sch'] )
				? (bool) $postMeta[ $pid ]['sch']
				: ( function_exists( 'get_post_status' ) && 'future' === get_post_status( $pid ) );
			$partialIdx = DomExtractor::isPartialIndexSource( DomExtractor::loadSegIndexSource( $pid ) );
			foreach ( array_keys( $lcSet ) as $lc ) {
				$cov = DomExtractor::coverageFromIndex( $pid, (string) $lc );
				if ( null === $cov ) {
					continue;
				}
				if ( ! $sched && ! $partialIdx ) {
					BundleStore::updateCoverage( (string) $lc, $pid, (float) $cov['pct'] );
				}
				if ( $sched || ! $partialIdx ) {
					$coverage[ $pid ][ $lc ] = (float) $cov['pct'];
					if ( $cov['total'] > 0 && 0 === (int) $cov['dirty'] ) {
						QueueWorker::markPostLangDone( $pid, (string) $lc );
						$completed[ $pid ][] = (string) $lc;
					}
				}
			}
			if ( ! $sched ) {
				foreach ( (array) CacheBridge::purgePost( $pid, array_keys( $lcSet ) ) as $u ) {
					$purged[] = (string) $u;
				}
			}
		}
		if ( $hasJs && ! $purgedAll ) {
			CacheBridge::purgeAll();
		}

		if ( $finalize && ! empty( $touched ) && 0 === QueueWorker::countPendingPosts( true ) ) {
			if ( class_exists( __NAMESPACE__ . '\\Notifier' ) ) {
				Notifier::onQueueDrained();
			}
			if ( class_exists( __NAMESPACE__ . '\\UpgradeAuditor' ) ) {
				UpgradeAuditor::markAutoRepairedIfClean();
			}
		}

		return array(
			'saved'       => $saved,
			'coverage'    => $coverage,
			'completed'   => $completed,
			'purged_urls' => array_values( array_unique( $purged ) ),
		);
	}

	/**
	 * Shortest unique hex ids (first 8 chars, extended in steps of 2 only for colliding hashes).
	 *
	 * @param array<int,string> $hashes SHA-1 hashes.
	 * @return array<string,string> `[hash => id]`.
	 */
	public static function shortIds( array $hashes, int $min = 8 ): array {
		$groups = array();
		foreach ( $hashes as $h ) {
			$h                                 = (string) $h;
			$groups[ substr( $h, 0, $min ) ][] = $h;
		}
		$out = array();
		foreach ( $groups as $pre => $list ) {
			$list = array_values( array_unique( $list ) );
			if ( 1 === count( $list ) ) {
				$out[ $list[0] ] = (string) $pre;
				continue;
			}
			$len = $min;
			do {
				$len     += 2;
				$prefixes = array();
				foreach ( $list as $h ) {
					$prefixes[ substr( $h, 0, $len ) ] = true;
				}
			} while ( count( $prefixes ) < count( $list ) && $len < 40 );
			foreach ( $list as $h ) {
				$out[ $h ] = substr( $h, 0, $len );
			}
		}
		return $out;
	}

	/**
	 * Resolve a short id (or full hash) against candidate hashes. Returns '' when unknown, '!' prefix when ambiguous.
	 *
	 * @param array<int,string> $hashes Candidate hashes.
	 */
	public static function resolveId( string $id, array $hashes ): string {
		if ( 1 !== preg_match( '/^[a-f0-9]{6,40}$/', $id ) ) {
			return '';
		}
		$hit = '';
		foreach ( $hashes as $h ) {
			$h = (string) $h;
			if ( 0 === strncmp( $h, $id, strlen( $id ) ) ) {
				if ( '' !== $hit ) {
					return '!ambiguous';
				}
				$hit = $h;
			}
		}
		return $hit;
	}

	/**
	 * Translation rules ONCE for all package languages (C1 multi-lang rules; per-language fallback before C1 lands).
	 *
	 * @param array<int,string> $langs Languages.
	 */
	public static function buildRules( array $langs, string $relevantText = '' ): string {
		$langs = array_values( $langs );
		if ( method_exists( __NAMESPACE__ . '\\Glossary', 'buildMultiLangPromptRules' ) ) {
			return (string) Glossary::buildMultiLangPromptRules( $langs, array(), $relevantText );
		}
		$parts = array();
		foreach ( $langs as $lc ) {
			$parts[] = '[' . $lc . "]\n" . Glossary::buildPromptRules( (string) $lc, array(), $relevantText );
		}
		return implode( "\n\n", $parts );
	}

	/* ---------------------------------------------------------------------------------------------
	 * Internals
	 * ------------------------------------------------------------------------------------------- */

	/**
	 * Scan one post: reuse a fresh `_evot_seg_index` (newer than the queue row), else fetch (or render locally for
	 * scheduled posts) via `extractBundle()` in read-only mode.
	 *
	 * @param array<string,mixed> $w Work row.
	 * @return array<string,mixed>
	 */
	private static function scanPost( int $pid, array $w ): array {
		$isSched = ( 'scheduled_prefetch' === (string) ( $w['reason'] ?? '' ) )
			|| ( function_exists( 'get_post_status' ) && 'future' === get_post_status( $pid ) );
		$langs   = (array) $w['langs'];

		if ( empty( $w['explicit'] ) && ! $isSched && '' !== (string) ( $w['updated'] ?? '' ) && function_exists( 'get_post_meta' ) ) {
			$at     = (string) get_post_meta( $pid, '_evot_seg_index_at', true );
			$idxSrc = DomExtractor::loadSegIndexSource( $pid );
			if ( '' !== $at && strcmp( $at, (string) $w['updated'] ) > 0 && ! DomExtractor::isPartialIndexSource( $idxSrc ) ) {
				$d = DomExtractor::dirtyFromIndex( $pid, $langs );
				if ( null !== $d && $d['total'] > 0 ) {
					return array(
						'ok'        => true,
						'total'     => (int) $d['total'],
						'dirty'     => $d['dirty'],
						'segs'      => DomExtractor::loadSegIndex( $pid ),
						'scheduled' => false,
						'source'    => 'index',
					);
				}
			}
		}

		if ( $isSched ) {
			$post = function_exists( 'get_post' ) ? get_post( $pid ) : null;
			$html = $post ? DomExtractor::buildLocalPostHtml( $post ) : '';
			if ( '' === trim( $html ) ) {
				return array( 'ok' => false, 'error' => 'scheduled_local_render_empty' );
			}
			$b = DomExtractor::extractBundle(
				$pid,
				'',
				$langs,
				$html,
				false,
				array(
					'fetch_source'    => 'local_scheduled',
					'store_index'     => true,
					'update_baseline' => false,
				)
			);
		} else {
			$b = DomExtractor::extractBundle( $pid, '', $langs, '', false );
		}
		if ( empty( $b['fetch_ok'] ) ) {
			$err = (string) ( $b['fetch_error'] ?? '' );
			return array( 'ok' => false, 'error' => (string) ( $b['fetch_source'] ?? 'failed' ) . ( '' !== $err ? ': ' . $err : '' ) );
		}
		$segs = array();
		foreach ( (array) ( $b['segments'] ?? array() ) as $s ) {
			$segs[ (string) $s['seg_hash'] ] = array( (string) $s['ctx'], (string) $s['source'] );
		}
		$dirty = array();
		foreach ( $langs as $lc ) {
			$dirty[ $lc ] = (array) ( $b['lang_status'][ $lc ]['dirty_hashes'] ?? array() );
		}
		return array(
			'ok'        => true,
			'total'     => (int) ( $b['segment_count'] ?? count( $segs ) ),
			'dirty'     => $dirty,
			'segs'      => $segs,
			'scheduled' => $isSched,
			'source'    => (string) ( $b['fetch_source'] ?? '' ),
		);
	}

	/**
	 * Build a normalized entry for `commit()`.
	 *
	 * @param array<string,mixed> $item Item with `c`, `s`, `p`.
	 * @return array<string,mixed>
	 */
	private static function entry( string $hash, array $item, string $lang, string $text, int $status ): array {
		$p = $item['p'] ?? array();
		// Candidate arrays use `[pid => true]`; records use a list of ints.
		$list = array();
		foreach ( (array) $p as $k => $v ) {
			$list[] = ( true === $v ) ? (int) $k : (int) $v;
		}
		return array(
			'h'      => $hash,
			'c'      => (string) ( $item['c'] ?? 'body' ),
			's'      => (string) ( $item['s'] ?? '' ),
			'lang'   => $lang,
			't'      => $text,
			'p'      => array_values( array_unique( $list ) ),
			'status' => $status,
		);
	}

	/**
	 * Integrity gate for agent-supplied translations: reject empty/non-string output and anything failing the
	 * 5D check (`Glossary::validateIntegrity`) so broken `<b1>/<a1>` tags are never persisted.
	 *
	 * @param mixed $text Candidate translation.
	 * @return string '' when accepted, else comma-separated reasons.
	 */
	private static function rejectReason( string $source, $text, string $ctx ): string {
		if ( ! is_string( $text ) ) {
			return 'expected_string';
		}
		$text = trim( (string) $text );
		if ( '' === $text ) {
			return 'empty';
		}
		$chk = Glossary::validateIntegrity( $source, $text, $ctx );
		if ( ! empty( $chk['valid'] ) ) {
			return '';
		}
		$reasons = (array) ( $chk['reasons'] ?? array() );
		return ! empty( $reasons ) ? implode( ',', $reasons ) : 'integrity_failed';
	}

	/**
	 * `[hash => [lang => true]]` pairs currently leased by unexpired packages (also garbage-collects dead records).
	 *
	 * @return array<string,array<string,bool>>
	 */
	private static function activeLeasedPairs(): array {
		$now    = time();
		$pairs  = array();
		$index  = self::loadIndex();
		$dirty  = false;
		foreach ( $index as $pkg => $meta ) {
			if ( (int) ( $meta['purge_at'] ?? 0 ) < $now ) {
				if ( function_exists( 'delete_option' ) ) {
					delete_option( self::LEASE_PREFIX . $pkg );
				}
				unset( $index[ $pkg ] );
				$dirty = true;
				continue;
			}
			if ( (int) ( $meta['exp'] ?? 0 ) <= $now ) {
				continue;
			}
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( self::LEASE_PREFIX . $pkg, 'options' );
			}
			$rec = get_option( self::LEASE_PREFIX . $pkg, null );
			if ( ! is_array( $rec ) ) {
				continue;
			}
			foreach ( (array) ( $rec['items'] ?? array() ) as $it ) {
				foreach ( (array) ( $it['l'] ?? array() ) as $lc ) {
					$pairs[ (string) $it['h'] ][ (string) $lc ] = true;
				}
			}
		}
		if ( $dirty ) {
			update_option( self::INDEX_OPT, $index, false );
		}
		return $pairs;
	}

	/**
	 * @return array<string,array{exp:int,purge_at:int}>
	 */
	private static function loadIndex(): array {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::INDEX_OPT, 'options' );
		}
		$idx = get_option( self::INDEX_OPT, array() );
		return is_array( $idx ) ? $idx : array();
	}

	/**
	 * Load a package record (null when unknown or past its resolvable grace window).
	 *
	 * @return array<string,mixed>|null
	 */
	private static function loadRecord( string $pkg ): ?array {
		if ( '' === $pkg ) {
			return null;
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::LEASE_PREFIX . $pkg, 'options' );
		}
		$rec = get_option( self::LEASE_PREFIX . $pkg, null );
		if ( ! is_array( $rec ) ) {
			return null;
		}
		if ( (int) ( $rec['purge_at'] ?? 0 ) < time() ) {
			self::deleteRecord( $pkg );
			return null;
		}
		return $rec;
	}

	/**
	 * @param array<string,mixed> $rec Package record.
	 */
	private static function saveRecord( array $rec ): void {
		$pkg = (string) $rec['id'];
		update_option( self::LEASE_PREFIX . $pkg, $rec, false );
		$index         = self::loadIndex();
		$index[ $pkg ] = array(
			'exp'      => (int) $rec['exp'],
			'purge_at' => (int) $rec['purge_at'],
		);
		update_option( self::INDEX_OPT, $index, false );
	}

	private static function deleteRecord( string $pkg ): void {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::LEASE_PREFIX . $pkg );
		} else {
			update_option( self::LEASE_PREFIX . $pkg, null, false );
		}
		$index = self::loadIndex();
		if ( isset( $index[ $pkg ] ) ) {
			unset( $index[ $pkg ] );
			update_option( self::INDEX_OPT, $index, false );
		}
	}

	private static function newPackageId(): string {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $e ) {
			if ( function_exists( 'openssl_random_pseudo_bytes' ) ) {
				$bytes = @openssl_random_pseudo_bytes( 16 );
				if ( is_string( $bytes ) && 16 === strlen( $bytes ) ) {
					return bin2hex( $bytes );
				}
			}
			$entropy = uniqid( '', true ) . '|' . microtime( true ) . '|' . ( function_exists( 'getmypid' ) ? (string) getmypid() : '' ) . '|' . (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) . '|' . (string) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? '' );
			return substr( hash( 'sha256', $entropy ), 0, 32 );
		}
	}

	/**
	 * Short MySQL named lock around lease bookkeeping (best-effort; falls through when unavailable).
	 */
	private static function lock(): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return false;
		}
		$res = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lockName(), 5 ) );
		return '1' === (string) $res;
	}

	private static function unlock(): void {
		global $wpdb;
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'query' ) ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lockName() ) );
		}
	}

	private static function lockName(): string {
		global $wpdb;
		return ( is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : 'wp_' ) . 'evot_work_lease';
	}

	/**
	 * @param mixed $raw Comma/space separated string or array.
	 * @return array<int,int>
	 */
	private static function parseIdList( $raw ): array {
		if ( null === $raw || '' === $raw ) {
			return array();
		}
		$parts = is_array( $raw ) ? $raw : preg_split( '/[\s,]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY );
		$out   = array();
		foreach ( (array) $parts as $p ) {
			$id = (int) $p;
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
				if ( count( $out ) >= 50 ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * @param mixed $val Raw value.
	 */
	private static function bool( $val, bool $default ): bool {
		if ( null === $val ) {
			return $default;
		}
		if ( is_bool( $val ) ) {
			return $val;
		}
		$s = strtolower( trim( (string) $val ) );
		if ( '' === $s ) {
			return $default;
		}
		if ( in_array( $s, array( '0', 'false', 'no', 'off', 'n' ), true ) ) {
			return false;
		}
		if ( in_array( $s, array( '1', 'true', 'yes', 'on', 'y' ), true ) ) {
			return true;
		}
		return $default;
	}

	private static function log( string $msg ): void {
		if ( function_exists( 'error_log' ) ) {
			@error_log( '[EvolutionTranslate] WorkPackages: ' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
