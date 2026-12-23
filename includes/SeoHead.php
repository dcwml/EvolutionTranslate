<?php
/**
 * Complete Multilingual SEO, GEO, 95% Indexation Gate & Architectural RTL Head Layer:
 *  - Q7 95% Readiness Indexation Gate: `< 95%` translated pages emit `noindex, follow` and are
 *    excluded from `hreflang` clusters and XML Sitemaps so Google never crawls half-baked machine/English pages!
 *  - Full `<link rel="alternate" hreflang="...">` + `hreflang="x-default"` matrix for indexable translations
 *  - Self-referencing localized `<link rel="canonical">` (WP core + Rank Math + Yoast filters)
 *  - Localized OpenGraph `og:locale` & `og:url`
 *  - Built-in Architectural RTL typography & zero-letter-spacing guard (`IBM Plex Sans Arabic`)
 *  - Rank Math, Yoast SEO & WP Core XML Sitemap multilingual URL injection
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class SeoHead {

	/**
	 * Boot SEO, 95% Indexation Gate, RTL, and Sitemap hooks.
	 */
	public static function boot(): void {
		if ( ! Options::get( 'enabled', 1 ) ) {
			return;
		}

		add_action( 'wp_head', array( __CLASS__, 'emitHreflangAndRtlCss' ), 2 );

		// Q7: 95% Readiness Indexation Gate across WP Core 5.7+, Rank Math, and Yoast SEO.
		add_filter( 'wp_robots', array( __CLASS__, 'filterWpRobots' ), 999 );
		add_filter( 'rank_math/frontend/robots', array( __CLASS__, 'filterRankMathRobots' ), 999 );
		add_filter( 'wpseo_robots', array( __CLASS__, 'filterYoastRobots' ), 999 );

		// Canonical & OpenGraph filters.
		add_filter( 'get_canonical_url', array( __CLASS__, 'filterCanonical' ), 999 );
		add_filter( 'rank_math/frontend/canonical', array( __CLASS__, 'filterCanonical' ), 999 );
		add_filter( 'wpseo_canonical', array( __CLASS__, 'filterCanonical' ), 999 );
		add_filter( 'rank_math/opengraph/url', array( __CLASS__, 'filterCanonical' ), 999 );
		add_filter( 'wpseo_opengraph_url', array( __CLASS__, 'filterCanonical' ), 999 );
		add_filter( 'rank_math/opengraph/facebook/og_locale', array( __CLASS__, 'filterOgLocale' ), 999 );
		add_filter( 'wpseo_locale', array( __CLASS__, 'filterOgLocale' ), 999 );

		// Rank Math, Yoast SEO & WP Core XML Sitemap integration.
		if ( Options::get( 'sitemap_multilang', 1 ) ) {
			add_filter( 'rank_math/sitemap/entry', array( __CLASS__, 'tagSitemapEntry' ), 20, 3 );
			add_filter( 'rank_math/sitemap/url', array( __CLASS__, 'appendRankMathMultilangUrls' ), 20, 2 );
			// Yoast SEO shares the identical wire contract (array entry tagger + rendered <url> block appender).
			add_filter( 'wpseo_sitemap_entry', array( __CLASS__, 'tagSitemapEntry' ), 20, 3 );
			add_filter( 'wpseo_sitemap_url', array( __CLASS__, 'appendRankMathMultilangUrls' ), 20, 2 );
			add_action( 'init', array( __CLASS__, 'registerDedicatedMultilangSitemap' ), 20 );
		}
	}

	/**
	 * Whether the current view is a non-singular, non-front-page archive/virtual view (category, tag, tax, author, date, search, 404).
	 * These views have no dedicated per-post coverage bundle and must never inherit `postId = 0` homepage readiness.
	 */
	public static function isNonSingularArchiveView(): bool {
		if ( is_singular() || is_front_page() ) {
			return false;
		}
		if ( function_exists( 'is_home' ) && is_home() && (int) get_option( 'page_for_posts' ) > 0 ) {
			return false;
		}
		return true;
	}

	/**
	 * Resolve effective post ID for the current frontend view (handles static front page & posts page cleanly).
	 */
	public static function currentResolvedPostId(): int {
		if ( is_singular() ) {
			return (int) get_queried_object_id();
		}
		if ( is_front_page() ) {
			$frontId = (int) get_option( 'page_on_front' );
			return $frontId > 0 ? $frontId : 0;
		}
		if ( function_exists( 'is_home' ) && is_home() ) {
			$postsPageId = (int) get_option( 'page_for_posts' );
			return $postsPageId > 0 ? $postsPageId : 0;
		}
		return 0;
	}

	/**
	 * Whether the current translated request is blocked from indexing by the 95% Readiness Gate.
	 *
	 * v1.5.3: eligible archive views (term taxonomy / CPT archive with `translate_archives` on) are
	 * gated by their NEGATIVE coverage key instead of unconditional `noindex`: never-scanned archives
	 * stay gated, scanned archives unlock at the gate threshold like any singular page.
	 */
	public static function isCurrentRequestGated(): bool {
		if ( ! Router::isTranslatedRequest() || is_admin() ) {
			return false;
		}
		if ( self::isNonSingularArchiveView() ) {
			$archKey = ArchiveTranslator::currentArchiveCoverageKey();
			if ( 0 === $archKey ) {
				return true;
			}
			return ! ArchiveTranslator::isArchiveIndexable( Router::currentLang(), $archKey );
		}
		$postId = self::currentResolvedPostId();
		return ! BundleStore::isIndexable( Router::currentLang(), $postId );
	}

	/**
	 * Whether target language `$code` is indexable for the CURRENT frontend view, archive-aware
	 * (negative coverage key on archives; singular post coverage otherwise). Used by the hreflang
	 * matrix and the frontend switcher so per-target links never leak gated translations or fall
	 * back to homepage `postId=0` coverage on author/date/unscanned/disabled archive views.
	 *
	 * @param string $code Target language code.
	 */
	public static function currentIndexableForLang( string $code ): bool {
		if ( self::isNonSingularArchiveView() ) {
			$archKey = ArchiveTranslator::currentArchiveCoverageKey();
			if ( 0 === $archKey ) {
				return false;
			}
			return ArchiveTranslator::isArchiveIndexable( $code, $archKey );
		}
		return BundleStore::isIndexable( $code, self::currentResolvedPostId() );
	}

	/**
	 * Enforce `noindex, follow` on WP Core `wp_robots` when coverage < 95% (Q7).
	 *
	 * @param array<string,bool|string> $robots WP robots array.
	 * @return array<string,bool|string>
	 */
	public static function filterWpRobots( array $robots ): array {
		if ( ! self::isCurrentRequestGated() ) {
			return $robots;
		}
		unset( $robots['index'] );
		$robots['noindex'] = true;
		$robots['follow']  = true;
		return $robots;
	}

	/**
	 * Enforce `noindex, follow` on Rank Math `rank_math/frontend/robots` when coverage < 95% (Q7).
	 *
	 * @param array<string,string> $robots Rank Math robots array.
	 * @return array<string,string>
	 */
	public static function filterRankMathRobots( array $robots ): array {
		if ( ! self::isCurrentRequestGated() ) {
			return $robots;
		}
		unset( $robots['index'], $robots['follow'] );
		$robots           = array_diff( $robots, array( 'index', 'follow' ) );
		$robots['index']  = 'noindex';
		$robots['follow'] = 'follow';
		return $robots;
	}

	/**
	 * Enforce `noindex, follow` on Yoast SEO when coverage < 95% (Q7).
	 *
	 * @param mixed $robots Yoast robots string.
	 * @return mixed
	 */
	public static function filterYoastRobots( $robots ) {
		if ( ! self::isCurrentRequestGated() ) {
			return $robots;
		}
		return 'noindex, follow';
	}

	/**
	 * Output `hreflang` matrix (+ `x-default`, strictly filtered by 95% Indexation Gate) and RTL typography guard.
	 */
	public static function emitHreflangAndRtlCss(): void {
		if ( is_admin() ) {
			return;
		}

		$postId       = self::currentResolvedPostId();
		$skipHreflang = is_404() || is_search();

		// v1.5.3: on non-singular archive views, ONLY eligible enabled archives may emit hreflang;
		// author/date/search/404 and disabled/off-whitelist archives MUST NEVER fall back to homepage postId=0!
		$archKey = ArchiveTranslator::currentArchiveCoverageKey();
		if ( self::isNonSingularArchiveView() ) {
			if ( 0 === $archKey ) {
				$skipHreflang = true;
			} else {
				$postId = $archKey;
				$qObj   = function_exists( 'get_queried_object' ) ? get_queried_object() : null;
				if ( $archKey < 0 && $archKey > -ArchiveTranslator::CPT_KEY_BASE ) {
					$qTax = is_object( $qObj ) ? (string) ( $qObj->taxonomy ?? '' ) : '';
					if ( self::isTermMarkedNoindex( abs( $archKey ), $qTax ) ) {
						$skipHreflang = true;
					}
				} elseif ( $archKey <= -ArchiveTranslator::CPT_KEY_BASE ) {
					$qPt = is_object( $qObj ) ? (string) ( $qObj->name ?? '' ) : '';
					if ( '' !== $qPt && self::isCptArchiveMarkedNoindex( $qPt ) ) {
						$skipHreflang = true;
					}
				}
			}
		}

		// Skip hreflang (but NEVER skip RTL CSS guard!) on pages explicitly marked noindex in Rank Math or Yoast SEO (e.g. `/thank-you/`).
		if ( ! $skipHreflang && $postId > 0 && self::isPostMarkedNoindex( $postId ) ) {
			$skipHreflang = true;
		}

		// Q7: Only emit hreflang cluster if current request itself is indexable (gated requests — including
		// never-scanned archives, author/date/search/404 — never emit hreflang).
		$targets = Options::targetLangs();
		if ( ! $skipHreflang && Options::get( 'seo_hreflang', 1 ) && ! empty( $targets ) && ! self::isCurrentRequestGated() ) {
			$srcLang = Router::sourceLang();
			$srcUrl  = Router::currentSourceUrl();
			$srcInfo = Languages::get( $srcLang );
			$srcHref = $srcInfo ? (string) $srcInfo['href'] : $srcLang;

			$indexableLangs = array();
			foreach ( $targets as $code ) {
				if ( self::currentIndexableForLang( $code ) ) {
					$indexableLangs[] = $code;
				}
			}

			if ( ! empty( $indexableLangs ) ) {
				echo "\n<!-- EvolutionTranslate SEO/GEO hreflang (95% Indexation Gate Verified) -->\n";
				echo '<link rel="alternate" hreflang="' . esc_attr( $srcHref ) . '" href="' . esc_url( $srcUrl ) . '" />' . "\n";
				foreach ( $indexableLangs as $code ) {
					$info  = Languages::get( $code );
					$hrefL = $info ? (string) $info['href'] : $code;
					$lUrl  = Router::urlForLang( $srcUrl, $code );
					echo '<link rel="alternate" hreflang="' . esc_attr( $hrefL ) . '" href="' . esc_url( $lUrl ) . '" />' . "\n";
				}
				echo '<link rel="alternate" hreflang="x-default" href="' . esc_url( $srcUrl ) . '" />' . "\n";
			}
		}

		// Architectural RTL automatic ligature & font protection (Arabic / Hebrew / Persian).
		$curLang = Router::currentLang();
		if ( Router::isTranslatedRequest() && Languages::isRtl( $curLang ) && Options::get( 'rtl_auto_fix', 1 ) ) {
			if ( 'ar' === $curLang ) {
				echo '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n";
				echo '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n";
				echo '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@300;400;500;600;700&display=swap">' . "\n";
			}
			echo '<style id="evot-rtl-guard">'
				. 'html[dir="rtl"],html[dir="rtl"] body{direction:rtl;text-align:right;letter-spacing:0 !important}'
				. ( 'ar' === $curLang ? 'html[lang="ar"] body,html[lang="ar"] button,html[lang="ar"] input,html[lang="ar"] select,html[lang="ar"] textarea{font-family:"IBM Plex Sans Arabic",-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}' : '' )
				. 'html[dir="rtl"] *,html[dir="rtl"] *::before,html[dir="rtl"] *::after{letter-spacing:0 !important}'
				. 'html[dir="rtl"] bdi,html[dir="rtl"] [dir="ltr"]{direction:ltr;unicode-bidi:isolate}'
				. '</style>' . "\n";
		}
	}

	/**
	 * Ensure `<link rel="canonical">` points to the current language URL on translated views.
	 *
	 * @param mixed $canonical Canonical URL string.
	 * @return mixed
	 */
	public static function filterCanonical( $canonical ) {
		if ( ! is_string( $canonical ) || '' === $canonical || ! Router::isTranslatedRequest() ) {
			return $canonical;
		}
		return Router::urlForLang( $canonical, Router::currentLang() );
	}

	/**
	 * Localize OpenGraph `og:locale` (e.g. `es_ES`, `ru_RU`, `ar`).
	 *
	 * @param mixed $locale Original locale.
	 * @return mixed
	 */
	public static function filterOgLocale( $locale ) {
		if ( ! Router::isTranslatedRequest() ) {
			return $locale;
		}
		$info = Languages::get( Router::currentLang() );
		return $info ? (string) $info['locale'] : $locale;
	}

	/**
	 * Whether a post is explicitly marked `noindex` in Rank Math or Yoast SEO post meta.
	 */
	public static function isPostMarkedNoindex( int $post_id ): bool {
		if ( $post_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return false;
		}
		$rmRobots = get_post_meta( $post_id, 'rank_math_robots', true );
		if ( is_array( $rmRobots ) && in_array( 'noindex', $rmRobots, true ) ) {
			return true;
		}
		$yoastNoindex = get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true );
		if ( '1' === (string) $yoastNoindex ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether a taxonomy term archive is marked `noindex` in Rank Math or Yoast SEO
	 * (term-level meta OR taxonomy-wide / empty-taxonomy global options) (v1.5.3).
	 */
	public static function isTermMarkedNoindex( int $term_id, string $taxonomy = '' ): bool {
		if ( $term_id <= 0 ) {
			return false;
		}
		$taxonomy        = sanitize_key( $taxonomy );
		$rmExplicitIndex = false;
		if ( function_exists( 'get_term_meta' ) ) {
			$rmRobots = get_term_meta( $term_id, 'rank_math_robots', true );
			if ( is_array( $rmRobots ) ) {
				if ( in_array( 'noindex', $rmRobots, true ) ) {
					return true;
				}
				if ( in_array( 'index', $rmRobots, true ) ) {
					$rmExplicitIndex = true;
				}
			}
		}

		$yoastTermVal = '';
		if ( '' !== $taxonomy && function_exists( 'get_option' ) ) {
			$yoastTaxMeta = get_option( 'wpseo_taxonomy_meta', array() );
			if ( is_array( $yoastTaxMeta ) && isset( $yoastTaxMeta[ $taxonomy ][ $term_id ]['wpseo_noindex'] ) ) {
				$yoastTermVal = strtolower( trim( (string) $yoastTaxMeta[ $taxonomy ][ $term_id ]['wpseo_noindex'] ) );
				if ( 'noindex' === $yoastTermVal ) {
					return true;
				}
			}
		}

		if ( function_exists( 'get_option' ) ) {
			// Rank Math global taxonomy robots + empty-taxonomy noindex rules.
			$rmTitles = get_option( 'rank-math-options-titles', array() );
			if ( is_array( $rmTitles ) && ! $rmExplicitIndex ) {
				if ( '' !== $taxonomy && 'on' === (string) ( $rmTitles[ 'tax_' . $taxonomy . '_custom_robots' ] ?? '' ) ) {
					$taxRobots = (array) ( $rmTitles[ 'tax_' . $taxonomy . '_robots' ] ?? array() );
					if ( in_array( 'noindex', $taxRobots, true ) ) {
						return true;
					}
				}
				if ( 'on' === (string) ( $rmTitles['noindex_empty_taxonomies'] ?? '' ) && function_exists( 'get_term' ) ) {
					$termObj = get_term( $term_id, $taxonomy );
					if ( is_object( $termObj )
						&& ( ! function_exists( 'is_wp_error' ) || ! is_wp_error( $termObj ) )
						&& isset( $termObj->count )
						&& 0 === (int) $termObj->count
					) {
						return true;
					}
				}
			}

			// Yoast global taxonomy noindex rule (unless term meta explicitly forces `index`).
			if ( '' !== $taxonomy && 'index' !== $yoastTermVal ) {
				$yoastTitles = get_option( 'wpseo_titles', array() );
				$yVal        = is_array( $yoastTitles ) ? ( $yoastTitles[ 'noindex-tax-' . $taxonomy ] ?? null ) : null;
				if ( ! empty( $yVal ) && ! in_array( strtolower( trim( (string) $yVal ) ), array( 'off', 'false', '0' ), true ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether a CPT post-type archive is marked `noindex` in Rank Math or Yoast SEO global options (v1.5.3).
	 */
	public static function isCptArchiveMarkedNoindex( string $post_type ): bool {
		$pt = sanitize_key( $post_type );
		if ( '' === $pt || ! function_exists( 'get_option' ) ) {
			return false;
		}
		$rmTitles = get_option( 'rank-math-options-titles', array() );
		if ( is_array( $rmTitles ) ) {
			$archRobots = $rmTitles[ 'pt_' . $pt . '_archive_robots' ] ?? null;
			if ( is_array( $archRobots ) && in_array( 'noindex', $archRobots, true ) ) {
				return true;
			}
			if ( 'on' === (string) ( $rmTitles[ 'pt_' . $pt . '_custom_robots' ] ?? '' ) ) {
				$ptRobots = $rmTitles[ 'pt_' . $pt . '_robots' ] ?? null;
				if ( is_array( $ptRobots )
					&& in_array( 'noindex', $ptRobots, true )
					&& ! ( is_array( $archRobots ) && in_array( 'index', $archRobots, true ) )
				) {
					return true;
				}
			}
		}
		$yoastTitles = get_option( 'wpseo_titles', array() );
		$yArchVal    = is_array( $yoastTitles ) ? ( $yoastTitles[ 'noindex-ptarchive-' . $pt ] ?? null ) : null;
		if ( ! empty( $yArchVal ) && ! in_array( strtolower( trim( (string) $yArchVal ) ), array( 'off', 'false', '0' ), true ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Tag a sitemap entry with `post_type` and `ID` so `appendRankMathMultilangUrls` can enforce excluded CPTs & 95% Gate.
	 * Registered on both Rank Math `rank_math/sitemap/entry` and Yoast `wpseo_sitemap_entry` (wire-compatible signatures).
	 *
	 * @param array<string,mixed>|false $url    Sitemap entry.
	 * @param string                    $type   Entry type (`post`, `term`, `user`).
	 * @param object                    $object Underlying WP_Post / WP_Term.
	 * @return array<string,mixed>|false
	 */
	public static function tagSitemapEntry( $url, $type, $object ) {
		if ( is_array( $url ) ) {
			$url['_evot_type'] = (string) $type;
			if ( 'post' === $type && is_object( $object ) ) {
				if ( isset( $object->post_type ) ) {
					$url['_evot_pt'] = (string) $object->post_type;
				}
				if ( isset( $object->ID ) ) {
					$url['_evot_id'] = (int) $object->ID;
				}
			}
			// v1.5.3: tag term entries so `appendRankMathMultilangUrls` can gate them by negative archive coverage.
			if ( 'term' === $type && is_object( $object ) && isset( $object->term_id ) ) {
				$url['_evot_id']  = (int) $object->term_id;
				$url['_evot_tax'] = (string) ( $object->taxonomy ?? '' );
			}
		}
		return $url;
	}

	/**
	 * Backward-compatible alias for `tagSitemapEntry()`.
	 *
	 * @param array<string,mixed>|false $url    Sitemap entry.
	 * @param string                    $type   Entry type (`post`, `term`, `user`).
	 * @param object                    $object Underlying WP_Post / WP_Term.
	 * @return array<string,mixed>|false
	 */
	public static function filterRankMathSitemapEntry( $url, $type, $object ) {
		return self::tagSitemapEntry( $url, $type, $object );
	}

	/**
	 * Append localized `<url>` blocks into Rank Math & Yoast XML sitemaps ONLY for verified indexable posts/pages/CPTs passing the 95% Indexation Gate (Q7).
	 *
	 * @param string              $output Rendered `<url>...</url>` XML string.
	 * @param array<string,mixed> $url    Entry array.
	 */
	public static function appendRankMathMultilangUrls( string $output, array $url ): string {
		if ( '' === trim( $output ) || empty( $url['loc'] ) || ! is_string( $url['loc'] ) ) {
			return $output;
		}
		$targets = Options::targetLangs();
		if ( empty( $targets ) ) {
			return $output;
		}

		// Only `post` and v1.5.3 whitelist-gated `term` entries receive multilingual URLs;
		// `user` and unknown entry types are still strictly skipped.
		$entryType = isset( $url['_evot_type'] ) ? (string) $url['_evot_type'] : '';
		if ( '' !== $entryType && ! in_array( $entryType, array( 'post', 'term' ), true ) ) {
			return $output;
		}
		$archKey = 0;
		if ( 'term' === $entryType ) {
			if ( ! ArchiveTranslator::isEnabled() ) {
				return $output;
			}
			$termTax = (string) ( $url['_evot_tax'] ?? '' );
			if ( ! ArchiveTranslator::termAllowedTaxonomy( $termTax ) ) {
				return $output;
			}
			$termId = (int) ( $url['_evot_id'] ?? 0 );
			if ( $termId <= 0 || self::isTermMarkedNoindex( $termId, $termTax ) ) {
				return $output;
			}
			$archKey = ArchiveTranslator::termCoverageKey( $termId );
		}

		$exRaw  = (string) Options::get( 'sitemap_exclude_cpts', 'ps_item' );
		$exCpts = preg_split( '/[\s,]+/', strtolower( $exRaw ), -1, PREG_SPLIT_NO_EMPTY );
		$pt     = isset( $url['_evot_pt'] ) ? strtolower( (string) $url['_evot_pt'] ) : '';
		if ( '' !== $pt && in_array( $pt, (array) $exCpts, true ) ) {
			return $output;
		}

		$loc = (string) $url['loc'];
		if ( 0 !== $archKey ) {
			// Term archive entry: indexability is resolved from the NEGATIVE archive coverage key below.
			$postId = $archKey;
		} elseif ( isset( $url['_evot_id'] ) ) {
			$postId = (int) $url['_evot_id'];
		} else {
			$isHomeLoc = rtrim( $loc, '/' ) === rtrim( (string) home_url( '/' ), '/' );
			if ( $isHomeLoc ) {
				$frontId = (int) get_option( 'page_on_front' );
				$postId  = $frontId > 0 ? $frontId : 0;
			} else {
				$postId = (int) url_to_postid( $loc );
				if ( $postId <= 0 ) {
					// Unknown / archive / taxonomy URL without a concrete post ID: never inherit postId=0 coverage.
					return $output;
				}
			}
		}

		if ( 0 === $archKey && self::isPostMarkedNoindex( $postId ) ) {
			return $output;
		}

		// Preserve W3C ISO-8601 <lastmod> already formatted by Rank Math / Yoast in `$output`, or normalize raw MySQL timestamps from `$url['mod']`.
		$lastmodVal = '';
		if ( preg_match( '#<lastmod>\s*([^<]+?)\s*</lastmod>#i', $output, $lmMatch ) ) {
			$lastmodVal = trim( (string) $lmMatch[1] );
		} elseif ( ! empty( $url['mod'] ) ) {
			$rawMod = trim( (string) $url['mod'] );
			if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2}$/', $rawMod ) ) {
				$ts         = strtotime( $rawMod . ' UTC' );
				$lastmodVal = ( false !== $ts ) ? gmdate( 'c', $ts ) : $rawMod;
			} else {
				$lastmodVal = $rawMod;
			}
		}
		$lastmod = '' !== $lastmodVal ? "\t\t<lastmod>" . esc_html( $lastmodVal ) . "</lastmod>\n" : '';
		$extra   = '';

		foreach ( $targets as $code ) {
			if ( 0 !== $archKey ) {
				$idxOk = ArchiveTranslator::isArchiveIndexable( $code, $archKey );
			} else {
				$idxOk = BundleStore::isIndexable( $code, $postId );
			}
			if ( ! $idxOk ) {
				continue;
			}
			$tLoc   = Router::urlForLang( $loc, $code );
			$extra .= "\t<url>\n\t\t<loc>" . esc_url( $tLoc ) . "</loc>\n" . $lastmod . "\t</url>\n";
		}
		return $output . $extra;
	}

	/**
	 * Provide a lightweight standalone XML sitemap endpoint `/?evot_sitemap=1` for sites WITHOUT Rank Math or Yoast
	 * (and auto-reference it in `/robots.txt` when neither is active), strictly filtered by the 95% Indexation Gate.
	 */
	public static function registerDedicatedMultilangSitemap(): void {
		if ( ! empty( $_GET['evot_sitemap'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			self::renderStandaloneMultilangSitemap();
		}
		if ( ! defined( 'RANK_MATH_VERSION' ) && ! defined( 'WPSEO_VERSION' ) ) {
			add_filter( 'robots_txt', array( __CLASS__, 'appendRobotsSitemapLine' ), 99, 2 );
		}
	}

	/**
	 * Append standalone multilingual sitemap reference to `robots.txt` on bare WordPress sites.
	 */
	public static function appendRobotsSitemapLine( string $output, bool $public ): string {
		if ( ! $public ) {
			return $output;
		}
		return rtrim( $output ) . "\nSitemap: " . esc_url( home_url( '/?evot_sitemap=1' ) ) . "\n";
	}

	/**
	 * Output standalone XML sitemap of all `>= 95%` indexable translated URLs.
	 */
	private static function renderStandaloneMultilangSitemap(): void {
		$targets = Options::targetLangs();
		$exRaw   = (string) Options::get( 'sitemap_exclude_cpts', 'ps_item' );
		$exCpts  = (array) preg_split( '/[\s,]+/', strtolower( $exRaw ), -1, PREG_SPLIT_NO_EMPTY );

		$pubTypes = get_post_types( array( 'public' => true ), 'names' );
		unset( $pubTypes['attachment'] );
		$types = array_values( array_diff( $pubTypes, $exCpts ) );

		$posts = get_posts(
			array(
				'post_type'      => $types ? $types : array( 'page', 'post' ),
				'post_status'    => 'publish',
				'posts_per_page' => 2000,
				'no_found_rows'  => true,
			)
		);

		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

		foreach ( $posts as $p ) {
			if ( self::isPostMarkedNoindex( (int) $p->ID ) ) {
				continue;
			}
			$perm = (string) get_permalink( $p->ID );
			$mod  = mysql2date( 'c', $p->post_modified_gmt ? $p->post_modified_gmt : $p->post_modified, false );
			foreach ( $targets as $code ) {
				if ( ! BundleStore::isIndexable( $code, (int) $p->ID ) ) {
					continue;
				}
				$tLoc = Router::urlForLang( $perm, $code );
				echo "\t<url>\n\t\t<loc>" . esc_url( $tLoc ) . "</loc>\n";
				if ( $mod ) {
					echo "\t\t<lastmod>" . esc_html( (string) $mod ) . "</lastmod>\n";
				}
				echo "\t</url>\n";
			}
		}

		// v1.5.3: archive views (term taxonomy archives & CPT post-type archives) gated by negative coverage keys.
		if ( class_exists( ArchiveTranslator::class ) && ArchiveTranslator::isEnabled() ) {
			foreach ( ArchiveTranslator::enumerate() as $arc ) {
				$arcUrl = (string) ( $arc['url'] ?? '' );
				$arcKey = (int) ( $arc['key'] ?? 0 );
				if ( '' === $arcUrl || 0 === $arcKey ) {
					continue;
				}
				if ( 'term' === (string) ( $arc['kind'] ?? '' ) && self::isTermMarkedNoindex( (int) ( $arc['id'] ?? 0 ), (string) ( $arc['taxonomy'] ?? '' ) ) ) {
					continue;
				}
				if ( 'cpt' === (string) ( $arc['kind'] ?? '' ) && self::isCptArchiveMarkedNoindex( (string) ( $arc['id'] ?? '' ) ) ) {
					continue;
				}
				foreach ( $targets as $code ) {
					if ( ! ArchiveTranslator::isArchiveIndexable( $code, $arcKey ) ) {
						continue;
					}
					$tLoc = Router::urlForLang( $arcUrl, $code );
					echo "\t<url>\n\t\t<loc>" . esc_url( $tLoc ) . "</loc>\n\t</url>\n";
				}
			}
		}

		echo "</urlset>\n";
		exit;
	}
}
