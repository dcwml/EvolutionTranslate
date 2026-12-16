<?php
/**
 * v1.5.2 regression tests:
 *  - 301/302 redirected legacy posts recognized as `source = 'redirected'` (not `fetch_failed_count`)
 *  - Transparent queue & audit breakdown (`post_modified`, `min_coverage`, `dirty_by_ctx`, `change_summary`)
 *  - Admin Dashboard rendering of pending queue transparency card & neutral redirected summary
 */

use EvolutionTranslate\BundleStore;
use EvolutionTranslate\DomExtractor;
use EvolutionTranslate\QueueWorker;
use EvolutionTranslate\UpgradeAuditor;

// 1. DomExtractor::isDifferentRedirectTarget()
evot_assert(
	false === DomExtractor::isDifferentRedirectTarget( 'https://example.com/guide/', 'https://example.com/guide/' ),
	'v1.5.2 isDifferentRedirectTarget ignores identical URL'
);
evot_assert(
	false === DomExtractor::isDifferentRedirectTarget( 'http://example.com/guide', 'https://www.example.com/guide/' ),
	'v1.5.2 isDifferentRedirectTarget ignores http->https, www, and trailing-slash canonicalization'
);
evot_assert(
	true === DomExtractor::isDifferentRedirectTarget( 'https://example.com/old-slug/', 'https://example.com/new-pillar-slug/' ),
	'v1.5.2 isDifferentRedirectTarget flags redirect to different same-host path'
);
evot_assert(
	true === DomExtractor::isDifferentRedirectTarget( 'https://example.com/old-slug/', '/new-pillar-slug/' ),
	'v1.5.2 isDifferentRedirectTarget flags relative redirect to different path'
);
evot_assert(
	true === DomExtractor::isDifferentRedirectTarget( 'https://example.com/old-slug/', 'https://other-domain.net/old-slug/' ),
	'v1.5.2 isDifferentRedirectTarget flags redirect to external host'
);

// 2. DomExtractor::fetchSourceHtmlDetailed() classifies loopback 301 + public identity-mismatch as `redirected`
$prevMockHttp = $GLOBALS['_evot_mock_http_cb'] ?? null;
$prevMockBody = $GLOBALS['_evot_mock_http_body'] ?? null;
if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	function wp_remote_retrieve_header( $response, string $header ) {
		if ( ! is_array( $response ) || empty( $response['headers'] ) || ! is_array( $response['headers'] ) ) {
			return '';
		}
		$lk = strtolower( $header );
		foreach ( $response['headers'] as $k => $v ) {
			if ( strtolower( (string) $k ) === $lk ) {
				return $v;
			}
		}
		return '';
	}
}
$GLOBALS['_evot_mock_http_body'] = '';
$GLOBALS['_evot_mock_http_cb']   = static function ( string $url, array $args ): array {
	if ( false !== strpos( $url, '127.0.0.1' ) ) {
		return array(
			'code'    => 301,
			'headers' => array( 'location' => 'https://example.com/pillar-guide/' ),
			'body'    => '',
		);
	}
	// Public tier followed 301 to a different page -> triggers identity mismatch.
	return array(
		'code'    => 200,
		'headers' => array(),
		'body'    => '<!doctype html><html><head><link rel="canonical" href="https://example.com/pillar-guide/"></head><body class="single postid-9999"><h1>Pillar Guide</h1></body></html>',
	);
};
if ( function_exists( 'delete_transient' ) ) {
	delete_transient( 'evot_loopback_down' );
}
$redirDet = DomExtractor::fetchSourceHtmlDetailed( 'https://example.com/old-legacy-article/', 7701 );
evot_assert(
	false === $redirDet['ok']
	&& 'redirected' === (string) ( $redirDet['source'] ?? '' )
	&& 301 === (int) ( $redirDet['http_code'] ?? 0 )
	&& 'https://example.com/pillar-guide/' === (string) ( $redirDet['redirect_target'] ?? '' ),
	'v1.5.2 fetchSourceHtmlDetailed classifies loopback 301 + public mismatch as source=redirected with redirect_target'
);

// 3. UpgradeAuditor::runTick() records 301 page under redirected_count (NOT fetch_failed_count!)
$prevAuditOpt = get_option( UpgradeAuditor::STATE_OPT, array() );
update_option(
	UpgradeAuditor::STATE_OPT,
	array(
		'status'                 => 'running',
		'mode'                   => 'manual',
		'full_site'              => false,
		'from_version'           => '1.5.1',
		'to_version'             => EVOT_VERSION,
		'cursor'                 => 0,
		'total_targets'          => 1,
		'scanned'                => 0,
		'queue_ids'              => array( 7701 ),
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
		'notify_on_complete'     => false,
		'started_at'             => time(),
		'finished_at'            => 0,
		'resolved_at'            => 0,
	),
	false
);
$auditAfterRedir = UpgradeAuditor::runTick();
evot_assert(
	'done' === (string) ( $auditAfterRedir['status'] ?? '' )
	&& 0 === (int) ( $auditAfterRedir['fetch_failed_count'] ?? -1 )
	&& 1 === (int) ( $auditAfterRedir['redirected_count'] ?? 0 )
	&& 1 === count( (array) ( $auditAfterRedir['redirected_urls'] ?? array() ) )
	&& 'https://example.com/pillar-guide/' === (string) ( $auditAfterRedir['redirected_urls'][0]['target'] ?? '' ),
	'v1.5.2 UpgradeAuditor counts 301 pages in redirected_count/redirected_urls and leaves fetch_failed_count=0'
);
$auSummaryV152 = UpgradeAuditor::getSummary();
evot_assert(
	1 === (int) ( $auSummaryV152['redirected_count'] ?? 0 ) && false === (bool) ( $auSummaryV152['has_issues'] ?? true ),
	'v1.5.2 UpgradeAuditor::getSummary exposes redirected_count without flagging has_issues'
);

// Restore HTTP mocks & audit option
$GLOBALS['_evot_mock_http_cb'] = $prevMockHttp;
if ( null !== $prevMockBody ) {
	$GLOBALS['_evot_mock_http_body'] = $prevMockBody;
}
update_option( UpgradeAuditor::STATE_OPT, $prevAuditOpt, false );

// 4. QueueWorker::formatChangeSummary() labels
evot_assert(
	'仅改了图片 alt（3 段）' === QueueWorker::formatChangeSummary( array( 'alt' => 3 ), 3, 'modified', 98.5 ),
	'v1.5.2 formatChangeSummary detects alt-only changes clearly'
);
evot_assert(
	'仅改了 SEO 标题/描述（2 段）' === QueueWorker::formatChangeSummary( array( 'title' => 1, 'meta_desc' => 1 ), 2, 'modified', 99.0 ),
	'v1.5.2 formatChangeSummary detects SEO-only changes clearly'
);
evot_assert(
	'定时发布预翻 · 12 段（未上线）' === QueueWorker::formatChangeSummary( array( 'body' => 12 ), 12, 'scheduled_prefetch', 0.0 ),
	'v1.5.2 formatChangeSummary labels scheduled_prefetch cleanly'
);
evot_assert(
	false !== strpos( QueueWorker::formatChangeSummary( array( 'body' => 40, 'alt' => 4 ), 44, 'publish', 0.0 ), '新发布待译（44 段' ),
	'v1.5.2 formatChangeSummary labels new published posts cleanly'
);
evot_assert(
	'已修改 · 局部增量待补翻' === QueueWorker::formatChangeSummary( array(), 0, 'modified', 96.4 ),
	'v1.5.2 formatChangeSummary provides crisp fallback label when segment index is absent'
);

// 5. QueueWorker::summarizeDirtyFromIndex() zero-HTTP breakdown
$hAlt1 = BundleStore::hash( 'Factory showcase beige leather sofa' );
$hAlt2 = BundleStore::hash( 'Modern walnut hotel bedside table' );
$hBody = BundleStore::hash( 'Already translated body paragraph' );
$GLOBALS['_evot_mock_post_meta'][7702]['_evot_seg_index'] = array(
	$hAlt1 => array( 'alt', 'Factory showcase beige leather sofa' ),
	$hAlt2 => array( 'alt', 'Modern walnut hotel bedside table' ),
	$hBody => array( 'body', 'Already translated body paragraph' ),
);
$oldGlobalEs = BundleStore::loadRenderMap( 'es', 0 );
$oldGlobalEs[ $hBody ] = 'Párrafo ya traducido';
$cacheFileEs = EVOT_CACHE_DIR . 'es/global.php';
wp_mkdir_p( dirname( $cacheFileEs ) );
file_put_contents( $cacheFileEs, "<?php\nreturn " . var_export( $oldGlobalEs, true ) . ";\n" );
$idxSum = QueueWorker::summarizeDirtyFromIndex( 7702, array( 'es' ), 'modified', 97.5 );
evot_assert(
	2 === (int) $idxSum['dirty_count']
	&& 2 === (int) ( $idxSum['by_ctx']['alt'] ?? 0 )
	&& '仅改了图片 alt（2 段）' === (string) $idxSum['summary'],
	'v1.5.2 summarizeDirtyFromIndex computes zero-HTTP alt-only summary from _evot_seg_index'
);

// 6. Admin.php contains transparent queue card & neutral redirected disclosure
$adminSrc152 = (string) file_get_contents( EVOT_DIR . 'includes/Admin.php' );
evot_assert(
	false !== strpos( $adminSrc152, 'id="evotPendingQueueCard"' )
	&& false !== strpos( $adminSrc152, '入队原因与变动详情' )
	&& false !== strpos( $adminSrc152, '最后修改时间' )
	&& false !== strpos( $adminSrc152, '301/302 重定向老页面' ),
	'v1.5.2 Admin Dashboard renders transparent pending queue breakdown and calm 301/302 redirected notice'
);
