<?php
/**
 * v1.5.3 Archive channel hardening regression tests (P0-1..P0-3, P1-1..P1-4, P2):
 *  - P0-1: English (source-lang) author/date/disabled/unscanned archive views NEVER leak hreflang or inherit homepage postId=0
 *  - P0-2: Disabling `translate_archives` immediately stops term XML sitemap injection even when negative coverage exists
 *  - P0-3: First HTTP autoStart leg bounded below Cloudflare 100s timeout (`AUTO_FIRST_LEG_BUDGET <= 45`) & admin.js auto-resume
 *  - P1-1: Rank Math (`get_term_meta`) & Yoast (`wpseo_taxonomy_meta`) explicit term `noindex` excluded from hreflang & sitemaps
 *  - P1-2: LLM total failure never writes fake `0.0` (which would unlock gate=0!) + no redundant cross-lang LLM re-translation
 *  - P1-3: `ArchiveTranslator::unschedule()` & `uninstall.php` clean archive cron hooks & `evot_archive_auto`
 *  - P1-4: Mode A zero-API-key `extractArchiveWork()` + `submitArchiveTranslations()` + Admin non-materialization when OFF
 */

use EvolutionTranslate\ArchiveTranslator;
use EvolutionTranslate\BundleStore;
use EvolutionTranslate\DomExtractor;
use EvolutionTranslate\Options;
use EvolutionTranslate\Router;
use EvolutionTranslate\SeoHead;

$v153PrevView    = $GLOBALS['_evot_mock_view'] ?? array();
$v153PrevTerms   = $GLOBALS['_evot_mock_terms'] ?? array();
$v153PrevLinks   = $GLOBALS['_evot_mock_term_links'] ?? array();
$v153PrevHttp    = $GLOBALS['_evot_mock_http_body'] ?? '';
$v153PrevLlm     = $GLOBALS['_evot_mock_llm_payload'] ?? null;
$v153PrevWpdb    = $GLOBALS['wpdb'] ?? null;
$v153PrevTermMeta = $GLOBALS['_evot_mock_term_meta'] ?? array();

if ( ! function_exists( 'get_term_meta' ) ) {
	function get_term_meta( int $term_id, string $key = '', bool $single = false ) {
		if ( '' === $key ) {
			return $GLOBALS['_evot_mock_term_meta'][ $term_id ] ?? array();
		}
		return $GLOBALS['_evot_mock_term_meta'][ $term_id ][ $key ] ?? ( $single ? '' : array() );
	}
}

$refLang53    = new ReflectionProperty( Router::class, 'currentLang' );
$refLang53->setAccessible( true );
$refIsTrans53 = new ReflectionProperty( Router::class, 'isTranslatedRequest' );
$refIsTrans53->setAccessible( true );
$prevLang53    = $refLang53->getValue();
$prevIsTrans53 = $refIsTrans53->getValue();

// Ensure homepage post_id=0 has 100% coverage so any erroneous fallback to post_id=0 would loudly trigger!
BundleStore::updateCoverage( 'es', 0, 100.0 );
BundleStore::updateCoverage( 'es', -5, 100.0 );

// 1. P0-1: English (source-lang) archive views when translate_archives=0 (default) MUST NOT inherit postId=0 or emit hreflang!
Options::patch( array( 'target_langs' => array( 'es' ), 'translate_archives' => 0, 'archive_taxonomies' => array() ) );
$refLang53->setValue( null, 'en' );
$refIsTrans53->setValue( null, false );
$GLOBALS['_evot_mock_view'] = array(
	'is_singular'    => false,
	'is_front_page'  => false,
	'is_home'        => false,
	'is_404'         => false,
	'is_search'      => false,
	'is_category'    => true,
	'queried_id'     => 0,
	'queried_object' => (object) array( 'term_id' => 5, 'taxonomy' => 'category', 'name' => 'Guides' ),
);
evot_assert(
	false === SeoHead::currentIndexableForLang( 'es' ),
	'v1.5.3 P0-1: disabled archive view on English source URL returns currentIndexableForLang=false (no fallback to homepage postId=0)'
);
ob_start();
SeoHead::emitHreflangAndRtlCss();
$enDisabledCatHead = (string) ob_get_clean();
evot_assert(
	false === strpos( $enDisabledCatHead, 'hreflang=' ),
	'v1.5.3 P0-1: disabled English category archive emits ZERO hreflang tags'
);

// Author/date archive on English source URL with translate_archives=1 ALSO must emit ZERO hreflang!
Options::patch( array( 'translate_archives' => 1, 'archive_taxonomies' => array( 'category' ) ) );
$GLOBALS['_evot_mock_view'] = array(
	'is_singular'    => false,
	'is_front_page'  => false,
	'is_home'        => false,
	'is_404'         => false,
	'is_search'      => false,
	'is_category'    => false,
	'queried_id'     => 0,
	'queried_object' => (object) array( 'ID' => 1, 'user_nicename' => 'admin' ),
);
evot_assert(
	false === SeoHead::currentIndexableForLang( 'es' ),
	'v1.5.3 P0-1: English author archive returns currentIndexableForLang=false even with translate_archives=1'
);
ob_start();
SeoHead::emitHreflangAndRtlCss();
$enAuthorHead = (string) ob_get_clean();
evot_assert(
	false === strpos( $enAuthorHead, 'hreflang=' ),
	'v1.5.3 P0-1: English author archive emits ZERO hreflang tags'
);

// 2. P0-2: Disabling translate_archives immediately stops term XML sitemap injection despite existing -5=100% coverage!
Options::patch( array( 'translate_archives' => 0, 'archive_taxonomies' => array( 'category' ) ) );
$termGuides53 = SeoHead::tagSitemapEntry( array( 'loc' => 'https://example.com/category/guides/' ), 'term', (object) array( 'term_id' => 5, 'taxonomy' => 'category' ) );
$xmlOff53     = SeoHead::appendRankMathMultilangUrls( "<url><loc>https://example.com/category/guides/</loc></url>\n", $termGuides53 );
evot_assert(
	false === strpos( $xmlOff53, '/es/category/guides/' ),
	'v1.5.3 P0-2: disabling translate_archives suppresses term sitemap injection even when negative coverage key exists'
);

// 3. P1-1: Rank Math & Yoast term-level noindex blocks both sitemap injection and hreflang!
Options::patch( array( 'translate_archives' => 1, 'archive_taxonomies' => array( 'category' ) ) );
$GLOBALS['_evot_mock_term_meta'][5]['rank_math_robots'] = array( 'noindex', 'follow' );
evot_assert( SeoHead::isTermMarkedNoindex( 5, 'category' ), 'v1.5.3 P1-1: detects Rank Math term noindex meta' );
$xmlRmNoindex = SeoHead::appendRankMathMultilangUrls( "<url><loc>https://example.com/category/guides/</loc></url>\n", $termGuides53 );
evot_assert(
	false === strpos( $xmlRmNoindex, '/es/category/guides/' ),
	'v1.5.3 P1-1: Rank Math term noindex blocks localized term sitemap URL'
);
$GLOBALS['_evot_mock_view'] = array(
	'is_singular'    => false,
	'is_front_page'  => false,
	'is_home'        => false,
	'is_404'         => false,
	'is_search'      => false,
	'is_category'    => true,
	'queried_id'     => 0,
	'queried_object' => (object) array( 'term_id' => 5, 'taxonomy' => 'category', 'name' => 'Guides' ),
);
ob_start();
SeoHead::emitHreflangAndRtlCss();
$headRmNoindex = (string) ob_get_clean();
evot_assert(
	false === strpos( $headRmNoindex, 'hreflang=' ),
	'v1.5.3 P1-1: Rank Math term noindex suppresses hreflang on category archive'
);
unset( $GLOBALS['_evot_mock_term_meta'][5]['rank_math_robots'] );

// Yoast taxonomy noindex check
$prevYoastTax = get_option( 'wpseo_taxonomy_meta', array() );
update_option( 'wpseo_taxonomy_meta', array( 'category' => array( 5 => array( 'wpseo_noindex' => 'noindex' ) ) ), false );
evot_assert( SeoHead::isTermMarkedNoindex( 5, 'category' ), 'v1.5.3 P1-1: detects Yoast wpseo_taxonomy_meta noindex' );
$xmlYoastNoindex = SeoHead::appendRankMathMultilangUrls( "<url><loc>https://example.com/category/guides/</loc></url>\n", $termGuides53 );
evot_assert(
	false === strpos( $xmlYoastNoindex, '/es/category/guides/' ),
	'v1.5.3 P1-1: Yoast term noindex blocks localized term sitemap URL'
);
update_option( 'wpseo_taxonomy_meta', $prevYoastTax, false );

// 4. P0-3: First HTTP autoStart leg budget stays safely below Cloudflare 100s timeout; admin.js restores running auto state.
evot_assert(
	ArchiveTranslator::AUTO_FIRST_LEG_BUDGET > 0 && ArchiveTranslator::AUTO_FIRST_LEG_BUDGET <= 45,
	'v1.5.3 P0-3: AUTO_FIRST_LEG_BUDGET capped <= 45s to avoid Cloudflare 524 timeouts on HTTP POST'
);
$adminJs53 = (string) file_get_contents( EVOT_DIR . 'includes/Assets/admin.js' );
evot_assert(
	false !== strpos( $adminJs53, 'restore live background auto-chain progress' )
	&& false !== strpos( $adminJs53, 'if (!auto.finished_at)' ),
	'v1.5.3 P0-3: admin.js restores running archive auto-chain progress and Stop button on page load'
);

// 5. P1-2: Total LLM failure must NOT write fake 0.0 coverage (which would unlock gate=0!).
$prevGate53 = (int) Options::get( 'indexation_gate_pct', 95 );
Options::patch( array( 'indexation_gate_pct' => 0, 'target_langs' => array( 'es' ), 'translate_archives' => 1 ) );
$GLOBALS['_evot_mock_http_body']  = '<!doctype html><html><head><title>Unbroken Archive Title</title></head><body><h1>Luxury Sofas Category</h1></body></html>';
$GLOBALS['_evot_mock_llm_payload'] = array(); // empty => LLM returns unparseable/empty failure
$failKey = -777;
$arcFail = array( 'key' => $failKey, 'url' => 'https://example.com/category/fail-test/', 'label' => 'FailTest (category)', 'kind' => 'term', 'id' => 777, 'taxonomy' => 'category' );
$llmFailRes = ArchiveTranslator::scanOne( $arcFail, array( 'es' ) );
evot_assert(
	empty( $llmFailRes['ok'] ),
	'v1.5.3 P1-2: scanOne returns ok=false when LLM saves zero translations and fails'
);
evot_assert(
	! ArchiveTranslator::isArchiveIndexable( 'es', $failKey ),
	'v1.5.3 P1-2: failed LLM scan NEVER writes 0.0 coverage that would unlock archive under gate=0'
);
Options::patch( array( 'indexation_gate_pct' => $prevGate53 ) );

// 6. P1-3: unschedule() and uninstall.php clean archive cron hooks & evot_archive_auto option.
$uninstallSrc53 = (string) file_get_contents( EVOT_DIR . 'uninstall.php' );
$mainSrc53      = (string) file_get_contents( EVOT_DIR . 'evolution-translate.php' );
evot_assert(
	method_exists( ArchiveTranslator::class, 'unschedule' )
	&& false !== strpos( $mainSrc53, 'ArchiveTranslator::unschedule();' )
	&& false !== strpos( $uninstallSrc53, 'evot_archive_rescan' )
	&& false !== strpos( $uninstallSrc53, 'evot_archive_auto_tick' )
	&& false !== strpos( $uninstallSrc53, 'evot_archive_auto' ),
	'v1.5.3 P1-3: deactivate() and uninstall.php cleanly remove archive cron hooks and evot_archive_auto option'
);

// 7. P1-4: Mode A zero-API-key `extractArchiveWork()` + `submitArchiveTranslations()` end-to-end!
$GLOBALS['wpdb'] = $mockDb;
Options::patch( array( 'target_langs' => array( 'es', 'fr' ), 'translate_archives' => 1, 'archive_taxonomies' => array( 'category' ), 'llm_api_key' => '' ) );
$GLOBALS['_evot_mock_terms']      = array(
	(object) array( 'term_id' => 88, 'name' => 'Custom Dining Tables', 'taxonomy' => 'category' ),
);
$GLOBALS['_evot_mock_term_links'] = array(
	88 => 'https://example.com/category/custom-dining-tables/',
);
$GLOBALS['_evot_mock_http_body'] = '<!doctype html><html><head><title>Custom Dining Tables | Showroom</title></head><body><h1>Custom Dining Tables</h1><p>Explore our <b1>bespoke</b1> stone dining tables.</p></body></html>';
$workArc = ArchiveTranslator::extractArchiveWork( -88, array( 'es', 'fr' ) );
evot_assert(
	! empty( $workArc['ok'] )
	&& -88 === (int) ( $workArc['key'] ?? 0 )
	&& count( (array) ( $workArc['items'] ?? array() ) ) >= 2
	&& ! empty( $workArc['rules'] ),
	'v1.5.3 P1-4: Mode A extractArchiveWork works with empty LLM API key and returns compact short-ID items + rules'
);
$submitT = array();
foreach ( (array) $workArc['items'] as $wit ) {
	$sid = (string) $wit['id'];
	$src = (string) $wit['s'];
	if ( false !== strpos( $src, '<b1>' ) ) {
		$submitT[ $sid ] = array(
			'es' => 'Explore nuestras mesas de comedor de piedra <b1>a medida</b1>.',
			'fr' => 'Découvrez nos tables de salle à manger en pierre <b1>sur mesure</b1>.',
		);
	} elseif ( 'title' === (string) ( $wit['c'] ?? 'body' ) ) {
		$submitT[ $sid ] = array(
			'es' => 'Mesas de comedor a medida | Showroom',
			'fr' => 'Tables de salle à manger sur mesure | Showroom',
		);
	} else {
		$submitT[ $sid ] = array(
			'es' => 'Mesas de comedor a medida',
			'fr' => 'Tables de salle à manger sur mesure',
		);
	}
}
$subArcRes = ArchiveTranslator::submitArchiveTranslations( -88, $submitT, array( 'es', 'fr' ) );
evot_assert(
	! empty( $subArcRes['ok'] )
	&& ! empty( $subArcRes['complete'] )
	&& 100.0 === (float) ( $subArcRes['coverage']['es'] ?? 0 )
	&& 100.0 === (float) ( $subArcRes['coverage']['fr'] ?? 0 )
	&& ArchiveTranslator::isArchiveIndexable( 'es', -88 )
	&& ArchiveTranslator::isArchiveIndexable( 'fr', -88 ),
	'v1.5.3 P1-4: Mode A submitArchiveTranslations validates integrity, compiles snapshots, updates negative key to 100%, and unlocks archive gate'
);

// Reject broken <b1> placeholder in Mode A submitArchiveTranslations!
$badSubmit = ArchiveTranslator::submitArchiveTranslations(
	-88,
	array( $workArc['items'][ count( $workArc['items'] ) - 1 ]['id'] => array( 'es' => 'Missing tag broken translation' ) ),
	array( 'es' )
);
// Pick the item with <b1> explicitly to assert rejection deterministically:
$b1ItemId = '';
foreach ( (array) $workArc['items'] as $wit ) {
	if ( false !== strpos( (string) $wit['s'], '<b1>' ) ) {
		$b1ItemId = (string) $wit['id'];
		break;
	}
}
if ( '' !== $b1ItemId ) {
	// Re-prime transient so short ID resolves.
	ArchiveTranslator::extractArchiveWork( -88, array( 'es' ) );
	$badB1Res = ArchiveTranslator::submitArchiveTranslations(
		-88,
		array( $b1ItemId => array( 'es' => 'Explore nuestras mesas de comedor de piedra sin etiqueta.' ) ),
		array( 'es' )
	);
	evot_assert(
		empty( $badB1Res['ok'] ) && 'all_rejected' === (string) ( $badB1Res['error'] ?? '' ) && ! empty( $badB1Res['rejected'] ),
		'v1.5.3 P1-4: Mode A submitArchiveTranslations rejects broken <b1> placeholders'
	);
}

// 8. Admin.php does NOT materialize archive_taxonomies textarea value when translate_archives is OFF & stored list is empty.
$adminSrc53 = (string) file_get_contents( EVOT_DIR . 'includes/Admin.php' );
evot_assert(
	false !== strpos( $adminSrc53, '$archTextareaVal = ( $archEnabled || ! empty( $archStoredTax ) )' )
	&& false !== strpos( $adminSrc53, '/archives/work' ),
	'v1.5.3 P1-4: Admin Tab 5 prevents silent whitelist materialization when archive channel is off and documents Mode A support'
);

// =========================================================================
// DeepInvestigator Hardening Pass (4 P0 + 8 P1 + 7 P2 regression assertions)
// =========================================================================

if ( ! function_exists( 'is_paged' ) ) {
	function is_paged(): bool {
		return ! empty( $GLOBALS['_evot_mock_view']['is_paged'] );
	}
}
if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( string $key, string $group = '' ): bool {
		$GLOBALS['_evot_mock_cache_deletes'][] = $group . ':' . $key;
		return true;
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $tag, $value, ...$args ) {
		if ( isset( $GLOBALS['_evot_mock_filter_cb'][ $tag ] ) && is_callable( $GLOBALS['_evot_mock_filter_cb'][ $tag ] ) ) {
			return ( $GLOBALS['_evot_mock_filter_cb'][ $tag ] )( $value, ...$args );
		}
		return $value;
	}
}

$v153PrevOrigUri      = null;
$refOrigUri53         = new ReflectionProperty( Router::class, 'originalRequestUri' );
$refOrigUri53->setAccessible( true );
$v153PrevOrigUri      = $refOrigUri53->getValue();
$v153PrevRmTitles     = get_option( 'rank-math-options-titles', array() );
$v153PrevYoastTitles  = get_option( 'wpseo_titles', array() );
$v153PrevTermBy       = $GLOBALS['_evot_mock_term_by'] ?? null;
$v153PrevExPaths      = Options::get( 'exclude_paths', '' );
$v153PrevExCpts       = Options::get( 'sitemap_exclude_cpts', 'ps_item' );
$v153PrevCacheSyn     = Options::get( 'cache_synergy', 1 );

// 9. P0-1: currentArchiveCoverageKey() returns 0 on is_paged(), is_search(), is_404(), and excluded paths.
Options::patch( array( 'target_langs' => array( 'es' ), 'translate_archives' => 1, 'archive_taxonomies' => array( 'category' ), 'exclude_paths' => '' ) );
$refLang53->setValue( null, 'es' );
$refIsTrans53->setValue( null, true );
$refOrigUri53->setValue( null, '/es/category/guides/page/2/' );
$GLOBALS['_evot_mock_view'] = array(
	'is_singular'    => false,
	'is_front_page'  => false,
	'is_home'        => false,
	'is_404'         => false,
	'is_search'      => false,
	'is_paged'       => true,
	'is_category'    => true,
	'queried_id'     => 0,
	'queried_object' => (object) array( 'term_id' => 5, 'taxonomy' => 'category', 'name' => 'Guides' ),
);
evot_assert(
	0 === ArchiveTranslator::currentArchiveCoverageKey() && SeoHead::isCurrentRequestGated(),
	'v1.5.3 P0-1: paginated archive view (is_paged) returns key=0 and stays gated'
);
ob_start();
SeoHead::emitHreflangAndRtlCss();
evot_assert(
	false === strpos( (string) ob_get_clean(), 'hreflang=' ),
	'v1.5.3 P0-1: paginated archive view emits ZERO hreflang tags'
);

$GLOBALS['_evot_mock_view']['is_paged']  = false;
$GLOBALS['_evot_mock_view']['is_404']    = true;
evot_assert( 0 === ArchiveTranslator::currentArchiveCoverageKey(), 'v1.5.3 P0-1: is_404 overrides category archive to key=0' );
$GLOBALS['_evot_mock_view']['is_404']    = false;
$GLOBALS['_evot_mock_view']['is_search'] = true;
evot_assert( 0 === ArchiveTranslator::currentArchiveCoverageKey(), 'v1.5.3 P0-1: is_search overrides category archive to key=0' );
$GLOBALS['_evot_mock_view']['is_search'] = false;

Options::patch( array( 'exclude_paths' => "/category/guides/\n/private/" ) );
$refOrigUri53->setValue( null, '/es/category/guides/' );
evot_assert(
	0 === ArchiveTranslator::currentArchiveCoverageKey(),
	'v1.5.3 P0-1: archive matching exclude_paths (translated URL) returns key=0'
);
$refOrigUri53->setValue( null, '/category/guides/' );
evot_assert(
	0 === ArchiveTranslator::currentArchiveCoverageKey(),
	'v1.5.3 P0-1: archive matching exclude_paths (source URL) returns key=0'
);
Options::patch( array( 'exclude_paths' => '' ) );
$refOrigUri53->setValue( null, '/es/category/guides/' );
evot_assert( -5 === ArchiveTranslator::currentArchiveCoverageKey(), 'v1.5.3 P0-1: non-excluded, non-paged category resolves -5' );

// 10. P0-2: Rank Math & Yoast global taxonomy/empty-taxonomy/CPT-archive noindex rules + enumerate() & hreflang enforcement.
$GLOBALS['_evot_mock_terms']      = array(
	(object) array( 'term_id' => 5, 'name' => 'Guides', 'taxonomy' => 'category', 'count' => 3 ),
);
$GLOBALS['_evot_mock_term_links'] = array(
	5 => 'https://example.com/category/guides/',
);
// 10a. Rank Math global taxonomy noindex & term-meta explicit `index` override.
update_option(
	'rank-math-options-titles',
	array(
		'tax_category_custom_robots' => 'on',
		'tax_category_robots'        => array( 'noindex' ),
	),
	false
);
evot_assert( SeoHead::isTermMarkedNoindex( 5, 'category' ), 'v1.5.3 P0-2: Rank Math global tax_category_robots=noindex detected' );
$enumRmTaxNo = ArchiveTranslator::enumerate();
$hasTerm5Rm  = false;
foreach ( $enumRmTaxNo as $ea ) {
	if ( -5 === (int) $ea['key'] ) {
		$hasTerm5Rm = true;
	}
}
evot_assert( ! $hasTerm5Rm, 'v1.5.3 P0-2: enumerate() skips term under Rank Math global taxonomy noindex' );
$GLOBALS['_evot_mock_term_meta'][5]['rank_math_robots'] = array( 'index' );
evot_assert( ! SeoHead::isTermMarkedNoindex( 5, 'category' ), 'v1.5.3 P0-2: explicit term rank_math_robots=[index] overrides global tax noindex' );
unset( $GLOBALS['_evot_mock_term_meta'][5]['rank_math_robots'] );

// 10b. Rank Math noindex_empty_taxonomies=on.
update_option( 'rank-math-options-titles', array( 'noindex_empty_taxonomies' => 'on' ), false );
$GLOBALS['_evot_mock_term_by'] = (object) array( 'term_id' => 5, 'taxonomy' => 'category', 'count' => 0 );
evot_assert( SeoHead::isTermMarkedNoindex( 5, 'category' ), 'v1.5.3 P0-2: Rank Math noindex_empty_taxonomies marks count=0 term as noindex' );
$GLOBALS['_evot_mock_term_by'] = (object) array( 'term_id' => 5, 'taxonomy' => 'category', 'count' => 4 );
evot_assert( ! SeoHead::isTermMarkedNoindex( 5, 'category' ), 'v1.5.3 P0-2: Rank Math noindex_empty_taxonomies allows non-empty term' );
update_option( 'rank-math-options-titles', array(), false );

// 10c. Yoast global noindex-tax-category & explicit term `index` override.
update_option( 'wpseo_titles', array( 'noindex-tax-category' => true ), false );
evot_assert( SeoHead::isTermMarkedNoindex( 5, 'category' ), 'v1.5.3 P0-2: Yoast global noindex-tax-category detected' );
update_option( 'wpseo_taxonomy_meta', array( 'category' => array( 5 => array( 'wpseo_noindex' => 'index' ) ) ), false );
evot_assert( ! SeoHead::isTermMarkedNoindex( 5, 'category' ), 'v1.5.3 P0-2: Yoast term wpseo_noindex=index overrides global tax noindex' );
update_option( 'wpseo_taxonomy_meta', array(), false );
update_option( 'wpseo_titles', array(), false );

// 10d. CPT archive noindex: Rank Math pt_{pt}_archive_robots / pt_{pt}_custom_robots & Yoast noindex-ptarchive-{pt}.
$cptKeyProd = ArchiveTranslator::cptCoverageKey( 'product' );
BundleStore::updateCoverage( 'es', $cptKeyProd, 100.0 );
$GLOBALS['_evot_mock_view'] = array(
	'is_singular'           => false,
	'is_front_page'         => false,
	'is_home'               => false,
	'is_404'                => false,
	'is_search'             => false,
	'is_paged'              => false,
	'is_category'           => false,
	'is_post_type_archive'  => true,
	'queried_id'            => 0,
	'queried_object'        => (object) array( 'name' => 'product', 'has_archive' => true ),
);
$refOrigUri53->setValue( null, '/es/product/' );

update_option( 'rank-math-options-titles', array( 'pt_product_archive_robots' => array( 'noindex' ) ), false );
evot_assert( SeoHead::isCptArchiveMarkedNoindex( 'product' ), 'v1.5.3 P0-2: Rank Math pt_product_archive_robots=noindex detected' );
$enumRmCpt = ArchiveTranslator::enumerate();
$hasCptRm  = false;
foreach ( $enumRmCpt as $ea ) {
	if ( 'cpt' === $ea['kind'] && 'product' === $ea['id'] ) {
		$hasCptRm = true;
	}
}
evot_assert( ! $hasCptRm, 'v1.5.3 P0-2: enumerate() skips CPT archive marked noindex in Rank Math' );
ob_start();
SeoHead::emitHreflangAndRtlCss();
evot_assert( false === strpos( (string) ob_get_clean(), 'hreflang=' ), 'v1.5.3 P0-2: Rank Math CPT archive noindex suppresses hreflang' );

update_option( 'rank-math-options-titles', array( 'pt_product_custom_robots' => 'on', 'pt_product_robots' => array( 'noindex' ) ), false );
evot_assert( SeoHead::isCptArchiveMarkedNoindex( 'product' ), 'v1.5.3 P0-2: Rank Math pt_product_custom_robots+robots=noindex detected' );
update_option( 'rank-math-options-titles', array( 'pt_product_custom_robots' => 'on', 'pt_product_robots' => array( 'noindex' ), 'pt_product_archive_robots' => array( 'index' ) ), false );
evot_assert( ! SeoHead::isCptArchiveMarkedNoindex( 'product' ), 'v1.5.3 P0-2: explicit pt_product_archive_robots=[index] overrides custom_robots' );
update_option( 'rank-math-options-titles', array(), false );

update_option( 'wpseo_titles', array( 'noindex-ptarchive-product' => true ), false );
evot_assert( SeoHead::isCptArchiveMarkedNoindex( 'product' ), 'v1.5.3 P0-2: Yoast noindex-ptarchive-product detected' );
ob_start();
SeoHead::emitHreflangAndRtlCss();
evot_assert( false === strpos( (string) ob_get_clean(), 'hreflang=' ), 'v1.5.3 P0-2: Yoast CPT archive noindex suppresses hreflang' );
update_option( 'wpseo_titles', array(), false );

// 11. P0-3: edited_term hook + 3-arg/2-arg onTermSaved + onRescanEvent Mode A/lock guard + per-lang LLM failure protection.
$arcSrc53 = (string) file_get_contents( EVOT_DIR . 'includes/ArchiveTranslator.php' );
evot_assert(
	false !== strpos( $arcSrc53, "add_action( 'edited_term', array( __CLASS__, 'onTermSaved' ), 20, 3 );" )
	&& false === strpos( $arcSrc53, 'edited_term_taxonomy' ),
	'v1.5.3 P0-3: boot() registers edited_term (3 args) instead of edited_term_taxonomy'
);
$GLOBALS['_evot_mock_cron'] = array();
ArchiveTranslator::onTermSaved( 5, 19, 'category' );
evot_assert( 1 === count( $GLOBALS['_evot_mock_cron'] ) && ArchiveTranslator::RESCAN_HOOK === $GLOBALS['_evot_mock_cron'][0]['hook'], 'v1.5.3 P0-3: 3-arg edited_term onTermSaved schedules RESCAN_HOOK' );
$GLOBALS['_evot_mock_cron'] = array();
ArchiveTranslator::onTermSaved( 5, 19, 'post_tag' );
evot_assert( empty( $GLOBALS['_evot_mock_cron'] ), 'v1.5.3 P0-3: 3-arg off-whitelist taxonomy schedules nothing' );

// onRescanEvent skips immediately on Mode A (no LLM key) and defers +60s when evot_queue_lock is held.
Options::patch( array( 'llm_api_key' => '', 'translate_archives' => 1, 'archive_taxonomies' => array( 'category' ) ) );
$GLOBALS['_evot_mock_cron']       = array();
$GLOBALS['_evot_mock_http_calls'] = array();
ArchiveTranslator::onRescanEvent( 5, 'category' );
evot_assert( empty( $GLOBALS['_evot_mock_http_calls'] ) && empty( $GLOBALS['_evot_mock_cron'] ), 'v1.5.3 P0-3: onRescanEvent returns silently without LLM calls when LLM key is unconfigured' );

Options::patch( array( 'llm_api_key' => 'evot-unit-mock-token-local' ) );
set_transient( 'evot_queue_lock', 1, 120 );
$GLOBALS['_evot_mock_cron']       = array();
$GLOBALS['_evot_mock_http_calls'] = array();
ArchiveTranslator::onRescanEvent( 5, 'category' );
evot_assert(
	empty( $GLOBALS['_evot_mock_http_calls'] )
	&& 1 === count( $GLOBALS['_evot_mock_cron'] )
	&& ArchiveTranslator::RESCAN_HOOK === $GLOBALS['_evot_mock_cron'][0]['hook']
	&& (bool) get_transient( 'evot_queue_lock' ),
	'v1.5.3 P0-3: onRescanEvent reschedules +60s without running or clearing lock when evot_queue_lock is busy'
);
delete_transient( 'evot_queue_lock' );

// Per-language LLM failure protection: partial multi-lang failure (es ok, fr fails with 0 LLM saves) under gate=0 must NOT write 0.0 for fr!
$GLOBALS['wpdb'] = $mockDb;
Options::patch( array( 'indexation_gate_pct' => 0, 'target_langs' => array( 'es', 'fr' ), 'translate_archives' => 1, 'multi_lang_requests' => 0 ) );
$partKey = -781;
$GLOBALS['_evot_mock_http_body'] = '<!doctype html><html><head><title>Acoustic Wall Panels</title></head><body><h1>Acoustic Wall Panels</h1></body></html>';
\EvolutionTranslate\LlmClient::setTransport(
	static function ( array $requests ): array {
		$out = array();
		foreach ( $requests as $rk => $req ) {
			$body = json_decode( (string) ( $req['body'] ?? '' ), true );
			$msg  = (string) ( $body['messages'][1]['content'] ?? '' );
			if ( false !== strpos( $msg, 'Target language code: es' ) ) {
				$out[ $rk ] = array(
					'code'  => 200,
					'body'  => wp_json_encode(
						array(
							'choices' => array(
								array( 'message' => array( 'content' => wp_json_encode( array( '1' => 'Paneles acústicos de pared' ) ) ) ),
							),
						)
					),
					'error' => '',
				);
			} else {
				$out[ $rk ] = array( 'code' => 400, 'body' => '{"error":"simulated upstream failure"}', 'error' => '' );
			}
		}
		return $out;
	}
);
$partMultiRes = ArchiveTranslator::scanOne(
	array( 'key' => $partKey, 'url' => 'https://example.com/category/acoustic-panels/', 'label' => 'Acoustic (category)', 'kind' => 'term', 'id' => 781 ),
	array( 'es', 'fr' )
);
\EvolutionTranslate\LlmClient::setTransport( null );
evot_assert(
	! empty( $partMultiRes['ok'] )
	&& 100.0 === (float) ( $partMultiRes['coverage']['es'] ?? 0 )
	&& ! array_key_exists( 'fr', (array) ( $partMultiRes['coverage'] ?? array() ) )
	&& in_array( 'fr', (array) ( $partMultiRes['failed_langs'] ?? array() ), true )
	&& ArchiveTranslator::isArchiveIndexable( 'es', $partKey )
	&& ! ArchiveTranslator::isArchiveIndexable( 'fr', $partKey ),
	'v1.5.3 P0-3: partial multi-lang LLM failure writes coverage for es only and NEVER writes 0.0 for failed fr under gate=0'
);

// Same guard under multi_lang_requests=1 when a single multi-lang unit returns es but omits fr completely!
Options::patch( array( 'indexation_gate_pct' => 0, 'target_langs' => array( 'es', 'fr' ), 'translate_archives' => 1, 'multi_lang_requests' => 1 ) );
$partKeyMulti = -785;
$GLOBALS['_evot_mock_http_body'] = '<!doctype html><html><head><title>Terrazzo Coffee Tables</title></head><body><h1>Terrazzo Coffee Tables</h1></body></html>';
\EvolutionTranslate\LlmClient::setTransport(
	static function ( array $requests ): array {
		$out = array();
		foreach ( $requests as $rk => $req ) {
			$out[ $rk ] = array(
				'code'  => 200,
				'body'  => wp_json_encode(
					array(
						'choices' => array(
							array( 'message' => array( 'content' => wp_json_encode( array( '1' => array( 'es' => 'Mesas de centro de terrazo' ) ) ) ) ),
						),
					)
				),
				'error' => '',
			);
		}
		return $out;
	}
);
$partMultiReqRes = ArchiveTranslator::scanOne(
	array( 'key' => $partKeyMulti, 'url' => 'https://example.com/category/terrazzo-tables/', 'label' => 'Terrazzo (category)', 'kind' => 'term', 'id' => 785 ),
	array( 'es', 'fr' )
);
\EvolutionTranslate\LlmClient::setTransport( null );
evot_assert(
	! empty( $partMultiReqRes['ok'] )
	&& 100.0 === (float) ( $partMultiReqRes['coverage']['es'] ?? 0 )
	&& ! array_key_exists( 'fr', (array) ( $partMultiReqRes['coverage'] ?? array() ) )
	&& ! ArchiveTranslator::isArchiveIndexable( 'fr', $partKeyMulti ),
	'v1.5.3 P0-3: multi_lang_requests=1 unit omitting fr writes coverage for es only and NEVER writes 0.0 for fr under gate=0'
);

// Mode A auto-deindexation guard: pre-existing 100% coverage preserved when Step 2b autofills a verbatim token but LLM fails!
Options::patch( array( 'indexation_gate_pct' => 95, 'target_langs' => array( 'es' ) ) );
$protKey = -782;
BundleStore::updateCoverage( 'es', $protKey, 100.0 );
$GLOBALS['_evot_mock_http_body']   = '<!doctype html><html><head><title>G2059</title></head><body><h1>Custom Velvet Sofas</h1></body></html>';
$GLOBALS['_evot_mock_llm_payload'] = array(); // LLM returns empty failure for "Custom Velvet Sofas" while "G2059" autofills verbatim
$protRes = ArchiveTranslator::scanOne(
	array( 'key' => $protKey, 'url' => 'https://example.com/category/velvet-sofas/', 'label' => 'Velvet (category)', 'kind' => 'term', 'id' => 782 ),
	array( 'es' )
);
evot_assert(
	empty( $protRes['ok'] ) && 100.0 === BundleStore::getCoverage( 'es', $protKey ),
	'v1.5.3 P0-3: LLM failure with 0 LLM saves (despite verbatim autofill) returns ok=false and preserves existing 100% coverage'
);

// 12. P0-4: deadline forwarded into scanOne -> LlmClient::translateUnits, plus expired/orphaned marker reconciliation!
$dlKey = -783;
$GLOBALS['_evot_mock_http_body']  = '<!doctype html><html><head><title>Deadline Budget Archive</title></head><body><h1>Deadline Budget Archive</h1></body></html>';
$GLOBALS['_evot_mock_http_calls'] = array();
$dlRes = ArchiveTranslator::scanOne(
	array( 'key' => $dlKey, 'url' => 'https://example.com/category/deadline-test/', 'label' => 'Deadline (category)', 'kind' => 'term', 'id' => 783 ),
	array( 'es' ),
	false,
	microtime( true ) - 1.0
);
evot_assert(
	empty( $dlRes['ok'] ) && 0 === count( $GLOBALS['_evot_mock_http_calls'] ) && ! ArchiveTranslator::isArchiveIndexable( 'es', $dlKey ),
	'v1.5.3 P0-4: expired deadline passed to scanOne stops LlmClient before HTTP calls and writes no coverage'
);

// Expired active marker auto-reconciles so autoStart() never sticks at already_running=true.
$GLOBALS['_evot_mock_terms']      = array( (object) array( 'term_id' => 5, 'name' => 'Guides', 'taxonomy' => 'category', 'count' => 3 ) );
$GLOBALS['_evot_mock_term_links'] = array( 5 => 'https://example.com/category/guides/' );
BundleStore::updateCoverage( 'es', -5, 100.0 );
BundleStore::updateCoverage( 'es', $cptKeyProd, 100.0 );
update_option(
	ArchiveTranslator::AUTO_OPT,
	array(
		'langs'       => array( 'es' ),
		'force'       => false,
		'started_at'  => time() - 25000,
		'updated_at'  => time() - 50,
		'rounds'      => 2,
		'deadline'    => time() - 5,
		'stall_since' => 0,
		'last_note'   => 'running',
	),
	false
);
$reconciledExp = ArchiveTranslator::autoState();
evot_assert(
	is_array( $reconciledExp ) && ! empty( $reconciledExp['finished_at'] ),
	'v1.5.3 P0-4: autoState() reconciles expired active marker into finished state'
);
$restartAfterExp = ArchiveTranslator::autoStart( array( 'es' ), false );
evot_assert(
	! empty( $restartAfterExp['ok'] ) && empty( $restartAfterExp['already_running'] ),
	'v1.5.3 P0-4: autoStart() replaces expired marker instead of sticking at already_running=true'
);

// Orphaned active marker (no lock, no scheduled AUTO_HOOK, updated_at > 180s ago) auto-reconciles!
delete_transient( 'evot_queue_lock' );
$GLOBALS['_evot_mock_cron'] = array();
update_option(
	ArchiveTranslator::AUTO_OPT,
	array(
		'langs'       => array( 'es' ),
		'force'       => false,
		'started_at'  => time() - 600,
		'updated_at'  => time() - 300,
		'rounds'      => 3,
		'deadline'    => time() + 3600,
		'stall_since' => 0,
		'last_note'   => 'orphaned',
	),
	false
);
$reconciledOrph = ArchiveTranslator::autoState();
evot_assert(
	is_array( $reconciledOrph ) && ! empty( $reconciledOrph['finished_at'] ),
	'v1.5.3 P0-4: autoState() reconciles orphaned marker (no lock, no cron, >180s stale)'
);
$restartAfterOrph = ArchiveTranslator::autoStart( array( 'es' ), false );
evot_assert(
	! empty( $restartAfterOrph['ok'] ) && empty( $restartAfterOrph['already_running'] ) && ! empty( $restartAfterOrph['state']['updated_at'] ),
	'v1.5.3 P0-4: autoStart() recovers orphaned marker and records updated_at'
);

// 13. P1-1: autoMarkerGet calls wp_cache_delete AND autoRunLeg aborts if marker cancelled mid-flight!
$GLOBALS['_evot_mock_cache_deletes'] = array();
ArchiveTranslator::autoState();
evot_assert(
	in_array( 'options:' . ArchiveTranslator::AUTO_OPT, $GLOBALS['_evot_mock_cache_deletes'], true ),
	'v1.5.3 P1-1: autoMarkerGet() invalidates object cache via wp_cache_delete before get_option()'
);

ArchiveTranslator::autoCancel();
$GLOBALS['_evot_mock_cron'] = array();
$GLOBALS['_evot_mock_filter_cb']['evot_archive_hide_empty'] = static function ( $val ) {
	// Simulate concurrent admin clicking Stop while scanAll() is running inside autoRunLeg().
	ArchiveTranslator::autoCancel();
	return $val;
};
$raceStart = ArchiveTranslator::autoStart( array( 'es' ), false );
unset( $GLOBALS['_evot_mock_filter_cb']['evot_archive_hide_empty'] );
evot_assert(
	! empty( $raceStart['leg']['cancelled'] )
	&& null === ArchiveTranslator::autoState()
	&& empty( $GLOBALS['_evot_mock_cron'] ),
	'v1.5.3 P1-1: autoRunLeg() aborts without writing back marker or re-scheduling AUTO_HOOK when cancelled mid-flight'
);

// 14. P1-2: scanAll($skipKeys) + multi-leg force=true auto run advances past done_keys instead of looping!
Options::patch( array( 'target_langs' => array( 'es' ), 'translate_archives' => 1, 'archive_taxonomies' => array( 'category' ), 'llm_api_key' => 'evot-unit-mock-token-local' ) );
$GLOBALS['_evot_mock_terms']      = array(
	(object) array( 'term_id' => 5, 'name' => 'Guides', 'taxonomy' => 'category', 'count' => 3 ),
	(object) array( 'term_id' => 6, 'name' => 'Chairs', 'taxonomy' => 'category', 'count' => 2 ),
);
$GLOBALS['_evot_mock_term_links'] = array(
	5 => 'https://example.com/category/guides/',
	6 => 'https://example.com/category/chairs/',
);
$GLOBALS['_evot_mock_http_body']   = '<!doctype html><html><head><title>Already Done</title></head><body><h1>Already Done</h1></body></html>';
$GLOBALS['_evot_mock_llm_payload'] = array( BundleStore::hash( 'Already Done' ) => 'Ya listo' );
$skipScanRes = ArchiveTranslator::scanAll( array( 'es' ), 0, true, array( -5, $cptKeyProd ) );
evot_assert(
	! empty( $skipScanRes['ok'] )
	&& 1 === (int) $skipScanRes['scanned']
	&& 2 === (int) $skipScanRes['skipped_complete']
	&& array( -6 ) === (array) ( $skipScanRes['done_keys'] ?? array() ),
	'v1.5.3 P1-2: scanAll(force=true, skipKeys) skips already-done keys and returns newly completed done_keys'
);
ArchiveTranslator::autoCancel();
$forceAuto = ArchiveTranslator::autoStart( array( 'es' ), true );
evot_assert(
	! empty( $forceAuto['ok'] )
	&& ! empty( $forceAuto['leg']['finished'] )
	&& in_array( -5, (array) ( $forceAuto['state']['done_keys'] ?? array() ), true )
	&& in_array( -6, (array) ( $forceAuto['state']['done_keys'] ?? array() ), true ),
	'v1.5.3 P1-2: autoStart(force=true) tracks done_keys in marker across legs'
);
ArchiveTranslator::autoCancel();

// 15. P1-3: extractArchiveWork + submitArchiveTranslations hardening (unknown/positive keys, excludeKeys, remaining, concurrent langs, full 40-char hash, no 0.0 overwrite).
Options::patch( array( 'target_langs' => array( 'es', 'fr' ), 'translate_archives' => 1, 'archive_taxonomies' => array( 'category' ), 'llm_api_key' => '' ) );
$GLOBALS['_evot_mock_terms']      = array(
	(object) array( 'term_id' => 91, 'name' => 'Marble Tables', 'taxonomy' => 'category', 'count' => 2 ),
	(object) array( 'term_id' => 92, 'name' => 'Walnut Desks', 'taxonomy' => 'category', 'count' => 2 ),
);
$GLOBALS['_evot_mock_term_links'] = array(
	91 => 'https://example.com/category/marble-tables/',
	92 => 'https://example.com/category/walnut-desks/',
);
$posKeyRes = ArchiveTranslator::extractArchiveWork( 91, array( 'es' ) );
evot_assert(
	empty( $posKeyRes['ok'] ) && 'unknown_archive_key' === (string) ( $posKeyRes['error'] ?? '' ),
	'v1.5.3 P1-3: positive archive key rejected with error=unknown_archive_key'
);
$unkKeyRes = ArchiveTranslator::extractArchiveWork( -99999, array( 'es' ) );
evot_assert(
	empty( $unkKeyRes['ok'] ) && 'unknown_archive_key' === (string) ( $unkKeyRes['error'] ?? '' ),
	'v1.5.3 P1-3: unknown negative archive key rejected with error=unknown_archive_key'
);

$GLOBALS['_evot_mock_http_body'] = '<!doctype html><html><head><title>Walnut Desks Collection</title></head><body><h1>Walnut Desks</h1></body></html>';
$exPickRes = ArchiveTranslator::extractArchiveWork( 0, array( 'es' ), '', array( -91 ) );
evot_assert(
	! empty( $exPickRes['ok'] ) && -92 === (int) ( $exPickRes['key'] ?? 0 ),
	'v1.5.3 P1-3: extractArchiveWork(0, excludeKeys=[-91]) skips excluded archive and picks -92'
);

// Concurrent per-lang extractArchiveWork for -91 (es then fr) -> transient merges all_segments/id_map;
// single-lang submit for es does NOT write 0.0 for untouched fr and does NOT delete transient until fr also finishes (using full 40-char seg_hash)!
$arc91Html = '<!doctype html><html><head><title>Marble Tables Studio</title></head><body><h1>Marble Tables</h1></body></html>';
$w91Es     = ArchiveTranslator::extractArchiveWork( -91, array( 'es' ), $arc91Html );
$w91Fr     = ArchiveTranslator::extractArchiveWork( -91, array( 'fr' ), $arc91Html );
evot_assert( ! empty( $w91Es['ok'] ) && ! empty( $w91Fr['ok'] ) && 2 === count( $w91Es['items'] ), 'v1.5.3 P1-3: concurrent es + fr extractArchiveWork succeed' );

$t91Es = array();
foreach ( $w91Es['items'] as $it ) {
	$t91Es[ $it['id'] ] = array( 'es' => 'ES-' . $it['s'] );
}
// Submit es with default targets (es + fr): fr MUST NOT get 0.0 written, and transient MUST stay alive!
Options::patch( array( 'indexation_gate_pct' => 0 ) );
$sub91Es = ArchiveTranslator::submitArchiveTranslations( -91, $t91Es );
evot_assert(
	! empty( $sub91Es['ok'] )
	&& 100.0 === (float) ( $sub91Es['coverage']['es'] ?? 0 )
	&& ! array_key_exists( 'fr', (array) ( $sub91Es['coverage'] ?? array() ) )
	&& ! ArchiveTranslator::isArchiveIndexable( 'fr', -91 )
	&& is_array( get_transient( 'evot_arc_work_91' ) ),
	'v1.5.3 P1-3: submitting es only does NOT write 0.0 for untouched fr and keeps transient alive until all active langs finish'
);
Options::patch( array( 'indexation_gate_pct' => 95 ) );

// Now submit fr using FULL 40-char seg_hashes (no short IDs!) -> resolves cleanly, completes archive, and deletes transient!
$t91FrFull = array(
	BundleStore::hash( 'Marble Tables Studio' ) => array( 'fr' => 'Studio Tables en Marbre' ),
	BundleStore::hash( 'Marble Tables' )        => array( 'fr' => 'Tables en Marbre' ),
);
$sub91Fr = ArchiveTranslator::submitArchiveTranslations( -91, $t91FrFull, array( 'fr' ) );
evot_assert(
	! empty( $sub91Fr['ok'] )
	&& ! empty( $sub91Fr['complete'] )
	&& 100.0 === (float) ( $sub91Fr['coverage']['fr'] ?? 0 )
	&& ArchiveTranslator::isArchiveIndexable( 'fr', -91 )
	&& false === get_transient( 'evot_arc_work_91' ),
	'v1.5.3 P1-3: submitArchiveTranslations resolves full 40-char seg_hash and deletes transient once all active langs complete'
);

// Already-complete archive queried explicitly does NOT decrement remaining_archives below actual incomplete count (-92 + product CPT)!
$recheckComplete91 = ArchiveTranslator::extractArchiveWork( -91, array( 'es', 'fr' ), $arc91Html );
$expectedRem91     = 0;
foreach ( ArchiveTranslator::enumerate() as $ea ) {
	if ( ! ArchiveTranslator::archiveComplete( (int) $ea['key'], array( 'es', 'fr' ) ) ) {
		++$expectedRem91;
	}
}
evot_assert(
	! empty( $recheckComplete91['ok'] )
	&& ! empty( $recheckComplete91['complete'] )
	&& $expectedRem91 === (int) $recheckComplete91['remaining_archives'],
	'v1.5.3 P1-3: already-complete archive in extractArchiveWork does NOT erroneously decrement remaining_archives'
);

// 16. P1-4: cptTypes() honors sitemap_exclude_cpts & enumerate() skips exclude_paths URLs.
Options::patch( array( 'sitemap_exclude_cpts' => 'ps_item, product' ) );
evot_assert( ! in_array( 'product', ArchiveTranslator::cptTypes(), true ), 'v1.5.3 P1-4: cptTypes() excludes CPTs listed in sitemap_exclude_cpts' );
Options::patch( array( 'sitemap_exclude_cpts' => 'ps_item', 'exclude_paths' => "/category/marble-tables/\n/product/" ) );
$enumEx = ArchiveTranslator::enumerate();
$exFound = false;
foreach ( $enumEx as $ea ) {
	if ( -91 === (int) $ea['key'] || 'product' === (string) $ea['id'] ) {
		$exFound = true;
	}
}
evot_assert( ! $exFound && 1 === count( $enumEx ) && -92 === (int) $enumEx[0]['key'], 'v1.5.3 P1-4: enumerate() skips both term and CPT archives matching exclude_paths' );
Options::patch( array( 'exclude_paths' => '' ) );

// 17. P1-5: DomExtractor::extractBundle() does NOT pollute archive URLs with site-wide js_ui, while preserving homepage js_ui & explicit include_js override!
\EvolutionTranslate\FormBridge::clearJsStrings();
\EvolutionTranslate\FormBridge::registerJsStrings( 'drawer', array( 'Selected {count} items' ) );
$bHtml = '<!doctype html><html><body><h1>Archive Page</h1></body></html>';
$bArc  = DomExtractor::extractBundle( 0, 'https://example.com/category/guides/', array( 'es' ), $bHtml, false );
$bHome = DomExtractor::extractBundle( 0, 'https://example.com/', array( 'es' ), $bHtml, false );
$bOpt  = DomExtractor::extractBundle( 0, 'https://example.com/category/guides/', array( 'es' ), $bHtml, false, array( 'include_js' => true ) );
$hasJsUi = static function ( array $bundle ): bool {
	foreach ( (array) ( $bundle['segments'] ?? array() ) as $seg ) {
		if ( 'js_ui' === (string) ( $seg['ctx'] ?? '' ) ) {
			return true;
		}
	}
	return false;
};
evot_assert( ! $hasJsUi( $bArc ), 'v1.5.3 P1-5: extractBundle(0, archive URL) excludes site-wide js_ui strings' );
evot_assert( $hasJsUi( $bHome ), 'v1.5.3 P1-5: extractBundle(0, home_url) still includes site-wide js_ui strings' );
evot_assert( $hasJsUi( $bOpt ), 'v1.5.3 P1-5: extractBundle(..., include_js=true) honors explicit opt-in' );
\EvolutionTranslate\FormBridge::clearJsStrings();

// 18. P1-6: TM fuzzy hints attached per-item (`$item['hints'][$lc]`) so LlmClient emits `"ref":` in LLM prompt!
if ( isset( $v151memDb ) && is_object( $v151memDb ) ) {
	$GLOBALS['wpdb'] = $v151memDb;
	$v151memDb->segments = array();
	$v151memDb->tm       = array();
	$v151memDb->nextId   = 1;
	// Donor with singular 1 -> target with plural 5: same TM skeleton, refused by CLDR plural guard, returned as fuzzy hint!
	$v151memDb->addSegment(
		'es',
		'Showing 1 sofa model in our 2026 showroom',
		'Mostrando 1 modelo de sofá en nuestra sala de exposición 2026',
		2,
		'body',
		0
	);
	Options::patch( array( 'target_langs' => array( 'es' ), 'translate_archives' => 1, 'llm_api_key' => 'evot-unit-mock-token-local' ) );
	$fuzzySrc = 'Showing 5 sofa model in our 2026 showroom';
	$GLOBALS['_evot_mock_http_body']   = '<!doctype html><html><body><p>' . $fuzzySrc . '</p></body></html>';
	$GLOBALS['_evot_mock_http_calls']  = array();
	$GLOBALS['_evot_mock_llm_payload'] = array( '1' => 'Mostrando 5 modelos de sofá en nuestra sala de exposición 2026' );
	ArchiveTranslator::scanOne(
		array( 'key' => -784, 'url' => 'https://example.com/category/linen-sofas/', 'label' => 'Linen (category)', 'kind' => 'term', 'id' => 784 ),
		array( 'es' )
	);
	$sentPromptJson = wp_json_encode( $GLOBALS['_evot_mock_http_calls'][0]['body'] ?? array() );
	evot_assert(
		false !== strpos( (string) $sentPromptJson, '\"ref\"' )
		&& false !== strpos( (string) $sentPromptJson, 'sala de exposici' ),
		'v1.5.3 P1-6: ArchiveTranslator::scanOne attaches TM fuzzy hints per-item so LlmClient sends `ref` to LLM'
	);
	$GLOBALS['wpdb'] = $mockDb;
}

// 19. P1-7: CacheBridge::purgeUrls() respects cache_synergy, clears Yoast sitemap cache, and ArchiveTranslator never calls purgeAll()!
Options::patch( array( 'cache_synergy' => 1 ) );
WPSEO_Sitemaps_Cache::$calls = array();
$purgedOn = \EvolutionTranslate\CacheBridge::purgeUrls(
	array( 'https://example.com/category/guides/', 'https://example.com/es/category/guides/', 'https://example.com/category/guides/' ),
	array( 'es' )
);
evot_assert(
	2 === count( $purgedOn ) && array( 'clear' ) === WPSEO_Sitemaps_Cache::$calls,
	'v1.5.3 P1-7: CacheBridge::purgeUrls() deduplicates URLs and clears Yoast sitemap cache when cache_synergy=1'
);
Options::patch( array( 'cache_synergy' => 0 ) );
WPSEO_Sitemaps_Cache::$calls = array();
$purgedOff = \EvolutionTranslate\CacheBridge::purgeUrls( array( 'https://example.com/category/guides/' ), array( 'es' ) );
evot_assert(
	empty( $purgedOff ) && array( 'clear' ) === WPSEO_Sitemaps_Cache::$calls,
	'v1.5.3 P1-7: CacheBridge::purgeUrls() skips page purge when cache_synergy=0 while still syncing Yoast sitemap cache'
);
Options::patch( array( 'cache_synergy' => 1 ) );
evot_assert(
	false === strpos( $arcSrc53, 'CacheBridge::purgeAll(' ) && false !== strpos( $arcSrc53, 'CacheBridge::purgeUrls(' ),
	'v1.5.3 P1-7: ArchiveTranslator uses targeted CacheBridge::purgeUrls() with zero purgeAll() calls'
);

// 20. P1-8: scanAll() returns ok=false immediately when archive channel is disabled.
Options::patch( array( 'translate_archives' => 0, 'llm_api_key' => 'evot-unit-mock-token-local' ) );
$scanAllDisabled = ArchiveTranslator::scanAll( array( 'es' ) );
evot_assert( empty( $scanAllDisabled['ok'] ), 'v1.5.3 P1-8: scanAll() rejects immediately when translate_archives=0' );

// 21. P2-1..P2-7 regression assertions.
// P2-1: scanOne rejects empty URL.
Options::patch( array( 'translate_archives' => 1 ) );
$emptyUrlRes = ArchiveTranslator::scanOne( array( 'key' => -5, 'url' => '   ', 'label' => 'Empty' ), array( 'es' ) );
evot_assert( empty( $emptyUrlRes['ok'] ) && 'invalid_archive_or_langs' === (string) ( $emptyUrlRes['error'] ?? '' ), 'v1.5.3 P2-1: scanOne rejects empty archive URL' );

// P2-2: Rest::postArchivesScan parseBoolArg, Rest::getArchivesWork langs+exclude_keys, Rest::postArchivesSubmit 403 when disabled.
ArchiveTranslator::autoCancel();
$scanBoolReq = new WP_REST_Request( array( 'auto' => 'false', 'cancel' => 'false', 'force' => 'false', 'budget' => 5 ) );
Options::patch( array( 'translate_archives' => 0 ) );
$scanBoolResp = \EvolutionTranslate\Rest::postArchivesScan( $scanBoolReq );
evot_assert(
	400 === $scanBoolResp->get_status()
	&& null === ArchiveTranslator::autoState()
	&& ! array_key_exists( 'cancelled', (array) $scanBoolResp->get_data() ),
	'v1.5.3 P2-2: postArchivesScan parses string "false" for auto/cancel/force via parseBoolArg'
);
$subDisResp = \EvolutionTranslate\Rest::postArchivesSubmit( new WP_REST_Request( array( 'key' => -91, 't' => array( 'abc' => array( 'es' => 'x' ) ) ) ) );
evot_assert( 403 === $subDisResp->get_status(), 'v1.5.3 P2-2: postArchivesSubmit returns HTTP 403 when translate_archives_disabled' );

Options::patch( array( 'translate_archives' => 1, 'target_langs' => array( 'es', 'fr' ), 'archive_taxonomies' => array( 'category' ) ) );
$GLOBALS['_evot_mock_terms']      = array(
	(object) array( 'term_id' => 93, 'name' => 'Bar Stools', 'taxonomy' => 'category', 'count' => 2 ),
	(object) array( 'term_id' => 94, 'name' => 'Lounge Chairs', 'taxonomy' => 'category', 'count' => 2 ),
);
$GLOBALS['_evot_mock_term_links'] = array(
	93 => 'https://example.com/category/bar-stools/',
	94 => 'https://example.com/category/lounge-chairs/',
);
$GLOBALS['_evot_mock_http_body'] = '<!doctype html><html><body><h1>Lounge Chairs</h1></body></html>';
$workQReq  = new WP_REST_Request( array(), array( 'langs' => 'es', 'exclude_keys' => '-93' ) );
$workQResp = \EvolutionTranslate\Rest::getArchivesWork( $workQReq );
$workQData = (array) $workQResp->get_data();
evot_assert(
	200 === $workQResp->get_status()
	&& -94 === (int) ( $workQData['key'] ?? 0 )
	&& array( 'es' ) === (array) ( $workQData['langs'] ?? array() ),
	'v1.5.3 P2-2: getArchivesWork reads query langs and exclude_keys cleanly'
);

// P2-3: 32/64-bit safe cptCoverageKey formula.
$expectedCptKey = -( ArchiveTranslator::CPT_KEY_BASE + 1 + ( ( crc32( 'product' ) & 0x7fffffff ) % ( ArchiveTranslator::CPT_KEY_BASE - 1 ) ) );
evot_assert(
	$expectedCptKey === ArchiveTranslator::cptCoverageKey( 'product' ),
	'v1.5.3 P2-3: cptCoverageKey uses 32/64-bit safe bitwise mask formula'
);

// P2-4: uninstall.php deletes archive work transients on wipe.
$uninstallSrc53b = (string) file_get_contents( EVOT_DIR . 'uninstall.php' );
evot_assert(
	false !== strpos( $uninstallSrc53b, 'evot\_arc\_work\_%' )
	&& false !== strpos( $uninstallSrc53b, 'timeout\_evot\_arc\_work\_%' ),
	'v1.5.3 P2-4: uninstall.php wipes _transient_evot_arc_work_% and timeout transients'
);

// P2-5 & P2-6: Admin.php data attributes + admin.js gated polling, single archAutoTimer, generation guard, and ended-first-leg handling.
$adminSrc53b = (string) file_get_contents( EVOT_DIR . 'includes/Admin.php' );
$adminJs53b  = (string) file_get_contents( EVOT_DIR . 'includes/Assets/admin.js' );
evot_assert(
	false !== strpos( $adminSrc53b, 'data-archive-auto-active="1"' )
	&& false !== strpos( $adminSrc53b, 'data-archive-last-note=' )
	&& false !== strpos( $adminJs53b, "getAttribute('data-archive-auto-active') === '1'" )
	&& false !== strpos( $adminJs53b, 'var archAutoTimer = null;' )
	&& false !== strpos( $adminJs53b, 'clearTimeout(archAutoTimer)' )
	&& false !== strpos( $adminJs53b, 'var archAutoGen = 0;' )
	&& false !== strpos( $adminJs53b, 'res.leg.finished || res.leg.cancelled || res.leg.stopped' ),
	'v1.5.3 P2-5/P2-6: Admin.php & admin.js gate initial /archives fetch, deduplicate poll timer with generation guard, and avoid duplicate toast on ended first leg'
);

// =========================================================================
// Independent Review Pass Regression Assertions (Bugs 1..9)
// =========================================================================

// R1: Yoast string 'off'/'false' values in wpseo_titles MUST NOT falsely mark term/CPT archives as noindex.
update_option( 'wpseo_titles', array( 'noindex-tax-category' => 'off', 'noindex-ptarchive-product' => 'false' ), false );
evot_assert(
	! SeoHead::isTermMarkedNoindex( 5, 'category' ) && ! SeoHead::isCptArchiveMarkedNoindex( 'product' ),
	'v1.5.3 R1: Yoast wpseo_titles string "off"/"false" is NOT treated as noindex'
);
update_option( 'wpseo_titles', array(), false );

// R2: scanOne() surfaces budget_stopped=true when deadline expires inside LlmClient, and whitespace-only/unmatched unit translations mark lang failed (no 0.0 under gate=0).
Options::patch( array( 'indexation_gate_pct' => 0, 'target_langs' => array( 'es' ), 'translate_archives' => 1, 'llm_api_key' => 'evot-unit-mock-token-local' ) );
$GLOBALS['_evot_mock_http_body']  = '<!doctype html><html><body><h1>Budget Surface Test</h1></body></html>';
$dlSurfaceRes = ArchiveTranslator::scanOne(
	array( 'key' => -790, 'url' => 'https://example.com/category/budget-surface/', 'label' => 'Budget (category)' ),
	array( 'es' ),
	false,
	microtime( true ) - 1.0
);
evot_assert(
	empty( $dlSurfaceRes['ok'] ) && ! empty( $dlSurfaceRes['budget_stopped'] ),
	'v1.5.3 R2: scanOne() surfaces budget_stopped=true when deadline cuts off LlmClient dispatch'
);
Options::patch( array( 'indexation_gate_pct' => 95 ) );

// R3: extractArchiveWork() drops deleted ghost segments from cached all_hashes when archive HTML shrinks within transient TTL.
Options::patch( array( 'target_langs' => array( 'es' ), 'translate_archives' => 1, 'archive_taxonomies' => array( 'category' ), 'llm_api_key' => '' ) );
$GLOBALS['_evot_mock_terms']      = array( (object) array( 'term_id' => 95, 'name' => 'Edited Archive', 'taxonomy' => 'category', 'count' => 2 ) );
$GLOBALS['_evot_mock_term_links'] = array( 95 => 'https://example.com/category/edited-archive/' );
$arc95Before = '<!doctype html><html><body><h1>Edited Archive</h1><p>Keep Paragraph</p><p>Deleted Ghost Paragraph</p></body></html>';
$arc95After  = '<!doctype html><html><body><h1>Edited Archive</h1><p>Keep Paragraph</p></body></html>';
ArchiveTranslator::extractArchiveWork( -95, array( 'es' ), $arc95Before );
$w95After = ArchiveTranslator::extractArchiveWork( -95, array( 'es' ), $arc95After );
$t95After = array();
foreach ( (array) ( $w95After['items'] ?? array() ) as $it ) {
	$t95After[ $it['id'] ] = array( 'es' => 'ES-' . $it['s'] );
}
$sub95After = ArchiveTranslator::submitArchiveTranslations( -95, $t95After, array( 'es' ) );
evot_assert(
	! empty( $sub95After['ok'] )
	&& ! empty( $sub95After['complete'] )
	&& 100.0 === (float) ( $sub95After['coverage']['es'] ?? 0 ),
	'v1.5.3 R3: edited archive drops removed ghost segments from cached all_hashes so submitting remaining segments reaches 100%'
);

// R4: submitArchiveTranslations() returns distinct archive_fetch_failed (HTTP 400) when transient expired & loopback fails, and no_target_langs for invalid langs; Rest accepts string `lang`.
delete_transient( 'evot_arc_work_95' );
$GLOBALS['_evot_mock_http_body'] = '';
$subFetchFailResp = \EvolutionTranslate\Rest::postArchivesSubmit(
	new WP_REST_Request( array( 'key' => -95, 'lang' => 'es', 't' => array( 'deadbeef' => array( 'es' => 'Hola' ) ) ) )
);
$subFetchFailData = (array) $subFetchFailResp->get_data();
evot_assert(
	400 === $subFetchFailResp->get_status()
	&& 'all_rejected' !== (string) ( $subFetchFailData['error'] ?? '' )
	&& '' !== (string) ( $subFetchFailData['error'] ?? '' ),
	'v1.5.3 R4: submitArchiveTranslations returns fetch error (HTTP 400, not 422 all_rejected) when transient expired & fallback fetch fails'
);
$subBadLangRes = ArchiveTranslator::submitArchiveTranslations( -95, array( 'deadbeef' => array( 'zz' => 'Hola' ) ), array( 'zz' ) );
evot_assert(
	empty( $subBadLangRes['ok'] ) && 'no_target_langs' === (string) ( $subBadLangRes['error'] ?? '' ),
	'v1.5.3 R4: submitArchiveTranslations returns no_target_langs when requested langs are all invalid'
);

// R5: Never-scanned archive that is already 100% in global.php (0 newly saved segments) STILL triggers CacheBridge::purgeUrls() upon unlocking coverage!
$GLOBALS['_evot_mock_terms']      = array( (object) array( 'term_id' => 96, 'name' => 'Zero Save Unlock', 'taxonomy' => 'category', 'count' => 2 ) );
$GLOBALS['_evot_mock_term_links'] = array( 96 => 'https://example.com/category/zero-save-unlock/' );
$arc96Html = '<!doctype html><html><body><h1>Edited Archive</h1></body></html>'; // already in es global.php from R3!
Options::patch( array( 'cache_synergy' => 1, 'target_langs' => array( 'es' ), 'translate_archives' => 1 ) );
WPSEO_Sitemaps_Cache::$calls = array();
$w96Unlock = ArchiveTranslator::extractArchiveWork( -96, array( 'es' ), $arc96Html );
evot_assert(
	! empty( $w96Unlock['ok'] )
	&& ! empty( $w96Unlock['complete'] )
	&& 0 === (int) ( $w96Unlock['autofilled'] ?? -1 )
	&& array( 'clear' ) === WPSEO_Sitemaps_Cache::$calls,
	'v1.5.3 R5: extractArchiveWork purges archive URLs & sitemap cache when previously-unscanned archive unlocks at 100% with 0 new saves'
);

// R6: onRescanEvent() skips terms marked noindex or matching exclude_paths without making HTTP requests.
Options::patch( array( 'llm_api_key' => 'evot-unit-mock-token-local', 'translate_archives' => 1, 'archive_taxonomies' => array( 'category' ), 'exclude_paths' => '' ) );
$GLOBALS['_evot_mock_term_by']             = (object) array( 'term_id' => 96, 'name' => 'Noindex Term', 'taxonomy' => 'category', 'count' => 2 );
$GLOBALS['_evot_mock_term_meta'][96]['rank_math_robots'] = array( 'noindex' );
$GLOBALS['_evot_mock_http_calls']          = array();
ArchiveTranslator::onRescanEvent( 96, 'category' );
evot_assert( empty( $GLOBALS['_evot_mock_http_calls'] ), 'v1.5.3 R6: onRescanEvent skips noindex term without HTTP/LLM calls' );
unset( $GLOBALS['_evot_mock_term_meta'][96]['rank_math_robots'] );

Options::patch( array( 'exclude_paths' => '/category/zero-save-unlock/' ) );
$GLOBALS['_evot_mock_http_calls'] = array();
ArchiveTranslator::onRescanEvent( 96, 'category' );
evot_assert( empty( $GLOBALS['_evot_mock_http_calls'] ), 'v1.5.3 R6: onRescanEvent skips excluded-path term without HTTP/LLM calls' );
Options::patch( array( 'exclude_paths' => '' ) );

// R7: autoTick() stops immediately (sets finished_at, 0 cron re-arms) if channel is disabled or LLM key cleared mid-run, and autoStart() writes run_id.
ArchiveTranslator::autoCancel();
update_option(
	ArchiveTranslator::AUTO_OPT,
	array(
		'run_id'      => 'arc_test_midrun',
		'langs'       => array( 'es' ),
		'force'       => false,
		'started_at'  => time(),
		'updated_at'  => time(),
		'rounds'      => 1,
		'deadline'    => time() + 3600,
		'stall_since' => 0,
		'done_keys'   => array(),
		'last_note'   => 'running',
	),
	false
);
Options::patch( array( 'llm_api_key' => '' ) );
$GLOBALS['_evot_mock_cron'] = array();
ArchiveTranslator::autoTick();
$stoppedMidRun = ArchiveTranslator::autoState();
evot_assert(
	is_array( $stoppedMidRun ) && ! empty( $stoppedMidRun['finished_at'] ) && empty( $GLOBALS['_evot_mock_cron'] ),
	'v1.5.3 R7: autoTick() finishes immediately without re-arming when LLM key is cleared mid-run'
);

// R8: Same-second supersede (identical started_at, different run_id) is caught by autoRunLeg()!
Options::patch( array( 'llm_api_key' => 'evot-unit-mock-token-local', 'translate_archives' => 1, 'target_langs' => array( 'es' ), 'archive_taxonomies' => array( 'category' ) ) );
ArchiveTranslator::autoCancel();
$GLOBALS['_evot_mock_cron'] = array();
$GLOBALS['_evot_mock_filter_cb']['evot_archive_hide_empty'] = static function ( $val ) {
	$cur = get_option( ArchiveTranslator::AUTO_OPT, array() );
	if ( is_array( $cur ) ) {
		// Simulate cancel + restart within the exact same Unix second (`started_at` identical, `run_id` changed).
		$cur['run_id'] = 'arc_superseded_same_sec';
		update_option( ArchiveTranslator::AUTO_OPT, $cur, false );
	}
	return $val;
};
$sameSecRace = ArchiveTranslator::autoStart( array( 'es' ), false );
unset( $GLOBALS['_evot_mock_filter_cb']['evot_archive_hide_empty'] );
evot_assert(
	! empty( $sameSecRace['leg']['cancelled'] )
	&& 'arc_superseded_same_sec' === (string) ( ArchiveTranslator::autoState()['run_id'] ?? '' )
	&& empty( $GLOBALS['_evot_mock_cron'] ),
	'v1.5.3 R8: autoRunLeg() detects same-second supersede via unique run_id without overwriting newer marker'
);
ArchiveTranslator::autoCancel();

// R9: scanAll() purges archive URLs & sitemap cache when a never-scanned archive unlocks at 100% with 0 newly saved segments!
$GLOBALS['_evot_mock_terms']      = array( (object) array( 'term_id' => 97, 'name' => 'ScanAll Zero Save', 'taxonomy' => 'category', 'count' => 2 ) );
$GLOBALS['_evot_mock_term_links'] = array( 97 => 'https://example.com/category/scanall-zero-save/' );
$GLOBALS['_evot_mock_http_body']  = '<!doctype html><html><body><h1>Edited Archive</h1></body></html>';
Options::patch( array( 'cache_synergy' => 1, 'target_langs' => array( 'es' ), 'translate_archives' => 1, 'sitemap_exclude_cpts' => 'ps_item, product' ) );
WPSEO_Sitemaps_Cache::$calls = array();
$saUnlock = ArchiveTranslator::scanAll( array( 'es' ) );
evot_assert(
	! empty( $saUnlock['ok'] )
	&& 0 === (int) ( $saUnlock['saved_segments'] ?? -1 )
	&& ArchiveTranslator::isArchiveIndexable( 'es', -97 )
	&& array( 'clear' ) === WPSEO_Sitemaps_Cache::$calls,
	'v1.5.3 R9: scanAll() purges archive URLs & Yoast sitemap cache when never-scanned archive unlocks at 100% with 0 new saves'
);

// R10: Rest::postArchivesSubmit() accepts string `lang` (consistent with getArchivesWork) and returns 200.
$GLOBALS['_evot_mock_terms']      = array( (object) array( 'term_id' => 98, 'name' => 'String Lang Test', 'taxonomy' => 'category', 'count' => 2 ) );
$GLOBALS['_evot_mock_term_links'] = array( 98 => 'https://example.com/category/string-lang-test/' );
$arc98Html = '<!doctype html><html><body><h1>String Lang Test Heading</h1></body></html>';
$w98       = ArchiveTranslator::extractArchiveWork( -98, array( 'es' ), $arc98Html );
$sid98     = (string) ( $w98['items'][0]['id'] ?? '' );
$subStrResp = \EvolutionTranslate\Rest::postArchivesSubmit(
	new WP_REST_Request( array( 'key' => -98, 'lang' => 'es', 't' => array( $sid98 => array( 'es' => 'Encabezado Prueba Idioma' ) ) ) )
);
evot_assert(
	200 === $subStrResp->get_status() && ArchiveTranslator::isArchiveIndexable( 'es', -98 ),
	'v1.5.3 R10: Rest::postArchivesSubmit accepts string lang parameter and unlocks archive'
);

// P2-7: CHANGELOG.md reflects 35 s first leg + 120 s cron legs.
$changelog53 = (string) file_get_contents( EVOT_DIR . 'CHANGELOG.md' );
evot_assert(
	false === strpos( $changelog53, 'runs the first 120 s' )
	&& false !== strpos( $changelog53, '35 s (`AUTO_FIRST_LEG_BUDGET`)' )
	&& false !== strpos( $changelog53, '120 s `AUTO_LEG_BUDGET`' ),
	'v1.5.3 P2-7: CHANGELOG.md accurately documents 35 s first leg + 120 s cron legs'
);

// Restore mocks
$refLang53->setValue( null, $prevLang53 );
$refIsTrans53->setValue( null, $prevIsTrans53 );
$refOrigUri53->setValue( null, $v153PrevOrigUri );
$GLOBALS['_evot_mock_view']        = $v153PrevView;
$GLOBALS['_evot_mock_terms']       = $v153PrevTerms;
$GLOBALS['_evot_mock_term_links']  = $v153PrevLinks;
$GLOBALS['_evot_mock_term_by']     = $v153PrevTermBy;
$GLOBALS['_evot_mock_http_body']   = $v153PrevHttp;
$GLOBALS['_evot_mock_llm_payload'] = $v153PrevLlm;
$GLOBALS['_evot_mock_term_meta']   = $v153PrevTermMeta;
$GLOBALS['wpdb']                   = $v153PrevWpdb;
update_option( 'rank-math-options-titles', $v153PrevRmTitles, false );
update_option( 'wpseo_titles', $v153PrevYoastTitles, false );
update_option( 'wpseo_taxonomy_meta', array(), false );
ArchiveTranslator::autoCancel();
Options::patch(
	array(
		'translate_archives'   => 0,
		'archive_taxonomies'   => array(),
		'target_langs'         => array( 'es' ),
		'exclude_paths'        => $v153PrevExPaths,
		'sitemap_exclude_cpts' => $v153PrevExCpts,
		'cache_synergy'        => $v153PrevCacheSyn,
	)
);
