<?php
/**
 * v1.5.0 `api` worker tests: C6 DomExtractor segment index + fetch helpers, C7 compact Mode A protocol
 * (`/work`, `/work/submit`, `format=compact` on `/batches` and `/push`) and C4 Admin inputs.
 *
 * Included from tests/run-tests.php (shares `evot_assert()`, `$mockDb` and the WP shims defined there).
 */

declare(strict_types=1);

require_once EVOT_DIR . 'includes/WorkPackages.php';

use EvolutionTranslate\BundleStore;
use EvolutionTranslate\DomExtractor;
use EvolutionTranslate\Options;
use EvolutionTranslate\Rest;
use EvolutionTranslate\WorkPackages;

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( string $k ): bool {
		unset( $GLOBALS['_evot_mock_options'][ $k ] );
		return true;
	}
}

/**
 * Letter-only unique token (no digits, so TM skeleton substitution never auto-fills test strings).
 */
function evot_v150_word( int $i ): string {
	$w = '';
	do {
		$w  = chr( 97 + ( $i % 26 ) ) . $w;
		$i  = intdiv( $i, 26 ) - 1;
	} while ( $i >= 0 );
	return 'q' . $w;
}

/**
 * Seed translations for `$hashToSource` into `$langs` (status 2) and recompile global snapshots.
 *
 * @param array<string,string> $hashToSource Hash => source.
 * @param array<int,string>    $langs        Languages.
 */
function evot_v150_seed( array $hashToSource, array $langs, int $postId ): void {
	foreach ( $langs as $lc ) {
		$items = array();
		foreach ( $hashToSource as $h => $src ) {
			$items[] = array( 'seg_hash' => $h, 'source' => $src, 'translated' => strtoupper( $lc ) . ' ' . $src, 'ctx' => 'body' );
		}
		BundleStore::saveSegments( $lc, $items, $postId, 2, true, false );
		BundleStore::compileSnapshot( $lc, 0 );
	}
}

function evot_v150_queue_status( $db, int $pid, string $lang ): string {
	foreach ( $db->queue as $r ) {
		if ( (int) $r['post_id'] === $pid && $r['lang'] === $lang ) {
			return (string) $r['status'];
		}
	}
	return '';
}

// ---------------------------------------------------------------------------------------------
// Isolated state.
// ---------------------------------------------------------------------------------------------
$GLOBALS['wpdb']   = $mockDb;
$mockDb->segments  = array();
$mockDb->queue     = array();
$mockDb->postsMap  = array();
$v150PrevLangs     = Options::get( 'target_langs', array() );
$v150PrevProt      = Options::get( 'protected_terms', '' );
Options::patch( array( 'target_langs' => array( 'es', 'fr' ), 'protected_terms' => '', 'indexation_gate_pct' => 95 ) );
delete_transient( 'evot_loopback_down' );
BundleStore::compileSnapshot( 'es', 0 );
BundleStore::compileSnapshot( 'fr', 0 );

// ---------------------------------------------------------------------------------------------
// C6: segment index persistence, coverageFromIndex, buildFetchRequest, acceptFetchedHtml.
// ---------------------------------------------------------------------------------------------
$v150Pid   = 7701;
$v150Paras = array();
for ( $i = 0; $i < 262; $i++ ) {
	$v150Paras[] = 'Handcrafted walnut sideboard detail ' . evot_v150_word( $i );
}
$v150Html262 = '<!doctype html><html><body><p>' . implode( '</p><p>', $v150Paras ) . '</p></body></html>';
$GLOBALS['_evot_mock_http_body'] = $v150Html262;
unset( $GLOBALS['_evot_mock_post_meta'][ $v150Pid ] );

$v150B = DomExtractor::extractBundle( $v150Pid, '', array( 'es', 'fr' ), '', false );
$v150Index = DomExtractor::loadSegIndex( $v150Pid );
evot_assert( ! empty( $v150B['fetch_ok'] ) && 262 === count( $v150Index ), 'v1.5.0 C6 extractBundle stores compact _evot_seg_index on fetch_ok (262 segments)' );
$v150First = reset( $v150Index );
evot_assert( is_array( $v150First ) && 'body' === $v150First[0] && 0 === strpos( (string) $v150First[1], 'Handcrafted walnut' ), 'v1.5.0 C6 index rows are compact [ctx, source]' );
evot_assert( '' !== (string) get_post_meta( $v150Pid, '_evot_seg_index_at', true ), 'v1.5.0 C6 index freshness stamp _evot_seg_index_at written' );

DomExtractor::extractBundle( $v150Pid, '', array( 'es' ), '<!doctype html><html><body><p>Only a local fragment here</p></body></html>', false );
evot_assert( 262 === count( DomExtractor::loadSegIndex( $v150Pid ) ), 'v1.5.0 C6 raw/local HTML never overwrites the full-page index unless store_index=true' );

evot_assert( null === DomExtractor::coverageFromIndex( 7799, 'es' ), 'v1.5.0 C6 coverageFromIndex returns null for never-indexed posts' );
$v150Cov0 = DomExtractor::coverageFromIndex( $v150Pid, 'es' );
evot_assert( is_array( $v150Cov0 ) && 262 === $v150Cov0['total'] && 0 === $v150Cov0['translated'] && 0.0 === (float) $v150Cov0['pct'], 'v1.5.0 C6 coverageFromIndex reports 0% before translation' );

$v150HashSrc = array();
foreach ( $v150Index as $h => $row ) {
	$v150HashSrc[ $h ] = (string) $row[1];
}
evot_v150_seed( $v150HashSrc, array( 'es', 'fr' ), $v150Pid );
$v150Cov1 = DomExtractor::coverageFromIndex( $v150Pid, 'es' );
evot_assert( is_array( $v150Cov1 ) && 100.0 === (float) $v150Cov1['pct'] && 0 === $v150Cov1['dirty'], 'v1.5.0 C6 coverageFromIndex reaches 100% from index + render map (no refetch)' );
$v150Upd = DomExtractor::updateCoverageFromIndex( $v150Pid, array( 'fr' ) );
evot_assert( 100.0 === (float) ( $v150Upd['fr']['pct'] ?? 0 ) && 100.0 === BundleStore::getCoverage( 'fr', $v150Pid ), 'v1.5.0 C6 updateCoverageFromIndex persists coverage.php without fetching' );

$v150Req = DomExtractor::buildFetchRequest( $v150Pid );
$v150LastTier = end( $v150Req['tiers'] );
evot_assert(
	true === $v150Req['ok'] && ! empty( $v150Req['tiers'] ) && 'public' === $v150LastTier['source']
	&& false !== strpos( (string) $v150LastTier['url'], 'noevot=1' ) && false !== strpos( (string) $v150LastTier['url'], 'post-7701' ),
	'v1.5.0 C6 buildFetchRequest returns ordered tiers ending with the public noevot URL'
);
evot_assert(
	'loopback' !== $v150Req['tiers'][0]['source'] || ( 'example.com' === ( $v150Req['tiers'][0]['headers']['Host'] ?? '' ) && 0 === strpos( (string) $v150Req['tiers'][0]['url'], 'http://127.0.0.1/' ) && 3 === $v150Req['tiers'][0]['connect_timeout'] ),
	'v1.5.0 C6 loopback tier mirrors internal fetcher (127.0.0.1 + Host header + 3s connect timeout)'
);
evot_assert( in_array( 'User-Agent: EvolutionTranslate-Extractor/' . EVOT_VERSION, (array) $v150Req['curl_headers'], true ), 'v1.5.0 C6 buildFetchRequest exposes curl_headers for curl_multi' );
$v150Acc = DomExtractor::acceptFetchedHtml( $v150Pid, 'http://127.0.0.1/post-7701/?noec=1&noevot=1', 200, $v150Html262 );
evot_assert( true === $v150Acc['ok'] && 'loopback' === $v150Acc['source'] && $v150Html262 === $v150Acc['html'], 'v1.5.0 C6 acceptFetchedHtml accepts a verified loopback body' );
$v150Acc404 = DomExtractor::acceptFetchedHtml( $v150Pid, 'https://example.com/post-7701/?noec=1&noevot=1', 404, $v150Html262 );
evot_assert( false === $v150Acc404['ok'] && false !== strpos( $v150Acc404['error'], 'public: HTTP 404' ), 'v1.5.0 C6 acceptFetchedHtml rejects non-200 responses' );
$v150AccWrong = DomExtractor::acceptFetchedHtml( $v150Pid, 'https://example.com/post-7701/', 200, '<!doctype html><html><body class="page page-id-999"><p>Other page</p></body></html>' );
evot_assert( false === $v150AccWrong['ok'] && false !== strpos( $v150AccWrong['error'], 'identity mismatch' ), 'v1.5.0 C6 acceptFetchedHtml keeps identity verification (wrong post id rejected)' );
$v150AccOff = DomExtractor::acceptFetchedHtml( $v150Pid, 'https://evil.example.net/post-7701/', 200, $v150Html262 );
evot_assert( false === $v150AccOff['ok'], 'v1.5.0 C6 acceptFetchedHtml blocks off-origin URLs' );

// ---------------------------------------------------------------------------------------------
// C7 format=compact on GET /batches: 262 segments, 0 dirty => tiny; N dirty => exactly N items.
// ---------------------------------------------------------------------------------------------
$v150Legacy      = Rest::getBatches( new WP_REST_Request( array(), array( 'post_id' => $v150Pid, 'lang' => 'all' ) ) );
$v150LegacyData  = $v150Legacy->get_data();
$v150LegacyBytes = strlen( (string) json_encode( $v150LegacyData ) );
$v150Compact     = Rest::getBatches( new WP_REST_Request( array(), array( 'post_id' => $v150Pid, 'lang' => 'all', 'format' => 'compact' ) ) );
$v150CompactData = $v150Compact->get_data();
$v150CompactJson = (string) json_encode( $v150CompactData );
evot_assert( isset( $v150LegacyData['bundles'][0]['segments'] ) && 262 === count( $v150LegacyData['bundles'][0]['segments'] ) && isset( $v150LegacyData['prompt_rules']['es'] ), 'v1.5.0 back-compat: legacy GET /batches still returns full bundles + per-lang prompt_rules' );
evot_assert(
	'compact' === ( $v150CompactData['format'] ?? '' ) && 0 === (int) ( $v150CompactData['pages'][0]['dirty'] ?? -1 ) && 262 === (int) ( $v150CompactData['pages'][0]['total'] ?? 0 )
	&& ! isset( $v150CompactData['pages'][0]['items'] ) && ! isset( $v150CompactData['rules'] ),
	'v1.5.0 compact /batches with 0 dirty returns no items and no rules'
);
evot_assert( $v150LegacyBytes > 20000 && strlen( $v150CompactJson ) < 300 && strlen( $v150CompactJson ) * 50 < $v150LegacyBytes, 'v1.5.0 token diet: 262-seg/0-dirty compact response is < 300 bytes and < 2% of legacy (' . strlen( $v150CompactJson ) . ' vs ' . $v150LegacyBytes . ' bytes)' );

$v150NewParas = array(
	'Order <strong>samples</strong> before the season closes',
	'Velvet cushion covers ship flat',
	'Ask about matching ottomans',
	'Showroom visits by appointment',
	'Our finishing room uses natural oils',
	'Every frame is kiln dried',
	'Delivery crates are reusable',
);
$v150HtmlDirty = str_replace( '</body>', '<p>' . implode( '</p><p>', $v150NewParas ) . '</p></body>', $v150Html262 );
$GLOBALS['_evot_mock_http_body'] = $v150HtmlDirty;
$v150CompactD  = Rest::getBatches( new WP_REST_Request( array(), array( 'post_id' => $v150Pid, 'lang' => 'all', 'format' => 'compact' ) ) )->get_data();
$v150DItems    = (array) ( $v150CompactD['pages'][0]['items'] ?? array() );
$v150IdsOk     = true;
foreach ( $v150DItems as $di ) {
	if ( 8 !== strlen( (string) $di['id'] ) || isset( $di['l'] ) || ! isset( $di['s'] ) || isset( $di['seg_hash'] ) ) {
		$v150IdsOk = false;
	}
}
evot_assert( 7 === count( $v150DItems ) && 7 === (int) $v150CompactD['pages'][0]['dirty'] && $v150IdsOk, 'v1.5.0 compact /batches with N=7 dirty lists exactly 7 items with 8-char ids (no hashes, l omitted when all langs missing)' );
evot_assert( is_string( $v150CompactD['rules'] ?? null ) && '' !== $v150CompactD['rules'] && 1 === substr_count( $v150CompactJson . (string) json_encode( $v150CompactD ), '"rules"' ), 'v1.5.0 compact /batches emits rules once (string, not per-language map)' );
evot_assert( 269 === count( DomExtractor::loadSegIndex( $v150Pid ) ), 'v1.5.0 compact /batches refreshes _evot_seg_index for later short-id resolution' );

// ---------------------------------------------------------------------------------------------
// C7 compact POST /push resolves short ids via _evot_seg_index (no refetch, integrity enforced).
// ---------------------------------------------------------------------------------------------
$mockDb->postsMap[ $v150Pid ] = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Sideboards' );
$mockDb->queue[] = array( 'id' => 77001, 'post_id' => $v150Pid, 'lang' => 'es', 'reason' => 'modified', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-09 01:00:00' );
$mockDb->queue[] = array( 'id' => 77002, 'post_id' => $v150Pid, 'lang' => 'fr', 'reason' => 'modified', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-09 01:00:00' );
$v150PushT   = array();
$v150PlaceId = '';
foreach ( $v150DItems as $di ) {
	if ( false !== strpos( (string) $di['s'], '<b1>' ) ) {
		$v150PlaceId = (string) $di['id'];
		$v150PushT[ $di['id'] ] = array( 'es' => 'Pida muestras antes de que cierre la temporada', 'fr' => 'Commandez des <b1>échantillons</b1> avant la fin de saison' );
	} else {
		$v150PushT[ $di['id'] ] = array( 'es' => 'ES · ' . $di['s'], 'fr' => 'FR · ' . $di['s'] );
	}
}
$GLOBALS['_evot_mock_get_count'] = 0;
$v150PushResp = Rest::postPush( new WP_REST_Request( array( 'post_id' => $v150Pid, 'format' => 'compact', 't' => $v150PushT ) ) );
$v150PushData = $v150PushResp->get_data();
evot_assert( 0 === $GLOBALS['_evot_mock_get_count'], 'v1.5.0 compact /push recomputes coverage from the index without refetching the page' );
evot_assert( '' !== $v150PlaceId && false !== strpos( (string) ( $v150PushData['rejected'][ $v150PlaceId ]['es'] ?? '' ), 'missing_tag:b1' ), 'v1.5.0 compact /push rejects broken <b1> placeholders with a reason' );
evot_assert( 13 === (int) $v150PushData['accepted'] && 13 === (int) $v150PushData['saved'] && 100.0 === (float) ( $v150PushData['coverage']['fr'] ?? 0 ) && (float) ( $v150PushData['coverage']['es'] ?? 100 ) < 100.0, 'v1.5.0 compact /push saves valid items and reports per-lang coverage' );
evot_assert( 'done' === evot_v150_queue_status( $mockDb, $v150Pid, 'fr' ) && 'pending' === evot_v150_queue_status( $mockDb, $v150Pid, 'es' ), 'v1.5.0 compact /push marks only fully covered langs done (total>0 && dirty==0)' );
$v150PushFix = Rest::postPush( new WP_REST_Request( array( 'post_id' => $v150Pid, 'format' => 'compact', 't' => array( $v150PlaceId => array( 'es' => 'Pida <b1>muestras</b1> antes de que cierre la temporada' ) ) ) ) )->get_data();
evot_assert( 1 === (int) $v150PushFix['saved'] && 100.0 === (float) ( $v150PushFix['coverage']['es'] ?? 0 ) && 'done' === evot_v150_queue_status( $mockDb, $v150Pid, 'es' ) && 100.0 === BundleStore::getCoverage( 'es', $v150Pid ), 'v1.5.0 compact /push fix completes es coverage + queue row' );
$v150PushBad = Rest::postPush( new WP_REST_Request( array( 'post_id' => $v150Pid, 'format' => 'compact', 't' => array( 'ffffffff' => array( 'es' => 'x y' ) ) ) ) );
evot_assert( 422 === $v150PushBad->get_status() && 'unknown_id' === ( $v150PushBad->get_data()['rejected']['ffffffff'] ?? '' ), 'v1.5.0 compact /push reports unknown short ids' );
$v150PushQParam = Rest::postPush( new WP_REST_Request( array( 't' => array( $v150PlaceId => array( 'es' => 'Pida <b1>muestras</b1> hoy' ) ) ), array( 'format' => 'compact', 'post_id' => $v150Pid ) ) );
evot_assert( 200 === $v150PushQParam->get_status() && 1 === (int) ( $v150PushQParam->get_data()['saved'] ?? 0 ), 'v1.5.0 compact /push also accepts format=compact and post_id as query params' );
// Finding #4: compactPush(status=1, force_overwrite=false) must NOT overwrite a locked status=2 segment.
$v150LockResp = Rest::postPush( new WP_REST_Request( array( 'post_id' => $v150Pid, 'format' => 'compact', 'status' => 1, 'force_overwrite' => false, 't' => array( $v150PlaceId => array( 'es' => 'Overwrite attempt <b1>blocked</b1>' ) ) ) ) );
$v150LockVal  = '';
foreach ( $mockDb->segments as $s ) {
	if ( 'es' === $s['lang'] && 0 === strncmp( $s['seg_hash'], $v150PlaceId, strlen( $v150PlaceId ) ) ) {
		$v150LockVal = (string) $s['translated_text'];
	}
}
evot_assert( 0 === (int) ( $v150LockResp->get_data()['saved'] ?? -1 ) && 'Pida <b1>muestras</b1> hoy' === $v150LockVal, 'v1.5.0 compact /push honors force_overwrite=false and protects status=2 locks against status=1 writes' );
// Finding #5: non-string JSON values (bool/int) are rejected instead of coerced.
$v150NonStr = Rest::postPush( new WP_REST_Request( array( 'post_id' => $v150Pid, 'format' => 'compact', 't' => array( $v150PlaceId => array( 'es' => true, 'fr' => 123 ) ) ) ) );
evot_assert(
	422 === $v150NonStr->get_status()
	&& 'expected_string' === ( $v150NonStr->get_data()['rejected'][ $v150PlaceId ]['es'] ?? '' )
	&& 'expected_string' === ( $v150NonStr->get_data()['rejected'][ $v150PlaceId ]['fr'] ?? '' ),
	'v1.5.0 rejectReason rejects non-string JSON values (boolean/int) with expected_string'
);
$v150LegacyPush = Rest::postPush(
	new WP_REST_Request(
		array(
			'lang'     => 'es',
			'post_id'  => $v150Pid,
			'raw_html' => $v150HtmlDirty,
			'segments' => array( array( 'source' => 'Velvet cushion covers ship flat', 'translated' => 'Las fundas de cojín de terciopelo se envían planas', 'ctx' => 'body' ) ),
		)
	)
)->get_data();
evot_assert( true === $v150LegacyPush['ok'] && 1 === (int) $v150LegacyPush['total_saved'] && isset( $v150LegacyPush['results'][0]['coverage'] ), 'v1.5.0 back-compat: legacy POST /push segments format still works' );
unset( $GLOBALS['_evot_mock_get_count'] );

// ---------------------------------------------------------------------------------------------
// C7 /work: cross-page dedupe, lease disjointness, submit by short id, rejection, coverage from index.
// ---------------------------------------------------------------------------------------------
$v150Header = 'Free design consultation for trade buyers';
$v150Footer = 'Visit our showroom in the furniture district';
$v150Pages  = array(
	7711 => array( 'Ask our <b1>design team</b1> today', 'Solid oak dining chairs' ),
	7712 => array( 'Linen sofa slipcovers', 'Marble coffee tables' ),
	7713 => array( 'Rattan lounge chairs', 'Brass floor lamps' ),
);
foreach ( $v150Pages as $pid => $uniq ) {
	$idx = array(
		BundleStore::hash( $v150Header ) => array( 'body', $v150Header ),
		BundleStore::hash( $uniq[0] )    => array( false !== strpos( $uniq[0], '<b1>' ) ? 'block' : 'body', $uniq[0] ),
		BundleStore::hash( $uniq[1] )    => array( 'body', $uniq[1] ),
		BundleStore::hash( $v150Footer ) => array( 'body', $v150Footer ),
	);
	$GLOBALS['_evot_mock_post_meta'][ $pid ]['_evot_seg_index']    = $idx;
	$GLOBALS['_evot_mock_post_meta'][ $pid ]['_evot_seg_index_at'] = '2026-12-09 01:00:05';
	$mockDb->postsMap[ $pid ] = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Page ' . $pid );
	foreach ( array( 'es', 'fr' ) as $lc ) {
		$mockDb->queue[] = array( 'id' => $pid * 10 + ( 'es' === $lc ? 1 : 2 ), 'post_id' => $pid, 'lang' => $lc, 'reason' => 'modified', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-09 01:00:00' );
	}
}

$v150Claim = static function ( array $params ): array {
	return Rest::getWork( new WP_REST_Request( array(), array_merge( array( 'lang' => 'all', 'include_js' => '0' ), $params ) ) )->get_data();
};

$GLOBALS['_evot_mock_get_count'] = 0;
$v150Peek = $v150Claim( array( 'lease' => '0' ) );
$v150PeekSrc = array_map( static function ( $it ) { return $it['s']; }, (array) ( $v150Peek['items'] ?? array() ) );
evot_assert( 0 === $GLOBALS['_evot_mock_get_count'], 'v1.5.0 /work reuses fresh _evot_seg_index (newer than queue row) without fetching pages' );
evot_assert( 8 === count( $v150PeekSrc ) && 1 === count( array_keys( $v150PeekSrc, $v150Header, true ) ) && 1 === count( array_keys( $v150PeekSrc, $v150Footer, true ) ), 'v1.5.0 /work dedupes shared header/footer strings across 3 pages (8 unique items)' );
evot_assert( is_string( $v150Peek['rules'] ?? null ) && array( 'es', 'fr' ) === $v150Peek['langs'] && 3 === (int) $v150Peek['remaining_posts'] && ! isset( $v150Peek['items'][0]['l'] ), 'v1.5.0 /work returns rules once, package langs and remaining_posts; l omitted when all langs missing' );

$v150A = $v150Claim( array( 'max_items' => '5' ) );
$v150B2 = $v150Claim( array() );
$v150C = $v150Claim( array() );
$v150ASrc = array_map( static function ( $it ) { return $it['s']; }, (array) $v150A['items'] );
$v150BSrc = array_map( static function ( $it ) { return $it['s']; }, (array) $v150B2['items'] );
evot_assert( 5 === count( $v150ASrc ) && 3 === count( $v150BSrc ) && array() === array_intersect( $v150ASrc, $v150BSrc ) && 8 === count( array_unique( array_merge( $v150ASrc, $v150BSrc ) ) ), 'v1.5.0 /work leases: two concurrent claims receive disjoint item sets covering all 8 items' );
evot_assert( ! empty( $v150A['more'] ) && $v150A['pkg'] !== $v150B2['pkg'] && 600 === (int) $v150A['lease_s'] && 1 === preg_match( '/^[a-f0-9]{32}$/', (string) $v150A['pkg'] ), 'v1.5.0 /work flags more=true when capped and issues distinct 128-bit (32-hex) package ids with 600s lease' );
evot_assert( array() === $v150C['items'] && 'leased' === ( $v150C['reason'] ?? '' ) && 3 === (int) $v150C['remaining_posts'], 'v1.5.0 /work third claim gets nothing while leases are active (reason=leased)' );

$v150Translate = static function ( array $pkgData, array $overrides = array() ): array {
	$t = array();
	foreach ( (array) $pkgData['items'] as $it ) {
		$langs = isset( $it['l'] ) ? $it['l'] : $pkgData['langs'];
		foreach ( $langs as $lc ) {
			$t[ $it['id'] ][ $lc ] = $overrides[ $it['s'] ][ $lc ] ?? ( strtoupper( $lc ) . ' » ' . $it['s'] );
		}
	}
	return $t;
};
$v150PlaceSrc = 'Ask our <b1>design team</b1> today';
evot_assert( in_array( $v150PlaceSrc, $v150ASrc, true ), 'v1.5.0 /work package A contains the placeholder segment from the first queued page' );
$v150SubA = Rest::postWorkSubmit(
	new WP_REST_Request(
		array(
			'pkg' => $v150A['pkg'],
			't'   => $v150Translate( $v150A, array( $v150PlaceSrc => array( 'es' => 'Pregunte hoy a nuestro equipo de diseño', 'fr' => 'Contactez notre <b1>équipe design</b1> dès aujourd’hui' ) ) ),
		)
	)
)->get_data();
$v150PlaceSid = '';
foreach ( $v150A['items'] as $it ) {
	if ( $v150PlaceSrc === $it['s'] ) {
		$v150PlaceSid = $it['id'];
	}
}
evot_assert( 9 === (int) $v150SubA['accepted'] && 1 === (int) ( $v150SubA['left'] ?? 0 ) && false !== strpos( (string) ( $v150SubA['rejected'][ $v150PlaceSid ]['es'] ?? '' ), 'missing_tag:b1' ), 'v1.5.0 /work/submit resolves short ids, rejects broken <b1> output and keeps it leased for retry' );
$v150SegSaved = false;
foreach ( $mockDb->segments as $s ) {
	if ( 'fr' === $s['lang'] && BundleStore::hash( $v150Header ) === $s['seg_hash'] && 2 === (int) $s['status'] && $v150Header === $s['source_text'] ) {
		$v150SegSaved = true;
	}
}
evot_assert( $v150SegSaved, 'v1.5.0 /work/submit persists status=2 rows with server-side source/ctx (no echo from the agent)' );
$v150NoBroken = true;
foreach ( $mockDb->segments as $s ) {
	if ( 'es' === $s['lang'] && BundleStore::hash( $v150PlaceSrc ) === $s['seg_hash'] ) {
		$v150NoBroken = false;
	}
}
evot_assert( $v150NoBroken, 'v1.5.0 /work/submit never persists the rejected broken-placeholder translation' );

$GLOBALS['_evot_mock_get_count'] = 0;
$v150SubB = Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v150B2['pkg'], 't' => $v150Translate( $v150B2 ) ) ) )->get_data();
evot_assert( 6 === (int) $v150SubB['accepted'] && ! isset( $v150SubB['rejected'] ) && ! isset( $v150SubB['left'] ) && 0 === $GLOBALS['_evot_mock_get_count'], 'v1.5.0 /work/submit package B accepted fully with zero page refetches' );
evot_assert(
	100.0 === BundleStore::getCoverage( 'es', 7712 ) && 100.0 === BundleStore::getCoverage( 'fr', 7713 ) && 100.0 === BundleStore::getCoverage( 'fr', 7711 ) && BundleStore::getCoverage( 'es', 7711 ) < 100.0,
	'v1.5.0 /work/submit recomputes coverage for every affected page from _evot_seg_index'
);
evot_assert(
	'done' === evot_v150_queue_status( $mockDb, 7712, 'es' ) && 'done' === evot_v150_queue_status( $mockDb, 7713, 'fr' ) && 'done' === evot_v150_queue_status( $mockDb, 7711, 'fr' ) && 'pending' === evot_v150_queue_status( $mockDb, 7711, 'es' ),
	'v1.5.0 /work/submit marks queue rows done only when total>0 && dirty==0'
);
$v150Wrong = Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v150A['pkg'], 't' => array( $v150PlaceSid => array( 'fr' => 'Déjà traduit <b1>x</b1>' ) ) ) ) )->get_data();
evot_assert( 'lang_not_requested' === ( $v150Wrong['rejected'][ $v150PlaceSid ]['fr'] ?? '' ) && 'all_rejected' === ( $v150Wrong['error'] ?? '' ), 'v1.5.0 /work/submit refuses languages that were not requested for an item' );
$v150Fix = Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v150A['pkg'], 't' => array( $v150PlaceSid => array( 'es' => 'Pregunte hoy a nuestro <b1>equipo de diseño</b1>' ) ) ) ) )->get_data();
evot_assert( 1 === (int) $v150Fix['accepted'] && ! isset( $v150Fix['left'] ) && 100.0 === BundleStore::getCoverage( 'es', 7711 ) && 'done' === evot_v150_queue_status( $mockDb, 7711, 'es' ) && 0 === (int) $v150Fix['remaining_posts'], 'v1.5.0 /work/submit retry of the rejected id completes the page and drains the queue' );
evot_assert( ! isset( $GLOBALS['_evot_mock_options'][ WorkPackages::LEASE_PREFIX . $v150A['pkg'] ] ) && ! isset( $GLOBALS['_evot_mock_options'][ WorkPackages::LEASE_PREFIX . $v150B2['pkg'] ] ), 'v1.5.0 fully submitted packages release their lease records' );
$v150Gone = Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v150A['pkg'], 't' => array( $v150PlaceSid => array( 'es' => 'x' ) ) ) ) );
evot_assert( 404 === $v150Gone->get_status() && 'unknown_or_expired_pkg' === ( $v150Gone->get_data()['error'] ?? '' ), 'v1.5.0 /work/submit returns 404 for released/unknown packages' );

$v150Empty = $v150Claim( array() );
evot_assert( '{"ok":true,"items":[],"remaining_posts":0}' === json_encode( $v150Empty ), 'v1.5.0 /work returns the tiny {"ok":true,"items":[],"remaining_posts":0} body when nothing is left' );
unset( $GLOBALS['_evot_mock_get_count'] );

// POST /work (JSON body) + non-translatable token verbatim autofill (status=1, integrity-checked, omitted from items).
$v150TokPid   = 7718;
$v150TokSku   = 'M2059-XL';
$v150TokLong  = str_repeat( '1234567890', 7 ); // 70-char numeric token in title ctx fails validateIntegrity (title>65).
$v150TokTxt   = 'Hand-stitched leather headboard';
$GLOBALS['_evot_mock_post_meta'][ $v150TokPid ]['_evot_seg_index'] = array(
	BundleStore::hash( $v150TokSku )  => array( 'body', $v150TokSku ),
	BundleStore::hash( $v150TokLong ) => array( 'title', $v150TokLong ),
	BundleStore::hash( $v150TokTxt )  => array( 'body', $v150TokTxt ),
);
$GLOBALS['_evot_mock_post_meta'][ $v150TokPid ]['_evot_seg_index_at']     = '2026-12-09 01:00:05';
$GLOBALS['_evot_mock_post_meta'][ $v150TokPid ]['_evot_seg_index_source'] = 'loopback';
$mockDb->postsMap[ $v150TokPid ] = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Headboard' );
$mockDb->queue[] = array( 'id' => 77181, 'post_id' => $v150TokPid, 'lang' => 'es', 'reason' => 'modified', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-09 01:00:00' );
$v150PostWork = Rest::getWork( new WP_REST_Request( array( 'lang' => 'es', 'include_js' => 0, 'lease' => 0 ) ) )->get_data();
$v150SkuStatus = 0;
$v150PostWorkSrcs = array_map( static function ( $it ) { return $it['s']; }, (array) ( $v150PostWork['items'] ?? array() ) );
foreach ( $mockDb->segments as $s ) {
	if ( 'es' === $s['lang'] && BundleStore::hash( $v150TokSku ) === $s['seg_hash'] ) {
		$v150SkuStatus = (int) $s['status'];
	}
}
evot_assert(
	in_array( $v150TokTxt, $v150PostWorkSrcs, true ) && ! in_array( $v150TokSku, $v150PostWorkSrcs, true )
	&& in_array( $v150TokLong, $v150PostWorkSrcs, true )
	&& 1 === (int) ( $v150PostWork['autofilled'] ?? 0 ) && 1 === $v150SkuStatus,
	'v1.5.0 POST /work autofills valid non-translatable SKU tokens as status=1 while refusing verbatim autofill that fails validateIntegrity (title>65)'
);
$mockDb->queue = array();

// Expired leases stop blocking and are garbage-collected.
$GLOBALS['_evot_mock_options'][ WorkPackages::INDEX_OPT ] = array( 'deadbeefcafe' => array( 'exp' => time() - 10, 'purge_at' => time() - 5 ) );
$GLOBALS['_evot_mock_options'][ WorkPackages::LEASE_PREFIX . 'deadbeefcafe' ] = array( 'id' => 'deadbeefcafe', 'exp' => time() - 10, 'purge_at' => time() - 5, 'items' => array() );
$v150Claim( array() );
evot_assert( ! isset( $GLOBALS['_evot_mock_options'][ WorkPackages::LEASE_PREFIX . 'deadbeefcafe' ] ), 'v1.5.0 expired package records are garbage-collected on the next claim' );

// Short id collision handling + resolution.
$v150Ids = WorkPackages::shortIds( array( 'abcdef0123456789aaaaaaaaaaaaaaaaaaaaaaaa', 'abcdef0199999999bbbbbbbbbbbbbbbbbbbbbbbb', '1234567890abcdef1234567890abcdef12345678' ) );
evot_assert( 'abcdef0123' === $v150Ids['abcdef0123456789aaaaaaaaaaaaaaaaaaaaaaaa'] && 'abcdef0199' === $v150Ids['abcdef0199999999bbbbbbbbbbbbbbbbbbbbbbbb'] && '12345678' === $v150Ids['1234567890abcdef1234567890abcdef12345678'], 'v1.5.0 shortIds uses 8 hex chars and extends only colliding ids' );
evot_assert( '!ambiguous' === WorkPackages::resolveId( 'abcdef01', array_keys( $v150Ids ) ) && 'abcdef0123456789aaaaaaaaaaaaaaaaaaaaaaaa' === WorkPackages::resolveId( 'abcdef0123', array_keys( $v150Ids ) ), 'v1.5.0 resolveId detects ambiguous prefixes and resolves extended ids' );

// Scheduled pre-translation (C5) packages use local HTML, never write coverage.
$GLOBALS['_evot_mock_post_objects'][7721] = (object) array( 'ID' => 7721, 'post_status' => 'future', 'post_type' => 'post', 'post_title' => 'Spring collection preview', 'post_content' => '<p>Spring collection arrives soon</p>' );
$mockDb->postsMap[7721] = array( 'post_status' => 'publish', 'post_type' => 'post', 'post_title' => 'Spring collection preview' );
$mockDb->queue[] = array( 'id' => 77211, 'post_id' => 7721, 'lang' => 'es', 'reason' => 'scheduled_prefetch', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-09 01:00:00' );
$GLOBALS['_evot_mock_get_count'] = 0;
$v150Sched = $v150Claim( array( 'lease' => '0' ) );
$v150SchedSrc = array_map( static function ( $it ) { return $it['s']; }, (array) ( $v150Sched['items'] ?? array() ) );
evot_assert( in_array( 'Spring collection arrives soon', $v150SchedSrc, true ) && 0 === $GLOBALS['_evot_mock_get_count'] && array( 'es' ) === $v150Sched['langs'], 'v1.5.0 /work includes scheduled_prefetch posts via local render (no HTTP fetch)' );
$v150SchedSub = Rest::postWorkSubmit( new WP_REST_Request( array( 'pkg' => $v150Sched['pkg'], 't' => $v150Translate( $v150Sched ) ) ) )->get_data();
evot_assert( (int) $v150SchedSub['accepted'] >= 1 && 0.0 === BundleStore::getCoverage( 'es', 7721 ) && 'done' === evot_v150_queue_status( $mockDb, 7721, 'es' ), 'v1.5.0 scheduled_prefetch submit saves translations + drains queue but never writes coverage.php' );
evot_assert( 'local_scheduled' === DomExtractor::loadSegIndexSource( 7721 ), 'v1.5.0 scheduled_prefetch tags _evot_seg_index_source as local_scheduled' );

// Finding #2 regression: once scheduled post publishes, partial local_scheduled index must NEVER write coverage.php or skip full fetch.
$GLOBALS['_evot_mock_post_objects'][7721]->post_status = 'publish';
evot_assert( array() === DomExtractor::updateCoverageFromIndex( 7721, array( 'es' ) ) && 0.0 === BundleStore::getCoverage( 'es', 7721 ), 'v1.5.0 updateCoverageFromIndex refuses to write coverage.php from partial local_scheduled index' );
$mockDb->queue = array(
	array( 'id' => 77212, 'post_id' => 7721, 'lang' => 'es', 'reason' => 'publish', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-09 00:59:00' ),
);
$v150SchedShortId = substr( BundleStore::hash( 'Spring collection arrives soon' ), 0, 8 );
$v150PartialPush  = Rest::postPush( new WP_REST_Request( array( 'post_id' => 7721, 'format' => 'compact', 't' => array( $v150SchedShortId => array( 'es' => 'La colección de primavera llega pronto' ) ) ) ) )->get_data();
evot_assert( 1 === (int) $v150PartialPush['saved'] && 0.0 === BundleStore::getCoverage( 'es', 7721 ) && 'pending' === evot_v150_queue_status( $mockDb, 7721, 'es' ), 'v1.5.0 compact /push refuses to write coverage.php or mark published post done from a partial local_scheduled index' );

$GLOBALS['_evot_mock_http_body'] = '<!doctype html><html><body><h1>Spring collection preview</h1><p>Spring collection arrives soon</p><p>Extra published footer segment</p></body></html>';
$GLOBALS['_evot_mock_get_count'] = 0;
$v150PubAfterSched = $v150Claim( array( 'lease' => '0' ) );
$v150PubSrcs       = array_map( static function ( $it ) { return $it['s']; }, (array) ( $v150PubAfterSched['items'] ?? array() ) );
evot_assert(
	$GLOBALS['_evot_mock_get_count'] >= 1
	&& 'loopback' === DomExtractor::loadSegIndexSource( 7721 )
	&& in_array( 'Extra published footer segment', $v150PubSrcs, true ),
	'v1.5.0 /work never reuses partial local_scheduled index after publish; performs full fetch and upgrades index source'
);
unset( $GLOBALS['_evot_mock_get_count'], $GLOBALS['_evot_mock_post_objects'][7721] );
$mockDb->queue = array();

// Finding #7: claim() auto-completing an already-clean published post purges cache and runs onQueueDrained().
$v150CleanPid = 7722;
$GLOBALS['_evot_mock_post_meta'][ $v150CleanPid ]['_evot_seg_index']        = array( BundleStore::hash( $v150Header ) => array( 'body', $v150Header ) );
$GLOBALS['_evot_mock_post_meta'][ $v150CleanPid ]['_evot_seg_index_at']     = '2026-12-09 01:00:05';
$GLOBALS['_evot_mock_post_meta'][ $v150CleanPid ]['_evot_seg_index_source'] = 'loopback';
$mockDb->postsMap[ $v150CleanPid ] = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Already Clean' );
$mockDb->queue = array(
	array( 'id' => 77221, 'post_id' => $v150CleanPid, 'lang' => 'es', 'reason' => 'modified', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-09 01:00:00' ),
);
$GLOBALS['_evot_mock_options'][ \EvolutionTranslate\Notifier::STATE_OPT ] = array( 'last_sent_hash' => 'prev-digest-hash' );
WPSEO_Sitemaps_Cache::$calls = array();
$v150CleanClaim = $v150Claim( array( 'lang' => 'es', 'lease' => '0' ) );
$v150NotifyAfter = \EvolutionTranslate\Notifier::getState();
evot_assert(
	'done' === evot_v150_queue_status( $mockDb, $v150CleanPid, 'es' )
	&& 100.0 === BundleStore::getCoverage( 'es', $v150CleanPid )
	&& in_array( 'invalidate_post:' . $v150CleanPid, WPSEO_Sitemaps_Cache::$calls, true )
	&& '' === (string) ( $v150NotifyAfter['last_sent_hash'] ?? 'x' )
	&& 0 === (int) ( $v150CleanClaim['remaining_posts'] ?? -1 ),
	'v1.5.0 /work auto-completing a clean post updates coverage, purges post cache, marks queue done, and triggers onQueueDrained()'
);
// Finding #6: activeLeasedPairs invalidates options object cache before reading lease records.
$v150WpSrc = (string) file_get_contents( EVOT_DIR . 'includes/WorkPackages.php' );
evot_assert( 3 <= substr_count( $v150WpSrc, "wp_cache_delete(" ), 'v1.5.0 WorkPackages invalidates options object cache in loadIndex, loadRecord, and activeLeasedPairs' );

// Routes & Admin (C4 inputs + /work takeover prompt).
$v150RestSrc  = (string) file_get_contents( EVOT_DIR . 'includes/Rest.php' );
evot_assert( false !== strpos( $v150RestSrc, "'/work'" ) && false !== strpos( $v150RestSrc, "'/work/submit'" ) && 2 <= substr_count( $v150RestSrc, "'callback'            => array( __CLASS__, 'getWork' )" ), 'v1.5.0 /work (GET+POST) and /work/submit routes registered' );
preg_match_all( "#'/work(?:/submit)?',\s*array\((.*?)\n\t\t\);#s", $v150RestSrc, $v150RouteM );
$v150AuthOk = ! empty( $v150RouteM[1] );
foreach ( $v150RouteM[1] as $rb ) {
	if ( substr_count( $rb, "'permission_callback' => \$auth" ) < substr_count( $rb, "'methods'" ) ) {
		$v150AuthOk = false;
	}
}
evot_assert( $v150AuthOk, 'v1.5.0 every /work method uses the 5-layer checkAuth permission callback' );
$v150AdminSrc = (string) file_get_contents( EVOT_DIR . 'includes/Admin.php' );
$v150C4Ok     = true;
foreach ( array( 'pipeline_pages', 'fetch_concurrency', 'llm_concurrency', 'multi_lang_requests', 'prefetch_scheduled', 'tick_time_budget' ) as $c4 ) {
	if ( false === strpos( $v150AdminSrc, '[' . $c4 . ']' ) ) {
		$v150C4Ok = false;
	}
}
evot_assert( $v150C4Ok, 'v1.5.0 Admin Tab 5 exposes all six C4 pipeline inputs' );
evot_assert( false !== strpos( $v150AdminSrc, 'value="multi_lang_requests"' ) && false !== strpos( $v150AdminSrc, 'value="prefetch_scheduled"' ), 'v1.5.0 Admin keeps _evot_tab_fields hidden list in sync with the new checkboxes' );
evot_assert( false !== strpos( $v150AdminSrc, '/work?lang=all' ) && false !== strpos( $v150AdminSrc, '/work/submit' ) && false !== strpos( $v150AdminSrc, 'format=compact' ), 'v1.5.0 Admin takeover prompts use /queue/pending -> /work -> /work/submit with compact fallback' );

// Restore shared state for subsequent suites.
Options::patch( array( 'target_langs' => $v150PrevLangs, 'protected_terms' => $v150PrevProt ) );
$mockDb->segments = array();
$mockDb->queue    = array();
unset( $GLOBALS['wpdb'] );
