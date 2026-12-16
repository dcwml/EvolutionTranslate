<?php
/**
 * Incremental SHA-1 content change detector & asynchronous semantic translation queue worker.
 *
 * Solves "static pages once forever vs daily new posts automatic":
 *  - Static pages stay locked unless their content SHA-1 changes (and even then, ONLY dirty segments translate!).
 *  - Newly published/edited posts in `auto_translate_types` automatically enqueue into `wp_evot_queue`.
 *  - Can be processed either autonomously via WP-Cron (`LlmClient`) OR remotely taken over by Antigravity (`Rest`).
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class QueueWorker {

	const CRON_HOOK        = 'evot_queue_cron_tick';
	const THEME_CHECK_HOOK = 'evot_theme_fingerprint_check';
	const THEME_FP_OPT     = 'evot_theme_fingerprint';
	const THEME_THROTTLE   = 'evot_theme_fp_throttle';

	/**
	 * Per-request memoized pending distinct-post count for Admin Bar.
	 *
	 * @var int|null
	 */
	private static $pendingPostCountCache = null;

	/**
	 * Per-request memoized published-only pending distinct-post count (excludes `scheduled_prefetch`).
	 *
	 * @var int|null
	 */
	private static $publishedPendingPostCountCache = null;

	/**
	 * Per-request guard for posts that just transitioned `future -> publish` so an immediately following
	 * `save_post:99` ("Publish immediately") never undoes the full-page publish enqueue via local coverage recalc.
	 *
	 * @var array<int,bool>
	 */
	private static $justPublishedFromFuture = array();

	/**
	 * Register post save listener, lifecycle cleanup hooks, theme template watcher & background cron schedule.
	 */
	public static function boot(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'addCronInterval' ) );
		add_action( 'save_post', array( __CLASS__, 'onSavePost' ), 99, 3 );
		add_action( 'elementor/document/after_save', array( __CLASS__, 'onElementorAfterSave' ), 20, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'onTransitionPostStatus' ), 20, 3 );
		add_action( 'wp_trash_post', array( __CLASS__, 'purgePostFromQueue' ), 20, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'purgePostFromQueue' ), 20, 1 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'cronTick' ) );
		add_action( self::THEME_CHECK_HOOK, array( __CLASS__, 'checkThemeFingerprint' ) );
	}

	/**
	 * Register 2-minute interval for responsive post-publish background translation.
	 *
	 * @param array<string,array<string,mixed>> $schedules WP cron schedules.
	 * @return array<string,array<string,mixed>>
	 */
	public static function addCronInterval( array $schedules ): array {
		if ( ! isset( $schedules['evot_two_min'] ) ) {
			$schedules['evot_two_min'] = array(
				'interval' => 120,
				'display'  => 'Every 2 Minutes (EvolutionTranslate Queue)',
			);
		}
		return $schedules;
	}

	/**
	 * Ensure recurring cron event is scheduled.
	 */
	public static function scheduleCron(): void {
		if ( function_exists( 'has_filter' ) && function_exists( 'add_filter' ) && ! has_filter( 'cron_schedules', array( __CLASS__, 'addCronInterval' ) ) ) {
			add_filter( 'cron_schedules', array( __CLASS__, 'addCronInterval' ) );
		}
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'evot_two_min', self::CRON_HOOK );
		}
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) && ! wp_next_scheduled( self::THEME_CHECK_HOOK ) ) {
			wp_schedule_event( time() + 1800, 'daily', self::THEME_CHECK_HOOK );
		}
	}

	/**
	 * Unschedule recurring cron event.
	 */
	public static function unscheduleCron(): void {
		foreach ( array( self::CRON_HOOK, self::THEME_CHECK_HOOK ) as $hook ) {
			if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
				wp_clear_scheduled_hook( $hook );
				continue;
			}
			if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_unschedule_event' ) ) {
				$ts = wp_next_scheduled( $hook );
				while ( $ts ) {
					wp_unschedule_event( $ts, $hook );
					$ts = wp_next_scheduled( $hook );
				}
			}
		}
	}

	/**
	 * Compute ultra-fast (<5ms) mtime+size SHA-1 fingerprint of active theme & child theme key PHP templates.
	 *
	 * @param array<int,string> $dirs Optional explicit directories (for unit tests).
	 * @return array{hash:string,files:int}
	 */
	public static function computeThemeFingerprint( array $dirs = array() ): array {
		if ( empty( $dirs ) ) {
			if ( function_exists( 'get_stylesheet_directory' ) ) {
				$dirs[] = (string) get_stylesheet_directory();
			}
			if ( function_exists( 'get_template_directory' ) ) {
				$tpl = (string) get_template_directory();
				if ( '' !== $tpl && ! in_array( $tpl, $dirs, true ) ) {
					$dirs[] = $tpl;
				}
			}
		}

		$entries = array();
		foreach ( $dirs as $dir ) {
			$dir = rtrim( str_replace( '\\', '/', (string) $dir ), '/' );
			if ( '' === $dir || ! is_dir( $dir ) ) {
				continue;
			}
			$topFiles = @glob( $dir . '/*.php' );
			foreach ( (array) $topFiles as $f ) {
				$base = strtolower( basename( (string) $f ) );
				if ( 1 === preg_match( '/^(?:header|footer|front-page|home|index|page|single|archive|functions|sidebar|search|404)/', $base ) ) {
					$entries[ $f ] = @filemtime( $f ) . ':' . @filesize( $f );
				}
			}
			foreach ( array( 'inc', 'template-parts', 'templates', 'parts' ) as $sub ) {
				$subDir = $dir . '/' . $sub;
				if ( ! is_dir( $subDir ) ) {
					continue;
				}
				try {
					$it = new \RecursiveIteratorIterator(
						new \RecursiveDirectoryIterator( $subDir, \RecursiveDirectoryIterator::SKIP_DOTS )
					);
					foreach ( $it as $fi ) {
						if ( count( $entries ) >= 150 ) {
							break 2;
						}
						if ( $fi->isFile() && 'php' === strtolower( (string) $fi->getExtension() ) ) {
							$p             = str_replace( '\\', '/', (string) $fi->getPathname() );
							$entries[ $p ] = $fi->getMTime() . ':' . $fi->getSize();
						}
					}
				} catch ( \Throwable $e ) {
					// Fail-open on unreadable subdirectory.
				}
			}
		}

		ksort( $entries );
		$parts = array();
		foreach ( $entries as $path => $sig ) {
			$parts[] = $path . '|' . $sig;
		}
		return array(
			'hash'  => sha1( implode( "\n", $parts ) ),
			'files' => count( $entries ),
		);
	}

	/**
	 * Detect PHP theme template edits (new buttons/H1s in `single-*.php`, `page-*.php`, `header.php`, etc.)
	 * and enqueue Homepage + 1 representative URL per active CPT/Page/Post with `reason = 'theme_changed'`.
	 *
	 * @param bool              $force Bypass 15-min throttle when true.
	 * @param array<int,string> $dirs  Optional explicit theme directories (for unit tests).
	 * @return array<string,mixed>
	 */
	public static function checkThemeFingerprint( bool $force = false, array $dirs = array() ): array {
		if ( ! Options::get( 'auto_translate_posts', 1 ) || empty( Options::targetLangs() ) ) {
			return array( 'checked' => false, 'changed' => false, 'enqueued' => 0 );
		}
		if ( ! $force && function_exists( 'get_transient' ) && get_transient( self::THEME_THROTTLE ) ) {
			return array( 'checked' => false, 'changed' => false, 'enqueued' => 0 );
		}
		if ( function_exists( 'set_transient' ) ) {
			set_transient( self::THEME_THROTTLE, 1, 900 );
		}

		$fp   = self::computeThemeFingerprint( $dirs );
		$prev = (string) get_option( self::THEME_FP_OPT, '' );
		if ( '' === $prev ) {
			update_option( self::THEME_FP_OPT, $fp['hash'], false );
			return array(
				'checked'  => true,
				'baseline' => true,
				'changed'  => false,
				'files'    => $fp['files'],
				'enqueued' => 0,
			);
		}
		if ( hash_equals( $prev, $fp['hash'] ) ) {
			return array(
				'checked'  => true,
				'changed'  => false,
				'files'    => $fp['files'],
				'enqueued' => 0,
			);
		}

		update_option( self::THEME_FP_OPT, $fp['hash'], false );

		$repIds  = array();
		$frontId = (int) get_option( 'page_on_front', 0 );
		if ( $frontId > 0 ) {
			$repIds[ $frontId ] = true;
		}
		if ( function_exists( 'get_posts' ) ) {
			$types = function_exists( 'get_post_types' )
				? array_values( array_diff( (array) get_post_types( array( 'public' => true ), 'names' ), array( 'attachment' ) ) )
				: array( 'page', 'post' );
			foreach ( $types as $pt ) {
				$ids = get_posts(
					array(
						'post_type'      => sanitize_key( (string) $pt ),
						'post_status'    => 'publish',
						'posts_per_page' => 1,
						'fields'         => 'ids',
						'no_found_rows'  => true,
						'orderby'        => 'modified',
						'order'          => 'DESC',
					)
				);
				if ( ! empty( $ids ) && (int) $ids[0] > 0 ) {
					$repIds[ (int) $ids[0] ] = true;
				}
			}
		}

		$enqueued = 0;
		$pidList  = array_keys( $repIds );
		foreach ( $pidList as $pid ) {
			$enqueued += self::enqueuePost( (int) $pid, array(), 'theme_changed', $fp['hash'] );
		}
		if ( $enqueued > 0 ) {
			self::scheduleCron();
			if ( class_exists( __NAMESPACE__ . '\\Notifier' ) && ! empty( $pidList ) ) {
				Notifier::onContentQueued( (int) $pidList[0], 'theme_changed' );
			}
		}

		return array(
			'checked'  => true,
			'changed'  => true,
			'files'    => $fp['files'],
			'post_ids' => $pidList,
			'enqueued' => $enqueued,
		);
	}

	/**
	 * Trigger change detection & incremental queue when Elementor saves a document (`elementor/document/after_save`).
	 *
	 * @param object     $document Elementor document instance.
	 * @param mixed|null $data     Saved document payload.
	 */
	public static function onElementorAfterSave( $document, $data = null ): void {
		if ( ! is_object( $document ) ) {
			return;
		}
		$postId = method_exists( $document, 'get_main_id' )
			? (int) $document->get_main_id()
			: ( method_exists( $document, 'get_id' ) ? (int) $document->get_id() : 0 );
		if ( $postId <= 0 || ! function_exists( 'get_post' ) ) {
			return;
		}
		$post = get_post( $postId );
		if ( is_object( $post ) ) {
			self::onSavePost( $postId, $post, true );
		}
	}

	/**
	 * Compute full + local-only SHA-1 content fingerprints for a post (shared by `publish` & `future` flows).
	 *
	 * @param int    $post_id Post ID.
	 * @param object $post    WP_Post object.
	 * @return array{full:string,local:string}
	 */
	private static function computePostFingerprints( int $post_id, $post ): array {
		$metaKeys = array(
			'rank_math_title',
			'rank_math_description',
			'_yoast_wpseo_title',
			'_yoast_wpseo_metadesc',
			'_aioseo_title',
			'_aioseo_description',
			'_elementor_data',
		);
		if ( function_exists( 'apply_filters' ) ) {
			$filteredKeys = apply_filters( 'evot_post_fingerprint_meta_keys', $metaKeys, $post_id, $post );
			if ( is_array( $filteredKeys ) ) {
				$metaKeys = $filteredKeys;
			}
		}
		$fpParts         = array(
			(string) ( $post->post_title ?? '' ),
			(string) ( $post->post_excerpt ?? '' ),
			(string) ( $post->post_content ?? '' ),
		);
		$localMetaValues = array();
		foreach ( $metaKeys as $mKey ) {
			$mKey = (string) $mKey;
			if ( '' === $mKey ) {
				continue;
			}
			$mv        = get_post_meta( $post_id, $mKey, true );
			$mvStr     = ( is_array( $mv ) || is_object( $mv ) ) ? (string) wp_json_encode( $mv ) : (string) $mv;
			$fpParts[] = $mKey . '=' . $mvStr;
			if ( in_array( $mKey, array( 'rank_math_title', 'rank_math_description', '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_aioseo_title', '_aioseo_description' ), true ) ) {
				$localMetaValues[ $mKey ] = $mvStr;
			}
		}
		$fingerprint = sha1( implode( "\x1f", $fpParts ) );
		$localFp     = sha1(
			implode(
				"\x1f",
				array(
					(string) ( $post->post_title ?? '' ),
					(string) ( $post->post_content ?? '' ),
					(string) ( $localMetaValues['rank_math_title'] ?? '' ),
					(string) ( $localMetaValues['rank_math_description'] ?? '' ),
					(string) ( $localMetaValues['_yoast_wpseo_title'] ?? '' ),
					(string) ( $localMetaValues['_yoast_wpseo_metadesc'] ?? '' ),
					(string) ( $localMetaValues['_aioseo_title'] ?? '' ),
					(string) ( $localMetaValues['_aioseo_description'] ?? '' ),
				)
			)
		);
		return array(
			'full'  => $fingerprint,
			'local' => $localFp,
		);
	}

	/**
	 * C5: Enqueue a scheduled (`post_status === 'future'`) post with lowest-priority `scheduled_prefetch` reason.
	 * Drafts are NEVER pre-translated; coverage.php and `_evot_content_hash` are left untouched until publish.
	 *
	 * @param int    $post_id Post ID.
	 * @param object $post    WP_Post object.
	 */
	private static function maybeEnqueueScheduled( int $post_id, $post ): void {
		if ( $post_id <= 0 || ! is_object( $post ) || 'future' !== (string) ( $post->post_status ?? '' ) ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! Options::get( 'auto_translate_posts', 1 ) || ! Options::get( 'prefetch_scheduled', 1 ) ) {
			return;
		}
		$allowedTypes = (array) Options::get( 'auto_translate_types', array( 'post' ) );
		if ( ! in_array( (string) ( $post->post_type ?? '' ), $allowedTypes, true ) ) {
			return;
		}
		$targets = Options::targetLangs();
		if ( empty( $targets ) ) {
			return;
		}

		$fps          = self::computePostFingerprints( $post_id, $post );
		$fingerprint  = $fps['full'];
		$prevPrefetch = (string) get_post_meta( $post_id, '_evot_prefetch_hash', true );
		if ( '' !== $prevPrefetch && hash_equals( $prevPrefetch, $fingerprint ) ) {
			return;
		}

		$localHtml = DomExtractor::buildLocalPostHtml( $post );
		if ( '' === trim( $localHtml ) ) {
			return;
		}

		if ( function_exists( 'update_post_meta' ) ) {
			update_post_meta( $post_id, '_evot_prefetch_hash', $fingerprint );
		}

		$bundle = DomExtractor::extractBundle(
			$post_id,
			'',
			$targets,
			$localHtml,
			false,
			array(
				'fetch_source'    => 'local_scheduled',
				'fetch_http_code' => 200,
				'fetch_ok'        => true,
				'update_baseline' => false,
			)
		);
		$dirtyLangs = array();
		$cleanLangs = array();
		foreach ( (array) ( $bundle['lang_status'] ?? array() ) as $lc => $st ) {
			if ( (int) ( $st['dirty_count'] ?? 0 ) > 0 ) {
				$dirtyLangs[] = (string) $lc;
			} elseif ( (int) ( $st['total'] ?? 0 ) > 0 ) {
				$cleanLangs[] = (string) $lc;
			}
		}
		foreach ( $cleanLangs as $cl ) {
			self::markPostLangDone( $post_id, $cl );
		}
		if ( ! empty( $dirtyLangs ) ) {
			self::enqueuePost( $post_id, $dirtyLangs, 'scheduled_prefetch', $fingerprint );
			self::scheduleCron();
		}
	}

	/**
	 * Detect new or genuinely modified posts and enqueue target languages cleanly.
	 *
	 * @param int      $post_id          Post ID.
	 * @param \WP_Post $post             Post object.
	 * @param bool     $update           Whether this is an update.
	 * @param bool     $forceFullEnqueue Bypass `recalcPostCoverageLocal()` and unconditionally enqueue all active target languages (used on `future -> publish`).
	 */
	public static function onSavePost( int $post_id, $post, bool $update, bool $forceFullEnqueue = false ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! is_object( $post ) ) {
			return;
		}
		if ( 'future' === $post->post_status ) {
			self::maybeEnqueueScheduled( $post_id, $post );
			return;
		}
		if ( 'publish' !== $post->post_status ) {
			return;
		}
		if ( ! Options::get( 'auto_translate_posts', 1 ) ) {
			return;
		}
		$allowedTypes = (array) Options::get( 'auto_translate_types', array( 'post' ) );
		if ( ! in_array( $post->post_type, $allowedTypes, true ) ) {
			return;
		}

		$fps           = self::computePostFingerprints( $post_id, $post );
		$fingerprint   = $fps['full'];
		$localFp       = $fps['local'];
		$prevHash      = (string) get_post_meta( $post_id, '_evot_content_hash', true );
		$prevLocalHash = (string) get_post_meta( $post_id, '_evot_local_content_hash', true );
		$fromFuture    = $forceFullEnqueue || ! empty( self::$justPublishedFromFuture[ $post_id ] );

		// Zero wasted work if content + SEO meta haven't changed (unless forced by `future -> publish`)!
		if ( ! $forceFullEnqueue && '' !== $prevHash && hash_equals( $prevHash, $fingerprint ) ) {
			return;
		}

		update_post_meta( $post_id, '_evot_content_hash', $fingerprint );
		update_post_meta( $post_id, '_evot_local_content_hash', $localFp );

		// On `future -> publish` (and any same-request follow-up `save_post:99` from "Publish immediately"),
		// bypass `recalcPostCoverageLocal()` so partial local HTML never writes fake 100% coverage or skips
		// the full-page fetch needed for theme chrome + accurate `_evot_last_total_segments` baseline!
		if ( $fromFuture ) {
			$dirtyLangs = Options::targetLangs();
			$cleanLangs = array();
		} else {
			// Only run local coverage recalc when core local-renderable fields changed; if ONLY non-local fields
			// (e.g. `post_excerpt`, `_elementor_data`, or custom `evot_post_fingerprint_meta_keys`) changed, enqueue
			// directly so local HTML cannot falsely report `dirty_count === 0` and swallow the edit!
			$onlyNonLocalChanged = ( '' !== $prevLocalHash && hash_equals( $prevLocalHash, $localFp ) );
			$langStatus          = $onlyNonLocalChanged ? array() : DomExtractor::recalcPostCoverageLocal( $post );
			$dirtyLangs          = array();
			$cleanLangs          = array();
			if ( ! empty( $langStatus ) ) {
				foreach ( $langStatus as $lc => $st ) {
					if ( (int) ( $st['dirty_count'] ?? 0 ) > 0 ) {
						$dirtyLangs[] = (string) $lc;
					} elseif ( (int) ( $st['total'] ?? 0 ) > 0 ) {
						$cleanLangs[] = (string) $lc;
					}
				}
			} else {
				$dirtyLangs = Options::targetLangs();
			}
		}

		// Self-heal stale pending queue rows if an author reverted an edit back to 100% translated copy.
		$clearedClean = false;
		foreach ( $cleanLangs as $cl ) {
			if ( self::markPostLangDone( $post_id, $cl ) > 0 ) {
				$clearedClean = true;
			}
		}

		$reason = ( '' === $prevHash || $fromFuture ) ? 'publish' : 'modified';
		if ( ! empty( $dirtyLangs ) ) {
			self::enqueuePost( $post_id, $dirtyLangs, $reason, $fingerprint );
			self::scheduleCron();
			CacheBridge::purgePost( $post_id, $dirtyLangs );
			if ( class_exists( __NAMESPACE__ . '\\Notifier' ) ) {
				Notifier::onContentQueued( $post_id, $reason );
			}
		} elseif ( $clearedClean && self::countPublishedPendingPosts( true ) === 0 && class_exists( __NAMESPACE__ . '\\Notifier' ) ) {
			Notifier::onQueueDrained();
		}
	}

	/**
	 * Handle post lifecycle transitions:
	 *  - `-> future`: enqueue lowest-priority `scheduled_prefetch` (C5).
	 *  - `future -> publish`: unconditionally enqueue all active target languages with `reason = 'publish'`
	 *    bypassing `recalcPostCoverageLocal()` so a real full-page fetch runs (WP's `wp_publish_post()` skips `save_post`,
	 *    and manual "Publish immediately" fires `save_post:99` right after).
	 *  - `publish|future -> draft/private/trash/...`: purge pending queue rows so ghost alerts never fire.
	 *
	 * @param string $new_status New post status.
	 * @param string $old_status Previous post status.
	 * @param object $post       WP_Post object.
	 */
	public static function onTransitionPostStatus( string $new_status, string $old_status, $post ): void {
		if ( ! is_object( $post ) || empty( $post->ID ) ) {
			return;
		}
		$pid = (int) $post->ID;

		if ( 'future' === $new_status ) {
			unset( self::$justPublishedFromFuture[ $pid ] );
			if ( 'publish' === $old_status ) {
				self::purgePostFromQueue( $pid );
			}
			self::maybeEnqueueScheduled( $pid, $post );
			return;
		}

		if ( 'publish' === $new_status && 'future' === $old_status ) {
			if ( function_exists( 'update_post_meta' ) ) {
				update_post_meta( $pid, '_evot_prefetch_hash', '' );
				update_post_meta( $pid, '_evot_content_hash', '' );
				update_post_meta( $pid, '_evot_local_content_hash', '' );
			}
			self::$justPublishedFromFuture[ $pid ] = true;
			self::onSavePost( $pid, $post, true, true );
			return;
		}

		if ( in_array( $old_status, array( 'publish', 'future' ), true ) && ! in_array( $new_status, array( 'publish', 'future' ), true ) ) {
			unset( self::$justPublishedFromFuture[ $pid ] );
			self::purgePostFromQueue( $pid );
			if ( 'future' === $old_status && function_exists( 'update_post_meta' ) ) {
				update_post_meta( $pid, '_evot_prefetch_hash', '' );
			}
		}
	}

	/**
	 * Delete pending/failed queue items for a trashed, deleted, or unpublished post so ghost alerts never fire.
	 */
	public static function purgePostFromQueue( int $post_id ): int {
		global $wpdb;
		if ( $post_id <= 0 || ! is_object( $wpdb ) ) {
			return 0;
		}
		$qTbl    = $wpdb->prefix . 'evot_queue';
		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$qTbl} WHERE post_id = %d AND status IN ('pending','failed','processing')",
				$post_id
			)
		);
		self::$pendingPostCountCache          = null;
		self::$publishedPendingPostCountCache = null;
		return $deleted;
	}

	/**
	 * Reset per-request memoized pending distinct-post counts.
	 */
	public static function resetPendingCache(): void {
		self::$pendingPostCountCache          = null;
		self::$publishedPendingPostCountCache = null;
	}

	/**
	 * Mark an active queue row for `(post_id, lang)` as `done` and reset pending cache.
	 *
	 * By default (`$allowRetranslate === false`), rows queued with `reason IN ('retranslate', 'retranslate_all')`
	 * are protected so `/work`, `/batches`, and `onSavePost` self-healing never swallow explicit retranslate jobs.
	 *
	 * @param int    $post_id          Post ID.
	 * @param string $lang             Target language code.
	 * @param bool   $allowRetranslate Allow completing `retranslate` / `retranslate_all` rows when true.
	 * @return int Number of affected rows.
	 */
	public static function markPostLangDone( int $post_id, string $lang, bool $allowRetranslate = false ): int {
		global $wpdb;
		$lang = sanitize_key( $lang );
		if ( $post_id <= 0 || '' === $lang || ! is_object( $wpdb ) ) {
			return 0;
		}
		$qTbl        = $wpdb->prefix . 'evot_queue';
		$reasonGuard = $allowRetranslate ? '' : " AND reason NOT IN ('retranslate','retranslate_all')";
		$updated     = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$qTbl} SET status = 'done', last_error = NULL, updated_at = %s WHERE post_id = %d AND lang = %s AND status IN ('pending','failed','processing'){$reasonGuard}",
				current_time( 'mysql' ),
				$post_id,
				$lang
			)
		);
		if ( $updated > 0 ) {
			self::$pendingPostCountCache          = null;
			self::$publishedPendingPostCountCache = null;
		}
		return $updated;
	}

	/**
	 * Fast distinct-post count of pending/failed queue jobs (memoized per request).
	 * Includes `future` posts with `reason = 'scheduled_prefetch'` for queue-draining loops.
	 *
	 * @param bool $fresh Bypass per-request static memoization when true.
	 */
	public static function countPendingPosts( bool $fresh = false ): int {
		if ( ! $fresh && null !== self::$pendingPostCountCache ) {
			return self::$pendingPostCountCache;
		}
		$activeLangs = Options::targetLangs();
		if ( empty( $activeLangs ) ) {
			self::$pendingPostCountCache = 0;
			return 0;
		}
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return 0;
		}
		$qTbl         = $wpdb->prefix . 'evot_queue';
		$pTbl         = $wpdb->posts;
		$activeLangs  = array_values( $activeLangs );
		$placeholders = implode( ',', array_fill( 0, count( $activeLangs ), '%s' ) );
		$sql          = "SELECT COUNT(DISTINCT q.post_id) FROM {$qTbl} q INNER JOIN {$pTbl} p ON p.ID = q.post_id WHERE q.status IN ('pending','failed') AND q.attempts < 3 AND (p.post_status = 'publish' OR (p.post_status = 'future' AND q.reason = 'scheduled_prefetch')) AND q.lang IN ({$placeholders})";
		$cnt          = (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$activeLangs ) );
		self::$pendingPostCountCache = max( 0, $cnt );
		return self::$pendingPostCountCache;
	}

	/**
	 * Fast distinct-post count of PUBLISHED pending/failed queue jobs (excludes `scheduled_prefetch` future posts).
	 * Used by `Notifier` alerts and Admin Bar badges so unpublished scheduled posts never nag site owners.
	 *
	 * @param bool $fresh Bypass per-request static memoization when true.
	 */
	public static function countPublishedPendingPosts( bool $fresh = false ): int {
		if ( ! $fresh && null !== self::$publishedPendingPostCountCache ) {
			return self::$publishedPendingPostCountCache;
		}
		$activeLangs = Options::targetLangs();
		if ( empty( $activeLangs ) ) {
			self::$publishedPendingPostCountCache = 0;
			return 0;
		}
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return 0;
		}
		$qTbl         = $wpdb->prefix . 'evot_queue';
		$pTbl         = $wpdb->posts;
		$activeLangs  = array_values( $activeLangs );
		$placeholders = implode( ',', array_fill( 0, count( $activeLangs ), '%s' ) );
		$sql          = "SELECT COUNT(DISTINCT q.post_id) FROM {$qTbl} q INNER JOIN {$pTbl} p ON p.ID = q.post_id WHERE q.status IN ('pending','failed') AND q.attempts < 3 AND p.post_status = 'publish' AND q.reason <> 'scheduled_prefetch' AND q.lang IN ({$placeholders})";
		$cnt          = (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$activeLangs ) );
		self::$publishedPendingPostCountCache = max( 0, $cnt );
		return self::$publishedPendingPostCountCache;
	}

	/**
	 * Build a concise, human-readable Chinese explanation of why a post is pending and what segment types are missing (v1.5.2).
	 *
	 * @param array<string,int> $byCtx      Missing segment counts grouped by `ctx`.
	 * @param int               $dirtyCount Total missing unique segments (0 when segment index unavailable).
	 * @param string            $reason     Queue reason (`publish`|`modified`|`upgrade_audit`|`scheduled_prefetch`|...).
	 * @param float             $minCov     Lowest current coverage percentage across pending languages.
	 */
	public static function formatChangeSummary( array $byCtx, int $dirtyCount, string $reason, float $minCov = 0.0 ): string {
		if ( 'scheduled_prefetch' === $reason ) {
			return $dirtyCount > 0
				? sprintf( '定时发布预翻 · %d 段（未上线）', $dirtyCount )
				: '定时发布预翻（未上线）';
		}

		$ctxLabels = array(
			'alt'       => '图片 alt',
			'title'     => 'SEO 标题',
			'meta_desc' => 'SEO 描述',
			'jsonld'    => '结构化数据',
			'attr'      => '属性文案',
			'js_ui'     => '交互提示',
			'block'     => '正文段落',
			'body'      => '正文',
		);

		if ( $dirtyCount > 0 && ! empty( $byCtx ) ) {
			if ( 1 === count( $byCtx ) && isset( $byCtx['alt'] ) ) {
				return sprintf( '仅改了图片 alt（%d 段）', (int) $byCtx['alt'] );
			}
			$nonSeo = array_diff( array_keys( $byCtx ), array( 'title', 'meta_desc', 'jsonld' ) );
			if ( empty( $nonSeo ) ) {
				return sprintf( '仅改了 SEO 标题/描述（%d 段）', $dirtyCount );
			}

			arsort( $byCtx );
			$parts = array();
			foreach ( array_slice( $byCtx, 0, 2, true ) as $ck => $cnt ) {
				$parts[] = ( $ctxLabels[ $ck ] ?? $ck ) . ' ' . (int) $cnt;
			}
			$detail = implode( ' / ', $parts );

			if ( 'retranslate' === $reason || 'retranslate_all' === $reason ) {
				return sprintf( '手动重翻（%d 段 · %s）', $dirtyCount, $detail );
			}
			if ( 'publish' === $reason || $minCov < 50.0 ) {
				return sprintf( '新发布待译（%d 段 · %s）', $dirtyCount, $detail );
			}
			return sprintf( '增量更新（%d 段 · %s）', $dirtyCount, $detail );
		}

		switch ( $reason ) {
			case 'publish':
				return '新发布待译';
			case 'modified':
				return $minCov >= 90.0 ? '已修改 · 局部增量待补翻' : '已修改待补翻';
			case 'upgrade_audit':
				return '体检检出缺段';
			case 'theme_changed':
				return '主题模板变更复检';
			case 'retranslate':
			case 'retranslate_all':
				return '手动触发重翻';
			default:
				return '待补翻';
		}
	}

	/**
	 * Zero-HTTP O(1) dirty-segment type breakdown from persisted `_evot_seg_index` + compiled snapshots (v1.5.2).
	 *
	 * @param int               $post_id Post ID.
	 * @param array<int,string> $langs   Pending target languages.
	 * @param string            $reason  Queue reason.
	 * @param float             $minCov  Lowest stored coverage percentage.
	 * @return array{dirty_count:int,by_ctx:array<string,int>,summary:string}
	 */
	public static function summarizeDirtyFromIndex( int $post_id, array $langs, string $reason, float $minCov = 0.0 ): array {
		$byCtx      = array();
		$dirtyCount = 0;

		if ( $post_id > 0 && ! empty( $langs ) && class_exists( __NAMESPACE__ . '\\DomExtractor' ) && method_exists( __NAMESPACE__ . '\\DomExtractor', 'loadSegIndex' ) ) {
			$idx = DomExtractor::loadSegIndex( $post_id );
			if ( ! empty( $idx ) ) {
				$maps = array();
				foreach ( $langs as $lc ) {
					$maps[ $lc ] = BundleStore::loadRenderMap( $lc, $post_id );
				}
				foreach ( $idx as $hash => $meta ) {
					$missingAny = false;
					foreach ( $maps as $map ) {
						if ( ! isset( $map[ $hash ] ) || '' === trim( (string) $map[ $hash ] ) ) {
							$missingAny = true;
							break;
						}
					}
					if ( $missingAny ) {
						++$dirtyCount;
						$ctx           = is_array( $meta ) ? (string) ( $meta[0] ?? 'body' ) : 'body';
						$byCtx[ $ctx ] = (int) ( $byCtx[ $ctx ] ?? 0 ) + 1;
					}
				}
			}
		}

		return array(
			'dirty_count' => $dirtyCount,
			'by_ctx'      => $byCtx,
			'summary'     => self::formatChangeSummary( $byCtx, $dirtyCount, $reason, $minCov ),
		);
	}

	/**
	 * Millisecond-fast pending incremental queue summary grouped by `post_id` (no DOM scan).
	 * Used by `GET /queue/pending`, `Notifier` email digests, and Mode A incremental prompts.
	 *
	 * Computes true totals (`pending_posts`, `pending_jobs`, `digest_hash`) across all pending rows
	 * while bounding `items` payload and `get_permalink()` calls strictly to `$limit`, and reports
	 * `exhausted_failed` (`attempts >= 3`) separately so permanently failed rows never trigger phantom alerts.
	 *
	 * @param int  $limit            Maximum distinct posts to include in `items`.
	 * @param bool $includeScheduled Whether to include `future` `scheduled_prefetch` rows (false for Notifier alert emails).
	 * @return array<string,mixed>
	 */
	public static function getPendingSummary( int $limit = 100, bool $includeScheduled = true ): array {
		global $wpdb;
		$limit       = max( 1, min( 500, $limit ) );
		$activeLangs = Options::targetLangs();
		if ( empty( $activeLangs ) || ! is_object( $wpdb ) ) {
			return array(
				'pending_posts'    => 0,
				'pending_jobs'     => 0,
				'exhausted_failed' => 0,
				'digest_hash'      => sha1( 'empty' ),
				'items'            => array(),
			);
		}
		$qTbl         = $wpdb->prefix . 'evot_queue';
		$pTbl         = $wpdb->posts;
		$activeLangs  = array_values( $activeLangs );
		$placeholders = implode( ',', array_fill( 0, count( $activeLangs ), '%s' ) );
		$sql          = "SELECT q.post_id, q.lang, q.reason, q.status, q.attempts, q.updated_at, p.post_status, p.post_type, p.post_title, p.post_modified FROM {$qTbl} q LEFT JOIN {$pTbl} p ON p.ID = q.post_id WHERE q.status IN ('pending','failed') AND q.lang IN ({$placeholders}) ORDER BY (q.reason = 'scheduled_prefetch') ASC, q.updated_at DESC, q.post_id ASC";
		$rows         = $wpdb->get_results( $wpdb->prepare( $sql, ...$activeLangs ), ARRAY_A );

		$allPostsLangs   = array();
		$grouped         = array();
		$ghostIds        = array();
		$totalJobs       = 0;
		$exhaustedFailed = 0;

		foreach ( (array) $rows as $row ) {
			$pid  = (int) ( $row['post_id'] ?? 0 );
			$lang = sanitize_key( (string) ( $row['lang'] ?? '' ) );
			if ( $pid <= 0 || '' === $lang || ! in_array( $lang, $activeLangs, true ) ) {
				continue;
			}

			$postStatus  = (string) ( $row['post_status'] ?? '' );
			$rowReason   = (string) ( $row['reason'] ?? '' );
			$isScheduled = ( 'future' === $postStatus && 'scheduled_prefetch' === $rowReason );
			if ( 'publish' !== $postStatus && ! $isScheduled ) {
				$ghostIds[ $pid ] = true;
				continue;
			}
			if ( ! $includeScheduled && ( $isScheduled || 'scheduled_prefetch' === $rowReason ) ) {
				continue;
			}

			if ( in_array( (string) ( $row['status'] ?? '' ), array( 'pending', 'failed' ), true ) && (int) ( $row['attempts'] ?? 0 ) >= 3 ) {
				++$exhaustedFailed;
				continue;
			}

			if ( ! isset( $allPostsLangs[ $pid ] ) ) {
				$allPostsLangs[ $pid ] = array();
			}
			if ( ! isset( $allPostsLangs[ $pid ][ $lang ] ) ) {
				$allPostsLangs[ $pid ][ $lang ] = true;
				++$totalJobs;
			}

			$effReason = '' !== $rowReason ? $rowReason : 'modified';
			if ( ! isset( $grouped[ $pid ] ) && count( $grouped ) < $limit ) {
				$grouped[ $pid ] = array(
					'post_id'         => $pid,
					'post_type'       => (string) ( $row['post_type'] ?? 'post' ),
					'post_status'     => $postStatus,
					'title'           => (string) ( $row['post_title'] ?? '' ),
					'url'             => (string) get_permalink( $pid ),
					'reason'          => $effReason,
					'reasons_by_lang' => array(),
					'updated_at'      => (string) ( $row['updated_at'] ?? '' ),
					'post_modified'   => (string) ( $row['post_modified'] ?? '' ),
					'langs'           => array(),
					'coverages'       => array(),
				);
			}

			if ( isset( $grouped[ $pid ] ) && ! in_array( $lang, $grouped[ $pid ]['langs'], true ) ) {
				$grouped[ $pid ]['langs'][]                  = $lang;
				$grouped[ $pid ]['reasons_by_lang'][ $lang ] = $effReason;
				$grouped[ $pid ]['coverages'][ $lang ]       = BundleStore::getCoverage( $lang, $pid );
			}
		}

		// Attach zero-HTTP min_coverage & change_summary metadata per pending post (v1.5.2).
		foreach ( $grouped as $pid => $gItem ) {
			$covVals = array_values( (array) $gItem['coverages'] );
			$minCov  = ! empty( $covVals ) ? (float) min( $covVals ) : 0.0;
			$dInfo   = self::summarizeDirtyFromIndex( (int) $pid, (array) $gItem['langs'], (string) $gItem['reason'], $minCov );
			$grouped[ $pid ]['min_coverage']   = round( $minCov, 1 );
			$grouped[ $pid ]['dirty_count']    = (int) $dInfo['dirty_count'];
			$grouped[ $pid ]['dirty_by_ctx']   = (array) $dInfo['by_ctx'];
			$grouped[ $pid ]['change_summary'] = (string) $dInfo['summary'];
		}

		// Self-heal any stale rows belonging to trashed/unpublished/deleted posts.
		foreach ( array_keys( $ghostIds ) as $gid ) {
			self::purgePostFromQueue( (int) $gid );
		}

		$sigPayload = array();
		foreach ( $allPostsLangs as $pid => $langMap ) {
			$lCopy = array_keys( $langMap );
			sort( $lCopy );
			$sigPayload[ $pid ] = $lCopy;
		}
		ksort( $sigPayload );

		return array(
			'pending_posts'    => count( $allPostsLangs ),
			'pending_jobs'     => $totalJobs,
			'exhausted_failed' => $exhaustedFailed,
			'digest_hash'      => empty( $sigPayload ) ? sha1( 'empty' ) : sha1( (string) wp_json_encode( $sigPayload ) ),
			'items'            => array_values( $grouped ),
		);
	}

	/**
	 * Enqueue a post across target languages.
	 *
	 * @param int               $post_id     Post ID.
	 * @param array<int,string> $langs       Languages (empty = all active target langs).
	 * @param string            $reason      `publish` | `modified` | `manual`.
	 * @param string            $source_hash Optional content hash.
	 */
	public static function enqueuePost( int $post_id, array $langs = array(), string $reason = 'manual', string $source_hash = '' ): int {
		global $wpdb;
		$langs = $langs ? $langs : Options::targetLangs();
		if ( $post_id <= 0 || empty( $langs ) ) {
			return 0;
		}
		$qTbl  = $wpdb->prefix . 'evot_queue';
		$now   = current_time( 'mysql' );
		$added = 0;

		foreach ( $langs as $l ) {
			$l = sanitize_key( $l );
			if ( '' === $l ) {
				continue;
			}
			$qRes = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$qTbl} (post_id, lang, reason, source_hash, status, attempts, last_error, created_at, updated_at) "
					. "VALUES (%d, %s, %s, %s, 'pending', 0, NULL, %s, %s) "
					. 'ON DUPLICATE KEY UPDATE '
					. "reason = VALUES(reason), source_hash = VALUES(source_hash), status = 'pending', attempts = 0, last_error = NULL, updated_at = VALUES(updated_at)",
					$post_id,
					$l,
					$reason,
					$source_hash,
					$now,
					$now
				)
			);
			if ( false !== $qRes ) {
				++$added;
			}
		}
		self::$pendingPostCountCache          = null;
		self::$publishedPendingPostCountCache = null;
		return $added;
	}

	/**
	 * Enqueue all published posts/pages/CPTs whose coverage is still below the 95% gate (skips already complete pages).
	 *
	 * @param array<int,string> $types         Post types to scan (empty = configured auto_translate_types).
	 * @param array<int,string> $langs         Target languages (empty = active target_langs).
	 * @param bool              $onlyBelowGate Skip post+lang pairs that already pass BundleStore::isIndexable().
	 * @return array<string,mixed>
	 */
	public static function enqueueUntranslated( array $types = array(), array $langs = array(), bool $onlyBelowGate = true ): array {
		$rawTypes = ! empty( $types ) ? $types : (array) Options::get( 'auto_translate_types', array( 'post', 'page' ) );
		$cleanPt  = array();
		foreach ( $rawTypes as $pt ) {
			$k = sanitize_key( (string) $pt );
			if ( '' !== $k && 'attachment' !== $k && ! in_array( $k, $cleanPt, true ) ) {
				$cleanPt[] = $k;
			}
		}
		if ( empty( $cleanPt ) ) {
			$cleanPt = array( 'post', 'page' );
		}

		$targetLangs = ! empty( $langs ) ? $langs : Options::targetLangs();
		if ( empty( $targetLangs ) ) {
			return array(
				'ok'               => false,
				'enqueued'         => 0,
				'skipped_complete' => 0,
				'posts_scanned'    => 0,
				'message'          => '尚未启用任何目标语种，请先在「语种与前端切换器」勾选目标语言。',
			);
		}

		$ids = get_posts(
			array(
				'post_type'      => $cleanPt,
				'post_status'    => 'publish',
				'posts_per_page' => 2000,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);

		$enqueued = 0;
		$skipped  = 0;
		foreach ( (array) $ids as $pid ) {
			$pid = (int) $pid;
			if ( $pid <= 0 ) {
				continue;
			}
			foreach ( $targetLangs as $lc ) {
				if ( $onlyBelowGate && BundleStore::isIndexable( $lc, $pid ) ) {
					++$skipped;
					continue;
				}
				$enqueued += self::enqueuePost( $pid, array( $lc ), 'backfill' );
			}
		}

		if ( $enqueued > 0 ) {
			self::scheduleCron();
		}

		$msg = $enqueued > 0
			? sprintf( '已入队 %d 项待译任务（扫描 %d 篇，自动跳过已完稿 %d 项），后台 Cron 将按批次自动推进。', $enqueued, count( (array) $ids ), $skipped )
			: sprintf( '扫描 %d 篇内容，所选类型下全部 %d 项均已达到收录门禁，无需重复入队！', count( (array) $ids ), $skipped );

		return array(
			'ok'               => true,
			'enqueued'         => $enqueued,
			'skipped_complete' => $skipped,
			'posts_scanned'    => count( (array) $ids ),
			'types'            => $cleanPt,
			'langs'            => $targetLangs,
			'message'          => $msg,
		);
	}

	/**
	 * Ensure `Pipeline` class is loaded (supports standalone unit tests that require `QueueWorker.php` directly).
	 */
	private static function ensurePipelineLoaded(): void {
		if ( ! class_exists( __NAMESPACE__ . '\\Pipeline' ) ) {
			$file = __DIR__ . '/Pipeline.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}

	/**
	 * Background cron callback (v1.5.0): advances Translation Memory backfill and delegates autonomous translation
	 * to the concurrent `Pipeline` within `tick_time_budget` (when an LLM key is configured; otherwise leaves items
	 * cleanly in `pending` for Mode A AI takeover!).
	 */
	public static function cronTick(): void {
		if ( class_exists( __NAMESPACE__ . '\\TranslationMemory' ) && method_exists( TranslationMemory::class, 'backfill' ) ) {
			TranslationMemory::backfill( 500 );
		}
		if ( ! LlmClient::isConfigured() ) {
			return;
		}
		self::ensurePipelineLoaded();
		Pipeline::run(
			array(
				'max_pages' => Options::pipelineInt( 'pipeline_pages' ),
				'unbounded' => false,
			)
		);
	}

	/**
	 * Execute up to `$limit` pending queue items using the v1.5.0 concurrent `Pipeline` (backward-compatible signature
	 * and return shape for REST foreground loops, retranslate calls, and existing callers).
	 *
	 * @param int               $limit      Max queue rows to process this tick.
	 * @param int               $onlyPostId Optional post_id filter (targets only this post when > 0).
	 * @param array<int,string> $onlyLangs  Optional target language subset filter.
	 * @return array<string,mixed>
	 */
	public static function processTick( int $limit = 2, int $onlyPostId = 0, array $onlyLangs = array() ): array {
		self::ensurePipelineLoaded();
		$effLimit = $onlyPostId > 0 ? max( 1, min( 25, $limit ) ) : max( 1, min( 10, $limit ) );
		return Pipeline::run(
			array(
				'max_rows'     => $effLimit,
				'only_post_id' => $onlyPostId,
				'only_langs'   => $onlyLangs,
				'unbounded'    => false,
			)
		);
	}

	/**
	 * Enqueue a published post (or all configured types when $post_id === 0) for semantic re-translation under updated tone/glossary rules.
	 * Protects human-locked `status=2` segments unless `$includeLocked` is explicitly true.
	 *
	 * @param int               $post_id       Post ID (0 = scan configured auto_translate_types).
	 * @param array<int,string> $langs         Target languages (empty = active target_langs).
	 * @param bool              $includeLocked Whether to overwrite `status=2` human-locked segments.
	 * @return array<string,mixed>
	 */
	public static function enqueueRetranslate( int $post_id = 0, array $langs = array(), bool $includeLocked = false ): array {
		$activeLangs = Options::targetLangs();
		if ( empty( $activeLangs ) ) {
			return array( 'ok' => false, 'enqueued' => 0, 'langs' => array(), 'message' => '尚未启用任何目标语种。' );
		}
		if ( ! empty( $langs ) ) {
			$requested   = array_values( array_unique( array_filter( array_map( 'sanitize_key', $langs ) ) ) );
			$targetLangs = array_values( array_intersect( $activeLangs, $requested ) );
			if ( empty( $targetLangs ) ) {
				return array( 'ok' => false, 'enqueued' => 0, 'langs' => array(), 'message' => '所选语种未在站点目标语种中启用。' );
			}
		} else {
			$targetLangs = $activeLangs;
		}
		$reason = $includeLocked ? 'retranslate_all' : 'retranslate';
		if ( $post_id > 0 ) {
			$post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
			if ( ! $post || ! is_object( $post ) || 'publish' !== (string) ( $post->post_status ?? '' ) ) {
				return array( 'ok' => false, 'enqueued' => 0, 'langs' => $targetLangs, 'message' => '指定页面不存在或尚未发布，无法加入重翻队列。' );
			}
			$added = self::enqueuePost( $post_id, $targetLangs, $reason );
			if ( $added > 0 ) {
				self::scheduleCron();
			}
			return array(
				'ok'       => true,
				'enqueued' => $added,
				'langs'    => $targetLangs,
				'message'  => sprintf( '已将该页 %d 项语种任务加入重翻队列（%s）。', $added, $includeLocked ? '含人工锁覆盖' : '已保护人工锁定译文' ),
			);
		}
		$types = (array) Options::get( 'auto_translate_types', array( 'post', 'page' ) );
		$ids   = get_posts(
			array(
				'post_type'      => $types ? $types : array( 'post', 'page' ),
				'post_status'    => 'publish',
				'posts_per_page' => 2000,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$added = 0;
		foreach ( (array) $ids as $pid ) {
			$added += self::enqueuePost( (int) $pid, $targetLangs, $reason );
		}
		if ( $added > 0 ) {
			self::scheduleCron();
		}
		return array(
			'ok'       => true,
			'enqueued' => $added,
			'langs'    => $targetLangs,
			'message'  => sprintf( '已将 %d 项全站重翻任务加入队列（%s）。', $added, $includeLocked ? '含人工锁覆盖' : '已保护人工锁定译文' ),
		);
	}
}
