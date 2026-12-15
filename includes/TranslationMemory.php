<?php
/**
 * Zero-risk translation memory (v1.5.0 "token diet").
 *
 * Fills segments WITHOUT calling an LLM only when the result is provably safe:
 *  1) Non-translatable tokens (`Glossary::isNonTranslatableToken`) are copied verbatim.
 *  2) Skeleton reuse: a sentence whose skeleton (numbers / SKU-model codes / years replaced by a marker) equals an
 *     already translated segment in the same language, where every variable token of the old source appears
 *     verbatim in the old translation, gets the old translation with the tokens substituted.
 *     Extra guards: same Track (A vs B), unambiguous token mapping, equal occurrence counts, identical CLDR-style
 *     plural category for changed numbers in the target language, no ordinals.
 * Every fill must pass `Glossary::validateIntegrity()`. Close fuzzy matches are returned as `hints`
 * so the LLM only performs a minimal edit.
 *
 * Index: `{prefix}evot_tm (lang, seg_hash, skel_hash)` keyed `(lang, skel_hash)` — written by
 * `BundleStore::saveSegments()` and back-filled in bounded primary-key chunks (never-terminating cursor, so rows
 * inserted by writers that bypass saveSegments() are indexed too). All lookups are indexed + LIMITed.
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class TranslationMemory {

	/** Marker replacing variable tokens inside a skeleton (never stored, only hashed). */
	const MARK = "\x01";

	/** Variable token: an ASCII alnum run containing a digit, optionally chained by . , / : - separators. */
	const TOKEN_RE = '/(?<![\p{L}\p{N}_])(?=[A-Za-z0-9]*[0-9])[A-Za-z0-9]+(?:[.,\/:\-][A-Za-z0-9]+)*(?![\p{L}\p{N}_])/u';

	/** Protected spans never tokenized: numbered inline placeholders (`<b1>`) and `{count}`-style JS placeholders. */
	const PROTECT_RE = '/(<\/?[A-Za-z]+\d*>|\{[^{}\s]{1,40}\})/u';

	/** Skeleton hashes per donor query (IN list size). */
	const SKEL_CHUNK = 200;

	/** Donor rows fetched per skeleton (LIMIT = n * this, capped). */
	const DONORS_PER_SKEL = 4;

	/** Hard cap of donor rows per query. */
	const MAX_DONOR_ROWS = 800;

	/** Max post ids considered for same-post fuzzy hints. */
	const MAX_HINT_POSTS = 20;

	/** Max rows of the same-post fuzzy hint pool. */
	const HINT_POOL_LIMIT = 1500;

	/** Minimum Dice similarity for a fuzzy hint. */
	const HINT_MIN_SCORE = 0.6;

	/** Option holding the back-fill cursor (last scanned segment id; a negative value disables back-fill). */
	const BACKFILL_OPT = 'evot_tm_backfill_cursor';

	/** Rows back-filled per opportunistic chunk inside autofill(). */
	const BACKFILL_AUTO_CHUNK = 300;

	/**
	 * Whether an opportunistic back-fill chunk already ran during this request.
	 *
	 * @var bool
	 */
	private static $backfillRan = false;

	/**
	 * Fully-qualified TM index table name.
	 */
	public static function table(): string {
		global $wpdb;
		return ( is_object( $wpdb ) ? (string) $wpdb->prefix : 'wp_' ) . 'evot_tm';
	}

	/**
	 * Split a source into skeleton + ordered variable tokens.
	 *
	 * @return array{skeleton:string,tokens:array<int,string>,normalized:string}|null Null when there is no variable token.
	 */
	public static function tokenize( string $source ): ?array {
		$norm = BundleStore::normalize( $source );
		if ( '' === $norm || 0 === strncmp( $norm, '[hash:', 6 ) || false !== strpos( $norm, self::MARK ) ) {
			return null;
		}
		$parts = preg_split( self::PROTECT_RE, $norm, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return null;
		}
		$tokens = array();
		$skel   = '';
		foreach ( $parts as $i => $part ) {
			if ( 1 === $i % 2 ) {
				$skel .= $part;
				continue;
			}
			$rep = preg_replace_callback(
				self::TOKEN_RE,
				static function ( array $m ) use ( &$tokens ): string {
					$tokens[] = $m[0];
					return self::MARK;
				},
				$part
			);
			if ( null === $rep ) {
				return null;
			}
			$skel .= $rep;
		}
		if ( empty( $tokens ) || 1 !== preg_match( '/\p{L}/u', $skel ) ) {
			return null;
		}
		return array(
			'skeleton'   => $skel,
			'tokens'     => $tokens,
			'normalized' => $norm,
		);
	}

	/**
	 * SHA-1 of the skeleton, or '' when the source has no variable token.
	 */
	public static function skeletonHash( string $source ): string {
		$tk = self::tokenize( $source );
		return null === $tk ? '' : sha1( $tk['skeleton'] );
	}

	/**
	 * Track of a segment context: `A` (title | meta_desc | jsonld) or `B` (everything else).
	 */
	public static function track( string $ctx ): string {
		return in_array( $ctx, array( 'title', 'meta_desc', 'jsonld' ), true ) ? 'A' : 'B';
	}

	/**
	 * Zero-risk autofill for one language.
	 *
	 * @param string                         $lang  Target language.
	 * @param array<int,array<string,mixed>> $items List of `['seg_hash','ctx','source']` (optional `post_id` enables same-post hints).
	 * @param array<string,mixed>            $opts  Optional: `post_id` (default post for hints), `hints` (bool, default true).
	 * @return array{filled:array<string,string>,hints:array<string,array{src:string,dst:string,score:float}>,remaining:array<int,array<string,mixed>>,filled_from:array<string,array<string,mixed>>}
	 */
	public static function autofill( string $lang, array $items, array $opts = array() ): array {
		$lang = sanitize_key( $lang );
		$out  = array(
			'filled'      => array(),
			'hints'       => array(),
			'remaining'   => array(),
			'filled_from' => array(),
		);
		if ( '' === $lang ) {
			foreach ( $items as $it ) {
				if ( is_array( $it ) ) {
					$out['remaining'][] = $it;
				}
			}
			return $out;
		}

		self::maybeBackfill();

		$defaultPid = isset( $opts['post_id'] ) ? max( 0, (int) $opts['post_id'] ) : 0;
		$wantHints  = ! isset( $opts['hints'] ) || ! empty( $opts['hints'] );
		$entries    = array();
		$pending    = array();

		foreach ( $items as $idx => $it ) {
			if ( ! is_array( $it ) ) {
				continue;
			}
			$hash   = strtolower( trim( (string) ( $it['seg_hash'] ?? '' ) ) );
			$source = (string) ( $it['source'] ?? '' );
			$ctx    = sanitize_key( (string) ( $it['ctx'] ?? 'body' ) );
			$ctx    = '' !== $ctx ? $ctx : 'body';
			$entry  = array(
				'item'   => $it,
				'hash'   => $hash,
				'ctx'    => $ctx,
				'source' => trim( $source ),
				'pid'    => isset( $it['post_id'] ) ? max( 0, (int) $it['post_id'] ) : $defaultPid,
				'tk'     => null,
			);
			$entries[ $idx ] = $entry;

			if ( 1 !== preg_match( '/^[a-f0-9]{40}$/', $hash ) || '' === $entry['source'] || isset( $out['filled'][ $hash ] ) ) {
				continue;
			}
			if ( Glossary::isNonTranslatableToken( $entry['source'] ) ) {
				$v = Glossary::validateIntegrity( $entry['source'], $entry['source'], $ctx );
				if ( ! empty( $v['valid'] ) ) {
					$out['filled'][ $hash ]      = $entry['source'];
					$out['filled_from'][ $hash ] = array( 'kind' => 'verbatim' );
				}
				continue;
			}
			$tk = self::tokenize( $entry['source'] );
			if ( null !== $tk ) {
				$entries[ $idx ]['tk'] = $tk;
				$pending[ $hash ]      = $idx;
			}
		}

		// Skeleton reuse (indexed lookup by (lang, skel_hash)).
		$refused = array();
		if ( ! empty( $pending ) ) {
			$skelHashes = array();
			foreach ( $pending as $hash => $idx ) {
				$skelHashes[ sha1( $entries[ $idx ]['tk']['skeleton'] ) ] = true;
			}
			$donorsBySkel = self::fetchDonors( $lang, array_keys( $skelHashes ) );
			foreach ( $pending as $hash => $idx ) {
				$e      = $entries[ $idx ];
				$skHash = sha1( $e['tk']['skeleton'] );
				$donors = $donorsBySkel[ $skHash ] ?? array();
				// Prefer same exact ctx, then status (2 before 1), then newest — stable & deterministic.
				usort(
					$donors,
					static function ( array $a, array $b ) use ( $e ): int {
						$ca = ( $a['ctx'] === $e['ctx'] ) ? 0 : 1;
						$cb = ( $b['ctx'] === $e['ctx'] ) ? 0 : 1;
						if ( $ca !== $cb ) {
							return $ca <=> $cb;
						}
						if ( $a['status'] !== $b['status'] ) {
							return $b['status'] <=> $a['status'];
						}
						return $b['id'] <=> $a['id'];
					}
				);
				foreach ( $donors as $d ) {
					if ( $d['seg_hash'] === $hash ) {
						continue;
					}
					$dTk = self::tokenize( $d['source'] );
					if ( null === $dTk || $dTk['skeleton'] !== $e['tk']['skeleton'] ) {
						continue;
					}
					$res = null;
					if ( self::track( $d['ctx'] ) === self::track( $e['ctx'] ) ) {
						$res = self::substitute( $lang, $e['tk']['tokens'], $dTk['tokens'], $d['translated'], $e['source'], $e['ctx'] );
					}
					if ( null !== $res ) {
						$out['filled'][ $hash ]      = $res;
						$out['filled_from'][ $hash ] = array(
							'kind'         => 'skeleton',
							'donor'        => $d['seg_hash'],
							'donor_status' => $d['status'],
						);
						break;
					}
					if ( ! isset( $refused[ $hash ] ) ) {
						$refused[ $hash ] = $d;
					}
				}
			}
		}

		// Remaining (original order, untouched item arrays).
		$unfilled = array();
		foreach ( $entries as $idx => $e ) {
			if ( '' !== $e['hash'] && isset( $out['filled'][ $e['hash'] ] ) ) {
				continue;
			}
			$out['remaining'][] = $e['item'];
			$unfilled[ $idx ]   = $e;
		}

		if ( $wantHints && ! empty( $unfilled ) ) {
			$out['hints'] = self::buildHints( $lang, $unfilled, $refused );
		}

		return $out;
	}

	/**
	 * Autofill for several languages at once (non-translatable detection is language independent).
	 *
	 * @param array<int,string>              $langs Target languages.
	 * @param array<int,array<string,mixed>> $items Items (see autofill()).
	 * @param array<string,mixed>            $opts  Options (see autofill()).
	 * @return array<string,array<string,mixed>> `[lang => autofill() result]`
	 */
	public static function autofillMulti( array $langs, array $items, array $opts = array() ): array {
		$out = array();
		foreach ( $langs as $lc ) {
			$lc = sanitize_key( (string) $lc );
			if ( '' === $lc || isset( $out[ $lc ] ) ) {
				continue;
			}
			$out[ $lc ] = self::autofill( $lc, $items, $opts );
		}
		return $out;
	}

	/**
	 * Substitute changed variable tokens of a donor translation. Returns null whenever anything is not provably safe.
	 *
	 * @param string            $lang        Target language.
	 * @param array<int,string> $newTokens   Tokens of the new source (same skeleton as donor).
	 * @param array<int,string> $donorTokens Tokens of the donor source.
	 * @param string            $donorDst    Donor translation.
	 * @param string            $newSource   New source (for integrity validation).
	 * @param string            $ctx         Segment ctx.
	 */
	public static function substitute( string $lang, array $newTokens, array $donorTokens, string $donorDst, string $newSource, string $ctx = 'body' ): ?string {
		$donorDst = trim( $donorDst );
		if ( '' === $donorDst || count( $newTokens ) !== count( $donorTokens ) || empty( $donorTokens ) ) {
			return null;
		}
		$map       = array();
		$srcCounts = array();
		foreach ( array_values( $donorTokens ) as $i => $old ) {
			$new = (string) $newTokens[ $i ];
			if ( isset( $map[ $old ] ) && $map[ $old ] !== $new ) {
				return null; // Ambiguous: the same old token maps to different new tokens.
			}
			$map[ $old ]       = $new;
			$srcCounts[ $old ] = ( $srcCounts[ $old ] ?? 0 ) + 1;
		}

		$changed = array();
		foreach ( $map as $old => $new ) {
			$old     = (string) $old;
			$dstHits = self::countToken( $donorDst, $old );
			if ( $dstHits < 1 ) {
				return null; // Every variable token of the old source must appear verbatim in the old translation.
			}
			if ( $old === $new ) {
				continue;
			}
			if ( $dstHits !== $srcCounts[ $old ] ) {
				return null; // Changed token used a different number of times than in the source.
			}
			if ( self::isOrdinal( $old ) || self::isOrdinal( $new ) ) {
				return null;
			}
			$co = self::pluralCategory( $lang, $old );
			$cn = self::pluralCategory( $lang, $new );
			if ( $co !== $cn ) {
				return null; // Plural agreement may change in the target language.
			}
			$changed[ $old ] = $new;
		}

		$result = $donorDst;
		if ( ! empty( $changed ) ) {
			$keys = array_keys( $changed );
			usort(
				$keys,
				static function ( $a, $b ): int {
					return strlen( (string) $b ) <=> strlen( (string) $a );
				}
			);
			$alts = array();
			foreach ( $keys as $k ) {
				$alts[] = preg_quote( (string) $k, '/' );
			}
			$parts = preg_split( self::PROTECT_RE, $donorDst, -1, PREG_SPLIT_DELIM_CAPTURE );
			if ( ! is_array( $parts ) ) {
				return null;
			}
			$re      = '/' . self::boundaryOpen() . '(?:' . implode( '|', $alts ) . ')' . self::boundaryClose() . '/u';
			$rebuilt = '';
			foreach ( $parts as $i => $part ) {
				if ( 1 === $i % 2 || '' === $part ) {
					$rebuilt .= $part;
					continue;
				}
				$rep = preg_replace_callback(
					$re,
					static function ( array $m ) use ( $changed ): string {
						return (string) $changed[ $m[0] ];
					},
					$part
				);
				if ( ! is_string( $rep ) ) {
					return null;
				}
				$rebuilt .= $rep;
			}
			$result = $rebuilt;
			if ( '' === trim( $result ) ) {
				return null;
			}
		}

		$v = Glossary::validateIntegrity( trim( $newSource ), $result, $ctx );
		return ! empty( $v['valid'] ) ? $result : null;
	}

	/**
	 * Count boundary-aware occurrences of a token strictly outside protected inline/JS placeholder spans
	 * (no match inside `2020` for `20`, `1.5` for `1`, `10-20`, `2025/2026`, `v1:a`, `A_1`, `<b1>`, or `{v1}`).
	 */
	public static function countToken( string $haystack, string $token ): int {
		if ( '' === $token || '' === $haystack ) {
			return 0;
		}
		$parts = preg_split( self::PROTECT_RE, $haystack, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return 0;
		}
		$re    = '/' . self::boundaryOpen() . preg_quote( $token, '/' ) . self::boundaryClose() . '/u';
		$total = 0;
		foreach ( $parts as $i => $part ) {
			if ( 1 === $i % 2 || '' === $part ) {
				continue;
			}
			$n = preg_match_all( $re, $part );
			if ( false !== $n ) {
				$total += (int) $n;
			}
		}
		return $total;
	}

	/**
	 * Left token boundary (ASCII alnum + compound separators blocked; CJK neighbours such as `20年` still match).
	 */
	private static function boundaryOpen(): string {
		return '(?<![A-Za-z0-9_\-\/:.])(?<![A-Za-z0-9_],)';
	}

	/**
	 * Right token boundary (blocks compound separators like `10-20`, `2025/2026`, `v1:a`, `A_1`, `1.5` while keeping sentence-end `.` / `,` / `: `).
	 */
	private static function boundaryClose(): string {
		return '(?![A-Za-z0-9_\-\/])(?![.,:][\p{L}\p{N}_])';
	}

	/**
	 * English ordinal tokens (`1st`, `22nd`) are never substituted (ordinal morphology differs per language).
	 */
	private static function isOrdinal( string $token ): bool {
		return 1 === preg_match( '/^\d+(?:st|nd|rd|th)$/i', $token );
	}

	/**
	 * Conservative CLDR-style plural category of a numeric token in a target language.
	 * Returns null for alphanumeric codes (SKUs / units such as `M205`, `5kg`) that do not drive noun agreement.
	 * Unknown languages get an exact-value category so changed numbers are never substituted there.
	 */
	public static function pluralCategory( string $lang, string $token ): ?string {
		$base = strtolower( (string) preg_replace( '/[-_].*$/', '', $lang ) );
		if ( 1 === preg_match( '/^\d+(?:[.,]\d+)+$/', $token ) && 1 !== preg_match( '/^\d{1,3}(?:,\d{3})+$/', $token ) ) {
			$intPart = (string) preg_replace( '/[.,].*$/', '', $token );
			$cat     = self::pluralCategory( $lang, $intPart );
			return 'f:' . (string) $cat;
		}
		if ( 1 !== preg_match( '/^\d+$|^\d{1,3}(?:,\d{3})+$/', $token ) ) {
			return null;
		}
		$digits = ltrim( str_replace( ',', '', $token ), '0' );
		$digits = '' === $digits ? '0' : $digits;
		$n10    = (int) substr( $digits, -1 );
		$n100   = (int) substr( $digits, -2 );
		$small  = strlen( $digits ) <= 6 ? (int) $digits : PHP_INT_MAX;

		$noPlural = array( 'ja', 'zh', 'ko', 'th', 'vi', 'id', 'ms', 'lo', 'km', 'my' );
		$oneOther = array( 'en', 'es', 'de', 'it', 'pt', 'nl', 'sv', 'da', 'nb', 'no', 'nn', 'fi', 'el', 'hu', 'tr', 'bg', 'et', 'ca', 'eu', 'gl', 'af', 'sq', 'az', 'ka', 'kk', 'ky', 'mn', 'ur', 'sw' );
		$zeroOne  = array( 'fr', 'hi', 'bn', 'fa', 'am', 'gu', 'kn', 'mr', 'zu' );

		if ( in_array( $base, $noPlural, true ) ) {
			return 'x';
		}
		if ( in_array( $base, $oneOther, true ) ) {
			return 1 === $small ? 'one' : 'other';
		}
		if ( in_array( $base, $zeroOne, true ) ) {
			return ( 0 === $small || 1 === $small ) ? 'one' : 'other';
		}
		switch ( $base ) {
			case 'ru':
			case 'uk':
			case 'be':
			case 'sr':
			case 'hr':
			case 'bs':
				if ( 1 === $n10 && 11 !== $n100 ) {
					return 'one';
				}
				return ( $n10 >= 2 && $n10 <= 4 && ( $n100 < 12 || $n100 > 14 ) ) ? 'few' : 'many';
			case 'pl':
				if ( 1 === $small ) {
					return 'one';
				}
				return ( $n10 >= 2 && $n10 <= 4 && ( $n100 < 12 || $n100 > 14 ) ) ? 'few' : 'many';
			case 'cs':
			case 'sk':
				if ( 1 === $small ) {
					return 'one';
				}
				return ( $small >= 2 && $small <= 4 ) ? 'few' : 'other';
			case 'ar':
				if ( 0 === $small ) {
					return 'zero';
				}
				if ( 1 === $small ) {
					return 'one';
				}
				if ( 2 === $small ) {
					return 'two';
				}
				if ( $n100 >= 3 && $n100 <= 10 ) {
					return 'few';
				}
				return ( $n100 >= 11 && $n100 <= 99 ) ? 'many' : 'other';
			case 'he':
				if ( 1 === $small ) {
					return 'one';
				}
				return 2 === $small ? 'two' : 'other';
			case 'lt':
				if ( 1 === $n10 && ( $n100 < 11 || $n100 > 19 ) ) {
					return 'one';
				}
				return ( $n10 >= 2 && ( $n100 < 11 || $n100 > 19 ) ) ? 'few' : 'many';
			case 'lv':
				if ( 0 === $n10 || ( $n100 >= 11 && $n100 <= 19 ) ) {
					return 'zero';
				}
				return ( 1 === $n10 && 11 !== $n100 ) ? 'one' : 'other';
			case 'sl':
				if ( 1 === $n100 ) {
					return 'one';
				}
				if ( 2 === $n100 ) {
					return 'two';
				}
				return ( 3 === $n100 || 4 === $n100 ) ? 'few' : 'other';
			case 'ro':
				if ( 1 === $small ) {
					return 'one';
				}
				return ( 0 === $small || ( $n100 >= 1 && $n100 <= 19 ) ) ? 'few' : 'other';
		}
		return 'v:' . $digits;
	}

	/**
	 * Fetch donor rows for skeleton hashes (indexed `(lang, skel_hash)` join, chunked IN lists, starvation-free).
	 *
	 * Runs a fast batched `IN (...) LIMIT` query first; if the batch hits `LIMIT` (meaning one or more high-frequency
	 * skeletons may have starved low-frequency skeletons in the same chunk), peels saturated skeletons and re-queries
	 * remaining ones (falling back to bounded per-skeleton `LIMIT` seeks after 4 peel rounds). Uses pure indexed SQL
	 * compatible with MySQL 5.7/8.0 and MariaDB 10.3+ (no window functions, no full table scans).
	 *
	 * @param string            $lang       Target language.
	 * @param array<int,string> $skelHashes Skeleton hashes.
	 * @return array<string,array<int,array{id:int,seg_hash:string,source:string,translated:string,status:int,ctx:string}>>
	 */
	private static function fetchDonors( string $lang, array $skelHashes ): array {
		global $wpdb;
		$out = array();
		if ( ! is_object( $wpdb ) || empty( $skelHashes ) ) {
			return $out;
		}
		$uniqueMap = array();
		foreach ( $skelHashes as $sk ) {
			if ( is_string( $sk ) && '' !== $sk ) {
				$uniqueMap[ $sk ] = true;
			}
		}
		$unique = array_keys( $uniqueMap );
		if ( empty( $unique ) ) {
			return $out;
		}
		$tmTbl   = self::table();
		$segTbl  = $wpdb->prefix . 'evot_segments';
		$seenSeg = array();
		$append  = static function ( array $rows ) use ( &$out, &$seenSeg ): array {
			$counts = array();
			foreach ( $rows as $r ) {
				$sk = (string) ( $r['skel_hash'] ?? '' );
				if ( '' === $sk ) {
					continue;
				}
				$counts[ $sk ] = ( $counts[ $sk ] ?? 0 ) + 1;
				$sh            = (string) ( $r['seg_hash'] ?? '' );
				if ( '' !== $sh && isset( $seenSeg[ $sk ][ $sh ] ) ) {
					continue;
				}
				if ( '' !== $sh ) {
					$seenSeg[ $sk ][ $sh ] = true;
				}
				$out[ $sk ][] = array(
					'id'         => (int) ( $r['id'] ?? 0 ),
					'seg_hash'   => $sh,
					'source'     => (string) ( $r['source_text'] ?? '' ),
					'translated' => (string) ( $r['translated_text'] ?? '' ),
					'status'     => (int) ( $r['status'] ?? 1 ),
					'ctx'        => (string) ( $r['ctx'] ?? 'body' ),
				);
			}
			return $counts;
		};
		$queryBatch = static function ( array $skels, int $limit ) use ( $wpdb, $tmTbl, $segTbl, $lang ): array {
			$ph  = implode( ',', array_fill( 0, count( $skels ), '%s' ) );
			$sql = $wpdb->prepare(
				"SELECT s.id, s.seg_hash, s.source_text, s.translated_text, s.status, s.ctx, t.skel_hash FROM {$tmTbl} t INNER JOIN {$segTbl} s ON s.lang = t.lang AND s.seg_hash = t.seg_hash WHERE t.lang = %s AND t.skel_hash IN ({$ph}) AND s.status >= 1 AND s.translated_text <> '' ORDER BY s.status DESC, s.id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( array( $lang ), $skels, array( $limit ) )
			);
			$rows = $wpdb->get_results( $sql, ARRAY_A );
			return is_array( $rows ) ? $rows : array();
		};

		foreach ( array_chunk( $unique, self::SKEL_CHUNK ) as $chunk ) {
			$pending = $chunk;
			$rounds  = 0;
			while ( ! empty( $pending ) ) {
				$limit = min( self::MAX_DONOR_ROWS, count( $pending ) * self::DONORS_PER_SKEL );
				$rows  = $queryBatch( $pending, $limit );
				$cnts  = $append( $rows );
				if ( count( $rows ) < $limit ) {
					// Strictly below LIMIT: every matching donor for every skeleton in $pending was returned.
					break;
				}
				// Batch was truncated by LIMIT: peel skeletons already saturated (>= DONORS_PER_SKEL) and re-query the rest.
				$next = array();
				foreach ( $pending as $sk ) {
					if ( ( $cnts[ $sk ] ?? 0 ) < self::DONORS_PER_SKEL ) {
						$next[] = $sk;
					}
				}
				if ( empty( $next ) ) {
					break;
				}
				++$rounds;
				// If peeling made no progress or exceeded 4 rounds, finish remaining skeletons with bounded per-skeleton seeks.
				if ( count( $next ) >= count( $pending ) || $rounds >= 4 ) {
					foreach ( $next as $sk ) {
						$append( $queryBatch( array( $sk ), self::DONORS_PER_SKEL ) );
					}
					break;
				}
				$pending = $next;
			}
		}
		return $out;
	}

	/**
	 * Build fuzzy hints for unfilled items: refused skeleton donors + same-post similar segments (one indexed query).
	 *
	 * @param string                           $lang     Target language.
	 * @param array<int,array<string,mixed>>   $unfilled Unfilled entries.
	 * @param array<string,array<string,mixed>> $refused  `[seg_hash => donor row]` skeleton matches that could not be filled.
	 * @return array<string,array{src:string,dst:string,score:float}>
	 */
	private static function buildHints( string $lang, array $unfilled, array $refused ): array {
		global $wpdb;
		$hints = array();
		$pids  = array();
		foreach ( $unfilled as $e ) {
			if ( $e['pid'] > 0 && count( $pids ) < self::MAX_HINT_POSTS ) {
				$pids[ $e['pid'] ] = true;
			}
		}

		$pool = array();
		if ( ! empty( $pids ) && is_object( $wpdb ) ) {
			$segTbl = $wpdb->prefix . 'evot_segments';
			$pidArr = array_keys( $pids );
			sort( $pidArr );
			$ph   = implode( ',', array_fill( 0, count( $pidArr ), '%d' ) );
			$sql  = $wpdb->prepare(
				"SELECT seg_hash, source_text, translated_text, ctx, post_id FROM {$segTbl} WHERE lang = %s AND post_id IN ({$ph}) AND status >= 1 AND translated_text <> '' ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( array( $lang ), $pidArr, array( self::HINT_POOL_LIMIT ) )
			);
			$rows = $wpdb->get_results( $sql, ARRAY_A );
			if ( is_array( $rows ) ) {
				foreach ( $rows as $r ) {
					$src = BundleStore::normalize( (string) ( $r['source_text'] ?? '' ) );
					if ( '' === $src || 0 === strncmp( $src, '[hash:', 6 ) ) {
						continue;
					}
					$words  = self::wordSet( $src );
					$pool[] = array(
						'seg_hash' => (string) ( $r['seg_hash'] ?? '' ),
						'src'      => $src,
						'dst'      => (string) ( $r['translated_text'] ?? '' ),
						'pid'      => (int) ( $r['post_id'] ?? 0 ),
						'words'    => $words,
						'wc'       => count( $words ),
					);
				}
			}
		}

		foreach ( $unfilled as $e ) {
			$hash = $e['hash'];
			if ( 1 !== preg_match( '/^[a-f0-9]{40}$/', $hash ) || '' === $e['source'] || isset( $hints[ $hash ] ) ) {
				continue;
			}
			$norm  = BundleStore::normalize( $e['source'] );
			$words = self::wordSet( $norm );
			$wc    = count( $words );
			$best  = null;

			if ( isset( $refused[ $hash ] ) ) {
				$d     = $refused[ $hash ];
				$score = max( 0.9, self::dice( $words, self::wordSet( BundleStore::normalize( $d['source'] ) ) ) );
				$best  = array(
					'src'   => BundleStore::normalize( $d['source'] ),
					'dst'   => (string) $d['translated'],
					'score' => round( $score, 3 ),
				);
			}

			if ( $wc >= 2 && $e['pid'] > 0 && ! empty( $pool ) ) {
				foreach ( $pool as $c ) {
					if ( $c['seg_hash'] === $hash || 0 === $c['wc'] || $c['src'] === $norm ) {
						continue;
					}
					if ( $c['pid'] !== $e['pid'] ) {
						continue;
					}
					if ( min( $wc, $c['wc'] ) / max( $wc, $c['wc'] ) < 0.5 ) {
						continue;
					}
					$score = round( self::dice( $words, $c['words'] ), 3 );
					if ( $score >= self::HINT_MIN_SCORE && ( null === $best || $score > $best['score'] ) ) {
						$best = array(
							'src'   => $c['src'],
							'dst'   => $c['dst'],
							'score' => $score,
						);
					}
				}
			}

			if ( null !== $best ) {
				$hints[ $hash ] = $best;
			}
		}
		return $hints;
	}

	/**
	 * Lower-cased feature set of a text (word runs for spaced scripts + character bigrams for CJK spans;
	 * inline/JS placeholders ignored).
	 *
	 * @return array<string,bool>
	 */
	private static function wordSet( string $text ): array {
		$t     = (string) preg_replace( self::PROTECT_RE, ' ', $text );
		$t     = function_exists( 'mb_strtolower' ) ? mb_strtolower( $t, 'UTF-8' ) : strtolower( $t );
		$parts = preg_split( '/[^\p{L}\p{N}]+/u', $t, -1, PREG_SPLIT_NO_EMPTY );
		$set   = array();
		foreach ( (array) $parts as $p ) {
			$p = (string) $p;
			if ( 1 !== preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $p ) ) {
				$set[ $p ] = true;
				continue;
			}
			$spans = preg_split( '/([\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]+)/u', $p, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
			foreach ( (array) $spans as $sp ) {
				$sp = (string) $sp;
				if ( 1 !== preg_match( '/^[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]+$/u', $sp ) ) {
					$set[ $sp ] = true;
					continue;
				}
				$chars = preg_split( '//u', $sp, -1, PREG_SPLIT_NO_EMPTY );
				$len   = is_array( $chars ) ? count( $chars ) : 0;
				if ( 1 === $len ) {
					$set[ $chars[0] ] = true;
				} elseif ( $len >= 2 ) {
					for ( $i = 0; $i < $len - 1; ++$i ) {
						$set[ $chars[ $i ] . $chars[ $i + 1 ] ] = true;
					}
				}
			}
		}
		return $set;
	}

	/**
	 * Dice coefficient between two word sets.
	 *
	 * @param array<string,bool> $a Set A.
	 * @param array<string,bool> $b Set B.
	 */
	private static function dice( array $a, array $b ): float {
		$na = count( $a );
		$nb = count( $b );
		if ( 0 === $na || 0 === $nb ) {
			return 0.0;
		}
		$inter = count( array_intersect_key( $a, $b ) );
		return ( 2.0 * $inter ) / ( $na + $nb );
	}

	/**
	 * Index skeleton hashes for freshly saved segments (called by `BundleStore::saveSegments()`).
	 * Only sources with at least one variable token are indexed (small table).
	 *
	 * @param string                         $lang Target language.
	 * @param array<int,array<string,string>> $rows List of `['seg_hash' => ..., 'source' => ...]`.
	 * @return int Rows sent to the index.
	 */
	public static function indexSegments( string $lang, array $rows ): int {
		$map = array();
		foreach ( $rows as $r ) {
			$hash = strtolower( (string) ( $r['seg_hash'] ?? '' ) );
			if ( 1 !== preg_match( '/^[a-f0-9]{40}$/', $hash ) ) {
				continue;
			}
			$sk = self::skeletonHash( (string) ( $r['source'] ?? '' ) );
			if ( '' !== $sk ) {
				$map[ $hash ] = $sk;
			}
		}
		return BundleStore::indexSkeletons( $lang, $map );
	}

	/**
	 * Back-fill the TM index from existing segments in bounded primary-key chunks (resumable, idempotent).
	 *
	 * @param int $limit Rows scanned per call.
	 * @return array{scanned:int,indexed:int,done:bool}
	 */
	public static function backfill( int $limit = 500 ): array {
		global $wpdb;
		$limit  = max( 1, min( 5000, $limit ) );
		$cursor = (int) get_option( self::BACKFILL_OPT, 0 );
		if ( $cursor < 0 || ! is_object( $wpdb ) ) {
			return array( 'scanned' => 0, 'indexed' => 0, 'done' => true ); // Negative cursor = explicit opt-out.
		}
		$segTbl = $wpdb->prefix . 'evot_segments';
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, lang, seg_hash, source_text FROM {$segTbl} WHERE id > %d ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cursor,
				$limit
			),
			ARRAY_A
		);
		$rows    = is_array( $rows ) ? $rows : array();
		$byLang  = array();
		$maxId   = $cursor;
		foreach ( $rows as $r ) {
			$maxId = max( $maxId, (int) ( $r['id'] ?? 0 ) );
			$lc    = sanitize_key( (string) ( $r['lang'] ?? '' ) );
			if ( '' === $lc ) {
				continue;
			}
			$byLang[ $lc ][] = array(
				'seg_hash' => (string) ( $r['seg_hash'] ?? '' ),
				'source'   => (string) ( $r['source_text'] ?? '' ),
			);
		}
		$indexed = 0;
		ksort( $byLang );
		foreach ( $byLang as $lc => $list ) {
			$indexed += self::indexSegments( $lc, $list );
		}
		// The cursor never terminates: later rows written by paths that bypass saveSegments() (e.g. MigratorTrp)
		// are picked up by the next cheap PK-range probe.
		$done = count( $rows ) < $limit;
		if ( $maxId > $cursor ) {
			update_option( self::BACKFILL_OPT, $maxId, false );
		}
		return array( 'scanned' => count( $rows ), 'indexed' => $indexed, 'done' => $done );
	}

	/**
	 * Restart the back-fill from the first segment (e.g. after a bulk import that bypassed saveSegments()).
	 */
	public static function resetBackfill(): void {
		update_option( self::BACKFILL_OPT, 0, false );
		self::$backfillRan = false;
	}

	/**
	 * Run at most one small back-fill probe per request (one indexed PK-range query once caught up).
	 */
	private static function maybeBackfill(): void {
		if ( self::$backfillRan ) {
			return;
		}
		self::$backfillRan = true;
		if ( (int) get_option( self::BACKFILL_OPT, 0 ) >= 0 ) {
			self::backfill( self::BACKFILL_AUTO_CHUNK );
		}
	}
}
