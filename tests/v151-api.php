<?php
/**
 * v1.5.1 `api-fix` regression tests:
 *  - P0-2: `/work`, `/batches`, and `/recheck` never auto-mark `retranslate` / `retranslate_all` queue rows `done`;
 *          `/work` returns non-locked segments for `retranslate` and all segments for `retranslate_all`, handles mixed
 *          per-language reasons cleanly, skips TM autofill for retranslate items, and marks `done` only when submitted.
 *  - P0-3: TM autofill in `WorkPackages::claim()` persists `status = 1` (never locking as `status = 2` even from a
 *          `status = 2` donor) with `$forceOverwriteLocked = false`; `compactPush()` passes `force_overwrite` (`false`/`0`/omitted).
 *  - P0-4: Multi-pass scan when autofill empties `max_items` (returns subsequent real items immediately AND always
 *          includes `more: true` when unscanned queued posts remain even if `items` is empty after pass cap).
 *  - P1-9: In-flight `scheduled_prefetch` submit after `future -> publish` saves segments/snapshots without writing
 *          `coverage.php` or marking the published queue row `done`.
 *  - P1-10: Full-page non-partial (`loopback`/`public`) fetches via `/work` + `/work/submit` always persist
 *           `_evot_last_total_segments` baseline (while `local_scheduled` never writes it).
 *  - P1-3: DB-scoped `GET_LOCK` name (<= 64 chars, varies by `dbname`/`prefix`), retryable HTTP 503 `evot_work_busy`
 *          when lock fails, atomic duplicate-submit guard under lock, and zero unlocked lease-index writes.
 *  - P1-4: `admin.js` removes hardcoded `{ limit: 1 }` / `{ limit: 3 }` on `/queue/run`, `Rest::postQueueRun({})`
 *          delegates to concurrent `Pipeline::run()`, and `Admin.php` clarifies `queue_batch_size` alongside `pipeline_pages`.
 *  - P2: `parseClaimArgs()` handles array `lang`/`langs` JSON params with zero PHP warnings; `all_rejected` returns
 *        consistent HTTP 422 + `ok: false` + `error: 'all_rejected'` across `/work/submit` and compact `/push`.
 *
 * Included from tests/run-tests.php (shares `evot_assert()`, `$mockDb`, and WP shims).
 */

declare(strict_types=1);

require_once EVOT_DIR . 'includes/WorkPackages.php';
require_once EVOT_DIR . 'includes/TranslationMemory.php';

use EvolutionTranslate\BundleStore;
use EvolutionTranslate\DomExtractor;
use EvolutionTranslate\Options;
use EvolutionTranslate\Rest;
use EvolutionTranslate\TranslationMemory;
use EvolutionTranslate\WorkPackages;

// ---------------------------------------------------------------------------------------------
// Isolated state + lock/TM-capable proxy wrapping `$mockDb`.
// ---------------------------------------------------------------------------------------------
$v151PrevOptions = $GLOBALS['_evot_mock_options'];
$v151PrevPosts   = $GLOBALS['_evot_mock_post_objects'] ?? array();
$v151PrevMeta    = $GLOBALS['_evot_mock_post_meta'] ?? array();
$v151PrevHttp    = $GLOBALS['_evot_mock_http_body'] ?? '';
$v151PrevWpdb    = $GLOBALS['wpdb'] ?? null;

$mockDb->segments = array();
$mockDb->queue    = array();
$mockDb->postsMap = array();

$v151Db = new class( $mockDb ) {
	public $inner;
	public $prefix            = 'wp_';
	public $dbname            = 'site_alpha_db';
	public $posts             = 'wp_posts';
	public $supports_get_lock = true;
	public $lockMode          = 'ok'; // 'ok' | 'busy_zero' | 'busy_false'
	public $lockLog           = array();
	public $releaseLog        = array();
	public $tm                = array();

	public function __construct( $inner ) {
		$this->inner = $inner;
	}
	public function prepare( string $query, ...$args ): array {
		return evot_mock_wpdb_prepare( $query, $args );
	}
	public function get_col( $q ): array {
		return $this->inner->get_col( $q );
	}
	public function get_row( $q, $output = ARRAY_A ) {
		return $this->inner->get_row( $q, $output );
	}
	public function insert( string $tbl, array $data ): int {
		return $this->inner->insert( $tbl, $data );
	}
	public function update( string $tbl, array $data, array $where ): int {
		return $this->inner->update( $tbl, $data, $where );
	}
	public function get_var( $q ) {
		$sql  = is_array( $q ) ? $q['sql'] : (string) $q;
		$args = is_array( $q ) ? $q['args'] : array();
		if ( false !== strpos( $sql, 'GET_LOCK' ) ) {
			$this->lockLog[] = (string) ( $args[0] ?? '' );
			if ( 'busy_zero' === $this->lockMode ) {
				return '0';
			}
			if ( 'busy_false' === $this->lockMode ) {
				return false;
			}
			return '1';
		}
		return $this->inner->get_var( $q );
	}
	public function get_results( $q, $output = ARRAY_A ): array {
		$sql  = is_array( $q ) ? $q['sql'] : (string) $q;
		$args = is_array( $q ) ? $q['args'] : array();
		if ( false !== strpos( $sql, 'evot_tm' ) && false !== strpos( $sql, 'evot_segments' ) ) {
			$lang  = (string) array_shift( $args );
			$limit = (int) array_pop( $args );
			$skels = array_flip( $args );
			$out   = array();
			foreach ( $this->tm as $t ) {
				if ( $t['lang'] !== $lang || ! isset( $skels[ $t['skel_hash'] ] ) ) {
					continue;
				}
				foreach ( $this->inner->segments as $s ) {
					if ( $s['lang'] === $lang && $s['seg_hash'] === $t['seg_hash'] && (int) ( $s['status'] ?? 0 ) >= 1 && '' !== (string) ( $s['translated_text'] ?? '' ) ) {
						$out[] = $s + array( 'skel_hash' => $t['skel_hash'] );
					}
				}
			}
			return array_slice( $out, 0, max( 1, $limit ) );
		}
		return $this->inner->get_results( $q, $output );
	}
	public function query( $q ): int {
		$sql  = is_array( $q ) ? $q['sql'] : (string) $q;
		$args = is_array( $q ) ? $q['args'] : array();
		if ( false !== strpos( $sql, 'RELEASE_LOCK' ) ) {
			$this->releaseLog[] = (string) ( $args[0] ?? '' );
			return 1;
		}
		if ( false !== strpos( $sql, 'evot_tm' ) && false !== strpos( $sql, 'INSERT INTO' ) ) {
			$cnt = 0;
			for ( $i = 0; $i + 2 < count( $args ); $i += 3 ) {
				$key              = $args[ $i ] . '|' . $args[ $i + 1 ];
				$this->tm[ $key ] = array(
					'lang'      => (string) $args[ $i ],
					'seg_hash'  => (string) $args[ $i + 1 ],
					'skel_hash' => (string) $args[ $i + 2 ],
				);
				++$cnt;
			}
			return $cnt;
		}
		return $this->inner->query( $q );
	}
};

$GLOBALS['wpdb'] = $v151Db;
Options::patch( array( 'target_langs' => array( 'es', 'fr' ), 'protected_terms' => '', 'indexation_gate_pct' => 95 ) );
delete_transient( 'evot_loopback_down' );
unset( $GLOBALS['_evot_mock_options'][ WorkPackages::INDEX_OPT ] );
BundleStore::compileSnapshot( 'es', 0 );
BundleStore::compileSnapshot( 'fr', 0 );

$v151QueueStatus = static function ( $db, int $pid, string $lang ): string {
	foreach ( $db->queue as $r ) {
		if ( (int) $r['post_id'] === $pid && $r['lang'] === $lang ) {
			return (string) $r['status'];
		}
	}
	return '';
};
$v151SegRow = static function ( $db, string $lang, string $hash ): ?array {
	foreach ( $db->segments as $s ) {
		if ( $s['lang'] === $lang && $s['seg_hash'] === $hash ) {
			return $s;
		}
	}
	return null;
};

// =============================================================================================
// 1. P0-2: `/batches`, `/recheck`, and `/work` protect `retranslate` / `retranslate_all` rows
//          and handle mixed per-language reasons cleanly (`es=retranslate`, `fr=modified`).
// =============================================================================================
$v151RtPid = 8101;
$v151S1    = 'Crafted beechwood armchair frame';
$v151S2    = 'Request <b1>fabric swatches</b1> now';
$v151S3    = 'Custom hospitality seating solutions';
$v151S4    = 'Shipping in 10 days worldwide';
$v151RtHtml = '<!doctype html><html><body><p>' . $v151S1 . '</p><p>Request <strong>fabric swatches</strong> now</p><p>' . $v151S3 . '</p><p>' . $v151S4 . '</p></body></html>';
$GLOBALS['_evot_mock_http_body'] = $v151RtHtml;
$mockDb->postsMap[ $v151RtPid ]  = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Armchairs' );
$GLOBALS['_evot_mock_post_objects'][ $v151RtPid ] = (object) array( 'ID' => $v151RtPid, 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Armchairs' );

// Seed: S1 & S3 are status=2 (human-locked); S2 & S4 are status=1 (AI). All 4 translated => dirty_count === 0.
$h1 = BundleStore::hash( $v151S1 );
$h2 = BundleStore::hash( $v151S2 );
$h3 = BundleStore::hash( $v151S3 );
$h4 = BundleStore::hash( $v151S4 );
foreach ( array( 'es', 'fr' ) as $lc ) {
	BundleStore::saveSegments(
		$lc,
		array(
			array( 'seg_hash' => $h1, 'source' => $v151S1, 'translated' => strtoupper( $lc ) . ' LOCKED-1', 'ctx' => 'body', 'status' => 2 ),
			array( 'seg_hash' => $h2, 'source' => $v151S2, 'translated' => strtoupper( $lc ) . ' AI <b1>muestras</b1>', 'ctx' => 'block', 'status' => 1 ),
			array( 'seg_hash' => $h3, 'source' => $v151S3, 'translated' => strtoupper( $lc ) . ' LOCKED-3', 'ctx' => 'body', 'status' => 2 ),
			array( 'seg_hash' => $h4, 'source' => $v151S4, 'translated' => strtoupper( $lc ) . ' Envío en 10 días', 'ctx' => 'body', 'status' => 1 ),
		),
		$v151RtPid,
		2,
		true,
		false
	);
	BundleStore::compileSnapshot( $lc, 0 );
}

// Mixed reasons on same post: es=retranslate, fr=modified.
$mockDb->queue = array(
	array( 'id' => 81011, 'post_id' => $v151RtPid, 'lang' => 'es', 'reason' => 'retranslate', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 01:00:00' ),
	array( 'id' => 81012, 'post_id' => $v151RtPid, 'lang' => 'fr', 'reason' => 'modified', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 01:00:00' ),
);

// 1a) GET /batches must NOT mark es (retranslate) done, while fr (modified, 0 dirty) IS marked done.
Rest::getBatches( new WP_REST_Request( array(), array( 'post_id' => $v151RtPid, 'lang' => 'all' ) ) );
evot_assert(
	'pending' === $v151QueueStatus( $mockDb, $v151RtPid, 'es' ) && 'done' === $v151QueueStatus( $mockDb, $v151RtPid, 'fr' ),
	'v1.5.1 P0-2: GET /batches skips auto-completing retranslate (es stays pending) while auto-completing clean modified (fr done)'
);

// 1b) POST /recheck must NOT mark es (retranslate) done either.
Rest::postRecheck( new WP_REST_Request( array( 'post_id' => $v151RtPid, 'lang' => 'es' ) ) );
evot_assert(
	'pending' === $v151QueueStatus( $mockDb, $v151RtPid, 'es' ),
	'v1.5.1 P0-2: POST /recheck also protects retranslate queue rows from auto-completion'
);

// 1c) Reset fr to pending modified; GET /work on mixed-reason post auto-completes fr, keeps es pending,
//     and returns ONLY the 2 non-locked (status=1) segments for es (never touching status=2 locks or TM-swallowing).
$mockDb->queue[1]['status'] = 'pending';
$v151RtClaim = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'all', 'include_js' => '0' ) ) )->get_data();
$v151RtSrcs  = array_map( static function ( $it ) { return $it['s']; }, (array) ( $v151RtClaim['items'] ?? array() ) );
evot_assert(
	'done' === $v151QueueStatus( $mockDb, $v151RtPid, 'fr' )
	&& 'pending' === $v151QueueStatus( $mockDb, $v151RtPid, 'es' )
	&& array( 'es' ) === ( $v151RtClaim['langs'] ?? array() )
	&& 2 === count( $v151RtSrcs )
	&& in_array( $v151S2, $v151RtSrcs, true ) && in_array( $v151S4, $v151RtSrcs, true )
	&& ! in_array( $v151S1, $v151RtSrcs, true ) && ! in_array( $v151S3, $v151RtSrcs, true ),
	'v1.5.1 P0-2: GET /work mixed-reason post completes clean modified (fr), keeps retranslate (es) pending, and claims only non-locked status<2 segments'
);

// Submit 1 accepted + 1 rejected (broken <b1>): es must STILL stay pending until retry succeeds.
$sid2 = '';
$sid4 = '';
foreach ( (array) $v151RtClaim['items'] as $it ) {
	if ( $v151S2 === $it['s'] ) {
		$sid2 = $it['id'];
	}
	if ( $v151S4 === $it['s'] ) {
		$sid4 = $it['id'];
	}
}
$v151RtPart = Rest::postWorkSubmit(
	new WP_REST_Request(
		array(
			'pkg' => $v151RtClaim['pkg'],
			't'   => array(
				$sid2 => array( 'es' => 'Solicite muestras sin etiqueta ahora' ), // broken <b1>
				$sid4 => array( 'es' => 'Envío internacional en 10 días' ),
			),
		)
	)
)->get_data();
evot_assert(
	1 === (int) $v151RtPart['accepted'] && 1 === (int) ( $v151RtPart['left'] ?? 0 )
	&& 'pending' === $v151QueueStatus( $mockDb, $v151RtPid, 'es' ),
	'v1.5.1 P0-2: partial /work/submit with rejected retranslate item keeps queue row pending'
);
$v151RtDone = Rest::postWorkSubmit(
	new WP_REST_Request(
		array(
			'pkg' => $v151RtClaim['pkg'],
			't'   => array(
				$sid2 => array( 'es' => 'Solicite <b1>muestras de tela</b1> ahora' ),
			),
		)
	)
)->get_data();
evot_assert(
	1 === (int) $v151RtDone['accepted']
	&& 'done' === $v151QueueStatus( $mockDb, $v151RtPid, 'es' )
	&& 'ES LOCKED-1' === (string) ( $v151SegRow( $mockDb, 'es', $h1 )['translated_text'] ?? '' )
	&& 'Solicite <b1>muestras de tela</b1> ahora' === (string) ( $v151SegRow( $mockDb, 'es', $h2 )['translated_text'] ?? '' ),
	'v1.5.1 P0-2: final /work/submit completes retranslate row while preserving status=2 locked segments'
);

// 1d) `retranslate_all` includes ALL 4 segments (including status=2 locks), splits cleanly with max_items=2,
//     and marks done only when all items are submitted.
$mockDb->queue = array(
	array( 'id' => 81013, 'post_id' => $v151RtPid, 'lang' => 'es', 'reason' => 'retranslate_all', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 01:01:00' ),
);
$v151RtAllA = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'include_js' => '0', 'max_items' => '2' ) ) )->get_data();
$v151RtAllB = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'include_js' => '0', 'max_items' => '2' ) ) )->get_data();
$v151AllSrc = array_merge(
	array_map( static function ( $it ) { return $it['s']; }, (array) ( $v151RtAllA['items'] ?? array() ) ),
	array_map( static function ( $it ) { return $it['s']; }, (array) ( $v151RtAllB['items'] ?? array() ) )
);
evot_assert(
	2 === count( $v151RtAllA['items'] ?? array() ) && 2 === count( $v151RtAllB['items'] ?? array() )
	&& 4 === count( array_unique( $v151AllSrc ) ) && in_array( $v151S1, $v151AllSrc, true ),
	'v1.5.1 P0-2: GET /work with retranslate_all claims all 4 segments (including status=2 locks) across disjoint leased packages'
);
$v151BuildT = static function ( array $pkg, string $prefix ): array {
	$t = array();
	foreach ( (array) ( $pkg['items'] ?? array() ) as $it ) {
		$t[ $it['id'] ]['es'] = $prefix . ' ' . $it['s'];
	}
	return $t;
};
Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v151RtAllA['pkg'], 't' => $v151BuildT( $v151RtAllA, 'REALL-A' ) ) ) );
evot_assert(
	'pending' === $v151QueueStatus( $mockDb, $v151RtPid, 'es' ),
	'v1.5.1 P0-2: submitting first half of split retranslate_all does NOT prematurely mark queue done while sibling lease active'
);
Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v151RtAllB['pkg'], 't' => $v151BuildT( $v151RtAllB, 'REALL-B' ) ) ) );
evot_assert(
	'done' === $v151QueueStatus( $mockDb, $v151RtPid, 'es' )
	&& 0 === strpos( (string) ( $v151SegRow( $mockDb, 'es', $h1 )['translated_text'] ?? '' ), 'REALL-' ),
	'v1.5.1 P0-2: submitting second half of retranslate_all overwrites locked segments and marks queue done'
);

// 1e) Sequential `retranslate_all` (`claim(max_items=2) -> submit -> claim(max_items=2) -> submit`):
//     MUST advance to the remaining 2 segments instead of looping on the first 2 forever, then mark done & clear progress.
$mockDb->queue = array(
	array( 'id' => 81014, 'post_id' => $v151RtPid, 'lang' => 'es', 'reason' => 'retranslate_all', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 01:02:00' ),
);
$v151Seq1     = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'include_js' => '0', 'max_items' => '2' ) ) )->get_data();
$v151Seq1Srcs = array_map( static function ( $it ) { return $it['s']; }, (array) ( $v151Seq1['items'] ?? array() ) );
Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v151Seq1['pkg'], 't' => $v151BuildT( $v151Seq1, 'SEQ-1' ) ) ) );
evot_assert(
	2 === count( $v151Seq1Srcs ) && 'pending' === $v151QueueStatus( $mockDb, $v151RtPid, 'es' ),
	'v1.5.1 P0-2 sequential retranslate_all: first submit leaves row pending until remaining segments complete'
);
$v151Seq2     = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'include_js' => '0', 'max_items' => '2' ) ) )->get_data();
$v151Seq2Srcs = array_map( static function ( $it ) { return $it['s']; }, (array) ( $v151Seq2['items'] ?? array() ) );
evot_assert(
	2 === count( $v151Seq2Srcs )
	&& array() === array_intersect( $v151Seq1Srcs, $v151Seq2Srcs )
	&& 4 === count( array_unique( array_merge( $v151Seq1Srcs, $v151Seq2Srcs ) ) ),
	'v1.5.1 P0-2 sequential retranslate_all: second claim advances to remaining 2 disjoint segments instead of looping'
);
Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v151Seq2['pkg'], 't' => $v151BuildT( $v151Seq2, 'SEQ-2' ) ) ) );
$v151ProgAfter = get_post_meta( $v151RtPid, WorkPackages::RT_PROGRESS_META, true );
evot_assert(
	'done' === $v151QueueStatus( $mockDb, $v151RtPid, 'es' )
	&& ( '' === $v151ProgAfter || empty( $v151ProgAfter['es'] ) ),
	'v1.5.1 P0-2 sequential retranslate_all: second submit marks queue done and clears _evot_rt_progress'
);

// 1f) 100% human-locked (`status=2`) page queued with `retranslate` (not `retranslate_all`) is cleanly marked done
//     (matching Pipeline `all_locked_protected`) instead of staying pending forever with empty items[].
$mockDb->queue = array(
	array( 'id' => 81015, 'post_id' => $v151RtPid, 'lang' => 'es', 'reason' => 'retranslate', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 01:03:00' ),
);
$v151AllLockClaim = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'include_js' => '0' ) ) )->get_data();
evot_assert(
	array() === ( $v151AllLockClaim['items'] ?? null )
	&& 'done' === $v151QueueStatus( $mockDb, $v151RtPid, 'es' )
	&& 0 === (int) ( $v151AllLockClaim['remaining_posts'] ?? -1 ),
	'v1.5.1 P0-2: 100% status=2 locked page queued with retranslate is marked done cleanly by GET /work'
);

// 1g) Multi-pass `rt_partial` reset: Pass 0 hits `max_items=2` on autofillable SKU tokens on the same post
//     (setting `rt_partial[fr]=true`), Step 3 autofills the SKUs for `es`, Pass 1 rescans from `$scanCache` and collects
//     ALL remaining `retranslate` segments for `fr` -> stale `rt_partial` is cleared so submit marks `fr` done!
$v151MpPid = 8109;
$v151MpS1  = 'M8109-AA';
$v151MpS2  = 'M8109-BB';
$v151MpS3  = 'Bespoke bronze dining table';
$v151MpH1  = BundleStore::hash( $v151MpS1 );
$v151MpH2  = BundleStore::hash( $v151MpS2 );
$v151MpH3  = BundleStore::hash( $v151MpS3 );
// es (ordered first in target_langs) has missing S1, S2 (autofillable SKUs) + S3 already translated;
// fr (ordered second) has `retranslate` needing only S3 (S1 & S2 status=2 locked, S3 status=1).
BundleStore::saveSegments(
	'es',
	array(
		array( 'seg_hash' => $v151MpH3, 'source' => $v151MpS3, 'translated' => 'Mesa de comedor de bronce', 'ctx' => 'body', 'status' => 2 ),
	),
	$v151MpPid,
	2,
	true,
	true
);
BundleStore::saveSegments(
	'fr',
	array(
		array( 'seg_hash' => $v151MpH1, 'source' => $v151MpS1, 'translated' => $v151MpS1, 'ctx' => 'body', 'status' => 2 ),
		array( 'seg_hash' => $v151MpH2, 'source' => $v151MpS2, 'translated' => $v151MpS2, 'ctx' => 'body', 'status' => 2 ),
		array( 'seg_hash' => $v151MpH3, 'source' => $v151MpS3, 'translated' => 'Ancienne table en bronze', 'ctx' => 'body', 'status' => 1 ),
	),
	$v151MpPid,
	2,
	true,
	true
);
$GLOBALS['_evot_mock_post_meta'][ $v151MpPid ] = array(
	'_evot_seg_index'        => array(
		$v151MpH1 => array( 'body', $v151MpS1 ),
		$v151MpH2 => array( 'body', $v151MpS2 ),
		$v151MpH3 => array( 'body', $v151MpS3 ),
	),
	'_evot_seg_index_at'     => '2026-12-15 01:05:05',
	'_evot_seg_index_source' => 'loopback',
);
$mockDb->postsMap[ $v151MpPid ] = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'MultiPass RT' );
$GLOBALS['_evot_mock_post_objects'][ $v151MpPid ] = (object) array( 'ID' => $v151MpPid, 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'MultiPass RT' );
$mockDb->queue = array(
	array( 'id' => 81091, 'post_id' => $v151MpPid, 'lang' => 'es', 'reason' => 'modified', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 01:05:00' ),
	array( 'id' => 81092, 'post_id' => $v151MpPid, 'lang' => 'fr', 'reason' => 'retranslate', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 01:05:00' ),
);
$v151MpClaim = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'all', 'max_items' => '2', 'include_js' => '0' ) ) )->get_data();
evot_assert(
	2 === (int) ( $v151MpClaim['autofilled'] ?? 0 )
	&& 1 === count( $v151MpClaim['items'] ?? array() )
	&& $v151MpS3 === (string) ( $v151MpClaim['items'][0]['s'] ?? '' ),
	'v1.5.1 multi-pass rt_partial: Pass 0 autofills 2 SKUs for es and Pass 1 claims remaining retranslate item for fr'
);
$v151MpSid = (string) ( $v151MpClaim['items'][0]['id'] ?? '' );
Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v151MpClaim['pkg'], 't' => array( $v151MpSid => array( 'fr' => 'Table de salle à manger en bronze sur mesure' ) ) ) ) );
evot_assert(
	'done' === $v151QueueStatus( $mockDb, $v151MpPid, 'fr' ),
	'v1.5.1 multi-pass rt_partial: stale rt_partial from Pass 0 is reset on Pass 1 so submit completes fr queue row'
);

// =============================================================================================
// 2. P0-3: TM autofill in `WorkPackages::claim()` persists `status = 1` (even when donor is
//          `status = 2`), and `compactPush()` honors `force_overwrite = false | 0 | omitted`.
// =============================================================================================
$v151TmPid   = 8102;
$v151DonorS  = 'Gross weight: 10 kg per carton';
$v151DonorT  = 'Peso bruto: 10 kg por caja';
$v151TargetS = 'Gross weight: 25 kg per carton';
$v151OtherS  = 'Solid walnut veneer finish';
$v151DonorH  = BundleStore::hash( $v151DonorS );
$v151TargetH = BundleStore::hash( $v151TargetS );
$v151OtherH  = BundleStore::hash( $v151OtherS );

BundleStore::saveSegments(
	'es',
	array(
		array( 'seg_hash' => $v151DonorH, 'source' => $v151DonorS, 'translated' => $v151DonorT, 'ctx' => 'body', 'status' => 2 ),
	),
	8100,
	2,
	true,
	false
);
BundleStore::compileSnapshot( 'es', 0 );
$v151SkelHash = TranslationMemory::skeletonHash( $v151DonorS );
$v151Db->tm[ 'es|' . $v151DonorH ] = array( 'lang' => 'es', 'seg_hash' => $v151DonorH, 'skel_hash' => $v151SkelHash );

$GLOBALS['_evot_mock_post_meta'][ $v151TmPid ] = array(
	'_evot_seg_index'        => array(
		$v151TargetH => array( 'body', $v151TargetS ),
		$v151OtherH  => array( 'body', $v151OtherS ),
	),
	'_evot_seg_index_at'     => '2026-12-15 02:00:05',
	'_evot_seg_index_source' => 'loopback',
);
$mockDb->postsMap[ $v151TmPid ] = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Cartons' );
$GLOBALS['_evot_mock_post_objects'][ $v151TmPid ] = (object) array( 'ID' => $v151TmPid, 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Cartons' );
$mockDb->queue = array(
	array( 'id' => 81021, 'post_id' => $v151TmPid, 'lang' => 'es', 'reason' => 'modified', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 02:00:00' ),
);

$v151TmClaim = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'include_js' => '0', 'lease' => '0' ) ) )->get_data();
$v151TmRow   = $v151SegRow( $mockDb, 'es', $v151TargetH );
evot_assert(
	1 === (int) ( $v151TmClaim['autofilled'] ?? 0 )
	&& is_array( $v151TmRow )
	&& 'Peso bruto: 25 kg por caja' === (string) $v151TmRow['translated_text']
	&& 1 === (int) $v151TmRow['status'],
	'v1.5.1 P0-3: TM autofill in /work saves heuristic substitution with status=1 even when donor is status=2'
);

// compactPush force_overwrite=false / 0 vs omitted (default true).
$v151OtherSid = substr( $v151OtherH, 0, 8 );
BundleStore::saveSegments(
	'es',
	array( array( 'seg_hash' => $v151OtherH, 'source' => $v151OtherS, 'translated' => 'Acabado de nogal macizo', 'ctx' => 'body', 'status' => 2 ) ),
	$v151TmPid,
	2,
	true,
	true
);
$v151PushF0 = Rest::postPush( new WP_REST_Request( array( 'post_id' => $v151TmPid, 'format' => 'compact', 'status' => 1, 'force_overwrite' => 0, 't' => array( $v151OtherSid => array( 'es' => 'Blocked zero' ) ) ) ) )->get_data();
$v151PushFf = Rest::postPush( new WP_REST_Request( array( 'post_id' => $v151TmPid, 'format' => 'compact', 'status' => 1, 'force_overwrite' => false, 't' => array( $v151OtherSid => array( 'es' => 'Blocked false' ) ) ) ) )->get_data();
evot_assert(
	0 === (int) $v151PushF0['saved'] && 0 === (int) $v151PushFf['saved']
	&& 'Acabado de nogal macizo' === (string) ( $v151SegRow( $mockDb, 'es', $v151OtherH )['translated_text'] ?? '' ),
	'v1.5.1 P0-3: compactPush honors force_overwrite=0 and force_overwrite=false'
);
$v151PushDef = Rest::postPush( new WP_REST_Request( array( 'post_id' => $v151TmPid, 'format' => 'compact', 't' => array( $v151OtherSid => array( 'es' => 'Chapa de nogal macizo' ) ) ) ) )->get_data();
evot_assert(
	1 === (int) $v151PushDef['saved']
	&& 'Chapa de nogal macizo' === (string) ( $v151SegRow( $mockDb, 'es', $v151OtherH )['translated_text'] ?? '' ),
	'v1.5.1 P0-3: compactPush defaults force_overwrite=true when omitted'
);

// =============================================================================================
// 3. P0-4: Autofill empties `max_items` while queued posts remain behind -> multi-pass scan
//          returns real items immediately; pass-capped empty response ALWAYS sets `more: true`.
// =============================================================================================
$mockDb->queue = array();
$v151P4Posts   = array(
	8111 => array( 'M9101-XL', 'M9102-XL' ), // 2 verbatim-autofilled SKU tokens
	8112 => array( 'Handwoven wool area rugs', 'Brushed bronze curtain rods' ), // 2 real prose items
	8113 => array( 'Upholstered storage benches', 'Tempered glass console tables' ), // 3rd queued post behind
);
foreach ( $v151P4Posts as $pid => $texts ) {
	$idx = array();
	foreach ( $texts as $txt ) {
		$idx[ BundleStore::hash( $txt ) ] = array( 'body', $txt );
	}
	$GLOBALS['_evot_mock_post_meta'][ $pid ] = array(
		'_evot_seg_index'        => $idx,
		'_evot_seg_index_at'     => '2026-12-15 03:00:05',
		'_evot_seg_index_source' => 'loopback',
	);
	$mockDb->postsMap[ $pid ] = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'P4-' . $pid );
	$GLOBALS['_evot_mock_post_objects'][ $pid ] = (object) array( 'ID' => $pid, 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'P4-' . $pid );
	$mockDb->queue[] = array( 'id' => $pid * 10 + 1, 'post_id' => $pid, 'lang' => 'es', 'reason' => 'modified', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 03:00:00' );
}
$v151P4Res  = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'max_items' => '2', 'include_js' => '0', 'lease' => '0' ) ) )->get_data();
$v151P4Srcs = array_map( static function ( $it ) { return $it['s']; }, (array) ( $v151P4Res['items'] ?? array() ) );
evot_assert(
	2 === (int) ( $v151P4Res['autofilled'] ?? 0 )
	&& 2 === count( $v151P4Srcs )
	&& in_array( 'Handwoven wool area rugs', $v151P4Srcs, true )
	&& true === ( $v151P4Res['more'] ?? false ),
	'v1.5.1 P0-4: when pass 1 autofills all max_items=2 items, claim() continues scanning queued post 8112 immediately and sets more=true for post 8113'
);

// 3b) 4 posts each with 2 SKU tokens (max_items=2): 3 passes autofill 6 items, 4th post still unscanned => items=[] MUST include more=true!
$mockDb->queue = array();
$v151SkuSets   = array(
	8121 => array( 'K401-AA', 'K402-AA' ),
	8122 => array( 'K403-AA', 'K404-AA' ),
	8123 => array( 'K405-AA', 'K406-AA' ),
	8124 => array( 'K407-AA', 'K408-AA' ),
);
foreach ( $v151SkuSets as $pid => $skus ) {
	$idx = array();
	foreach ( $skus as $sk ) {
		$idx[ BundleStore::hash( $sk ) ] = array( 'body', $sk );
	}
	$GLOBALS['_evot_mock_post_meta'][ $pid ] = array(
		'_evot_seg_index'        => $idx,
		'_evot_seg_index_at'     => '2026-12-15 03:10:05',
		'_evot_seg_index_source' => 'loopback',
	);
	$mockDb->postsMap[ $pid ] = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'SKU-' . $pid );
	$GLOBALS['_evot_mock_post_objects'][ $pid ] = (object) array( 'ID' => $pid, 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'SKU-' . $pid );
	$mockDb->queue[] = array( 'id' => $pid * 10 + 1, 'post_id' => $pid, 'lang' => 'es', 'reason' => 'modified', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 03:10:00' );
}
$v151P4Cap = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'max_items' => '2', 'include_js' => '0', 'lease' => '0' ) ) )->get_data();
evot_assert(
	array() === ( $v151P4Cap['items'] ?? null )
	&& 6 === (int) ( $v151P4Cap['autofilled'] ?? 0 )
	&& true === ( $v151P4Cap['more'] ?? false )
	&& 'pending' === $v151QueueStatus( $mockDb, 8124, 'es' ),
	'v1.5.1 P0-4: when 3-pass autofill cap leaves unscanned queued posts behind with empty items[], response ALWAYS includes more=true'
);

// =============================================================================================
// 4. P1-9: In-flight `scheduled_prefetch` submit after `future -> publish` saves translations
//          but does NOT write `coverage.php` and does NOT mark the published queue row `done`.
// =============================================================================================
$v151SchPid = 8131;
unset( $GLOBALS['_evot_mock_post_meta'][ $v151SchPid ] );
$GLOBALS['_evot_mock_post_objects'][ $v151SchPid ] = (object) array(
	'ID'           => $v151SchPid,
	'post_status'  => 'future',
	'post_type'    => 'post',
	'post_title'   => 'Autumn velvet lookbook',
	'post_content' => '<p>Autumn velvet collection opens next week</p>',
);
$mockDb->postsMap[ $v151SchPid ] = array( 'post_status' => 'future', 'post_type' => 'post', 'post_title' => 'Autumn velvet lookbook' );
$mockDb->queue = array(
	array( 'id' => 81311, 'post_id' => $v151SchPid, 'lang' => 'es', 'reason' => 'scheduled_prefetch', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 04:00:00' ),
);
$v151SchClaim = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'include_js' => '0' ) ) )->get_data();
evot_assert(
	! empty( $v151SchClaim['pkg'] ) && ! empty( $v151SchClaim['items'] )
	&& 'local_scheduled' === DomExtractor::loadSegIndexSource( $v151SchPid )
	&& 0 === (int) get_post_meta( $v151SchPid, '_evot_last_total_segments', true ),
	'v1.5.1 P1-9/P1-10: scheduled_prefetch claim builds local_scheduled index and never writes _evot_last_total_segments'
);

// Transition future -> publish while the /work package is in flight!
$GLOBALS['_evot_mock_post_objects'][ $v151SchPid ]->post_status = 'publish';
$mockDb->postsMap[ $v151SchPid ]['post_status']                = 'publish';
$mockDb->queue = array(
	array( 'id' => 81312, 'post_id' => $v151SchPid, 'lang' => 'es', 'reason' => 'publish', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 04:05:00' ),
);
$v151SchT = array();
foreach ( (array) $v151SchClaim['items'] as $it ) {
	$v151SchT[ $it['id'] ]['es'] = 'ES ' . $it['s'];
}
$v151SchSub = Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v151SchClaim['pkg'], 't' => $v151SchT ) ) )->get_data();
$v151SchH   = BundleStore::hash( 'Autumn velvet collection opens next week' );
$v151SchMap = BundleStore::loadRenderMap( 'es', $v151SchPid );
evot_assert(
	(int) $v151SchSub['saved'] >= 1
	&& 'ES Autumn velvet collection opens next week' === (string) ( $v151SchMap[ $v151SchH ] ?? '' )
	&& 0.0 === BundleStore::getCoverage( 'es', $v151SchPid )
	&& 'pending' === $v151QueueStatus( $mockDb, $v151SchPid, 'es' ),
	'v1.5.1 P1-9: in-flight scheduled_prefetch submit after future->publish saves segments/snapshot, skips coverage.php, and keeps published queue row pending'
);

// =============================================================================================
// 5. P1-10: Full-page `/work` + `/work/submit` always populates `_evot_last_total_segments`.
// =============================================================================================
$v151BasePid = 8141;
unset( $GLOBALS['_evot_mock_post_meta'][ $v151BasePid ] );
$v151BasePs = array();
for ( $i = 1; $i <= 12; $i++ ) {
	$v151BasePs[] = 'Architectural travertine slab edition ' . chr( 64 + $i );
}
$GLOBALS['_evot_mock_http_body'] = '<!doctype html><html><body><p>' . implode( '</p><p>', $v151BasePs ) . '</p></body></html>';
$mockDb->postsMap[ $v151BasePid ] = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Travertine' );
$GLOBALS['_evot_mock_post_objects'][ $v151BasePid ] = (object) array( 'ID' => $v151BasePid, 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Travertine' );
$mockDb->queue = array(
	array( 'id' => 81411, 'post_id' => $v151BasePid, 'lang' => 'es', 'reason' => 'publish', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 05:00:00' ),
);
$v151BaseClaim = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'include_js' => '0' ) ) )->get_data();
evot_assert(
	12 === (int) get_post_meta( $v151BasePid, '_evot_last_total_segments', true ),
	'v1.5.1 P1-10: full-page loopback fetch via /work persists _evot_last_total_segments=12 via storeSegIndex()'
);
// Also verify commit() backfills `_evot_last_total_segments` if a pre-1.5.1 index lacked it.
$GLOBALS['_evot_mock_post_meta'][ $v151BasePid ]['_evot_last_total_segments'] = 0;
$v151BaseT = array();
foreach ( (array) $v151BaseClaim['items'] as $it ) {
	$v151BaseT[ $it['id'] ]['es'] = 'ES ' . $it['s'];
}
$v151BaseSub = Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v151BaseClaim['pkg'], 't' => $v151BaseT ) ) )->get_data();
evot_assert(
	12 === (int) $v151BaseSub['saved']
	&& 100.0 === BundleStore::getCoverage( 'es', $v151BasePid )
	&& 12 === (int) get_post_meta( $v151BasePid, '_evot_last_total_segments', true ),
	'v1.5.1 P1-10: /work/submit backfills _evot_last_total_segments=12 when updating coverage from non-partial index'
);

// =============================================================================================
// 6. P1-3: DB-scoped `GET_LOCK`, retryable 503 `evot_work_busy`, atomic duplicate-submit guard,
//          and zero unlocked lease-index writes.
// =============================================================================================
$v151LockPid = 8151;
$v151LockTxt = 'Acoustic felt wall panel series';
$v151LockH   = BundleStore::hash( $v151LockTxt );
$GLOBALS['_evot_mock_post_meta'][ $v151LockPid ] = array(
	'_evot_seg_index'        => array( $v151LockH => array( 'body', $v151LockTxt ) ),
	'_evot_seg_index_at'     => '2026-12-15 06:00:05',
	'_evot_seg_index_source' => 'loopback',
);
$mockDb->postsMap[ $v151LockPid ] = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Panels' );
$GLOBALS['_evot_mock_post_objects'][ $v151LockPid ] = (object) array( 'ID' => $v151LockPid, 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Panels' );
$mockDb->queue = array(
	array( 'id' => 81511, 'post_id' => $v151LockPid, 'lang' => 'es', 'reason' => 'modified', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 06:00:00' ),
);

// 6a) DB-scoped lock name differs by dbname/prefix and stays <= 64 chars.
$v151Db->lockLog = array();
$v151Db->dbname  = 'tenant_one_db';
$v151Db->prefix  = 'wp_';
$v151ClaimL1     = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'include_js' => '0', 'lease' => '0' ) ) );
$v151LockName1   = (string) end( $v151Db->lockLog );

$v151Db->dbname = 'tenant_two_db';
Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'include_js' => '0', 'lease' => '0' ) ) );
$v151LockName2  = (string) end( $v151Db->lockLog );

$v151Db->prefix = 'wp_sub_';
Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'include_js' => '0', 'lease' => '0' ) ) );
$v151LockName3  = (string) end( $v151Db->lockLog );
$v151Db->prefix = 'wp_';
$v151Db->dbname = 'site_alpha_db';
evot_assert(
	'' !== $v151LockName1 && strlen( $v151LockName1 ) <= 64
	&& $v151LockName1 !== $v151LockName2 && $v151LockName2 !== $v151LockName3,
	'v1.5.1 P1-3: GET_LOCK name is <= 64 chars and scoped by both dbname and table prefix'
);

// 6b) Expired lease must NOT be mutated outside the lock when Step 4 hits busy.
$GLOBALS['_evot_mock_options'][ WorkPackages::INDEX_OPT ] = array(
	'deadbeef0000' => array( 'exp' => time() - 60, 'purge_at' => time() - 30 ),
);
$GLOBALS['_evot_mock_options'][ WorkPackages::LEASE_PREFIX . 'deadbeef0000' ] = array(
	'id' => 'deadbeef0000', 'exp' => time() - 60, 'purge_at' => time() - 30, 'items' => array(),
);
$v151Db->lockMode = 'busy_zero';
$v151BusyClaim    = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'include_js' => '0' ) ) );
$v151BusyBody     = $v151BusyClaim->get_data();
evot_assert(
	503 === $v151BusyClaim->get_status()
	&& false === ( $v151BusyBody['ok'] ?? true )
	&& 'evot_work_busy' === ( $v151BusyBody['code'] ?? '' )
	&& isset( $GLOBALS['_evot_mock_options'][ WorkPackages::LEASE_PREFIX . 'deadbeef0000' ] ),
	'v1.5.1 P1-3: GET_LOCK returning "0" returns HTTP 503 evot_work_busy and never mutates evot_work_leases unlocked'
);

// 6c) Busy submit (false) also returns 503 evot_work_busy without deleting lease or saving DB.
$v151Db->lockMode = 'ok';
$v151OkPkg        = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'es', 'include_js' => '0' ) ) )->get_data();
$v151OkSid        = (string) ( $v151OkPkg['items'][0]['id'] ?? '' );
$v151Db->lockMode = 'busy_false';
$v151BusySub      = Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v151OkPkg['pkg'], 't' => array( $v151OkSid => array( 'es' => 'Panel acústico' ) ) ) ) );
evot_assert(
	503 === $v151BusySub->get_status()
	&& 'evot_work_busy' === ( $v151BusySub->get_data()['code'] ?? '' )
	&& isset( $GLOBALS['_evot_mock_options'][ WorkPackages::LEASE_PREFIX . $v151OkPkg['pkg'] ] )
	&& null === $v151SegRow( $mockDb, 'es', $v151LockH ),
	'v1.5.1 P1-3: POST /work/submit returns HTTP 503 evot_work_busy when GET_LOCK fails and keeps lease untouched'
);

// 6d) Duplicate submit for same pkg: first acquires lock & deletes lease, second gets 404 (zero double-write).
$v151Db->lockMode   = 'ok';
$v151Db->lockLog    = array();
$v151Db->releaseLog = array();
$v151SubFirst       = Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v151OkPkg['pkg'], 't' => array( $v151OkSid => array( 'es' => 'Serie de paneles acústicos' ) ) ) ) );
$v151SubSecond      = Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v151OkPkg['pkg'], 't' => array( $v151OkSid => array( 'es' => 'Duplicate overwrite' ) ) ) ) );
evot_assert(
	200 === $v151SubFirst->get_status() && 1 === (int) $v151SubFirst->get_data()['saved']
	&& 404 === $v151SubSecond->get_status()
	&& count( $v151Db->lockLog ) === 2 && count( $v151Db->releaseLog ) === 2
	&& 'Serie de paneles acústicos' === (string) ( $v151SegRow( $mockDb, 'es', $v151LockH )['translated_text'] ?? '' ),
	'v1.5.1 P1-3: submit() acquires & releases lock before loadRecord; duplicate submit returns 404 with zero double-write'
);

// =============================================================================================
// 7. P1-4: `admin.js` removes hardcoded `{ limit: 1 }` / `{ limit: 3 }`, `Rest::postQueueRun({})`
//          delegates to concurrent `Pipeline::run()`, and `Admin.php` clarifies `queue_batch_size`.
// =============================================================================================
$v151JsSrc    = (string) file_get_contents( EVOT_DIR . 'includes/Assets/admin.js' );
$v151AdminSrc = (string) file_get_contents( EVOT_DIR . 'includes/Admin.php' );
evot_assert(
	false === strpos( $v151JsSrc, "api('/queue/run', 'POST', { limit: 1 })" )
	&& false === strpos( $v151JsSrc, "api('/queue/run', 'POST', { limit: 3 })" )
	&& 2 <= substr_count( $v151JsSrc, "api('/queue/run', 'POST', {})" ),
	'v1.5.1 P1-4: admin.js foreground queue buttons omit hardcoded limit:1 / limit:3 so /queue/run runs concurrent multi-page Pipeline'
);
evot_assert(
	false === strpos( $v151AdminSrc, '每次 Cron 推进篇数' )
	&& false !== strpos( $v151AdminSrc, '[queue_batch_size]' )
	&& false !== strpos( $v151AdminSrc, '流水线篇数' ),
	'v1.5.1 P1-4: Admin.php clarifies queue_batch_size role alongside pipeline_pages without contradictory Cron copy'
);
$v151QRunResp = Rest::postQueueRun( new WP_REST_Request( array() ) );
$v151QRunData = $v151QRunResp->get_data();
evot_assert(
	200 === $v151QRunResp->get_status() && isset( $v151QRunData['stats'] ) && is_array( $v151QRunData['stats'] ),
	'v1.5.1 P1-4: Rest::postQueueRun({}) delegates to Pipeline::run() and returns pipeline stats'
);

// =============================================================================================
// 8. P2: `parseClaimArgs()` handles array `lang`/`langs` with zero PHP warnings + `all_rejected`
//        returns consistent HTTP 422 across `/work/submit` and compact `/push`.
// =============================================================================================
$v151Warnings = array();
set_error_handler(
	static function ( int $errno, string $errstr ) use ( &$v151Warnings ): bool {
		$v151Warnings[] = $errstr;
		return true;
	}
);
$v151ArgsArr1 = WorkPackages::parseClaimArgs(
	static function ( string $k, $d = null ) {
		return 'lang' === $k ? array( 'es', 'fr' ) : $d;
	}
);
$v151ArgsArr2 = WorkPackages::parseClaimArgs(
	static function ( string $k, $d = null ) {
		return 'langs' === $k ? array( 'es', 'fr', 'es' ) : $d;
	}
);
$v151ArgsAll  = WorkPackages::parseClaimArgs(
	static function ( string $k, $d = null ) {
		return 'langs' === $k ? array( 'es', 'all' ) : $d;
	}
);
$v151ArgsStr  = WorkPackages::parseClaimArgs(
	static function ( string $k, $d = null ) {
		return 'langs' === $k ? 'es, fr' : $d;
	}
);
$v151ArrWork  = Rest::getWork( new WP_REST_Request( array( 'langs' => array( 'es', 'fr' ), 'include_js' => 0 ) ) );
restore_error_handler();
evot_assert(
	array() === $v151Warnings
	&& array( 'es', 'fr' ) === $v151ArgsArr1['langs']
	&& array( 'es', 'fr' ) === $v151ArgsArr2['langs']
	&& array() === $v151ArgsAll['langs']
	&& array( 'es', 'fr' ) === $v151ArgsStr['langs']
	&& 200 === $v151ArrWork->get_status(),
	'v1.5.1 P2: parseClaimArgs() handles array lang/langs JSON params cleanly with zero PHP warnings'
);

// all_rejected consistency: /work/submit returns HTTP 422 + ok=false + error=all_rejected (matching compactPush).
$mockDb->queue = array(
	array( 'id' => 81512, 'post_id' => $v151LockPid, 'lang' => 'fr', 'reason' => 'modified', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-15 06:10:00' ),
);
$v151RejPkg  = Rest::getWork( new WP_REST_Request( array(), array( 'lang' => 'fr', 'include_js' => '0' ) ) )->get_data();
$v151RejSid  = (string) ( $v151RejPkg['items'][0]['id'] ?? '' );
$v151RejResp = Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v151RejPkg['pkg'], 't' => array( $v151RejSid => array( 'es' => 'Wrong lang' ) ) ) ) );
$v151RejData = $v151RejResp->get_data();
evot_assert(
	422 === $v151RejResp->get_status()
	&& false === ( $v151RejData['ok'] ?? true )
	&& 'all_rejected' === ( $v151RejData['error'] ?? '' ),
	'v1.5.1 P2: POST /work/submit returns HTTP 422 + ok=false + error=all_rejected when all entries are rejected'
);
$v151CpRej = Rest::postPush( new WP_REST_Request( array( 'post_id' => $v151LockPid, 'format' => 'compact', 't' => array( 'deadbeef' => array( 'fr' => 'Nope' ) ) ) ) );
evot_assert(
	422 === $v151CpRej->get_status()
	&& false === ( $v151CpRej->get_data()['ok'] ?? true )
	&& 'all_rejected' === ( $v151CpRej->get_data()['error'] ?? '' ),
	'v1.5.1 P2: compact POST /push also returns HTTP 422 + ok=false + error=all_rejected consistently'
);

// ---------------------------------------------------------------------------------------------
// Restore shared test globals cleanly.
// ---------------------------------------------------------------------------------------------
$GLOBALS['_evot_mock_options']      = $v151PrevOptions;
$GLOBALS['_evot_mock_post_objects'] = $v151PrevPosts;
$GLOBALS['_evot_mock_post_meta']    = $v151PrevMeta;
$GLOBALS['_evot_mock_http_body']    = $v151PrevHttp;
$mockDb->segments                   = array();
$mockDb->queue                      = array();
$mockDb->postsMap                   = array();
if ( null !== $v151PrevWpdb ) {
	$GLOBALS['wpdb'] = $v151PrevWpdb;
} else {
	unset( $GLOBALS['wpdb'] );
}
