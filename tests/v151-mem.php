<?php
/**
 * v1.5.1 hotfix — memory/storage/glossary regression tests (`mem-fix` slice):
 *  - P0-3: BundleStore::saveSegments() always protects existing status>=2 rows when $forceOverwriteLocked=false
 *          (even when incoming $rowStat=2), while allowing brand-new inserts, status=1->2 upgrades, and force=true overwrites.
 *  - P1-1: TranslationMemory::fetchDonors() eliminates global LIMIT starvation across mixed high/low-frequency skeletons
 *          with MySQL 5.7+ / MariaDB 10.3+ compatible indexed SQL (no window functions, no full table scans).
 *  - P1-2 + P1-11: TranslationMemory::countToken()/substitute() skip PROTECT_RE spans (<b1>, </a1>, {v1}), tighten
 *          compound-separator boundaries (10-20, 2025/2026, v1:a, A_1, v.1), and Glossary::validateIntegrity() enforces
 *          exact {placeholder} multiplicity and zero invented placeholders.
 *  - P2: BundleStore::stats() includes fail-open evot_tm row count (`tm_indexed`), and TranslationMemory::wordSet()
 *        generates CJK character bigrams so Chinese/Japanese/Korean fuzzy hints compute meaningful scores.
 *
 * Included from tests/run-tests.php (reuses evot_assert(), evot_mock_wpdb_prepare() and the WP shims).
 */

declare(strict_types=1);

require_once EVOT_DIR . 'includes/TranslationMemory.php';

use EvolutionTranslate\BundleStore as V151MemBundleStore;
use EvolutionTranslate\Glossary as V151MemGlossary;
use EvolutionTranslate\Options as V151MemOptions;
use EvolutionTranslate\TranslationMemory as V151MemTM;

$v151memPrevOptions = $GLOBALS['_evot_mock_options'];
$v151memPrevWpdb    = $GLOBALS['wpdb'] ?? null;

V151MemOptions::patch(
	array(
		'target_langs'    => array( 'es', 'fr', 'ja', 'zh', 'ko' ),
		'protected_terms' => "AcmeBrand\nZenith Pro",
		'glossary_json'   => '{}',
	)
);

// ---------------------------------------------------------------------------------------------
// Standalone mock wpdb for v1.5.1 mem-fix tests (supports segments, queue, media, evot_tm,
// realistic ON DUPLICATE KEY UPDATE `IF(status >= 2, ...)` simulation, and missing-table toggle).
// ---------------------------------------------------------------------------------------------
$v151memDb = new class() {
	public $prefix            = 'wp_';
	public $segments          = array();
	public $tm                = array();
	public $queue             = array();
	public $media             = array();
	public $log               = array();
	public $nextId            = 1;
	public $tmTableMissing    = false;
	public $tmThrowsOnMissing = false;
	public $suppressState     = false;
	public $hideLockedInRead  = false; // Simulates a concurrent lock race between pre-check and SQL.

	public function prepare( string $query, ...$args ): array {
		return evot_mock_wpdb_prepare( $query, $args );
	}

	public function suppress_errors( $suppress = true ): bool {
		$prev                = $this->suppressState;
		$this->suppressState = (bool) $suppress;
		return $prev;
	}

	public function addSegment( string $lang, string $source, string $translated, int $status = 2, string $ctx = 'body', int $postId = 0 ): string {
		$hash             = V151MemBundleStore::hash( $source );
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
		$sk = V151MemTM::skeletonHash( $source );
		if ( '' !== $sk ) {
			$this->tm[] = array(
				'lang'      => $lang,
				'seg_hash'  => $hash,
				'skel_hash' => $sk,
			);
		}
		return $hash;
	}

	public function get_var( $q ) {
		$sql         = is_array( $q ) ? $q['sql'] : (string) $q;
		$args        = is_array( $q ) ? $q['args'] : array();
		$this->log[] = $sql;

		if ( false !== strpos( $sql, 'FROM wp_evot_tm' ) ) {
			if ( $this->tmTableMissing ) {
				if ( $this->tmThrowsOnMissing ) {
					throw new \RuntimeException( "Table 'wp_evot_tm' doesn't exist" );
				}
				return null;
			}
			return (string) count( $this->tm );
		}
		if ( false !== strpos( $sql, 'FROM wp_evot_media_map' ) ) {
			return (string) count( $this->media );
		}
		if ( false !== strpos( $sql, 'information_schema.TABLES' ) ) {
			return (string) ( 1024 * count( $args ) );
		}
		return '0';
	}

	public function get_results( $q, $output = ARRAY_A ): array {
		$sql         = is_array( $q ) ? $q['sql'] : (string) $q;
		$args        = is_array( $q ) ? $q['args'] : array();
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
			return array_slice( $out, 0, max( 1, $limit ) );
		}

		if ( false !== strpos( $sql, 'GROUP BY lang, status' ) ) {
			$counts = array();
			foreach ( $this->segments as $s ) {
				$k = $s['lang'] . '|' . $s['status'];
				if ( ! isset( $counts[ $k ] ) ) {
					$counts[ $k ] = array( 'lang' => $s['lang'], 'status' => $s['status'], 'c' => 0 );
				}
				++$counts[ $k ]['c'];
			}
			return array_values( $counts );
		}

		if ( false !== strpos( $sql, 'GROUP BY status' ) && false !== strpos( $sql, 'wp_evot_queue' ) ) {
			return array();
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
			return array_slice( $out, 0, max( 1, $limit ) );
		}

		if ( false !== strpos( $sql, 'seg_hash IN' ) ) {
			if ( $this->hideLockedInRead ) {
				return array();
			}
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
			return (int) ( count( $args ) / 3 );
		}

		if ( false !== strpos( $sql, 'INSERT INTO wp_evot_segments' ) ) {
			list( $lang, $hash, $pid, $ctx, $src, $dst, $stat ) = $args;
			$isGuarded = ( false !== strpos( $sql, 'IF(status >= 2, translated_text, VALUES(translated_text))' ) );
			foreach ( $this->segments as &$s ) {
				if ( $s['lang'] === $lang && $s['seg_hash'] === $hash ) {
					if ( $isGuarded && (int) $s['status'] >= 2 ) {
						// SQL-level lock guard preserves the locked row untouched.
						return 0;
					}
					if ( 0 === (int) $s['post_id'] && (int) $pid > 0 ) {
						$s['post_id'] = (int) $pid;
					}
					$s['ctx'] = $ctx;
					if ( '' === $s['source_text'] || 0 === strncmp( $s['source_text'], '[hash:', 6 ) ) {
						$s['source_text'] = $src;
					}
					$s['translated_text'] = $dst;
					$s['status']          = $isGuarded ? max( (int) $s['status'], (int) $stat ) : (int) $stat;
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

$GLOBALS['wpdb'] = $v151memDb;
update_option( V151MemTM::BACKFILL_OPT, -1 );

// =============================================================================================
// 1. P0-3: BundleStore::saveSegments() lock protection when $forceOverwriteLocked === false
// =============================================================================================
$v151LockSrc  = 'Handcrafted Italian Leather Sofa';
$v151LockHash = V151MemBundleStore::hash( $v151LockSrc );

// 1a. status=2, force=false DOES insert a brand-new row with status=2.
$v151memDb->log = array();
$v151ResNew     = V151MemBundleStore::saveSegments(
	'es',
	array( array( 'source' => $v151LockSrc, 'translated' => 'Sofá artesanal de cuero italiano', 'ctx' => 'body' ) ),
	501,
	2,
	false,
	false
);
evot_assert(
	1 === (int) $v151ResNew['saved']
		&& 0 === (int) $v151ResNew['skipped_locked']
		&& 1 === count( $v151memDb->segments )
		&& 2 === (int) $v151memDb->segments[0]['status']
		&& 'Sofá artesanal de cuero italiano' === $v151memDb->segments[0]['translated_text'],
	'v151-mem P0-3: saveSegments(status=2, force=false) inserts a brand-new row with status=2'
);
$v151InsertSqls = array_values( array_filter( $v151memDb->log, static function ( $s ) { return false !== strpos( $s, 'INSERT INTO wp_evot_segments' ); } ) );
evot_assert(
	1 === count( $v151InsertSqls )
		&& false !== strpos( $v151InsertSqls[0], 'IF(status >= 2, translated_text, VALUES(translated_text))' )
		&& false !== strpos( $v151InsertSqls[0], 'status = IF(status >= 2, status, GREATEST(status, VALUES(status)))' ),
	'v151-mem P0-3: saveSegments(status=2, force=false) uses the status>=2 guarded SQL branch'
);

// 1b. status=2, force=false MUST NOT overwrite an existing status=2 locked row.
$v151memDb->log  = array();
$v151ResNoClobbr = V151MemBundleStore::saveSegments(
	'es',
	array( array( 'source' => $v151LockSrc, 'translated' => 'SOBRESCRITURA PROHIBIDA', 'ctx' => 'body' ) ),
	501,
	2,
	false,
	false
);
$v151NoClobbrInserts = array_filter( $v151memDb->log, static function ( $s ) { return false !== strpos( $s, 'INSERT INTO wp_evot_segments' ); } );
evot_assert(
	0 === (int) $v151ResNoClobbr['saved']
		&& 1 === (int) $v151ResNoClobbr['skipped_locked']
		&& 'Sofá artesanal de cuero italiano' === $v151memDb->segments[0]['translated_text']
		&& 0 === count( $v151NoClobbrInserts ),
	'v151-mem P0-3: saveSegments(status=2, force=false) skips existing status=2 locked row without overwriting'
);

// 1c. Concurrent-race safety: even if pre-check misses a newly locked row, SQL branch still protects status=2 when force=false, status=2.
$v151memDb->hideLockedInRead = true;
V151MemBundleStore::saveSegments(
	'es',
	array( array( 'source' => $v151LockSrc, 'translated' => 'RACE CLOBBER ATTEMPT', 'ctx' => 'title' ) ),
	501,
	2,
	false,
	false
);
$v151memDb->hideLockedInRead = false;
evot_assert(
	'Sofá artesanal de cuero italiano' === $v151memDb->segments[0]['translated_text']
		&& 'body' === $v151memDb->segments[0]['ctx']
		&& 2 === (int) $v151memDb->segments[0]['status'],
	'v151-mem P0-3: SQL ON DUPLICATE KEY guard still protects status=2 row during concurrent race when force=false, status=2'
);

// 1d. status=2, force=false DOES upgrade an existing status=1 row to status=2.
$v151AiSrc  = 'Modular Sectional Collection';
$v151AiHash = $v151memDb->addSegment( 'es', $v151AiSrc, 'Colección modular IA', 1, 'body', 501 );
$v151ResUpg = V151MemBundleStore::saveSegments(
	'es',
	array( array( 'source' => $v151AiSrc, 'translated' => 'Colección modular verificada', 'ctx' => 'body' ) ),
	501,
	2,
	false,
	false
);
$v151UpgRow = null;
foreach ( $v151memDb->segments as $v151Seg ) {
	if ( $v151Seg['seg_hash'] === $v151AiHash ) {
		$v151UpgRow = $v151Seg;
	}
}
evot_assert(
	1 === (int) $v151ResUpg['saved']
		&& 0 === (int) $v151ResUpg['skipped_locked']
		&& is_array( $v151UpgRow )
		&& 2 === (int) $v151UpgRow['status']
		&& 'Colección modular verificada' === $v151UpgRow['translated_text'],
	'v151-mem P0-3: saveSegments(status=2, force=false) upgrades existing status=1 row to status=2'
);

// 1e. Mixed batch (1 locked + 1 status=1 + 1 brand-new) with status=2, force=false.
$v151Ai2Src   = 'Kiln Dried Oak Frame';
$v151Ai2Hash  = $v151memDb->addSegment( 'es', $v151Ai2Src, 'Marco de roble IA', 1, 'body', 501 );
$v151FreshSrc = 'Direct Factory Warranty';
$v151ResMix   = V151MemBundleStore::saveSegments(
	'es',
	array(
		array( 'source' => $v151LockSrc, 'translated' => 'No sobrescribir', 'ctx' => 'body' ),
		array( 'source' => $v151Ai2Src, 'translated' => 'Estructura de roble secado al horno', 'ctx' => 'body' ),
		array( 'source' => $v151FreshSrc, 'translated' => 'Garantía directa de fábrica', 'ctx' => 'body' ),
	),
	501,
	2,
	false,
	false
);
evot_assert(
	2 === (int) $v151ResMix['saved'] && 1 === (int) $v151ResMix['skipped_locked'],
	'v151-mem P0-3: mixed batch with status=2, force=false saves new+status=1 rows and skips locked row'
);

// 1f. status=2, force=true DOES overwrite an existing status=2 locked row.
$v151ResForce = V151MemBundleStore::saveSegments(
	'es',
	array( array( 'source' => $v151LockSrc, 'translated' => 'Sofá de cuero italiano actualizado', 'ctx' => 'body' ) ),
	501,
	2,
	true,
	false
);
evot_assert(
	1 === (int) $v151ResForce['saved']
		&& 0 === (int) $v151ResForce['skipped_locked']
		&& 'Sofá de cuero italiano actualizado' === $v151memDb->segments[0]['translated_text'],
	'v151-mem P0-3: saveSegments(status=2, force=true) overwrites existing status=2 locked row'
);

// =============================================================================================
// 2. P1-1: TranslationMemory::fetchDonors() eliminates global LIMIT starvation
// =============================================================================================
$v151memDb->segments = array();
$v151memDb->tm       = array();
$v151memDb->nextId   = 1;

// Seed 1 low-frequency donor FIRST (oldest id=1, lower status=1) so ORDER BY status DESC, id DESC puts it dead last!
$v151memDb->addSegment( 'es', 'Lead time 14 days for bulk orders', 'Plazo de entrega 14 días para pedidos al por mayor', 1, 'body', 600 );

// Seed 55 high-frequency donors (status=2, newer ids) for a different skeleton.
for ( $v151I = 100; $v151I < 155; ++$v151I ) {
	$v151memDb->addSegment( 'es', "Model M{$v151I} modular velvet sofa", "Sofá modular de terciopelo modelo M{$v151I}", 2, 'body', 601 );
}

$v151Item = static function ( string $src, string $ctx = 'body', array $extra = array() ): array {
	return array_merge( array( 'seg_hash' => V151MemBundleStore::hash( $src ), 'ctx' => $ctx, 'source' => $src ), $extra );
};

$v151memDb->log = array();
$v151StarveRes  = V151MemTM::autofill(
	'es',
	array(
		$v151Item( 'Model M999 modular velvet sofa' ),
		$v151Item( 'Lead time 21 days for bulk orders' ),
	),
	array( 'hints' => false )
);
evot_assert(
	'Sofá modular de terciopelo modelo M999' === ( $v151StarveRes['filled'][ V151MemBundleStore::hash( 'Model M999 modular velvet sofa' ) ] ?? null )
		&& 'Plazo de entrega 21 días para pedidos al por mayor' === ( $v151StarveRes['filled'][ V151MemBundleStore::hash( 'Lead time 21 days for bulk orders' ) ] ?? null ),
	'v151-mem P1-1: 55-donor high-frequency skeleton does NOT starve 1-donor status=1 skeleton in same autofill() call'
);
$v151StarveSqlOk = ! empty( $v151memDb->log );
foreach ( $v151memDb->log as $v151Sql ) {
	$v151StarveSqlOk = $v151StarveSqlOk
		&& false !== strpos( $v151Sql, 'LIMIT %d' )
		&& false !== strpos( $v151Sql, 'skel_hash IN' )
		&& false === stripos( $v151Sql, 'OVER (' )
		&& false === stripos( $v151Sql, 'ROW_NUMBER' );
}
evot_assert(
	$v151StarveSqlOk && 2 === count( $v151memDb->log ),
	'v151-mem P1-1: starvation recovery uses pure MySQL 5.7+ indexed IN+LIMIT queries (zero window functions) in 2 queries'
);

// Multi-hog stress test: 6 high-frequency skeletons (30 donors each = 180 rows) + 2 low-frequency skeletons (1 donor each, status=1).
// Forces peel rounds + per-skeleton fallback when >4 rounds are needed.
$v151memDb->segments = array();
$v151memDb->tm       = array();
$v151memDb->nextId   = 1;
$v151memDb->addSegment( 'es', 'Low freq alpha 12 pcs', 'Baja frecuencia alfa 12 uds', 1, 'body', 602 );
$v151memDb->addSegment( 'es', 'Low freq beta 18 pcs', 'Baja frecuencia beta 18 uds', 1, 'body', 602 );
$v151HogNames = array( 'chair', 'table', 'bench', 'stool', 'bed', 'desk' );
foreach ( $v151HogNames as $v151Hn ) {
	for ( $v151J = 10; $v151J < 40; ++$v151J ) {
		$v151memDb->addSegment( 'es', "Catalog {$v151Hn} item K{$v151J}", "Artículo de catálogo {$v151Hn} K{$v151J}", 2, 'body', 603 );
	}
}
$v151MultiHogItems = array(
	$v151Item( 'Low freq alpha 25 pcs' ),
	$v151Item( 'Low freq beta 30 pcs' ),
);
foreach ( $v151HogNames as $v151Hn ) {
	$v151MultiHogItems[] = $v151Item( "Catalog {$v151Hn} item K999" );
}
$v151MultiHogRes = V151MemTM::autofill( 'es', $v151MultiHogItems, array( 'hints' => false ) );
evot_assert(
	8 === count( $v151MultiHogRes['filled'] )
		&& 'Baja frecuencia alfa 25 uds' === ( $v151MultiHogRes['filled'][ V151MemBundleStore::hash( 'Low freq alpha 25 pcs' ) ] ?? null )
		&& 'Baja frecuencia beta 30 uds' === ( $v151MultiHogRes['filled'][ V151MemBundleStore::hash( 'Low freq beta 30 pcs' ) ] ?? null ),
	'v151-mem P1-1: 6 high-frequency hog skeletons (180 rows) cannot starve low-frequency skeletons across peel + per-skeleton fallback'
);

// =============================================================================================
// 3. P1-2 + P1-11: Protected spans in TM, strict compound boundaries, & Glossary {placeholder} guard
// =============================================================================================

// 3a. Protected spans (`{v1}`, `<b1>`, `</a1>`) are NEVER counted or substituted by TranslationMemory.
evot_assert(
	1 === V151MemTM::countToken( 'Versión v1 muestra {v1} artículos', 'v1' )
		&& 0 === V151MemTM::countToken( 'Muestra {v1} artículos', 'v1' )
		&& 1 === V151MemTM::countToken( 'Opción b1 en <b1>negrita</b1> y <a1>enlace a1</a1>', 'b1' )
		&& 1 === V151MemTM::countToken( 'Opción b1 en <b1>negrita</b1> y <a1>enlace a1</a1>', 'a1' )
		&& 0 === V151MemTM::countToken( 'Solo <b1>negrita</b1> y <a1>enlace</a1>', 'b1' )
		&& 0 === V151MemTM::countToken( 'Solo <b1>negrita</b1> y <a1>enlace</a1>', 'a1' ),
	'v151-mem P1-2: countToken() strictly ignores {v1}, <b1>, </b1>, <a1>, </a1> protected spans'
);

$v151SubV1 = V151MemTM::substitute(
	'es',
	array( 'v2' ),
	array( 'v1' ),
	'Versión v1 muestra {v1} artículos',
	'Version v2 shows {v1} items',
	'js_ui'
);
evot_assert(
	'Versión v2 muestra {v1} artículos' === $v151SubV1,
	'v151-mem P1-2: substitute() replaces visible v1 -> v2 while leaving {v1} JS placeholder untouched'
);

$v151SubTags = V151MemTM::substitute(
	'es',
	array( 'b2', 'a2' ),
	array( 'b1', 'a1' ),
	'Opción b1 en <b1>negrita</b1> y <a1>enlace a1</a1>',
	'Option b2 in <b1>bold</b1> and <a1>link a2</a1>',
	'block'
);
evot_assert(
	'Opción b2 en <b1>negrita</b1> y <a1>enlace a2</a1>' === $v151SubTags,
	'v151-mem P1-2: substitute() replaces visible b1/a1 tokens while leaving <b1>/</b1>/<a1>/</a1> untouched'
);

$v151SubRefuseProtectedOnly = V151MemTM::substitute(
	'es',
	array( 'v2' ),
	array( 'v1' ),
	'Muestra {v1} artículos',
	'Version v2 shows {v1} items',
	'js_ui'
);
evot_assert(
	null === $v151SubRefuseProtectedOnly,
	'v151-mem P1-2: substitute() refuses when donor token only appears inside {v1} placeholder'
);

// End-to-end autofill test for {v1} non-corruption.
$v151memDb->segments = array();
$v151memDb->tm       = array();
$v151memDb->nextId   = 1;
$v151memDb->addSegment( 'es', 'Release v1 includes {v1} updates', 'La versión v1 incluye {v1} actualizaciones', 2, 'js_ui', 700 );
$v151V1Fill = V151MemTM::autofill(
	'es',
	array( $v151Item( 'Release v2 includes {v1} updates', 'js_ui' ) ),
	array( 'hints' => false )
);
evot_assert(
	'La versión v2 incluye {v1} actualizaciones' === ( $v151V1Fill['filled'][ V151MemBundleStore::hash( 'Release v2 includes {v1} updates' ) ] ?? null ),
	'v151-mem P1-2: autofill() substitutes v1->v2 end-to-end without corrupting {v1}'
);

// 3b. Strict compound-separator token boundaries (-, /, :, _, .).
evot_assert(
	0 === V151MemTM::countToken( 'Pedir 10-20 piezas', '10' )
		&& 0 === V151MemTM::countToken( 'Pedir 10-20 piezas', '20' )
		&& 0 === V151MemTM::countToken( 'Catálogo 2025/2026', '2025' )
		&& 0 === V151MemTM::countToken( 'Catálogo 2025/2026', '2026' )
		&& 0 === V151MemTM::countToken( 'Versión v1:a disponible', 'v1' )
		&& 0 === V151MemTM::countToken( 'Versión a:v1 disponible', 'v1' )
		&& 0 === V151MemTM::countToken( 'Código A_1 listo', '1' )
		&& 0 === V151MemTM::countToken( 'Código 1_A listo', '1' )
		&& 0 === V151MemTM::countToken( 'Revisión v.1 lista', '1' )
		&& 0 === V151MemTM::countToken( 'Versión 10.5.2 activa', '10.5' ),
	'v151-mem P1-2: countToken() refuses tokens adjacent to compound separators (-, /, :, _, .)'
);
evot_assert(
	1 === V151MemTM::countToken( 'Modelo M205.', 'M205' )
		&& 1 === V151MemTM::countToken( 'Paso 2: Configurar', '2' )
		&& 1 === V151MemTM::countToken( 'Lote 20, disponible', '20' )
		&& 1 === V151MemTM::countToken( 'Pedir 10-20 piezas', '10-20' )
		&& 1 === V151MemTM::countToken( '保証2年', '2' ),
	'v151-mem P1-2: countToken() preserves sentence punctuation (., :, ,), exact range tokens (10-20), and CJK neighbours'
);

evot_assert(
	null === V151MemTM::substitute( 'es', array( '30' ), array( '10' ), 'Pedir 10-20 piezas', 'Order 30 pieces' )
		&& null === V151MemTM::substitute( 'es', array( '2027' ), array( '2025' ), 'Catálogo 2025/2026', 'Catalog 2027' )
		&& null === V151MemTM::substitute( 'es', array( 'v2' ), array( 'v1' ), 'Versión v1:a', 'Version v2' )
		&& null === V151MemTM::substitute( 'es', array( '2' ), array( '1' ), 'Código A_1', 'Code 2' ),
	'v151-mem P1-2: substitute() refuses hyphenated ranges (10-20), slashes (2025/2026), colons (v1:a), and underscores (A_1)'
);

// End-to-end autofill refusal on 10-20 hyphenated range expansion in donor translation.
$v151memDb->addSegment( 'es', 'Order 10 pieces minimum', 'Pedir 10-20 piezas mínimo', 2, 'body', 701 );
$v151RangeFill = V151MemTM::autofill(
	'es',
	array( $v151Item( 'Order 30 pieces minimum', 'body' ) ),
	array( 'hints' => false )
);
evot_assert(
	empty( $v151RangeFill['filled'] ) && 1 === count( $v151RangeFill['remaining'] ),
	'v151-mem P1-2: autofill() refuses to corrupt 10-20 hyphenated range into 30-20'
);

// 3c. P1-11: Glossary::validateIntegrity() validates {placeholder} JS tokens strictly.
$v151PhOk = V151MemGlossary::validateIntegrity(
	'Selected {count} of {total} items',
	'Seleccionados {total} de {count} artículos',
	'js_ui'
);
evot_assert( true === $v151PhOk['valid'], 'v151-mem P1-11: reordered intact {count}/{total} placeholders pass validateIntegrity()' );

$v151PhRenamed = V151MemGlossary::validateIntegrity(
	'Selected {count} items',
	'Seleccionados {cantidad} artículos',
	'js_ui'
);
evot_assert(
	false === $v151PhRenamed['valid']
		&& in_array( '{count}', $v151PhRenamed['missing_tags'], true )
		&& in_array( '{cantidad}', $v151PhRenamed['missing_tags'], true )
		&& in_array( 'missing_placeholder:{count}', $v151PhRenamed['reasons'], true )
		&& in_array( 'unexpected_placeholder:{cantidad}', $v151PhRenamed['reasons'], true ),
	'v151-mem P1-11: translated/corrupted {count} -> {cantidad} is rejected in missing_tags and reasons'
);

$v151PhDropped = V151MemGlossary::validateIntegrity( 'Selected {count} items', 'Seleccionados artículos', 'js_ui' );
evot_assert(
	false === $v151PhDropped['valid'] && in_array( 'missing_placeholder:{count}', $v151PhDropped['reasons'], true ),
	'v151-mem P1-11: dropped {count} placeholder is rejected'
);

$v151PhSpaced = V151MemGlossary::validateIntegrity( 'Selected {count} items', 'Seleccionados { count } artículos', 'js_ui' );
evot_assert(
	false === $v151PhSpaced['valid'] && in_array( 'missing_placeholder:{count}', $v151PhSpaced['reasons'], true ),
	'v151-mem P1-11: space-corrupted { count } placeholder is rejected'
);

$v151PhCase = V151MemGlossary::validateIntegrity( 'Selected {count} items', 'Seleccionados {Count} artículos', 'js_ui' );
evot_assert(
	false === $v151PhCase['valid']
		&& in_array( 'missing_placeholder:{count}', $v151PhCase['reasons'], true )
		&& in_array( 'unexpected_placeholder:{Count}', $v151PhCase['reasons'], true ),
	'v151-mem P1-11: case-corrupted {Count} placeholder is rejected'
);

$v151PhDup = V151MemGlossary::validateIntegrity( 'Selected {count} items', 'Seleccionados {count} ({count}) artículos', 'js_ui' );
evot_assert(
	false === $v151PhDup['valid'] && in_array( 'duplicate_placeholder:{count}', $v151PhDup['reasons'], true ),
	'v151-mem P1-11: duplicate {count} multiplicity mismatch is rejected'
);

$v151PhUnder = V151MemGlossary::validateIntegrity( 'Compare {count} vs {count}', 'Comparar {count} solamente', 'js_ui' );
evot_assert(
	false === $v151PhUnder['valid'] && in_array( 'missing_placeholder:{count}', $v151PhUnder['reasons'], true ),
	'v151-mem P1-11: under-multiplicity (2 in source, 1 in translation) is rejected'
);

$v151PhInvJs = V151MemGlossary::validateIntegrity( 'Submit Inquiry Now', 'Enviar {extra} ahora', 'js_ui' );
evot_assert(
	false === $v151PhInvJs['valid'] && in_array( 'unexpected_placeholder:{extra}', $v151PhInvJs['reasons'], true ),
	'v151-mem P1-11: invented placeholder in js_ui context is rejected'
);

$v151PhInvBody = V151MemGlossary::validateIntegrity( 'Loaded {v1} items', 'Cargados {v1} y {v2} artículos', 'body' );
evot_assert(
	false === $v151PhInvBody['valid'] && in_array( 'unexpected_placeholder:{v2}', $v151PhInvBody['reasons'], true ),
	'v151-mem P1-11: invented placeholder when source has {v1} (body ctx) is rejected'
);

$v151JsonLdOk = V151MemGlossary::validateIntegrity(
	'{"@type":"FAQPage","name":"Modular Sofas"}',
	'{"@type":"FAQPage","name":"Sofás Modulares"}',
	'jsonld'
);
evot_assert( true === $v151JsonLdOk['valid'], 'v151-mem P1-11: JSON-LD braces do not trigger false placeholder errors' );

// =============================================================================================
// 4. P2: BundleStore::stats() evot_tm count (fail-open) + CJK fuzzy matching in wordSet()
// =============================================================================================

// 4a. BundleStore::stats() includes `tm_indexed` and fails open if evot_tm table is missing.
$v151memDb->tmTableMissing    = false;
$v151memDb->tmThrowsOnMissing = false;
$v151StatsOk                  = V151MemBundleStore::stats();
evot_assert(
	isset( $v151StatsOk['tm_indexed'] ) && count( $v151memDb->tm ) === (int) $v151StatsOk['tm_indexed'] && (int) $v151StatsOk['tm_indexed'] > 0,
	'v151-mem P2: BundleStore::stats() reports exact evot_tm row count in tm_indexed'
);

$v151memDb->tmTableMissing = true;
$v151memDb->suppressState  = false;
$v151StatsMissingNull      = V151MemBundleStore::stats();
evot_assert(
	0 === (int) ( $v151StatsMissingNull['tm_indexed'] ?? -1 ) && false === $v151memDb->suppressState,
	'v151-mem P2: BundleStore::stats() fails open to tm_indexed=0 when evot_tm is missing (null) and restores suppress_errors'
);

$v151memDb->tmThrowsOnMissing = true;
$v151memDb->suppressState     = false;
$v151StatsMissingThrow        = V151MemBundleStore::stats();
evot_assert(
	0 === (int) ( $v151StatsMissingThrow['tm_indexed'] ?? -1 ) && false === $v151memDb->suppressState,
	'v151-mem P2: BundleStore::stats() fails open to tm_indexed=0 when evot_tm query throws and restores suppress_errors'
);
$v151memDb->tmTableMissing    = false;
$v151memDb->tmThrowsOnMissing = false;

// 4b. CJK fuzzy matching via character bigrams in TranslationMemory::wordSet().
$v151memDb->segments = array();
$v151memDb->tm       = array();
$v151memDb->nextId   = 1;

// Seed Chinese, Japanese, Korean, and mixed CJK+ASCII translated segments on post 800.
$v151ZhBase = '我们的展厅每个工作日向专业采购商开放';
$v151ZhEdit = '我们的展厅每个工作日向全球专业采购商开放';
$v151ZhDiff = '海运整柜物流与报关清关费用明细说明';
$v151memDb->addSegment( 'en', $v151ZhBase, 'Our showroom is open every weekday to trade buyers', 2, 'body', 800 );

$v151JaBase = 'ショールームは平日毎日バイヤー向けに営業しています';
$v151JaEdit = 'ショールームは平日毎日プロのバイヤー向けに営業しています';
$v151memDb->addSegment( 'en', $v151JaBase, 'The showroom is open every weekday for buyers', 2, 'body', 800 );

$v151KoBase = '우리 쇼룸은 평일 매일 전문 바이어를 위해 열려 있습니다';
$v151KoEdit = '우리 쇼룸은 평일 매일 글로벌 전문 바이어를 위해 열려 있습니다';
$v151memDb->addSegment( 'en', $v151KoBase, 'Our showroom is open weekdays for professional buyers', 2, 'body', 800 );

$v151MixBase = 'OEM定制真皮沙发工厂直供';
$v151MixEdit = 'OEM定制布艺沙发工厂直供';
$v151memDb->addSegment( 'en', $v151MixBase, 'OEM custom leather sofa factory direct', 2, 'body', 800 );

$v151CjkRes = V151MemTM::autofill(
	'en',
	array(
		$v151Item( $v151ZhEdit, 'body', array( 'post_id' => 800 ) ),
		$v151Item( $v151ZhDiff, 'body', array( 'post_id' => 800 ) ),
		$v151Item( $v151JaEdit, 'body', array( 'post_id' => 800 ) ),
		$v151Item( $v151KoEdit, 'body', array( 'post_id' => 800 ) ),
		$v151Item( $v151MixEdit, 'body', array( 'post_id' => 800 ) ),
	)
);
$v151CjkH   = $v151CjkRes['hints'];
$v151ZhHint = $v151CjkH[ V151MemBundleStore::hash( $v151ZhEdit ) ] ?? null;
$v151JaHint = $v151CjkH[ V151MemBundleStore::hash( $v151JaEdit ) ] ?? null;
$v151KoHint = $v151CjkH[ V151MemBundleStore::hash( $v151KoEdit ) ] ?? null;
$v151MxHint = $v151CjkH[ V151MemBundleStore::hash( $v151MixEdit ) ] ?? null;

evot_assert(
	is_array( $v151ZhHint )
		&& $v151ZhBase === $v151ZhHint['src']
		&& $v151ZhHint['score'] >= 0.6
		&& $v151ZhHint['score'] < 1.0,
	'v151-mem P2: Chinese unspaced sentence produces high-score CJK bigram fuzzy hint'
);
evot_assert(
	! isset( $v151CjkH[ V151MemBundleStore::hash( $v151ZhDiff ) ] ),
	'v151-mem P2: unrelated Chinese sentence does NOT produce a false fuzzy hint'
);
evot_assert(
	is_array( $v151JaHint )
		&& $v151JaBase === $v151JaHint['src']
		&& $v151JaHint['score'] >= 0.6
		&& $v151JaHint['score'] < 1.0,
	'v151-mem P2: Japanese Katakana+Kanji+Hiragana sentence produces high-score CJK bigram fuzzy hint'
);
evot_assert(
	is_array( $v151KoHint )
		&& $v151KoBase === $v151KoHint['src']
		&& $v151KoHint['score'] >= 0.6
		&& $v151KoHint['score'] < 1.0,
	'v151-mem P2: Korean Hangul sentence produces high-score CJK bigram fuzzy hint'
);
evot_assert(
	is_array( $v151MxHint )
		&& $v151MixBase === $v151MxHint['src']
		&& $v151MxHint['score'] >= 0.6
		&& $v151MxHint['score'] < 1.0,
	'v151-mem P2: mixed ASCII + Chinese string produces accurate fuzzy hint'
);

// Restore global test state cleanly.
$GLOBALS['_evot_mock_options'] = $v151memPrevOptions;
if ( null === $v151memPrevWpdb ) {
	unset( $GLOBALS['wpdb'] );
} else {
	$GLOBALS['wpdb'] = $v151memPrevWpdb;
}
