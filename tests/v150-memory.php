<?php
/**
 * v1.5.0 "token diet" — memory slice tests:
 *  C1 Glossary::buildPromptRules( $relevantText ) filtering + byte identity, buildMultiLangPromptRules determinism,
 *  C2 TranslationMemory::autofill / autofillMulti (verbatim, skeleton substitution, refusals, integrity, hints),
 *  C3 BundleStore evot_tm skeleton index + bounded back-fill (mock wpdb query log).
 *
 * Included from tests/run-tests.php (reuses evot_assert(), evot_mock_wpdb_prepare() and the WP shims).
 */

declare(strict_types=1);

require_once EVOT_DIR . 'includes/TranslationMemory.php';

use EvolutionTranslate\BundleStore as V150MemBundleStore;
use EvolutionTranslate\Glossary as V150MemGlossary;
use EvolutionTranslate\Options as V150MemOptions;
use EvolutionTranslate\TranslationMemory as V150MemTM;

$v150memPrevOptions = $GLOBALS['_evot_mock_options'];
$v150memPrevWpdb    = $GLOBALS['wpdb'] ?? null;

V150MemOptions::patch(
	array(
		'protected_terms'   => "AcmeBrand\nZenith Pro\nH&M",
		'glossary_json'     => wp_json_encode(
			array(
				'sofa'        => array( 'es' => 'sofá', 'fr' => 'canapé' ),
				'lead time'   => array( 'es' => 'plazo de entrega', 'fr' => 'délai de fabrication' ),
				'upholstery'  => 'tapicería',
			)
		),
		'llm_tone'          => 'b2b_trade',
		'llm_custom_prompt' => 'Never use exclamation marks.',
		'brand_context'     => 'Contract furniture manufacturer.',
	)
);

// ---------------------------------------------------------------------------------------------
// C1. buildPromptRules(): byte-identical to the v1.4.5 algorithm when $relevantText === ''.
// ---------------------------------------------------------------------------------------------
$v150memLegacyRules = static function ( string $lang, array $overrides = array() ): string {
	$info          = \EvolutionTranslate\Languages::get( $lang );
	$langLabel     = $info ? "{$info['name_en']} ({$info['native']}, locale {$info['locale']})" : $lang;
	$brandCtx      = trim( (string) ( $overrides['brand_context'] ?? V150MemOptions::get( 'brand_context', '' ) ) );
	$tone          = (string) ( $overrides['llm_tone'] ?? V150MemOptions::get( 'llm_tone', 'editorial' ) );
	$customPrompt  = trim( (string) ( $overrides['llm_custom_prompt'] ?? V150MemOptions::get( 'llm_custom_prompt', '' ) ) );
	$protected     = V150MemGlossary::protectedTerms();
	$pairs         = V150MemGlossary::pairsForLang( $lang );
	$transcreation = (bool) V150MemOptions::get( 'transcreation_seo', 1 );
	$lines         = array();
	$lines[]       = "Target Language: {$langLabel}.";
	$lines[]       = 'Language Register & Idiom Guide: ' . V150MemGlossary::languageStyleGuide( $lang );
	$lines[]       = V150MemGlossary::toneInstruction( $tone );
	if ( '' !== $brandCtx ) {
		$lines[] = "Site & Brand Context: {$brandCtx}";
	}
	$lines[] = 'Dual-Track Localization Rules:';
	if ( $transcreation ) {
		$lines[] = '1. TRACK A (SEO/GEO Transcreation — role = title | meta_desc | jsonld): Do NOT translate literally word-for-word. Rewrite using high-intent native buyer search keywords in the target market while STRICTLY respecting Google display limits (title <= 65 characters, meta_desc <= 158 characters) AND ALWAYS keeping the brand name intact if present in the source.';
	} else {
		$lines[] = '1. Keep SEO title <= 65 characters (preserving brand name if present) and meta_desc <= 158 characters.';
	}
	$lines[] = '2. TRACK B (Whole-Sentence Block & Inline Tag Reordering — role = block | body | alt | attr): Perform idiomatic page-context semantic localization with consistent core terminology across every segment. When an input contains numbered inline placeholders like `<b1>...</b1>`, `<a1>...</a1>`, `<em1>...</em1>`, or `<span1>...</span1>`, you MUST preserve every placeholder tag pair intact, and you MAY freely reorder them to produce 100% natural target-language sentence word order. Never invent, drop, or rename HTML tags.';
	$lines[] = '3. Preserve ALL model/SKU codes (e.g. M205, B100, CT01, 40HQ, 20GP), percentages, certifications (ISO 9001, FSC-C000000, BS 5852, CAL 117), dimensions, emails, and phone numbers verbatim.';
	if ( $protected ) {
		$lines[] = '4. Protected Brand/Entity Terms (MUST keep verbatim whenever present in source): ' . implode( ', ', $protected ) . '.';
	}
	if ( $pairs ) {
		$gParts = array();
		foreach ( $pairs as $k => $v ) {
			$gParts[] = "\"{$k}\" => \"{$v}\"";
		}
		$lines[] = '5. Mandatory Domain Glossary: ' . implode( '; ', $gParts ) . '.';
	}
	if ( '' !== $customPrompt ) {
		$lines[] = '6. Site Owner Custom Style & Correction Notes (highest priority): ' . $customPrompt;
	}
	return implode( "\n", $lines );
};

foreach ( array( 'es', 'fr', 'ru', 'xx' ) as $v150memLc ) {
	evot_assert(
		$v150memLegacyRules( $v150memLc ) === V150MemGlossary::buildPromptRules( $v150memLc )
			&& V150MemGlossary::buildPromptRules( $v150memLc ) === V150MemGlossary::buildPromptRules( $v150memLc, array(), '' ),
		"v150-memory C1: buildPromptRules('{$v150memLc}') with empty relevantText is byte-identical to v1.4.5"
	);
}
$v150memOv = array( 'llm_tone' => 'literal', 'llm_custom_prompt' => 'Override note.', 'brand_context' => 'Override ctx.' );
evot_assert( $v150memLegacyRules( 'de', $v150memOv ) === V150MemGlossary::buildPromptRules( 'de', $v150memOv ), 'v150-memory C1: byte identity also holds with UI overrides' );

$v150memFull = V150MemGlossary::buildPromptRules( 'es' );
evot_assert(
	false !== strpos( $v150memFull, 'Zenith Pro' ) && false !== strpos( $v150memFull, '"lead time" => "plazo de entrega"' ) && false !== strpos( $v150memFull, '"upholstery" => "tapicería"' ),
	'v150-memory C1: unfiltered rules still list every protected term and glossary pair'
);

$v150memFiltered = V150MemGlossary::buildPromptRules( 'es', array(), 'Our ACMEBRAND Sofa ships in 4 weeks.' );
evot_assert(
	false !== strpos( $v150memFiltered, 'Protected Brand/Entity Terms (MUST keep verbatim whenever present in source): AcmeBrand.' )
		&& false === strpos( $v150memFiltered, 'Zenith Pro' )
		&& false === strpos( $v150memFiltered, 'H&M' )
		&& false !== strpos( $v150memFiltered, '5. Mandatory Domain Glossary: "sofa" => "sofá".' )
		&& false === strpos( $v150memFiltered, '"lead time"' )
		&& false === strpos( $v150memFiltered, 'upholstery' ),
	'v150-memory C1: relevantText keeps only protected terms / glossary pairs occurring case-insensitively in the text'
);
evot_assert( strlen( $v150memFiltered ) < strlen( $v150memFull ), 'v150-memory C1: filtered rules are shorter (token diet)' );

$v150memNone = V150MemGlossary::buildPromptRules( 'es', array(), 'Nothing relevant here at all.' );
evot_assert(
	false === strpos( $v150memNone, '4. Protected' ) && false === strpos( $v150memNone, '5. Mandatory' )
		&& false !== strpos( $v150memNone, '3. Preserve ALL model/SKU codes' ) && false !== strpos( $v150memNone, '6. Site Owner Custom Style' ),
	'v150-memory C1: no matching terms => protected/glossary lines omitted, SKU rule and owner notes kept'
);
$v150memEntity = V150MemGlossary::buildPromptRules( 'es', array(), 'Collab with H&amp;M and zenith   PRO line' );
evot_assert(
	false !== strpos( $v150memEntity, 'H&M' ) && false !== strpos( $v150memEntity, 'Zenith Pro' ),
	'v150-memory C1: matching is entity-decoded and whitespace-insensitive'
);
evot_assert(
	V150MemGlossary::buildPromptRules( 'es', array(), 'Sofa by AcmeBrand' ) === V150MemGlossary::buildPromptRules( 'es', array(), 'Sofa by AcmeBrand' ),
	'v150-memory C1: filtered output is deterministic'
);
evot_assert(
	array( 'AcmeBrand' ) === V150MemGlossary::filterTermsForText( array( 'AcmeBrand', 'Other' ), 'acmebrand' )
		&& array( 'a', 'b' ) === V150MemGlossary::filterTermsForText( array( 'a', 'b' ), '' )
		&& array( 'sofa' => 'sofá' ) === V150MemGlossary::filterPairsForText( array( 'sofa' => 'sofá', 'bed' => 'cama' ), 'SOFA set' ),
	'v150-memory C1: filterTermsForText()/filterPairsForText() helpers'
);

// C1. buildMultiLangPromptRules().
$v150memMulti = V150MemGlossary::buildMultiLangPromptRules( array( 'es', 'fr', 'ru' ), array(), 'AcmeBrand sofa with short lead time' );
evot_assert(
	0 === strpos( $v150memMulti, 'Target Languages: es = Spanish (' )
		&& false !== strpos( $v150memMulti, 'fr = French (' )
		&& false !== strpos( $v150memMulti, 'ru = Russian (' )
		&& 1 === substr_count( $v150memMulti, 'TRACK A' )
		&& 1 === substr_count( $v150memMulti, 'TRACK B' )
		&& 1 === substr_count( $v150memMulti, '3. Preserve ALL model/SKU codes' )
		&& 1 === substr_count( $v150memMulti, 'Protected Brand/Entity Terms' )
		&& 1 === substr_count( $v150memMulti, V150MemGlossary::toneInstruction( 'b2b_trade' ) )
		&& 1 === substr_count( $v150memMulti, 'Site & Brand Context: Contract furniture manufacturer.' )
		&& 1 === substr_count( $v150memMulti, 'Never use exclamation marks.' ),
	'v150-memory C1: multi-lang rules emit shared rules exactly once'
);
evot_assert(
	false !== strpos( $v150memMulti, "\n[es]\n- Language Register & Idiom Guide: " . V150MemGlossary::languageStyleGuide( 'es' ) )
		&& false !== strpos( $v150memMulti, "\n[fr]\n" )
		&& false !== strpos( $v150memMulti, "\n[ru]\n" )
		&& false === strpos( $v150memMulti, '[es] ' ) && 1 === substr_count( $v150memMulti, V150MemGlossary::langLabel( 'es' ) )
		&& false !== strpos( $v150memMulti, '- Language Register & Idiom Guide: ' . V150MemGlossary::languageStyleGuide( 'ru' ) )
		&& false !== strpos( $v150memMulti, '"sofa" => "sofá"; "lead time" => "plazo de entrega"' )
		&& false !== strpos( $v150memMulti, '"sofa" => "canapé"; "lead time" => "délai de fabrication"' )
		&& false === strpos( $v150memMulti, 'upholstery' )
		&& false === strpos( $v150memMulti, 'Zenith Pro' ),
	'v150-memory C1: per-language blocks carry label, register guide and filtered glossary pairs'
);
evot_assert(
	strpos( $v150memMulti, '[es]' ) < strpos( $v150memMulti, '[fr]' ) && strpos( $v150memMulti, '[fr]' ) < strpos( $v150memMulti, '[ru]' )
		&& strrpos( $v150memMulti, 'Never use exclamation marks.' ) > strpos( $v150memMulti, '[ru]' ),
	'v150-memory C1: language order preserved; owner notes placed last (highest priority)'
);
evot_assert(
	$v150memMulti === V150MemGlossary::buildMultiLangPromptRules( array( 'es', 'fr', 'ru' ), array(), 'AcmeBrand sofa with short lead time' )
		&& $v150memMulti === V150MemGlossary::buildMultiLangPromptRules( array( 'es', 'ES', 'fr', 'es', 'ru', '' ), array(), 'AcmeBrand sofa with short lead time' ),
	'v150-memory C1: multi-lang output deterministic and languages deduplicated'
);
evot_assert( '' === V150MemGlossary::buildMultiLangPromptRules( array() ) && '' === V150MemGlossary::buildMultiLangPromptRules( array( '', '!!' ) ), 'v150-memory C1: no languages => empty rules' );
$v150memSingles = strlen( V150MemGlossary::buildPromptRules( 'es' ) ) + strlen( V150MemGlossary::buildPromptRules( 'fr' ) ) + strlen( V150MemGlossary::buildPromptRules( 'ru' ) );
evot_assert(
	strlen( V150MemGlossary::buildMultiLangPromptRules( array( 'es', 'fr', 'ru' ) ) ) < (int) ( $v150memSingles * 0.6 ),
	'v150-memory C1: one 3-language rule block is < 60% of three single-language blocks'
);
$v150memMultiOv = V150MemGlossary::buildMultiLangPromptRules( array( 'es' ), array( 'llm_tone' => 'literal', 'llm_custom_prompt' => 'OV-NOTE', 'brand_context' => '' ) );
evot_assert(
	false !== strpos( $v150memMultiOv, V150MemGlossary::toneInstruction( 'literal' ) ) && false !== strpos( $v150memMultiOv, 'OV-NOTE' ) && false === strpos( $v150memMultiOv, 'Site & Brand Context' ),
	'v150-memory C1: multi-lang honours UI overrides (tone, custom notes, empty brand context)'
);

// ---------------------------------------------------------------------------------------------
// Mock wpdb with query log (segments + evot_tm), strict prepare().
// ---------------------------------------------------------------------------------------------
$v150memDb = new class() {
	public $prefix   = 'wp_';
	public $segments = array();
	public $tm       = array();
	public $log      = array();
	public $nextId   = 1;

	public function prepare( string $query, ...$args ): array {
		return evot_mock_wpdb_prepare( $query, $args );
	}
	public function addSegment( string $lang, string $source, string $translated, int $status = 2, string $ctx = 'body', int $postId = 0 ): string {
		$hash             = V150MemBundleStore::hash( $source );
		$this->segments[] = array(
			'id'              => $this->nextId++,
			'lang'            => $lang,
			'seg_hash'        => $hash,
			'post_id'         => $postId,
			'ctx'             => $ctx,
			'source_text'     => $source,
			'translated_text' => $translated,
			'status'          => $status,
		);
		return $hash;
	}
	public function get_results( $q, $output = ARRAY_A ): array {
		$sql        = is_array( $q ) ? $q['sql'] : (string) $q;
		$args       = is_array( $q ) ? $q['args'] : array();
		$this->log[] = $sql;
		if ( false !== strpos( $sql, 'FROM wp_evot_tm t INNER JOIN wp_evot_segments s' ) ) {
			$lang  = (string) array_shift( $args );
			$limit = (int) array_pop( $args );
			$skels = array_flip( $args );
			$out   = array();
			foreach ( $this->tm as $t ) {
				if ( $t['lang'] !== $lang || ! isset( $skels[ $t['skel_hash'] ] ) ) {
					continue;
				}
				foreach ( $this->segments as $s ) {
					if ( $s['lang'] === $lang && $s['seg_hash'] === $t['seg_hash'] && (int) $s['status'] >= 1 && '' !== $s['translated_text'] ) {
						$out[] = $s + array( 'skel_hash' => $t['skel_hash'] );
					}
				}
			}
			usort(
				$out,
				static function ( $a, $b ) {
					return ( (int) $b['status'] <=> (int) $a['status'] ) ?: ( (int) $b['id'] <=> (int) $a['id'] );
				}
			);
			return array_slice( $out, 0, $limit );
		}
		if ( false !== strpos( $sql, 'WHERE id > %d ORDER BY id ASC LIMIT %d' ) ) {
			$out = array();
			foreach ( $this->segments as $s ) {
				if ( (int) $s['id'] > (int) $args[0] ) {
					$out[] = $s;
				}
			}
			return array_slice( $out, 0, (int) $args[1] );
		}
		if ( false !== strpos( $sql, 'post_id IN' ) ) {
			$lang  = (string) array_shift( $args );
			$limit = (int) array_pop( $args );
			$pids  = array_map( 'intval', $args );
			$out   = array();
			foreach ( array_reverse( $this->segments ) as $s ) {
				if ( $s['lang'] === $lang && in_array( (int) $s['post_id'], $pids, true ) && (int) $s['status'] >= 1 && '' !== $s['translated_text'] ) {
					$out[] = $s;
				}
			}
			return array_slice( $out, 0, $limit );
		}
		if ( false !== strpos( $sql, 'seg_hash IN' ) ) {
			$lang = (string) array_shift( $args );
			$out  = array();
			foreach ( $this->segments as $s ) {
				if ( $s['lang'] === $lang && in_array( $s['seg_hash'], $args, true ) ) {
					$out[] = $s;
				}
			}
			return $out;
		}
		return array();
	}
	public function query( $q ) {
		$sql         = is_array( $q ) ? $q['sql'] : (string) $q;
		$args        = is_array( $q ) ? $q['args'] : array();
		$this->log[] = $sql;
		if ( false !== strpos( $sql, 'INSERT INTO wp_evot_tm' ) ) {
			foreach ( array_chunk( $args, 3 ) as $tri ) {
				$found = false;
				foreach ( $this->tm as &$t ) {
					if ( $t['lang'] === $tri[0] && $t['seg_hash'] === $tri[1] ) {
						$t['skel_hash'] = $tri[2];
						$found          = true;
					}
				}
				unset( $t );
				if ( ! $found ) {
					$this->tm[] = array( 'lang' => $tri[0], 'seg_hash' => $tri[1], 'skel_hash' => $tri[2] );
				}
			}
			return count( $args ) / 3;
		}
		if ( false !== strpos( $sql, 'INSERT INTO wp_evot_segments' ) ) {
			list( $lang, $hash, $pid, $ctx, $src, $dst, $stat ) = $args;
			foreach ( $this->segments as &$s ) {
				if ( $s['lang'] === $lang && $s['seg_hash'] === $hash ) {
					$s['translated_text'] = $dst;
					$s['status']          = $stat;
					$s['ctx']             = $ctx;
					return 2;
				}
			}
			unset( $s );
			$this->segments[] = array(
				'id'              => $this->nextId++,
				'lang'            => $lang,
				'seg_hash'        => $hash,
				'post_id'         => (int) $pid,
				'ctx'             => $ctx,
				'source_text'     => $src,
				'translated_text' => $dst,
				'status'          => (int) $stat,
			);
			return 1;
		}
		return 0;
	}
};
$GLOBALS['wpdb'] = $v150memDb;

// ---------------------------------------------------------------------------------------------
// C2. Skeleton tokenizer & plural categories.
// ---------------------------------------------------------------------------------------------
$v150memTk = V150MemTM::tokenize( '<b1>Model M205-B</b1> ships 1,200 units in 2024, {count} left at 3.5m and ISO-9001.' );
evot_assert(
	is_array( $v150memTk ) && array( 'M205-B', '1,200', '2024', '3.5m', '9001' ) === $v150memTk['tokens']
		&& false !== strpos( $v150memTk['skeleton'], '<b1>' ) && false !== strpos( $v150memTk['skeleton'], '{count}' ),
	'v150-memory C2: tokenizer extracts numbers/SKU codes/years, never touches <b1> placeholders or {count}'
);
evot_assert(
	null === V150MemTM::tokenize( 'Hello world' ) && null === V150MemTM::tokenize( '2024' ) && null === V150MemTM::tokenize( '' ) && null === V150MemTM::tokenize( '[hash:abc]' ),
	'v150-memory C2: no skeleton for token-free text, pure numbers (no letters), empty or hash-placeholder sources'
);
evot_assert(
	V150MemTM::skeletonHash( 'Model M205 sofa' ) === V150MemTM::skeletonHash( "Model  M999\n sofa" )
		&& V150MemTM::skeletonHash( 'Model M205 sofa' ) !== V150MemTM::skeletonHash( 'Model M205 sofas' )
		&& '' === V150MemTM::skeletonHash( 'Plain words only' ),
	'v150-memory C2: skeleton hash is whitespace-normalized and exact on the remaining text'
);
evot_assert(
	'one' === V150MemTM::pluralCategory( 'ru', '21' ) && 'few' === V150MemTM::pluralCategory( 'ru', '3' ) && 'many' === V150MemTM::pluralCategory( 'ru', '13' )
		&& 'many' === V150MemTM::pluralCategory( 'ru', '5' ) && 'few' === V150MemTM::pluralCategory( 'pl', '22' ) && 'one' === V150MemTM::pluralCategory( 'pl', '1' )
		&& 'zero' === V150MemTM::pluralCategory( 'ar', '0' ) && 'two' === V150MemTM::pluralCategory( 'ar', '2' ) && 'few' === V150MemTM::pluralCategory( 'ar', '105' )
		&& 'one' === V150MemTM::pluralCategory( 'fr', '0' ) && 'one' === V150MemTM::pluralCategory( 'en', '1' ) && 'other' === V150MemTM::pluralCategory( 'es', '1,200' )
		&& 'x' === V150MemTM::pluralCategory( 'ja', '7' ) && 'v:5' === V150MemTM::pluralCategory( 'xx', '5' )
		&& null === V150MemTM::pluralCategory( 'ru', 'M205' ) && 'f:one' === V150MemTM::pluralCategory( 'en', '1.5' ) && 'f:other' === V150MemTM::pluralCategory( 'en', '2.5' )
		&& 'other' === V150MemTM::pluralCategory( 'pt-br', '7' ) && 'other' === V150MemTM::pluralCategory( 'pt', '0' ) && 'one' === V150MemTM::pluralCategory( 'pt-pt', '1' ),
	'v150-memory C2: conservative CLDR-style plural categories (ru/pl/ar/fr/en/ja, unknown=exact value, codes=null)'
);
evot_assert(
	1 === V150MemTM::countToken( 'Desde 2020 y 20 años, 1.5 y 1', '20' ) && 1 === V150MemTM::countToken( 'Desde 2020 y 20 años, 1.5 y 1', '1' ) && 1 === V150MemTM::countToken( '保証2年', '2' ),
	'v150-memory C2: token counting is boundary-aware (no hit inside 2020 or 1.5; CJK neighbours allowed)'
);

// ---------------------------------------------------------------------------------------------
// C3. saveSegments() keeps the skeleton index in sync (only tokenized sources).
// ---------------------------------------------------------------------------------------------
update_option( V150MemTM::BACKFILL_OPT, -1 );
$v150memSeed = array(
	array( 'source' => 'Model M205 sofa with 3 seats', 'translated' => 'Sofá modelo M205 con 3 plazas', 'ctx' => 'body' ),
	array( 'source' => 'Delivery in 2 weeks', 'translated' => 'Entrega en dos semanas', 'ctx' => 'body' ),
	array( 'source' => 'Size 5 x 5 cm', 'translated' => 'Tamaño 5 x 5 cm', 'ctx' => 'body' ),
	array( 'source' => 'Since 2005 with AcmeBrand', 'translated' => 'Desde 2005 con AcmeBrand (2005)', 'ctx' => 'body' ),
	array( 'source' => 'M205 Sofa | AcmeBrand', 'translated' => 'Sofá M205 | AcmeBrand', 'ctx' => 'title' ),
	array( 'source' => 'M1 sofa collection for hotel lobbies | AcmeBrand', 'translated' => 'Colección de sofás M1 para los vestíbulos de hoteles | AcmeBrand', 'ctx' => 'title' ),
	array( 'source' => '<b1>Model M205</b1> in stock: 12 units', 'translated' => '<b1>Modelo M205</b1> en stock: 12 unidades', 'ctx' => 'body' ),
	array( 'source' => 'Pack of 20 in 2020', 'translated' => 'Paquete de 20 en 2020', 'ctx' => 'body' ),
	array( 'source' => 'Rated 1st in 2023', 'translated' => 'Clasificado 1st en 2023', 'ctx' => 'body' ),
	array( 'source' => 'Our showroom is open every weekday for trade buyers', 'translated' => 'Nuestro showroom abre todos los días laborables para compradores profesionales', 'ctx' => 'body' ),
	array( 'source' => 'Hello world', 'translated' => 'Hola mundo', 'ctx' => 'body' ),
);
$v150memTitleLen = mb_strlen( $v150memSeed[5]['translated'], 'UTF-8' );
evot_assert( $v150memTitleLen <= 65 && $v150memTitleLen + 4 > 65, 'v150-memory fixture: title donor fits 65 chars but M1 -> M10000 pushes it over' );
$v150memSaveRes = V150MemBundleStore::saveSegments( 'es', $v150memSeed, 100, 2, true, false );
evot_assert( 11 === (int) $v150memSaveRes['saved'], 'v150-memory C3: saveSegments() still saves all rows' );
evot_assert( 9 === count( $v150memDb->tm ), 'v150-memory C3: saveSegments() indexes only the 9 sources with variable tokens (not token-free text)' );
$v150memTmInserts = array_filter( $v150memDb->log, static function ( $s ) { return false !== strpos( $s, 'INSERT INTO wp_evot_tm' ); } );
evot_assert( 1 === count( $v150memTmInserts ), 'v150-memory C3: index written with ONE batched multi-row upsert per saveSegments() call' );
evot_assert(
	false !== strpos( (string) file_get_contents( EVOT_DIR . 'includes/BundleStore.php' ), 'KEY lang_skel (lang, skel_hash)' ),
	'v150-memory C3: install() declares the indexed (lang, skel_hash) evot_tm table via dbDelta'
);
// Status-1 donor (older) + status-2 donor (newer) for the same skeleton.
V150MemBundleStore::saveSegments( 'es', array( array( 'source' => 'Chair C10 in oak', 'translated' => 'Silla C10 de roble (IA)', 'ctx' => 'body' ) ), 100, 1, true, false );
V150MemBundleStore::saveSegments( 'es', array( array( 'source' => 'Chair C11 in oak', 'translated' => 'Silla C11 en roble', 'ctx' => 'body' ) ), 100, 2, true, false );
V150MemBundleStore::saveSegments( 'ru', array( array( 'source' => 'Warranty 2 years', 'translated' => 'Гарантия 2 года', 'ctx' => 'body' ) ), 100, 2, true, false );
V150MemBundleStore::saveSegments( 'ja', array( array( 'source' => 'Warranty 2 years', 'translated' => '保証2年', 'ctx' => 'body' ) ), 100, 2, true, false );

// ---------------------------------------------------------------------------------------------
// C2. autofill().
// ---------------------------------------------------------------------------------------------
$v150memItem = static function ( string $source, string $ctx = 'body', array $extra = array() ): array {
	return array_merge( array( 'seg_hash' => V150MemBundleStore::hash( $source ), 'ctx' => $ctx, 'source' => $source ), $extra );
};
$v150memItems = array(
	$v150memItem( 'M205' ),
	$v150memItem( 'https://example.com/catalog.pdf', 'attr' ),
	$v150memItem( 'info@example.com' ),
	$v150memItem( '+86 123 4567 8900' ),
	$v150memItem( 'AcmeBrand' ),
	$v150memItem( 'Model M206 sofa with 4 seats' ),
	$v150memItem( 'Model M207 sofa with 1 seats' ),
	$v150memItem( 'Delivery in 3 weeks' ),
	$v150memItem( 'Size 5 x 6 cm' ),
	$v150memItem( 'Since 2006 with AcmeBrand' ),
	$v150memItem( 'M300 Sofa | AcmeBrand', 'title' ),
	$v150memItem( 'M300 Sofa | AcmeBrand', 'body', array( 'seg_hash' => sha1( 'other-ctx-variant' ) ) ),
	$v150memItem( 'M10000 sofa collection for hotel lobbies | AcmeBrand', 'title' ),
	$v150memItem( '<b1>Model M330</b1> in stock: 40 units' ),
	$v150memItem( 'Pack of 30 in 2020' ),
	$v150memItem( 'Rated 2nd in 2023' ),
	$v150memItem( 'Chair C12 in oak' ),
	$v150memItem( 'Model M205 sofa with 3 seats' ),
	$v150memItem( 'Our showroom is open every weekday for professional trade buyers', 'body', array( 'post_id' => 100 ) ),
	$v150memItem( 'Completely unrelated marketing sentence about logistics', 'body', array( 'post_id' => 100 ) ),
	array( 'seg_hash' => 'not-a-hash', 'ctx' => 'body', 'source' => 'Model M999 sofa with 4 seats' ),
	array( 'seg_hash' => sha1( 'empty' ), 'ctx' => 'body', 'source' => '   ' ),
);
$v150memDb->log = array();
$v150memRes     = V150MemTM::autofill( 'es', $v150memItems );
$v150memFirstLog = $v150memDb->log;
$v150memF       = $v150memRes['filled'];
$v150memH       = $v150memRes['hints'];
$v150memHash    = static function ( string $s ): string {
	return V150MemBundleStore::hash( $s );
};

evot_assert(
	'M205' === ( $v150memF[ $v150memHash( 'M205' ) ] ?? null )
		&& 'https://example.com/catalog.pdf' === ( $v150memF[ $v150memHash( 'https://example.com/catalog.pdf' ) ] ?? null )
		&& 'info@example.com' === ( $v150memF[ $v150memHash( 'info@example.com' ) ] ?? null )
		&& '+86 123 4567 8900' === ( $v150memF[ $v150memHash( '+86 123 4567 8900' ) ] ?? null )
		&& 'AcmeBrand' === ( $v150memF[ $v150memHash( 'AcmeBrand' ) ] ?? null )
		&& 'verbatim' === ( $v150memRes['filled_from'][ $v150memHash( 'AcmeBrand' ) ]['kind'] ?? '' ),
	'v150-memory C2: non-translatable tokens (SKU, URL, email, phone, protected term) are copied verbatim'
);
evot_assert(
	'Sofá modelo M206 con 4 plazas' === ( $v150memF[ $v150memHash( 'Model M206 sofa with 4 seats' ) ] ?? null )
		&& 'skeleton' === ( $v150memRes['filled_from'][ $v150memHash( 'Model M206 sofa with 4 seats' ) ]['kind'] ?? '' ),
	'v150-memory C2: skeleton match substitutes SKU + number tokens into the old translation'
);
evot_assert(
	'<b1>Modelo M330</b1> en stock: 40 unidades' === ( $v150memF[ $v150memHash( '<b1>Model M330</b1> in stock: 40 units' ) ] ?? null ),
	'v150-memory C2: substitution preserves <b1> placeholders'
);
evot_assert(
	'Paquete de 30 en 2020' === ( $v150memF[ $v150memHash( 'Pack of 30 in 2020' ) ] ?? null ),
	'v150-memory C2: boundary-aware replacement (20 -> 30 never corrupts 2020)'
);
evot_assert(
	'Sofá M300 | AcmeBrand' === ( $v150memF[ $v150memHash( 'M300 Sofa | AcmeBrand' ) ] ?? null )
		&& ! isset( $v150memF[ sha1( 'other-ctx-variant' ) ] ),
	'v150-memory C2: Track A donor fills Track A item; never fills a Track B item'
);
evot_assert(
	'Silla C12 en roble' === ( $v150memF[ $v150memHash( 'Chair C12 in oak' ) ] ?? null )
		&& 2 === ( $v150memRes['filled_from'][ $v150memHash( 'Chair C12 in oak' ) ]['donor_status'] ?? 0 ),
	'v150-memory C2: status-2 donors preferred over status-1 donors'
);
evot_assert( ! isset( $v150memF[ $v150memHash( 'Model M207 sofa with 1 seats' ) ] ), 'v150-memory C2: refused when number changes plural category (es: 3 -> 1)' );
evot_assert( ! isset( $v150memF[ $v150memHash( 'Delivery in 3 weeks' ) ] ), 'v150-memory C2: refused when old token is not verbatim in old translation (2 -> "dos")' );
evot_assert( ! isset( $v150memF[ $v150memHash( 'Size 5 x 6 cm' ) ] ), 'v150-memory C2: refused on ambiguous token mapping (5 -> 5 and 5 -> 6)' );
evot_assert( ! isset( $v150memF[ $v150memHash( 'Since 2006 with AcmeBrand' ) ] ), 'v150-memory C2: refused when token occurrence count differs between old source and translation' );
evot_assert( ! isset( $v150memF[ $v150memHash( 'M10000 sofa collection for hotel lobbies | AcmeBrand' ) ] ), 'v150-memory C2: refused when the substituted result fails validateIntegrity (title > 65 chars)' );
evot_assert( ! isset( $v150memF[ $v150memHash( 'Rated 2nd in 2023' ) ] ), 'v150-memory C2: ordinals are never substituted' );
evot_assert( ! isset( $v150memF[ $v150memHash( 'Model M205 sofa with 3 seats' ) ] ), 'v150-memory C2: an item never fills itself from its own (same seg_hash) row' );
evot_assert( ! isset( $v150memF['not-a-hash'] ) && ! isset( $v150memF[ sha1( 'empty' ) ] ), 'v150-memory C2: invalid hash / empty source never filled' );

$v150memAllValid = true;
foreach ( $v150memItems as $v150memIt ) {
	$v150memHx = strtolower( (string) $v150memIt['seg_hash'] );
	if ( isset( $v150memF[ $v150memHx ] ) ) {
		$v150memV = V150MemGlossary::validateIntegrity( trim( $v150memIt['source'] ), $v150memF[ $v150memHx ], $v150memIt['ctx'] );
		$v150memAllValid = $v150memAllValid && ! empty( $v150memV['valid'] );
	}
}
evot_assert( $v150memAllValid && 10 === count( $v150memF ), 'v150-memory C2: exactly 10 fills (5 verbatim + 5 skeleton), every one passes Glossary::validateIntegrity' );

$v150memRemHashes = array();
foreach ( $v150memRes['remaining'] as $v150memR ) {
	$v150memRemHashes[] = (string) $v150memR['seg_hash'];
}
$v150memExpectRem = array();
foreach ( $v150memItems as $v150memIt ) {
	if ( ! isset( $v150memF[ strtolower( (string) $v150memIt['seg_hash'] ) ] ) ) {
		$v150memExpectRem[] = (string) $v150memIt['seg_hash'];
	}
}
evot_assert(
	$v150memExpectRem === $v150memRemHashes && count( $v150memItems ) === count( $v150memRes['remaining'] ) + count( $v150memF )
		&& $v150memItems[20] === $v150memRes['remaining'][ count( $v150memRes['remaining'] ) - 2 ],
	'v150-memory C2: remaining = every unfilled item, untouched, in original order'
);

// Hints.
$v150memHintSofa = $v150memH[ $v150memHash( 'Model M207 sofa with 1 seats' ) ] ?? null;
evot_assert(
	is_array( $v150memHintSofa ) && 'Model M205 sofa with 3 seats' === $v150memHintSofa['src'] && 'Sofá modelo M205 con 3 plazas' === $v150memHintSofa['dst'] && $v150memHintSofa['score'] >= 0.9,
	'v150-memory C2: refused skeleton match becomes a high-score hint (src/dst/score)'
);
evot_assert(
	'Entrega en dos semanas' === ( $v150memH[ $v150memHash( 'Delivery in 3 weeks' ) ]['dst'] ?? null ),
	'v150-memory C2: hint for token-missing refusal points at the old translation for a minimal LLM edit'
);
$v150memHintShow = $v150memH[ $v150memHash( 'Our showroom is open every weekday for professional trade buyers' ) ] ?? null;
evot_assert(
	is_array( $v150memHintShow ) && 'Our showroom is open every weekday for trade buyers' === $v150memHintShow['src'] && $v150memHintShow['score'] >= 0.6 && $v150memHintShow['score'] < 1.0 && is_float( $v150memHintShow['score'] ),
	'v150-memory C2: same-post fuzzy hint for an edited sentence'
);
evot_assert(
	! isset( $v150memH[ $v150memHash( 'Completely unrelated marketing sentence about logistics' ) ] ) && ! isset( $v150memH[ $v150memHash( 'M205' ) ] ),
	'v150-memory C2: no hint for unrelated sentences; no hints for filled items'
);
$v150memOtherPost = V150MemTM::autofill( 'es', array( $v150memItem( 'Our showroom is open every weekday for professional trade buyers', 'body', array( 'post_id' => 200 ) ) ) );
evot_assert( empty( $v150memOtherPost['hints'] ), 'v150-memory C2: same-post hints never leak from another post' );
$v150memOptPost = V150MemTM::autofill( 'es', array( $v150memItem( 'Our showroom is open every weekday for professional trade buyers' ) ), array( 'post_id' => 100 ) );
evot_assert( 1 === count( $v150memOptPost['hints'] ), 'v150-memory C2: $opts[post_id] enables same-post hints for items without post_id' );
$v150memNoHints = V150MemTM::autofill( 'es', array( $v150memItem( 'Model M207 sofa with 1 seats' ) ), array( 'hints' => false ) );
evot_assert( empty( $v150memNoHints['hints'] ) && 1 === count( $v150memNoHints['remaining'] ), 'v150-memory C2: hints can be disabled' );

// Bounded DB cost for the 22-item call above: one donor join + one hint-pool query, all indexed & LIMITed.
$v150memSelects = array_values( array_filter( $v150memFirstLog, static function ( $s ) { return 0 === strpos( ltrim( $s ), 'SELECT' ); } ) );
$v150memAllLimited = true;
foreach ( $v150memSelects as $v150memSel ) {
	$v150memAllLimited = $v150memAllLimited && false !== strpos( $v150memSel, 'LIMIT %d' ) && false !== strpos( $v150memSel, 'lang = %s' );
}
evot_assert( 2 === count( $v150memSelects ) && $v150memAllLimited && count( $v150memFirstLog ) === 2, 'v150-memory C2: autofill() = 2 SELECTs (donor join + hint pool), each lang-keyed and LIMITed, zero writes' );

$v150memBig = array();
for ( $v150memI = 0; $v150memI < 450; $v150memI++ ) {
	$v150memWord = '';
	$v150memN    = $v150memI;
	do {
		$v150memWord .= chr( 97 + $v150memN % 26 );
		$v150memN     = intdiv( $v150memN, 26 );
	} while ( $v150memN > 0 );
	$v150memBig[] = $v150memItem( "Unique wording {$v150memWord} item K{$v150memI}" );
}
$v150memDb->log = array();
V150MemTM::autofill( 'es', $v150memBig, array( 'hints' => false ) );
evot_assert(
	3 === count( $v150memDb->log ) && false !== strpos( $v150memDb->log[0], 'skel_hash IN' ),
	'v150-memory C2: 450 distinct skeletons => exactly 3 chunked donor queries (200 per IN list)'
);

// Language-specific plural safety + CJK boundaries.
$v150memRu = V150MemTM::autofill( 'ru', array( $v150memItem( 'Warranty 3 years' ), $v150memItem( 'Warranty 5 years' ), $v150memItem( 'Warranty 22 years' ) ) );
evot_assert(
	'Гарантия 3 года' === ( $v150memRu['filled'][ $v150memHash( 'Warranty 3 years' ) ] ?? null )
		&& 'Гарантия 22 года' === ( $v150memRu['filled'][ $v150memHash( 'Warranty 22 years' ) ] ?? null )
		&& ! isset( $v150memRu['filled'][ $v150memHash( 'Warranty 5 years' ) ] ),
	'v150-memory C2: Russian plural guard (2->3, 2->22 same "few" category filled; 2->5 "many" refused)'
);
$v150memMultiRes = V150MemTM::autofillMulti( array( 'ja', 'es', 'ja', '' ), array( $v150memItem( 'Warranty 5 years' ), $v150memItem( 'M205' ) ) );
evot_assert(
	array( 'ja', 'es' ) === array_keys( $v150memMultiRes )
		&& '保証5年' === ( $v150memMultiRes['ja']['filled'][ $v150memHash( 'Warranty 5 years' ) ] ?? null )
		&& 'M205' === ( $v150memMultiRes['es']['filled'][ $v150memHash( 'M205' ) ] ?? null )
		&& 1 === count( $v150memMultiRes['es']['remaining'] )
		&& isset( $v150memMultiRes['es']['filled'], $v150memMultiRes['es']['hints'], $v150memMultiRes['es']['remaining'] ),
	'v150-memory C2: autofillMulti() returns per-language results (ja substitution next to CJK, es leaves untranslated donor-less item)'
);
$v150memBadLang = V150MemTM::autofill( '', array( $v150memItem( 'M205' ) ) );
evot_assert( empty( $v150memBadLang['filled'] ) && 1 === count( $v150memBadLang['remaining'] ), 'v150-memory C2: empty language returns all items as remaining' );

// Direct substitute() refusals.
evot_assert(
	null === V150MemTM::substitute( 'es', array( 'M2', 'M3' ), array( 'M1' ), 'Modelo M1', 'Model M2 M3' )
		&& null === V150MemTM::substitute( 'es', array( 'M2' ), array( 'M1' ), '', 'Model M2' )
		&& 'Modelo M2' === V150MemTM::substitute( 'es', array( 'M2' ), array( 'M1' ), 'Modelo M1', 'Model M2' ),
	'v150-memory C2: substitute() refuses token-count mismatch / empty translation, substitutes clean case'
);
evot_assert(
	null === V150MemTM::substitute( 'es', array( 'M206' ), array( 'M205' ), 'Modelo M205 de AcmeBrand', 'Model M206 by AcmeBrand Zenith Pro' ),
	'v150-memory C2: substitute() result still subject to protected-term integrity (Zenith Pro missing => refused)'
);

// ---------------------------------------------------------------------------------------------
// C3. Bounded, resumable back-fill for pre-existing rows (e.g. TRP import that bypassed saveSegments()).
// ---------------------------------------------------------------------------------------------
$v150memDb->segments = array();
$v150memDb->tm       = array();
$v150memDb->nextId   = 1;
$v150memDb->addSegment( 'fr', 'Table T100 en chêne', 'Table T100 en chêne', 2 );
$v150memDb->addSegment( 'fr', 'Plain words', 'Mots simples', 2 );
$v150memDb->addSegment( 'de', 'Lieferzeit 4 Wochen', 'Lieferzeit 4 Wochen', 2 );
$v150memDb->addSegment( 'fr', 'Lit B20 king size', 'Lit B20 king size', 1 );
$v150memDb->addSegment( 'fr', '[hash:' . sha1( 'x' ) . ']', 'Inconnu 5', 1 );
V150MemTM::resetBackfill();
$v150memDb->log = array();
$v150memB1 = V150MemTM::backfill( 2 );
evot_assert(
	2 === $v150memB1['scanned'] && 1 === $v150memB1['indexed'] && false === $v150memB1['done'] && 2 === (int) get_option( V150MemTM::BACKFILL_OPT )
		&& false !== strpos( $v150memDb->log[0], 'WHERE id > %d ORDER BY id ASC LIMIT %d' ),
	'v150-memory C3: backfill() scans a bounded primary-key chunk and stores the cursor'
);
$v150memB2 = V150MemTM::backfill( 2 );
$v150memB3 = V150MemTM::backfill( 2 );
$v150memB4 = V150MemTM::backfill( 2 );
evot_assert(
	2 === $v150memB2['indexed'] && 1 === $v150memB3['scanned'] && 0 === $v150memB3['indexed'] && true === $v150memB3['done']
		&& 5 === (int) get_option( V150MemTM::BACKFILL_OPT ) && 0 === $v150memB4['scanned'] && true === $v150memB4['done'] && 3 === count( $v150memDb->tm ),
	'v150-memory C3: backfill() resumes, skips token-free and [hash:] sources, reports done and then no-ops'
);
// A row inserted later by a writer that bypasses saveSegments() (e.g. MigratorTrp) is still picked up.
$v150memDb->addSegment( 'fr', 'Banc B40 en frêne', 'Banc B40 en frêne', 2 );
$v150memB5 = V150MemTM::backfill( 2 );
evot_assert(
	1 === $v150memB5['scanned'] && 1 === $v150memB5['indexed'] && true === $v150memB5['done'] && 6 === (int) get_option( V150MemTM::BACKFILL_OPT ) && 4 === count( $v150memDb->tm ),
	'v150-memory C3: back-fill cursor never terminates, so rows inserted after a full pass are indexed by the next probe'
);
update_option( V150MemTM::BACKFILL_OPT, -1 );
evot_assert( 0 === V150MemTM::backfill( 2 )['scanned'], 'v150-memory C3: negative cursor disables back-fill (explicit opt-out)' );
// autofill() runs one opportunistic back-fill chunk per request while incomplete.
$v150memDb->addSegment( 'fr', 'Chaise C30 en noyer', 'Chaise C30 en noyer', 2 );
V150MemTM::resetBackfill();
$v150memFr = V150MemTM::autofill( 'fr', array( $v150memItem( 'Chaise C31 en noyer' ) ) );
evot_assert(
	'Chaise C31 en noyer' === ( $v150memFr['filled'][ $v150memHash( 'Chaise C31 en noyer' ) ] ?? null ) && 7 === (int) get_option( V150MemTM::BACKFILL_OPT ),
	'v150-memory C3: autofill() back-fills the index opportunistically and then finds the donor'
);
$v150memDb->log = array();
V150MemTM::autofill( 'fr', array( $v150memItem( 'Chaise C32 en noyer' ) ) );
evot_assert(
	0 === count( array_filter( $v150memDb->log, static function ( $s ) { return false !== strpos( $s, 'WHERE id > %d' ); } ) ),
	'v150-memory C3: a back-fill probe runs at most once per request (zero extra queries on later autofill() calls)'
);
evot_assert( 0 === V150MemBundleStore::indexSkeletons( 'fr', array( 'bad' => sha1( 'x' ) ) ) && 0 === V150MemBundleStore::indexSkeletons( '', array( sha1( 'a' ) => sha1( 'b' ) ) ), 'v150-memory C3: indexSkeletons() rejects invalid hashes / language' );

// Restore shared state for any later suites.
$GLOBALS['_evot_mock_options'] = $v150memPrevOptions;
V150MemOptions::flushRuntimeCache();
if ( null === $v150memPrevWpdb ) {
	unset( $GLOBALS['wpdb'] );
} else {
	$GLOBALS['wpdb'] = $v150memPrevWpdb;
}
