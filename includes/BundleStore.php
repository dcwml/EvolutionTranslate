<?php
/**
 * Dual-layer translation, media override & 95% indexation gate storage:
 *  1) Lightweight indexed MariaDB/MySQL tables (`wp_evot_segments`, `wp_evot_queue`, `wp_evot_media_map` — ZERO FULLTEXT bloat!)
 *  2) Compiled O(1) PHP array snapshots in `wp-content/cache/evolution-translate/{lang}/`
 *     (`global.php`, `bundle-{id}.php`, `media-{id}.php`, `coverage.php` — OPcache-resident, 0 SQL on frontend & sitemap hits).
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class BundleStore {

	/**
	 * In-memory per-request cache of compiled `coverage.php` maps `[lang => [post_id => float]]`.
	 *
	 * @var array<string,array<int,float>>
	 */
	private static $coverageCache = array();

	/**
	 * Normalize source text consistently before SHA-1 hashing so whitespace variations never miss.
	 */
	public static function normalize( string $text ): string {
		$t = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$t = preg_replace( '/\s+/u', ' ', trim( $t ) );
		return is_string( $t ) ? $t : trim( $text );
	}

	/**
	 * Deterministic 40-char SHA-1 key for a normalized source segment.
	 */
	public static function hash( string $text ): string {
		return sha1( self::normalize( $text ) );
	}

	/**
	 * Create or upgrade the three lightweight tables.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset  = $wpdb->get_charset_collate();
		$segTbl   = $wpdb->prefix . 'evot_segments';
		$qTbl     = $wpdb->prefix . 'evot_queue';
		$mediaTbl = $wpdb->prefix . 'evot_media_map';

		$sql1 = "CREATE TABLE {$segTbl} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			lang VARCHAR(12) NOT NULL,
			seg_hash CHAR(40) NOT NULL,
			post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			ctx VARCHAR(24) NOT NULL DEFAULT 'body',
			source_text LONGTEXT NOT NULL,
			translated_text LONGTEXT NOT NULL,
			status TINYINT UNSIGNED NOT NULL DEFAULT 1,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY lang_hash (lang, seg_hash),
			KEY lang_post (lang, post_id),
			KEY status_idx (lang, status)
		) {$charset};";

		$sql2 = "CREATE TABLE {$qTbl} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT UNSIGNED NOT NULL,
			lang VARCHAR(12) NOT NULL,
			reason VARCHAR(24) NOT NULL DEFAULT 'publish',
			source_hash CHAR(40) NOT NULL DEFAULT '',
			status VARCHAR(16) NOT NULL DEFAULT 'pending',
			attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			last_error TEXT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY post_lang (post_id, lang),
			KEY status_updated (status, updated_at)
		) {$charset};";

		$sql3 = "CREATE TABLE {$mediaTbl} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			lang VARCHAR(12) NOT NULL,
			post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			src_hash CHAR(40) NOT NULL,
			media_type VARCHAR(16) NOT NULL DEFAULT 'image',
			source_url TEXT NOT NULL,
			target_url TEXT NOT NULL,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY lang_post_src (lang, post_id, src_hash),
			KEY lang_post (lang, post_id)
		) {$charset};";

		// v1.5.0 translation-memory skeleton index (only segments with variable numbers/SKU codes are indexed).
		$tmTbl = $wpdb->prefix . 'evot_tm';
		$sql4  = "CREATE TABLE {$tmTbl} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			lang VARCHAR(12) NOT NULL,
			seg_hash CHAR(40) NOT NULL,
			skel_hash CHAR(40) NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY lang_hash (lang, seg_hash),
			KEY lang_skel (lang, skel_hash)
		) {$charset};";

		dbDelta( $sql1 );
		dbDelta( $sql2 );
		dbDelta( $sql3 );
		dbDelta( $sql4 );
		self::ensureCacheDir();
	}

	/**
	 * Ensure filesystem snapshot directory exists with protective index.php, .htaccess, and web.config.
	 */
	public static function ensureCacheDir( string $lang = '' ): string {
		$dir = EVOT_CACHE_DIR . ( '' !== $lang ? sanitize_key( $lang ) . '/' : '' );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( is_dir( EVOT_CACHE_DIR ) ) {
			$idx = EVOT_CACHE_DIR . 'index.php';
			if ( ! file_exists( $idx ) ) {
				@file_put_contents( $idx, "<?php\n// Silence is golden.\n" );
			}
			$ht = EVOT_CACHE_DIR . '.htaccess';
			if ( ! file_exists( $ht ) ) {
				@file_put_contents( $ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
			}
			$wc = EVOT_CACHE_DIR . 'web.config';
			if ( ! file_exists( $wc ) ) {
				@file_put_contents( $wc, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n" );
			}
		}
		return $dir;
	}

	/**
	 * Atomically write an ABSPATH-guarded PHP array snapshot and invalidate OPcache.
	 *
	 * @param string       $file Target file path.
	 * @param array<mixed> $data Array to export.
	 */
	private static function writePhpSnapshot( string $file, array $data ): bool {
		$export = "<?php\ndefined( 'ABSPATH' ) || exit;\nreturn " . var_export( $data, true ) . ";\n";
		$tmp    = $file . '.tmp.' . uniqid( '', true );
		if ( false === @file_put_contents( $tmp, $export, LOCK_EX ) ) {
			return false;
		}
		$ok = @rename( $tmp, $file );
		if ( ! $ok ) {
			// Windows-safe fallback when target file is open/read concurrently.
			if ( @copy( $tmp, $file ) ) {
				$ok = true;
			}
			@unlink( $tmp );
		}
		if ( $ok && function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $file, true );
		}
		return $ok;
	}

	/**
	 * Load O(1) dictionary map `[seg_hash => translated_text]` for rendering a frontend request.
	 * Uses `global.php` as the single authoritative source of truth (0 SQL on hot path, zero stale bundle divergence).
	 * If a legacy/pre-seeded `bundle-{id}.php` file exists on disk, `global.php` takes precedence via `array_replace($page, $global)`.
	 *
	 * @param string $lang    Target language code.
	 * @param int    $post_id Singular post/page ID (0 for archives/404).
	 * @return array<string,string>
	 */
	public static function loadRenderMap( string $lang, int $post_id = 0 ): array {
		$lang   = sanitize_key( $lang );
		$dir    = self::ensureCacheDir( $lang );
		$gFile  = $dir . 'global.php';
		$global = array();

		if ( is_file( $gFile ) ) {
			$loaded = @include $gFile;
			if ( is_array( $loaded ) ) {
				$global = $loaded;
			}
		} else {
			$global = self::compileSnapshot( $lang, 0 );
		}

		if ( $post_id <= 0 ) {
			return $global;
		}

		$pFile = $dir . 'bundle-' . $post_id . '.php';
		if ( is_file( $pFile ) ) {
			$loaded = @include $pFile;
			if ( is_array( $loaded ) && ! empty( $loaded ) ) {
				return array_replace( $loaded, $global );
			}
		}

		return $global;
	}

	/**
	 * Compile & atomically write PHP array snapshot for a language + scope (0 = authoritative global dictionary, >0 = post).
	 * Paginates `global.php` in 10,000-row chunks so large sites never hit a hard truncation ceiling.
	 *
	 * @param string $lang    Target language.
	 * @param int    $post_id Post ID or 0 for global dictionary.
	 * @return array<string,string>
	 */
	public static function compileSnapshot( string $lang, int $post_id = 0 ): array {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return array();
		}
		$lang   = sanitize_key( $lang );
		$segTbl = $wpdb->prefix . 'evot_segments';
		$map    = array();

		if ( 0 === $post_id ) {
			$lastId    = 0;
			$chunkSize = 10000;
			$guard     = 0;
			while ( $guard < 200 ) {
				++$guard;
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id, seg_hash, translated_text FROM {$segTbl} WHERE lang = %s AND id > %d AND status >= 1 AND translated_text <> '' ORDER BY id ASC LIMIT %d",
						$lang,
						$lastId,
						$chunkSize
					),
					ARRAY_A
				);
				if ( ! is_array( $rows ) || empty( $rows ) ) {
					break;
				}
				$maxId = $lastId;
				foreach ( $rows as $r ) {
					$map[ $r['seg_hash'] ] = (string) $r['translated_text'];
					if ( isset( $r['id'] ) && (int) $r['id'] > $maxId ) {
						$maxId = (int) $r['id'];
					}
				}
				if ( count( $rows ) < $chunkSize || $maxId <= $lastId ) {
					break;
				}
				$lastId = $maxId;
			}
			$file = self::ensureCacheDir( $lang ) . 'global.php';
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT seg_hash, translated_text FROM {$segTbl} WHERE lang = %s AND post_id = %d AND status >= 1 AND translated_text <> ''",
					$lang,
					$post_id
				),
				ARRAY_A
			);
			if ( is_array( $rows ) ) {
				foreach ( $rows as $r ) {
					$map[ $r['seg_hash'] ] = (string) $r['translated_text'];
				}
			}
			$file = self::ensureCacheDir( $lang ) . 'bundle-' . $post_id . '.php';
		}

		self::writePhpSnapshot( $file, $map );
		return $map;
	}

	/**
	 * Load O(1) per-language media/PDF URL replacement map `[source_url => target_url]`.
	 *
	 * @param string $lang    Target language code.
	 * @param int    $post_id Post ID (merges global post_id=0 + specific post_id overrides).
	 * @return array<string,string>
	 */
	public static function loadMediaMap( string $lang, int $post_id = 0 ): array {
		$lang   = sanitize_key( $lang );
		$dir    = self::ensureCacheDir( $lang );
		$gFile  = $dir . 'media-0.php';
		$global = is_file( $gFile ) ? @include $gFile : self::compileMediaSnapshot( $lang, 0 );
		if ( ! is_array( $global ) ) {
			$global = array();
		}
		if ( $post_id <= 0 ) {
			return $global;
		}
		$pFile = $dir . 'media-' . $post_id . '.php';
		$page  = is_file( $pFile ) ? @include $pFile : self::compileMediaSnapshot( $lang, $post_id );
		return is_array( $page ) && $page ? array_replace( $global, $page ) : $global;
	}

	/**
	 * Compile media replacement snapshot `[source_url => target_url]`.
	 *
	 * @return array<string,string>
	 */
	public static function compileMediaSnapshot( string $lang, int $post_id = 0 ): array {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return array();
		}
		$lang     = sanitize_key( $lang );
		$mediaTbl = $wpdb->prefix . 'evot_media_map';
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT source_url, target_url FROM {$mediaTbl} WHERE lang = %s AND post_id = %d AND target_url <> ''",
				$lang,
				$post_id
			),
			ARRAY_A
		);
		$map = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$src = trim( (string) $r['source_url'] );
				$dst = trim( (string) $r['target_url'] );
				if ( '' !== $src && '' !== $dst ) {
					$map[ $src ] = $dst;
				}
			}
		}
		$file = self::ensureCacheDir( $lang ) . 'media-' . $post_id . '.php';
		self::writePhpSnapshot( $file, $map );
		return $map;
	}

	/**
	 * Upsert or remove per-language media/PDF overrides for a page/post (Q13).
	 * Passing empty `target_url` deletes the override so the original image/PDF is restored.
	 *
	 * @param string                         $lang    Target language code.
	 * @param int                            $post_id Post ID (0 for sitewide).
	 * @param array<int,array<string,mixed>> $items   List of `['source_url' => ..., 'target_url' => ..., 'media_type' => 'image'|'pdf']`.
	 * @return array{saved:int,deleted:int}
	 */
	public static function saveMediaOverrides( string $lang, int $post_id, array $items ): array {
		global $wpdb;
		$lang     = sanitize_key( $lang );
		$mediaTbl = $wpdb->prefix . 'evot_media_map';
		$now      = current_time( 'mysql' );
		$saved    = 0;
		$deleted  = 0;

		foreach ( $items as $it ) {
			$src  = isset( $it['source_url'] ) ? trim( (string) $it['source_url'] ) : '';
			$dst  = isset( $it['target_url'] ) ? trim( (string) $it['target_url'] ) : '';
			$type = isset( $it['media_type'] ) && 'pdf' === $it['media_type'] ? 'pdf' : 'image';
			if ( '' === $src ) {
				continue;
			}
			$srcHash = sha1( $src );
			if ( '' === $dst ) {
				$del = (int) $wpdb->delete(
					$mediaTbl,
					array(
						'lang'     => $lang,
						'post_id'  => $post_id,
						'src_hash' => $srcHash,
					),
					array( '%s', '%d', '%s' )
				);
				$deleted += $del;
				continue;
			}
			$dstSafe = self::sanitizeMediaTargetUrl( $dst );
			if ( '' === $dstSafe ) {
				continue;
			}
			$qRes = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$mediaTbl} (lang, post_id, src_hash, media_type, source_url, target_url, updated_at) VALUES (%s, %d, %s, %s, %s, %s, %s) ON DUPLICATE KEY UPDATE media_type = VALUES(media_type), source_url = VALUES(source_url), target_url = VALUES(target_url), updated_at = VALUES(updated_at)",
					$lang,
					$post_id,
					$srcHash,
					$type,
					$src,
					$dstSafe,
					$now
				)
			);
			if ( false !== $qRes ) {
				++$saved;
			}
		}

		self::compileMediaSnapshot( $lang, $post_id );
		if ( 0 !== $post_id ) {
			self::compileMediaSnapshot( $lang, 0 );
		}
		return array(
			'saved'   => $saved,
			'deleted' => $deleted,
		);
	}

	/**
	 * Strictly allow only `http://`, `https://`, or same-site relative `/path` URLs for media/PDF overrides.
	 */
	public static function sanitizeMediaTargetUrl( string $url ): string {
		$u = trim( $url );
		if ( '' === $u ) {
			return '';
		}
		if ( '/' === $u[0] && ( strlen( $u ) === 1 || '/' !== $u[1] ) ) {
			$clean = (string) preg_replace( '/[\x00-\x1F\x7F"\'<>`\\\\]/', '', $u );
			return '' !== $clean ? $clean : '';
		}
		$clean = esc_url_raw( $u, array( 'https', 'http' ) );
		if ( '' === $clean ) {
			return '';
		}
		$scheme = strtolower( (string) parse_url( $clean, PHP_URL_SCHEME ) );
		return in_array( $scheme, array( 'http', 'https' ), true ) ? $clean : '';
	}

	/**
	 * Load O(1) compiled coverage map `[post_id => coverage_pct]` for 95% Indexation Gate (Q7).
	 *
	 * @return array<int,float>
	 */
	public static function loadCoverageMap( string $lang ): array {
		$lang = sanitize_key( $lang );
		if ( isset( self::$coverageCache[ $lang ] ) ) {
			return self::$coverageCache[ $lang ];
		}
		$file = self::ensureCacheDir( $lang ) . 'coverage.php';
		$map  = array();
		if ( is_file( $file ) ) {
			$loaded = @include $file;
			if ( is_array( $loaded ) ) {
				$map = $loaded;
			}
		}
		self::$coverageCache[ $lang ] = $map;
		return $map;
	}

	/**
	 * Record updated translation coverage percentage (0.0 .. 100.0) for a post + language into `coverage.php`.
	 * Protected by an exclusive file lock + in-lock disk reload + OPcache invalidation to prevent lost updates under concurrency.
	 */
	public static function updateCoverage( string $lang, int $post_id, float $pct ): void {
		$lang     = sanitize_key( $lang );
		$dir      = self::ensureCacheDir( $lang );
		$file     = $dir . 'coverage.php';
		$lockFile = $dir . 'coverage.lock';
		$normPct  = round( max( 0.0, min( 100.0, $pct ) ), 1 );

		$fp = @fopen( $lockFile, 'c' );
		if ( is_resource( $fp ) ) {
			@flock( $fp, LOCK_EX );
		}
		try {
			$map = array();
			if ( is_file( $file ) ) {
				if ( function_exists( 'opcache_invalidate' ) ) {
					@opcache_invalidate( $file, true );
				}
				$loaded = @include $file;
				if ( is_array( $loaded ) ) {
					$map = $loaded;
				}
			}
			$map[ $post_id ] = $normPct;
			if ( self::writePhpSnapshot( $file, $map ) ) {
				self::$coverageCache[ $lang ] = $map;
			}
		} finally {
			if ( is_resource( $fp ) ) {
				@flock( $fp, LOCK_UN );
				@fclose( $fp );
			}
		}
	}

	/**
	 * Read recorded coverage percentage for `$post_id` in `$lang` (returns `0.0` if never scanned/translated yet).
	 */
	public static function getCoverage( string $lang, int $post_id ): float {
		$map = self::loadCoverageMap( $lang );
		if ( isset( $map[ $post_id ] ) ) {
			return (float) $map[ $post_id ];
		}
		// If front page is queried as post_id=0 or vice versa, check `page_on_front` alias.
		$frontId = (int) get_option( 'page_on_front' );
		if ( 0 === $post_id && $frontId > 0 && isset( $map[ $frontId ] ) ) {
			return (float) $map[ $frontId ];
		}
		if ( $post_id > 0 && $post_id === $frontId && isset( $map[0] ) ) {
			return (float) $map[0];
		}
		return 0.0;
	}

	/**
	 * Check whether `$post_id` in target `$lang` passes the 95% Indexation Gate (Q7).
	 * Zero SQL queries — reads O(1) OPcache-resident `coverage.php`!
	 */
	public static function isIndexable( string $lang, int $post_id ): bool {
		$gate = (int) Options::get( 'indexation_gate_pct', 95 );
		if ( $gate <= 0 ) {
			return true;
		}
		return self::getCoverage( $lang, $post_id ) >= (float) $gate;
	}

	/**
	 * Batch upsert translated segments into DB and recompile affected snapshots.
	 *
	 * Status levels:
	 *   1 = AI semantic translation
	 *   2 = Human / Antigravity verified lock (NEVER overwritten when $forceOverwriteLocked=false, regardless of incoming status)
	 *
	 * @param string                         $lang                 Target language code.
	 * @param array<int,array<string,mixed>> $items                List of `['source' => ..., 'translated' => ..., 'ctx' => 'body', 'seg_hash' => optional, 'status' => optional]`.
	 * @param int                            $post_id              Associated post ID (0 for global).
	 * @param int                            $status               Default status 1 or 2.
	 * @param bool                           $forceOverwriteLocked Allow overwriting status=2 rows.
	 * @return array{saved:int,skipped_locked:int,invalid:int}
	 */
	public static function saveSegments(
		string $lang,
		array $items,
		int $post_id = 0,
		int $status = 2,
		bool $forceOverwriteLocked = true,
		bool $compileSnapshots = true
	): array {
		global $wpdb;
		$lang   = sanitize_key( $lang );
		$segTbl = $wpdb->prefix . 'evot_segments';
		$now    = current_time( 'mysql' );
		$saved  = 0;
		$locked = 0;
		$bad    = 0;

		// Pre-validate items and batch-load existing locked (`status >= 2`) hashes when protecting human locks.
		$prepared    = array();
		$checkHashes = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				++$bad;
				continue;
			}
			$src     = isset( $item['source'] ) ? (string) $item['source'] : '';
			$dst     = isset( $item['translated'] ) ? trim( (string) $item['translated'] ) : '';
			$ctx     = isset( $item['ctx'] ) ? sanitize_key( (string) $item['ctx'] ) : 'body';
			$rowStat = isset( $item['status'] ) ? max( 1, min( 2, (int) $item['status'] ) ) : $status;
			$hash    = ! empty( $item['seg_hash'] ) ? strtolower( trim( (string) $item['seg_hash'] ) ) : self::hash( $src );

			if ( '' === $dst || 40 !== strlen( $hash ) || 1 !== preg_match( '/^[a-f0-9]{40}$/', $hash ) ) {
				++$bad;
				continue;
			}
			if ( '' === $src ) {
				$src = '[hash:' . $hash . ']';
			}
			if ( ! $forceOverwriteLocked ) {
				$checkHashes[ $hash ] = true;
			}
			$prepared[] = array(
				'hash'   => $hash,
				'ctx'    => '' !== $ctx ? $ctx : 'body',
				'src'    => $src,
				'dst'    => $dst,
				'status' => $rowStat,
			);
		}

		$tmRows    = array();
		$lockedSet = array();
		if ( ! empty( $checkHashes ) && is_object( $wpdb ) ) {
			$existingDetails = self::getSegmentsDetail( $lang, array_keys( $checkHashes ) );
			foreach ( $existingDetails as $eh => $ed ) {
				if ( (int) ( $ed['status'] ?? 0 ) >= 2 ) {
					$lockedSet[ $eh ] = true;
				}
			}
		}

		foreach ( $prepared as $row ) {
			$hash    = $row['hash'];
			$rowStat = $row['status'];
			if ( ! $forceOverwriteLocked && isset( $lockedSet[ $hash ] ) ) {
				++$locked;
				continue;
			}

			if ( $forceOverwriteLocked ) {
				$sql = "INSERT INTO {$segTbl} (lang, seg_hash, post_id, ctx, source_text, translated_text, status, updated_at) "
					. 'VALUES (%s, %s, %d, %s, %s, %s, %d, %s) '
					. 'ON DUPLICATE KEY UPDATE '
					. 'post_id = IF(post_id > 0, post_id, VALUES(post_id)), '
					. 'ctx = VALUES(ctx), '
					. "source_text = IF(source_text = '' OR LEFT(source_text, 6) = '[hash:', VALUES(source_text), source_text), "
					. 'translated_text = VALUES(translated_text), '
					. 'status = VALUES(status), '
					. 'updated_at = VALUES(updated_at)';
			} else {
				$sql = "INSERT INTO {$segTbl} (lang, seg_hash, post_id, ctx, source_text, translated_text, status, updated_at) "
					. 'VALUES (%s, %s, %d, %s, %s, %s, %d, %s) '
					. 'ON DUPLICATE KEY UPDATE '
					. 'post_id = IF(status >= 2, post_id, IF(post_id > 0, post_id, VALUES(post_id))), '
					. 'ctx = IF(status >= 2, ctx, VALUES(ctx)), '
					. "source_text = IF(status >= 2, source_text, IF(source_text = '' OR LEFT(source_text, 6) = '[hash:', VALUES(source_text), source_text)), "
					. 'translated_text = IF(status >= 2, translated_text, VALUES(translated_text)), '
					. 'updated_at = IF(status >= 2, updated_at, VALUES(updated_at)), '
					. 'status = IF(status >= 2, status, GREATEST(status, VALUES(status)))';
			}

			$qRes = $wpdb->query(
				$wpdb->prepare(
					$sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					$lang,
					$hash,
					$post_id,
					$row['ctx'],
					$row['src'],
					$row['dst'],
					$rowStat,
					$now
				)
			);
			if ( false !== $qRes ) {
				++$saved;
				$tmRows[] = array(
					'seg_hash' => $hash,
					'source'   => $row['src'],
				);
			}
		}

		// v1.5.0: keep the translation-memory skeleton index in sync (one batched upsert, no-op when class not loaded).
		if ( ! empty( $tmRows ) && is_object( $wpdb ) && class_exists( TranslationMemory::class ) ) {
			TranslationMemory::indexSegments( $lang, $tmRows );
		}

		if ( $compileSnapshots && $saved > 0 ) {
			self::compileSnapshot( $lang, 0 );
		}

		return array(
			'saved'          => $saved,
			'skipped_locked' => $locked,
			'invalid'        => $bad,
		);
	}

	/**
	 * Upsert translation-memory skeleton index rows `[seg_hash => skel_hash]` for `$lang` (v1.5.0).
	 * Batched multi-row `INSERT ... ON DUPLICATE KEY UPDATE` in chunks of 200 rows.
	 *
	 * @param string               $lang       Target language.
	 * @param array<string,string> $skelByHash `[seg_hash => skel_hash]` (both 40-char lowercase hex).
	 * @return int Rows sent.
	 */
	public static function indexSkeletons( string $lang, array $skelByHash ): int {
		global $wpdb;
		$lang = sanitize_key( $lang );
		if ( '' === $lang || empty( $skelByHash ) || ! is_object( $wpdb ) ) {
			return 0;
		}
		$clean = array();
		foreach ( $skelByHash as $h => $sk ) {
			$h  = strtolower( (string) $h );
			$sk = strtolower( (string) $sk );
			if ( 1 === preg_match( '/^[a-f0-9]{40}$/', $h ) && 1 === preg_match( '/^[a-f0-9]{40}$/', $sk ) ) {
				$clean[ $h ] = $sk;
			}
		}
		if ( empty( $clean ) ) {
			return 0;
		}
		$tmTbl = $wpdb->prefix . 'evot_tm';
		$sent  = 0;
		foreach ( array_chunk( $clean, 200, true ) as $chunk ) {
			$values = array();
			$args   = array();
			foreach ( $chunk as $h => $sk ) {
				$values[] = '(%s, %s, %s)';
				$args[]   = $lang;
				$args[]   = $h;
				$args[]   = $sk;
			}
			$res = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$tmTbl} (lang, seg_hash, skel_hash) VALUES " . implode( ', ', $values ) . ' ON DUPLICATE KEY UPDATE skel_hash = VALUES(skel_hash)', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$args
				)
			);
			if ( false !== $res ) {
				$sent += count( $chunk );
			}
		}
		return $sent;
	}

	/**
	 * Fetch segment statuses (`1` vs `2` locked) for a list of hashes in `$lang` (used by Admin 3-Column Studio).
	 *
	 * @param string            $lang   Target language.
	 * @param array<int,string> $hashes SHA-1 segment hashes.
	 * @return array<string,array{translated:string,status:int}>
	 */
	public static function getSegmentsDetail( string $lang, array $hashes ): array {
		global $wpdb;
		$lang = sanitize_key( $lang );
		if ( empty( $hashes ) ) {
			return array();
		}
		$clean = array();
		foreach ( $hashes as $h ) {
			if ( is_string( $h ) && preg_match( '/^[a-f0-9]{40}$/', $h ) ) {
				$clean[] = $h;
			}
		}
		if ( empty( $clean ) ) {
			return array();
		}
		$segTbl       = $wpdb->prefix . 'evot_segments';
		$placeholders = implode( ',', array_fill( 0, count( $clean ), '%s' ) );
		$sql          = $wpdb->prepare(
			"SELECT seg_hash, translated_text, status FROM {$segTbl} WHERE lang = %s AND seg_hash IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			array_merge( array( $lang ), $clean )
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		$out  = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$out[ $r['seg_hash'] ] = array(
					'translated' => (string) $r['translated_text'],
					'status'     => (int) $r['status'],
				);
			}
		}
		return $out;
	}

	/**
	 * Wipe compiled PHP snapshot files (preserving `coverage.php` unless `$includeCoverage=true`).
	 */
	public static function flushCompiledSnapshots( string $lang = '', bool $includeCoverage = false ): int {
		$root  = '' !== $lang ? EVOT_CACHE_DIR . sanitize_key( $lang ) : EVOT_CACHE_DIR;
		$count = 0;
		if ( ! is_dir( $root ) ) {
			return 0;
		}
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \RecursiveDirectoryIterator::SKIP_DOTS )
		);
		foreach ( $it as $f ) {
			$fn = $f->getFilename();
			if ( ! $f->isFile() || 'index.php' === $fn || substr( $fn, -4 ) !== '.php' ) {
				continue;
			}
			if ( ! $includeCoverage && 'coverage.php' === $fn ) {
				continue;
			}
			$realPath = $f->getRealPath();
			if ( false !== $realPath ) {
				if ( function_exists( 'opcache_invalidate' ) ) {
					@opcache_invalidate( $realPath, true );
				}
				if ( @unlink( $realPath ) ) {
					++$count;
				}
			}
		}
		if ( $includeCoverage ) {
			self::$coverageCache = array();
		}
		return $count;
	}

	/**
	 * Rebuild all compiled O(1) PHP dictionary & media snapshots (for a single language or all target langs),
	 * invalidate OPcache, and purge EvolutionCache / page caches (v1.4.0).
	 *
	 * @param string $lang Optional single language code (empty = all configured target languages).
	 * @return array<string,mixed>
	 */
	public static function rebuildSnapshots( string $lang = '' ): array {
		global $wpdb;
		$lang = sanitize_key( $lang );
		if ( '' !== $lang ) {
			if ( null === Languages::get( $lang ) ) {
				return array( 'ok' => false, 'error' => 'Invalid target language.' );
			}
			$langs = array( $lang );
		} else {
			$langs = Options::targetLangs();
		}

		$flushed    = 0;
		$recompiled = 0;
		$mediaTbl   = is_object( $wpdb ) ? $wpdb->prefix . 'evot_media_map' : '';

		foreach ( $langs as $lc ) {
			$flushed += self::flushCompiledSnapshots( $lc, false );
			self::compileSnapshot( $lc, 0 );
			self::compileMediaSnapshot( $lc, 0 );
			++$recompiled;

			if ( is_object( $wpdb ) && '' !== $mediaTbl ) {
				$mPids = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT post_id FROM {$mediaTbl} WHERE lang = %s AND post_id > 0 AND target_url <> ''",
						$lc
					)
				);
				foreach ( (array) $mPids as $mpid ) {
					$mpid = (int) $mpid;
					if ( $mpid > 0 ) {
						self::compileMediaSnapshot( $lc, $mpid );
						++$recompiled;
					}
				}
			}
		}

		CacheBridge::purgeAll();

		return array(
			'ok'         => true,
			'langs'      => $langs,
			'flushed'    => $flushed,
			'recompiled' => $recompiled,
		);
	}

	/**
	 * Dashboard telemetry summary across all target languages (including 95% gate indexable page counts & DB footprint).
	 *
	 * @return array<string,mixed>
	 */
	public static function stats(): array {
		global $wpdb;
		$segTbl   = $wpdb->prefix . 'evot_segments';
		$qTbl     = $wpdb->prefix . 'evot_queue';
		$mediaTbl = $wpdb->prefix . 'evot_media_map';
		$tmTbl    = $wpdb->prefix . 'evot_tm';
		$targets  = Options::targetLangs();
		$gate     = (int) Options::get( 'indexation_gate_pct', 95 );

		$byLang = array();
		foreach ( $targets as $l ) {
			$covMap  = self::loadCoverageMap( $l );
			$idxCnt  = 0;
			$heldCnt = 0;
			$sumPct  = 0.0;
			$trackedCnt = 0;
			foreach ( $covMap as $pid => $pct ) {
				if ( (int) $pid < 0 ) {
					// v1.5.3 archive negative keys belong to ArchiveTranslator telemetry, never to page stats.
					continue;
				}
				++$trackedCnt;
				$sumPct += (float) $pct;
				if ( $gate <= 0 || (float) $pct >= (float) $gate ) {
					++$idxCnt;
				} else {
					++$heldCnt;
				}
			}
			$byLang[ $l ] = array(
				'total'         => 0,
				'locked'        => 0,
				'ai'            => 0,
				'tracked_pages' => $trackedCnt,
				'indexed_pages' => $idxCnt,
				'guarded_pages' => $heldCnt,
				'avg_coverage'  => $trackedCnt > 0 ? round( $sumPct / $trackedCnt, 1 ) : 0.0,
			);
		}

		$rows = $wpdb->get_results( "SELECT lang, status, COUNT(*) c FROM {$segTbl} GROUP BY lang, status", ARRAY_A );
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$l = $r['lang'];
				if ( ! isset( $byLang[ $l ] ) ) {
					continue;
				}
				$c                     = (int) $r['c'];
				$byLang[ $l ]['total'] += $c;
				if ( (int) $r['status'] >= 2 ) {
					$byLang[ $l ]['locked'] += $c;
				} elseif ( 1 === (int) $r['status'] ) {
					$byLang[ $l ]['ai'] += $c;
				}
			}
		}

		$qStats = array(
			'pending'    => 0,
			'processing' => 0,
			'done'       => 0,
			'failed'     => 0,
		);
		$qRows = $wpdb->get_results( "SELECT status, COUNT(*) c FROM {$qTbl} GROUP BY status", ARRAY_A );
		if ( is_array( $qRows ) ) {
			foreach ( $qRows as $qr ) {
				$st = $qr['status'];
				if ( isset( $qStats[ $st ] ) ) {
					$qStats[ $st ] = (int) $qr['c'];
				}
			}
		}

		$mediaCount = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$mediaTbl}" );

		// v1.5.1: count indexed TM skeleton rows (fail-open to 0 if evot_tm table is missing).
		$tmCount = 0;
		$prevSup = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : null;
		try {
			$tmRaw = $wpdb->get_var( "SELECT COUNT(*) FROM {$tmTbl}" );
			if ( is_numeric( $tmRaw ) ) {
				$tmCount = max( 0, (int) $tmRaw );
			}
		} catch ( \Throwable $e ) {
			$tmCount = 0;
		} finally {
			if ( null !== $prevSup && method_exists( $wpdb, 'suppress_errors' ) ) {
				$wpdb->suppress_errors( (bool) $prevSup );
			}
		}

		// Calculate exact physical table size in bytes (if information_schema available, e.g. MariaDB/MySQL).
		$dbBytes = 0;
		if ( defined( 'DB_NAME' ) && '' !== DB_NAME ) {
			$sz = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name IN (%s, %s, %s, %s)',
					DB_NAME,
					$segTbl,
					$qTbl,
					$mediaTbl,
					$tmTbl
				)
			);
			if ( null !== $sz ) {
				$dbBytes = (int) $sz;
			}
		}

		$snapFiles = 0;
		$snapBytes = 0;
		if ( is_dir( EVOT_CACHE_DIR ) ) {
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( EVOT_CACHE_DIR, \RecursiveDirectoryIterator::SKIP_DOTS )
			);
			foreach ( $it as $f ) {
				if ( $f->isFile() && 'index.php' !== $f->getFilename() ) {
					++$snapFiles;
					$snapBytes += (int) $f->getSize();
				}
			}
		}

		return array(
			'languages'       => $byLang,
			'queue'           => $qStats,
			'media_overrides' => $mediaCount,
			'tm_indexed'      => $tmCount,
			'snapshot_files'  => $snapFiles,
			'snapshot_bytes'  => $snapBytes,
			'db_bytes'        => $dbBytes,
			'gate_pct'        => $gate,
		);
	}
}
