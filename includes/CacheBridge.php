<?php
/**
 * Native zero-config cache invalidation & warm-up synergy with EvolutionCache (FeatherCache)
 * and LiteSpeed / WordPress object caches.
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class CacheBridge {

	/**
	 * Register WordPress option hooks so saving language changes in WP Admin (`options.php`)
	 * immediately syncs active language prefixes into EvolutionCache (`config.json`).
	 */
	public static function boot(): void {
		add_action( 'update_option_' . Options::OPT, array( __CLASS__, 'onSettingsUpdated' ), 10, 2 );
		add_action( 'add_option_' . Options::OPT, array( __CLASS__, 'onSettingsUpdated' ), 10, 2 );
	}

	/**
	 * Triggered after settings persist; resets Options static cache, syncs EvolutionCache prefixes,
	 * and flushes cached pages/sitemaps when the archive-channel toggle flips so stale `noindex`/`hreflang` HTML never lingers.
	 *
	 * @param mixed $old_value Previous option value (or option name on `add_option`).
	 * @param mixed $new_value Updated option value.
	 */
	public static function onSettingsUpdated( $old_value = null, $new_value = null ): void {
		Options::flushRuntimeCache();
		self::syncLangPrefixes();
		if ( is_array( $old_value ) && is_array( $new_value )
			&& ( (int) ( $old_value['translate_archives'] ?? 0 ) !== (int) ( $new_value['translate_archives'] ?? 0 ) )
		) {
			self::purgePost( 0 );
		}
	}

	/**
	 * Whether EvolutionCache / FeatherCache is active on this WordPress install.
	 */
	public static function hasEvolutionCache(): bool {
		return class_exists( '\\FeatherCache\\CacheStore' ) || defined( 'FEATHERCACHE_VERSION' );
	}

	/**
	 * Canonical alias used by REST / Admin telemetry.
	 */
	public static function isEvolutionCacheActive(): bool {
		return self::hasEvolutionCache();
	}

	/**
	 * Fail-open invalidation for Yoast SEO XML sitemap caches (`WPSEO_Sitemaps_Cache`).
	 */
	private static function invalidateYoastSitemapCache( int $post_id = 0 ): void {
		if ( ! class_exists( '\\WPSEO_Sitemaps_Cache' ) ) {
			return;
		}
		try {
			if ( $post_id <= 0 ) {
				if ( method_exists( '\\WPSEO_Sitemaps_Cache', 'clear' ) ) {
					\WPSEO_Sitemaps_Cache::clear();
				}
			} elseif ( method_exists( '\\WPSEO_Sitemaps_Cache', 'invalidate_post' ) ) {
				\WPSEO_Sitemaps_Cache::invalidate_post( $post_id );
			}
		} catch ( \Throwable $e ) {
			// Fail-open.
		}
	}

	/**
	 * Precision-purge translated URLs for a specific post (or entire site if $post_id === 0).
	 *
	 * @param int               $post_id Post ID (0 = full site flush).
	 * @param array<int,string> $langs   Specific language codes (empty = all active target langs).
	 * @return array<int,string> Purged absolute URLs (empty when full-site flush or cache synergy disabled).
	 */
	public static function purgePost( int $post_id = 0, array $langs = array() ): array {
		$cacheSynergy = (bool) Options::get( 'cache_synergy', 1 );

		// Sitemap XML freshness is SEO correctness, not a page-cache preference: sync Yoast sitemap caches
		// even when cache_synergy is off, so freshly-completed translations appear on the next sitemap render.
		// When $post_id <= 0 and cache_synergy is on, flushAll() below runs the site-wide Yoast clear once.
		if ( $post_id > 0 || ! $cacheSynergy ) {
			self::invalidateYoastSitemapCache( $post_id );
		}

		if ( ! $cacheSynergy ) {
			return array();
		}

		$langs = $langs ? $langs : Options::targetLangs();

		if ( $post_id <= 0 ) {
			self::flushAll();
			return array();
		}

		$permalink = get_permalink( $post_id );
		if ( ! is_string( $permalink ) || '' === $permalink ) {
			return array();
		}

		$urls = array( $permalink );
		foreach ( $langs as $l ) {
			$urls[] = Router::urlForLang( $permalink, $l );
		}
		$urls = array_values( array_unique( $urls ) );

		// 1) EvolutionCache / FeatherCache precision URL purge.
		if ( class_exists( '\\FeatherCache\\PurgeIndex' ) && method_exists( '\\FeatherCache\\PurgeIndex', 'purgeUrls' ) ) {
			try {
				\FeatherCache\PurgeIndex::purgeUrls( $urls );
			} catch ( \Throwable $e ) {
				// Fail-open.
			}
		} elseif ( class_exists( '\\FeatherCache\\CacheStore' ) && method_exists( '\\FeatherCache\\CacheStore', 'flush' ) ) {
			try {
				\FeatherCache\CacheStore::flush( false );
			} catch ( \Throwable $e ) {
				// Fail-open.
			}
		}

		// 1b) Optional EvolutionCache Cloudflare edge bridge if present on the site.
		if ( class_exists( '\\FeatherCache\\Cloudflare' ) && method_exists( '\\FeatherCache\\Cloudflare', 'purgeUrls' ) ) {
			try {
				\FeatherCache\Cloudflare::purgeUrls( $urls );
			} catch ( \Throwable $e ) {
				// Fail-open.
			}
		}

		// 2) Standard LiteSpeed / WP cache hooks & extensible edge-CDN hook.
		foreach ( $urls as $u ) {
			do_action( 'litespeed_purge_url', $u );
		}
		clean_post_cache( $post_id );
		do_action( 'evot_after_purge_urls', $urls, $post_id, $langs );

		return $urls;
	}

	/**
	 * Precision-purge an explicit list of absolute URLs (e.g. archive source + localized URLs)
	 * without flushing the entire site's page cache or Cloudflare zone.
	 *
	 * @param array<int,string> $urls  Absolute URLs to invalidate.
	 * @param array<int,string> $langs Optional affected language codes (passed to `evot_after_purge_urls`).
	 * @return array<int,string> Purged absolute URLs (empty when `cache_synergy` is disabled or `$urls` is empty).
	 */
	public static function purgeUrls( array $urls, array $langs = array() ): array {
		$cacheSynergy = (bool) Options::get( 'cache_synergy', 1 );

		// Sitemap XML freshness is SEO correctness, not a page-cache preference.
		self::invalidateYoastSitemapCache( 0 );

		if ( ! $cacheSynergy ) {
			return array();
		}

		$clean = array();
		foreach ( $urls as $u ) {
			$u = trim( (string) $u );
			if ( '' !== $u && ! in_array( $u, $clean, true ) ) {
				$clean[] = $u;
			}
		}
		if ( empty( $clean ) ) {
			return array();
		}

		// 1) EvolutionCache / FeatherCache precision URL purge.
		if ( class_exists( '\\FeatherCache\\PurgeIndex' ) && method_exists( '\\FeatherCache\\PurgeIndex', 'purgeUrls' ) ) {
			try {
				\FeatherCache\PurgeIndex::purgeUrls( $clean );
			} catch ( \Throwable $e ) {
				// Fail-open.
			}
		} elseif ( class_exists( '\\FeatherCache\\CacheStore' ) && method_exists( '\\FeatherCache\\CacheStore', 'flush' ) ) {
			try {
				\FeatherCache\CacheStore::flush( false );
			} catch ( \Throwable $e ) {
				// Fail-open.
			}
		}

		// 1b) Optional EvolutionCache Cloudflare edge bridge if present on the site.
		if ( class_exists( '\\FeatherCache\\Cloudflare' ) && method_exists( '\\FeatherCache\\Cloudflare', 'purgeUrls' ) ) {
			try {
				\FeatherCache\Cloudflare::purgeUrls( $clean );
			} catch ( \Throwable $e ) {
				// Fail-open.
			}
		}

		// 2) Standard LiteSpeed / extensible edge-CDN hook.
		if ( function_exists( 'do_action' ) ) {
			foreach ( $clean as $u ) {
				do_action( 'litespeed_purge_url', $u );
			}
			do_action( 'evot_after_purge_urls', $clean, 0, $langs );
		}

		return $clean;
	}

	/**
	 * Full page-cache flush across EvolutionCache & object cache.
	 */
	public static function flushAll(): void {
		self::invalidateYoastSitemapCache( 0 );
		if ( class_exists( '\\FeatherCache\\CacheStore' ) && method_exists( '\\FeatherCache\\CacheStore', 'flush' ) ) {
			try {
				\FeatherCache\CacheStore::flush( false );
			} catch ( \Throwable $e ) {
				// Fail-open.
			}
		}
		if ( class_exists( '\\FeatherCache\\Cloudflare' ) ) {
			try {
				if ( method_exists( '\\FeatherCache\\Cloudflare', 'purgeAll' ) ) {
					\FeatherCache\Cloudflare::purgeAll();
				} elseif ( method_exists( '\\FeatherCache\\Cloudflare', 'purgeEverything' ) ) {
					\FeatherCache\Cloudflare::purgeEverything();
				}
			} catch ( \Throwable $e ) {
				// Fail-open.
			}
		}
		do_action( 'litespeed_purge_all' );
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
		do_action( 'evot_after_purge_all' );
	}

	/**
	 * Canonical alias for full site cache invalidation.
	 */
	public static function purgeAll(): void {
		self::flushAll();
	}

	/**
	 * Sync active EvolutionTranslate language directory slugs into EvolutionCache (`FeatherCache`)
	 * `config.json`. EvolutionCache v2.3+ reads `evolution_translate_settings` natively via
	 * `Dropin::detectLangPrefixes()`; legacy `trp_settings` is only mirrored if already present
	 * so fresh sites without TranslatePress stay free of orphan options.
	 */
	public static function syncLangPrefixes(): void {
		$src     = Router::sourceLang();
		$targets = Options::targetLangs();
		$trp     = get_option( 'trp_settings', null );
		if ( is_array( $trp ) ) {
			$slugs = array( $src => $src );
			foreach ( $targets as $lc ) {
				$slugs[ $lc ] = $lc;
			}
			$trp['default-language']                     = $src;
			$trp['add-subdirectory-to-default-language'] = 'no';
			$trp['url-slugs']                            = $slugs;
			update_option( 'trp_settings', $trp, false );
		}

		if ( class_exists( '\\FeatherCache\\Dropin' ) && method_exists( '\\FeatherCache\\Dropin', 'writeConfig' ) ) {
			try {
				\FeatherCache\Dropin::writeConfig();
			} catch ( \Throwable $e ) {
				// Fail-open.
			}
		}
	}
}
