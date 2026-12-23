<?php
/**
 * Non-destructive HTML5 lexical semantic extractor, <b1>/<a1> inline-tag reordering protocol,
 * per-language media/PDF replacer, and O(1) hash replacement engine.
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class DomExtractor {

	/**
	 * Void HTML elements that do not push onto the tag stack.
	 *
	 * @var array<string,bool>
	 */
	private static $voidTags = array(
		'area' => true, 'base' => true, 'br' => true, 'col' => true, 'embed' => true,
		'hr' => true, 'img' => true, 'input' => true, 'link' => true, 'meta' => true,
		'param' => true, 'source' => true, 'track' => true, 'wbr' => true,
	);

	/**
	 * Raw-text / non-translatable container tags whose inner text must never be altered.
	 *
	 * @var array<string,bool>
	 */
	private static $skipTags = array(
		'script' => true, 'style' => true, 'noscript' => true, 'code' => true,
		'pre' => true, 'svg' => true, 'math' => true, 'textarea' => true, 'template' => true,
	);

	/**
	 * Inline phrasing tags eligible for Q11 `<b1>` / `<a1>` placeholder reordering inside compound sentence blocks.
	 *
	 * @var array<string,string>
	 */
	private static $inlineShortMap = array(
		'strong' => 'b',
		'b'      => 'b',
		'em'     => 'em',
		'i'      => 'em',
		'a'      => 'a',
		'span'   => 'span',
		'u'      => 'u',
		'mark'   => 'mark',
		'small'  => 'small',
		'sup'    => 'sup',
		'sub'    => 'sub',
		'abbr'   => 'abbr',
	);

	/**
	 * Always-safe explicit EvolutionTranslate attributes extracted & translated by default (v1.4.0).
	 *
	 * @var array<int,string>
	 */
	private static $explicitDataAttrs = array(
		'data-evot-text',
		'data-evot-title',
		'data-evot-desc',
		'data-evot-label',
		'data-evot-caption',
	);

	/**
	 * Technical / business attributes that must NEVER be translated even if passed via filter (v1.4.0).
	 *
	 * @var array<string,bool>
	 */
	private static $forbiddenTextAttrs = array(
		'id' => true, 'class' => true, 'style' => true, 'href' => true, 'src' => true,
		'srcset' => true, 'action' => true, 'name' => true, 'type' => true, 'role' => true,
		'value' => true, 'target' => true, 'rel' => true, 'data-id' => true, 'data-slug' => true,
		'data-sku' => true, 'data-json' => true, 'data-config' => true, 'data-options' => true,
		'data-url' => true, 'data-href' => true, 'data-evot-url' => true, 'data-evot-href' => true,
		'data-evot-translate' => true, 'data-no-translate' => true, 'data-evot-no-rewrite' => true,
	);

	/**
	 * Block regex pattern for compound inline-tag sentence extraction & rendering.
	 */
	const COMPOUND_BLOCK_REGEX = '#<(p|li|td|th|dd|dt|figcaption|blockquote|h[1-6])\b([^>]*)>([\s\S]*?)</\1>#i';

	/**
	 * Resolve active translatable HTML attribute whitelist (`alt`, `placeholder`, `aria-label`, `data-evot-*`,
	 * optional opted-in attributes, plus `evot_translatable_attrs` filter) while blocking dangerous technical attrs.
	 *
	 * @return array<int,string>
	 */
	public static function translatableAttrs(): array {
		$attrs = array();
		if ( Options::get( 'seo_translate_alt', 1 ) ) {
			$attrs = array( 'alt', 'placeholder', 'aria-label' );
		}
		foreach ( self::$explicitDataAttrs as $da ) {
			$attrs[] = $da;
		}
		$extra = (array) Options::get( 'extra_translatable_attrs', array() );
		foreach ( $extra as $ea ) {
			$attrs[] = (string) $ea;
		}
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'evot_translatable_attrs', $attrs );
			if ( is_array( $filtered ) ) {
				$attrs = $filtered;
			}
		}
		$clean = array();
		foreach ( $attrs as $a ) {
			$k = strtolower( trim( (string) $a ) );
			if ( '' !== $k && 1 === preg_match( '/^[a-z][a-z0-9\-_]{1,48}$/', $k ) && ! isset( self::$forbiddenTextAttrs[ $k ] ) && ! in_array( $k, $clean, true ) ) {
				$clean[] = $k;
			}
		}
		return $clean;
	}

	/**
	 * Resolve HTML attributes whose internal URLs should receive the active language prefix (`data-evot-url`,
	 * `data-evot-href`, plus `evot_url_attrs` filter).
	 *
	 * @return array<int,string>
	 */
	public static function urlAttrs(): array {
		$attrs = array( 'data-evot-url', 'data-evot-href' );
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'evot_url_attrs', $attrs );
			if ( is_array( $filtered ) ) {
				$attrs = $filtered;
			}
		}
		$clean = array();
		foreach ( $attrs as $a ) {
			$k = strtolower( trim( (string) $a ) );
			if ( '' !== $k && 1 === preg_match( '/^[a-z][a-z0-9\-_]{1,48}$/', $k ) && ! in_array( $k, array( 'href', 'action', 'src', 'srcset' ), true ) && ! in_array( $k, $clean, true ) ) {
				$clean[] = $k;
			}
		}
		return $clean;
	}

	/**
	 * Build regex matching whitelisted translatable attributes inside an HTML opening-tag attribute string.
	 *
	 * @param array<int,string> $attrs Attribute names.
	 */
	private static function buildAttrRegex( array $attrs ): string {
		if ( empty( $attrs ) ) {
			return '';
		}
		$quoted = array_map(
			static function ( string $a ): string {
				return preg_quote( $a, '#' );
			},
			$attrs
		);
		return '#(?<![a-z0-9\-_])(' . implode( '|', $quoted ) . ')\s*=\s*(["\'])(.*?)\2#is';
	}

	/**
	 * Whether a `<template>` opening tag explicitly opts into server-side semantic translation (`data-evot-translate="1"` or boolean `data-evot-translate`).
	 */
	private static function hasTranslateTemplateAttr( string $attrs ): bool {
		if ( false === stripos( $attrs, 'data-evot-translate' ) ) {
			return false;
		}
		if ( preg_match( '#(?<![a-z0-9\-_])data-evot-translate\s*=\s*(["\'])(.*?)\1#i', $attrs, $m ) ) {
			$val = strtolower( trim( $m[2] ) );
			return ! in_array( $val, array( '0', 'false', 'no', 'off' ), true );
		}
		return 1 === preg_match( '#(?<![a-z0-9\-_])data-evot-translate(?:\s|$|>)#i', $attrs );
	}

	/**
	 * Apply whitelisted text-attribute translation & internal URL-attribute prefixing to an opening-tag attribute string.
	 *
	 * @param string               $attrs     Raw HTML tag attribute string.
	 * @param string               $attrRegex Compiled regex from `buildAttrRegex()`.
	 * @param array<int,string>    $urlAttrs  Active URL attribute names.
	 * @param array<string,string> $map       Translation lookup map.
	 * @param callable             $lookup    Lookup closure.
	 * @param string               $lang      Target language code.
	 * @param string               $homeHost  Site home host.
	 * @param bool                 $skipText  Whether to skip translating text attrs (e.g. `data-no-translate`).
	 */
	private static function translateTagAttrs( string $attrs, string $attrRegex, array $urlAttrs, array $map, callable $lookup, string $lang, string $homeHost, bool $skipText = false ): string {
		if ( '' === $attrs || false === strpos( $attrs, '=' ) ) {
			return $attrs;
		}
		if ( ! empty( $urlAttrs ) && false === stripos( $attrs, 'data-evot-no-rewrite' ) ) {
			foreach ( $urlAttrs as $uAttr ) {
				if ( false !== stripos( $attrs, $uAttr ) ) {
					$attrs = self::rewriteLinkAttr( $attrs, $uAttr, $lang, $homeHost );
				}
			}
		}
		if ( ! $skipText && '' !== $attrRegex && ! empty( $map ) ) {
			$attrs = (string) preg_replace_callback(
				$attrRegex,
				static function ( array $am ) use ( $lookup ): string {
					$tr = $lookup( $am[3] );
					if ( null === $tr ) {
						return $am[0];
					}
					return $am[1] . '=' . $am[2] . esc_attr( $tr ) . $am[2];
				},
				$attrs
			);
		}
		return $attrs;
	}

	/**
	 * Locate the byte offset of the real `<body` opening tag while ignoring comments, `<script>`, and `<style>` blocks in `<head>`.
	 * Returns `-1` for HTML fragments without a `<body>` tag.
	 */
	private static function findBodyStartOffset( string $html ): int {
		if ( preg_match_all( '#<!--[\s\S]*?-->|<(script|style)\b[^>]*>[\s\S]*?</\1\s*>|<body\b#i', $html, $matches, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches[0] as $m ) {
				if ( 0 === stripos( $m[0], '<body' ) ) {
					return (int) $m[1];
				}
			}
		}
		return -1;
	}

	/**
	 * Extract inner HTML of `<body>...</body>` safely (ignoring `<body` strings inside `<head>` scripts/styles/comments).
	 */
	private static function extractBodyInnerHtml( string $html ): string {
		$bodyPos = self::findBodyStartOffset( $html );
		if ( $bodyPos < 0 ) {
			return $html;
		}
		$tail = substr( $html, $bodyPos );
		if ( preg_match( '#^<body\b[^>]*>([\s\S]*)</body>#i', $tail, $bm ) ) {
			return $bm[1];
		}
		if ( preg_match( '#^<body\b[^>]*>([\s\S]*)$#i', $tail, $bm2 ) ) {
			return $bm2[1];
		}
		return $tail;
	}

	/**
	 * HTML5 non-nestable elements that implicitly close themselves when another opening tag of the same name appears,
	 * plus block tags that implicitly close an open `<p>` element.
	 */
	private static function isImplicitlyClosedBy( string $openTag, string $nextTag ): bool {
		if ( '' === $openTag ) {
			return false;
		}
		if ( $openTag === $nextTag && in_array( $openTag, array( 'p', 'dt', 'dd', 'option', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ), true ) ) {
			return true;
		}
		if ( 'p' === $openTag && in_array(
			$nextTag,
			array(
				'address', 'article', 'aside', 'blockquote', 'details', 'div', 'dl', 'fieldset',
				'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
				'header', 'hgroup', 'hr', 'main', 'menu', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'ul',
			),
			true
		) ) {
			return true;
		}
		return false;
	}

	/**
	 * Temporarily mask protected subtrees (`data-no-translate`, `.notranslate`, `.evot-switcher`, `<pre>`, `<code>`,
	 * `<svg>`, `<math>`, `<textarea>`, `<noscript>`, and non-opted-in `<template>`) so compound block regex passes
	 * never extract or rewrite markup inside protected containers.
	 *
	 * @param string               $html         Body HTML fragment.
	 * @param string               $nonce        Unique placeholder nonce.
	 * @param array<string,string> $placeholders Output map `[placeholder => original HTML]`.
	 */
	private static function maskProtectedContainers( string $html, string $nonce, array &$placeholders ): string {
		if ( '' === $html || false === strpos( $html, '<' ) ) {
			return $html;
		}
		$tokens   = preg_split( '/(<!--[\s\S]*?-->|<[^>]+>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out      = array();
		$protTag  = '';
		$protDep  = 0;
		$protBuf  = '';
		$protSkip = false;

		foreach ( (array) $tokens as $tok ) {
			if ( '' === $tok ) {
				continue;
			}
			if ( '' !== $protTag ) {
				if ( '<' === $tok[0] && 0 !== strpos( $tok, '<!--' ) && 0 !== strpos( $tok, '<!' ) && 0 !== strpos( $tok, '</' ) ) {
					if ( ! $protSkip && preg_match( '#^<\s*([a-zA-Z0-9:-]+)(.*?)(/?)>$#s', $tok, $omCheck ) ) {
						$nextName = strtolower( $omCheck[1] );
						if ( self::isImplicitlyClosedBy( $protTag, $nextName ) ) {
							$key                  = '<!--evot_prot_' . $nonce . '_' . count( $placeholders ) . '-->';
							$placeholders[ $key ] = $protBuf;
							$out[]                = $key;
							$protTag              = '';
							$protDep              = 0;
							$protBuf              = '';
							$protSkip             = false;
							// Fall through to process `$tok` normally below.
						}
					}
				}
			}
			if ( '' !== $protTag ) {
				$protBuf .= $tok;
				if ( '<' === $tok[0] && 0 !== strpos( $tok, '<!--' ) && 0 !== strpos( $tok, '<!' ) ) {
					if ( preg_match( '#^</\s*([a-zA-Z0-9:-]+)#', $tok, $cm ) ) {
						if ( strtolower( $cm[1] ) === $protTag ) {
							--$protDep;
							if ( $protDep <= 0 ) {
								$key                  = '<!--evot_prot_' . $nonce . '_' . count( $placeholders ) . '-->';
								$placeholders[ $key ] = $protBuf;
								$out[]                = $key;
								$protTag              = '';
								$protDep              = 0;
								$protBuf              = '';
								$protSkip             = false;
							}
						}
					} elseif ( preg_match( '#^<\s*([a-zA-Z0-9:-]+)(.*?)(/?)>$#s', $tok, $om ) ) {
						$tName       = strtolower( $om[1] );
						$selfClosing = ( '/' === $om[3] ) || isset( self::$voidTags[ $tName ] );
						if ( ! $selfClosing && $tName === $protTag ) {
							++$protDep;
						}
					}
				}
				continue;
			}

			if ( '<' === $tok[0] && 0 !== strpos( $tok, '<!--' ) && 0 !== strpos( $tok, '<!' ) && 0 !== strpos( $tok, '</' ) ) {
				if ( preg_match( '#^<\s*([a-zA-Z0-9:-]+)(.*?)(/?)>$#s', $tok, $om ) ) {
					$tName       = strtolower( $om[1] );
					$attrs       = $om[2];
					$selfClosing = ( '/' === $om[3] ) || isset( self::$voidTags[ $tName ] );
					if ( ! $selfClosing ) {
						$isSkip    = isset( self::$skipTags[ $tName ] ) && ! ( 'template' === $tName && self::hasTranslateTemplateAttr( $attrs ) );
						$isNoTrans = self::hasNoTranslateAttr( $attrs );
						if ( $isSkip || $isNoTrans ) {
							$protTag  = $tName;
							$protDep  = 1;
							$protBuf  = $tok;
							$protSkip = $isSkip;
							continue;
						}
					}
				}
			}
			$out[] = $tok;
		}

		if ( '' !== $protBuf ) {
			$key                  = '<!--evot_prot_' . $nonce . '_' . count( $placeholders ) . '-->';
			$placeholders[ $key ] = $protBuf;
			$out[]                = $key;
		}

		return implode( '', $out );
	}

	/**
	 * Read-only heuristic scanner for UpgradeAuditor Class-B hints: detects non-whitelisted `data-*` attributes
	 * carrying apparent natural-language English prose (>= 3 words, non-URL, non-JSON, non-code) without modifying DOM.
	 *
	 * v1.4.2 false-positive elimination:
	 *  - Built-in technical ignore list (`data-ari-sizes`, `data-sizes`, `data-search`, `data-filter`, `data-keywords`,
	 *    `data-item-title`, plus prefix ignores `data-select-*` & `data-prefill-*`) and admin-saved `ignored_data_attrs`.
	 *  - Optional target-language secondary verification (`$translatedHtml`): if a candidate attribute's English value
	 *    is absent from the target-language rendered HTML (meaning theme/plugin already localized it, e.g. `data-sw-name`),
	 *    it is treated as localized and NOT reported.
	 *
	 * @param string $html           Rendered source HTML.
	 * @param int    $max            Maximum distinct findings to return per page.
	 * @param string $translatedHtml Optional rendered target-language HTML for secondary localization verification.
	 * @return array<int,array{attr:string,sample:string}>
	 */
	public static function detectSuspiciousDataAttrs( string $html, int $max = 15, string $translatedHtml = '' ): array {
		if ( '' === trim( $html ) ) {
			return array();
		}
		$bodyHtml = self::extractBodyInnerHtml( $html );
		$bodyHtml = (string) preg_replace( '#<!--[\s\S]*?-->|<(script|style)\b[^>]*>[\s\S]*?</\1\s*>#i', '', $bodyHtml );

		$handled = array_flip( array_merge( self::translatableAttrs(), self::urlAttrs() ) );
		$ignore  = array(
			'data-id' => true, 'data-slug' => true, 'data-sku' => true, 'data-json' => true,
			'data-config' => true, 'data-options' => true, 'data-settings' => true, 'data-src' => true,
			'data-srcset' => true, 'data-bg' => true, 'data-lazy-src' => true, 'data-sizes' => true,
			'data-ari-sizes' => true, 'data-search' => true, 'data-filter' => true, 'data-keywords' => true,
			'data-item-title' => true,
			'data-class' => true, 'data-style' => true, 'data-target' => true, 'data-toggle' => true,
			'data-action' => true, 'data-nonce' => true, 'data-url' => true, 'data-href' => true,
			'data-no-translate' => true, 'data-evot-translate' => true, 'data-evot-no-rewrite' => true,
			'data-ec-keep' => true, 'data-ec-live' => true, 'data-elementor-settings' => true,
			'data-widget_type' => true, 'data-element_type' => true,
		);
		foreach ( (array) Options::get( 'ignored_data_attrs', array() ) as $uIgn ) {
			$uKey = strtolower( trim( (string) $uIgn ) );
			if ( '' !== $uKey ) {
				$ignore[ $uKey ] = true;
			}
		}

		// Optional target-language attribute value index for secondary false-positive verification.
		$trAttrVals = array();
		$hasTrCheck = ( '' !== trim( $translatedHtml ) );
		if ( $hasTrCheck ) {
			$trBody = self::extractBodyInnerHtml( $translatedHtml );
			$trBody = (string) preg_replace( '#<!--[\s\S]*?-->|<(script|style)\b[^>]*>[\s\S]*?</\1\s*>#i', '', $trBody );
			if ( preg_match_all( '#(?<![a-z0-9\-_])(data-[a-z0-9\-_]{2,40})\s*=\s*(["\'])([^"\']{1,600})\2#i', $trBody, $tMatches, PREG_SET_ORDER ) ) {
				foreach ( $tMatches as $tm ) {
					$tAttr = strtolower( $tm[1] );
					$tVal  = trim( html_entity_decode( $tm[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					if ( '' !== $tVal ) {
						$trAttrVals[ $tAttr ][ $tVal ] = true;
					}
				}
			}
		}

		$found = array();
		$seen  = array();
		if ( preg_match_all( '#(?<![a-z0-9\-_])(data-[a-z0-9\-_]{2,40})\s*=\s*(["\'])([^"\']{12,500})\2#i', $bodyHtml, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$attr = strtolower( $m[1] );
				if (
					isset( $handled[ $attr ] )
					|| isset( $ignore[ $attr ] )
					|| 0 === strpos( $attr, 'data-evot-' )
					|| 0 === strpos( $attr, 'data-select-' )
					|| 0 === strpos( $attr, 'data-prefill-' )
				) {
					continue;
				}
				$val = trim( html_entity_decode( $m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				if ( '' === $val || in_array( $val[0], array( '{', '[', '<', '#', '/' ), true ) ) {
					continue;
				}
				if ( preg_match( '#^(https?://|mailto:|tel:|data:|javascript:)#i', $val ) ) {
					continue;
				}
				if ( false !== strpos( $val, '::' ) || false !== strpos( $val, '=>' ) || 1 === preg_match( '/[{}();=]{2,}/', $val ) ) {
					continue;
				}
				if ( 1 === preg_match( '/(?:max|min)-width\s*:.*?(?:vw|px)\b/i', $val ) ) {
					continue;
				}
				$words = array();
				if ( preg_match_all( '/\b[A-Za-z]{2,}\b/', $val, $wm ) ) {
					$words = $wm[0];
				}
				if ( count( $words ) < 3 || false === strpos( $val, ' ' ) ) {
					continue;
				}
				// Secondary check: if target-language HTML renders this same attribute with a DIFFERENT (localized) value
				// and no longer contains the English value, skip it (already localized by theme/plugin, e.g. `data-sw-name`).
				if ( $hasTrCheck && isset( $trAttrVals[ $attr ] ) && ! isset( $trAttrVals[ $attr ][ $val ] ) ) {
					continue;
				}
				$sig = $attr . '|' . sha1( $val );
				if ( isset( $seen[ $sig ] ) ) {
					continue;
				}
				$seen[ $sig ] = true;
				$found[]      = array(
					'attr'   => $attr,
					'sample' => mb_substr( $val, 0, 120, 'UTF-8' ),
				);
				if ( count( $found ) >= $max ) {
					break;
				}
			}
		}
		return $found;
	}

	/**
	 * Extract a complete Page Semantic Bundle from a live post/page (or raw HTML).
	 *
	 * v1.4.4 reliability & read-only guarantees:
	 *  - Exposes explicit `fetch_ok`, `fetch_source` (`raw_html`|`loopback`|`public`|`local_fallback`|`failed`),
	 *    `fetch_http_code`, `fetch_error`, and `coverage_written` on both bundle and per-language status.
	 *  - When `total === 0` (fetch failed), `coverage_pct` is `null` (NEVER fabricated `0`), `stale = true`,
	 *    and `indexable` reflects the existing stored coverage gate rather than falsely flipping a live page.
	 *  - Respects `$write_coverage = false` for read-only callers (e.g. default `GET /batches` & `GET /inspector`).
	 *  - Guards against partial/fallback coverage downgrades: never overwrites `coverage.php` from a `local_fallback`
	 *    or when extracted segment count drops > 50% below previously recorded `_evot_last_total_segments` (unless
	 *    explicit `raw_html` is supplied).
	 *
	 * @param int                 $post_id        Post ID (0 for homepage/url).
	 * @param string              $url            Optional explicit source URL.
	 * @param array<int,string>   $langs          Target languages to check dirty status against.
	 * @param string              $raw_html       Optional pre-supplied HTML (for unit tests / CLI / external push/recheck).
	 * @param bool                $write_coverage Whether to persist recalculated coverage into `coverage.php` (default true for backward compatibility; read-only REST endpoints pass false).
	 * @param array<string,mixed> $options        Optional controls: `force` (bool), `fetch_source` (string), `fetch_ok` (bool), `fetch_http_code` (int), `fetch_error` (string), `update_baseline` (bool), `return_html` (bool).
	 * @return array<string,mixed>
	 */
	public static function extractBundle( int $post_id = 0, string $url = '', array $langs = array(), string $raw_html = '', bool $write_coverage = true, array $options = array() ): array {
		$langs = $langs ? $langs : Options::targetLangs();
		if ( 0 === $post_id && '' === $url ) {
			$frontId = (int) get_option( 'page_on_front' );
			if ( $frontId > 0 ) {
				$post_id = $frontId;
			}
		}
		if ( '' === $url ) {
			$url = $post_id > 0 ? (string) get_permalink( $post_id ) : home_url( '/' );
		}
		$srcUrl = Router::urlForLang( $url, Router::sourceLang() );

		$fetchOk       = false;
		$fetchSource   = 'failed';
		$fetchHttpCode = 0;
		$fetchError    = '';

		if ( '' !== $raw_html ) {
			$html          = $raw_html;
			$fetchOk       = array_key_exists( 'fetch_ok', $options ) ? (bool) $options['fetch_ok'] : true;
			$fetchSource   = ! empty( $options['fetch_source'] ) ? (string) $options['fetch_source'] : 'raw_html';
			$fetchHttpCode = isset( $options['fetch_http_code'] ) ? (int) $options['fetch_http_code'] : ( 'raw_html' === $fetchSource ? 0 : 200 );
			$fetchError    = isset( $options['fetch_error'] ) ? (string) $options['fetch_error'] : '';
		} elseif ( ! empty( $options['fetch_source'] ) ) {
			$html          = '';
			$fetchOk       = false;
			$fetchSource   = (string) $options['fetch_source'];
			$fetchHttpCode = isset( $options['fetch_http_code'] ) ? (int) $options['fetch_http_code'] : 0;
			$fetchError    = isset( $options['fetch_error'] ) ? (string) $options['fetch_error'] : '';
		} else {
			$fetchRes      = self::fetchSourceHtmlDetailed( $srcUrl, $post_id );
			$html          = (string) ( $fetchRes['html'] ?? '' );
			$fetchOk       = ! empty( $fetchRes['ok'] );
			$fetchSource   = (string) ( $fetchRes['source'] ?? 'failed' );
			$fetchHttpCode = (int) ( $fetchRes['http_code'] ?? 0 );
			$fetchError    = (string) ( $fetchRes['error'] ?? '' );
		}

		if ( '' === $html && $post_id > 0 ) {
			$post = get_post( $post_id );
			if ( $post ) {
				$localFallback = self::buildLocalPostHtml( $post );
				if ( '' !== trim( $localFallback ) ) {
					$html        = $localFallback;
					$fetchOk     = false; // Explicit degraded fallback (Elementor/template HTML was unreachable).
					$fetchSource = 'local_fallback';
				}
			}
		}

		$segments = self::scanHtmlSegments( $html );
		// v1.4.0/v1.4.4/v1.5.3: Merge registered 0-SQL JS dictionary strings (`ctx = 'js_ui'`) ONLY when HTML fetch succeeded
		// AND the bundle targets the homepage (or caller explicitly sets `$options['include_js'] = true`), so archive URLs
		// extracted with `post_id = 0` are never polluted with site-wide `js_ui` strings.
		$frontId          = (int) get_option( 'page_on_front' );
		$isHomepageBundle = ( ( $frontId > 0 && $post_id === $frontId )
			|| ( 0 === $post_id && ( '' === trim( $url ) || rtrim( $srcUrl, '/' ) === rtrim( (string) home_url( '/' ), '/' ) ) ) );
		$includeJs        = array_key_exists( 'include_js', $options ) ? (bool) $options['include_js'] : $isHomepageBundle;
		if ( $fetchOk && '' !== trim( $html ) && $includeJs && class_exists( __NAMESPACE__ . '\\FormBridge' ) ) {
			foreach ( FormBridge::allRegisteredStrings() as $jsStr ) {
				$norm = BundleStore::normalize( $jsStr );
				if ( '' === $norm || Glossary::isNonTranslatableToken( $norm ) ) {
					continue;
				}
				$jh = sha1( $norm );
				if ( ! isset( $segments[ $jh ] ) ) {
					$segments[ $jh ] = array(
						'seg_hash'    => $jh,
						'ctx'         => 'js_ui',
						'source'      => $norm,
						'leaf_hashes' => array(),
					);
				}
			}
		}
		$mediaAssets = self::scanHtmlMedia( $html );
		$gate        = (int) Options::get( 'indexation_gate_pct', 95 );
		$total       = count( $segments );

		// Guard against partial/degraded fetches downgrading persisted coverage.php:
		// Never persist coverage from `local_fallback`, nor when a network fetch unexpectedly drops > 50% vs prior baseline
		// (unless caller explicitly sets `force = true` after an intentional page trim).
		$forceUpdate    = ! empty( $options['force'] );
		$updateBaseline = ! array_key_exists( 'update_baseline', $options ) || ! empty( $options['update_baseline'] );
		$prevTotal      = ( $post_id > 0 && function_exists( 'get_post_meta' ) ) ? (int) get_post_meta( $post_id, '_evot_last_total_segments', true ) : 0;
		$suspiciousDrop = (
			! $forceUpdate
			&& $total > 0
			&& 'raw_html' !== $fetchSource
			&& $prevTotal >= 10
			&& $total < (int) floor( $prevTotal * 0.5 )
		);
		$effectiveFetchOk = ( $fetchOk && $total > 0 && ! $suspiciousDrop );
		$canWriteCoverage = ( $write_coverage && $effectiveFetchOk );
		if ( $suspiciousDrop && '' === $fetchError ) {
			$fetchError = sprintf( 'Suspicious segment count drop (%d < 50%% of baseline %d); coverage preserved.', $total, $prevTotal );
			if ( function_exists( 'error_log' ) ) {
				@error_log( '[EvolutionTranslate] ' . $fetchError . ' post_id=' . $post_id . ' source=' . $fetchSource ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
		if ( $canWriteCoverage && $updateBaseline && $post_id > 0 && function_exists( 'update_post_meta' ) ) {
			update_post_meta( $post_id, '_evot_last_total_segments', $total );
		}

		// v1.5.0 (C6): Persist a compact `[seg_hash => [ctx, source(, leaf_hashes)]]` segment index for full rendered pages so
		// `/work/submit` + compact `/push` can resolve short ids and recompute coverage WITHOUT refetching the page.
		// Only genuine full-page fetches (loopback/public) write it by default; local post_content HTML never overwrites it
		// unless the caller explicitly opts in via `store_index => true` (e.g. scheduled pre-translation).
		$storeIndex = array_key_exists( 'store_index', $options )
			? ! empty( $options['store_index'] )
			: in_array( $fetchSource, array( 'loopback', 'public' ), true );
		if ( $storeIndex && $effectiveFetchOk && $post_id > 0 ) {
			self::storeSegIndex( $post_id, $segments, $fetchSource, $updateBaseline );
		}

		$langStatus = array();
		foreach ( $langs as $l ) {
			$map       = BundleStore::loadRenderMap( $l, $post_id );
			$storedPct = BundleStore::getCoverage( $l, $post_id );
			$dirty     = array();
			$done      = 0;
			foreach ( $segments as $hash => $seg ) {
				if ( isset( $map[ $hash ] ) && '' !== trim( $map[ $hash ] ) ) {
					++$done;
				} elseif ( ! empty( $seg['leaf_hashes'] ) && self::areAllLeavesTranslated( $seg['leaf_hashes'], $map ) ) {
					// Legacy TRP imported leaf-node translations cover 100% of this compound block!
					++$done;
				} else {
					$dirty[] = $hash;
				}
			}

			if ( $total > 0 ) {
				$pct = round( ( $done / $total ) * 100, 1 );
				if ( $canWriteCoverage ) {
					BundleStore::updateCoverage( $l, $post_id, $pct );
					$storedPct = $pct;
				}
				$stale     = ( ! $effectiveFetchOk );
				$indexable = $canWriteCoverage
					? ( $gate <= 0 || $pct >= (float) $gate )
					: ( $stale ? BundleStore::isIndexable( $l, $post_id ) : ( $gate <= 0 || $pct >= (float) $gate ) );
			} else {
				// Fetch yielded 0 segments: NEVER fabricate 0% coverage; return null + stale=true and keep stored gate truth.
				$pct       = null;
				$stale     = true;
				$indexable = BundleStore::isIndexable( $l, $post_id );
			}

			$langStatus[ $l ] = array(
				'total'               => $total,
				'total_segments'      => $total,
				'translated'          => $done,
				'translated_segments' => $done,
				'dirty_count'         => count( $dirty ),
				'coverage_pct'        => $pct,
				'stored_coverage_pct' => $storedPct,
				'indexable'           => $indexable,
				'fetch_ok'            => $effectiveFetchOk,
				'fetch_source'        => $fetchSource,
				'stale'               => $stale,
				'dirty_hashes'        => $dirty,
			);
		}

		// Compute cross-language dirty union & per-language missing map so `lang=all` pulls never drop tail segments (v1.4.2).
		$unionMap      = array();
		$missingByLang = array();
		foreach ( $langStatus as $lc => $st ) {
			$dh                   = (array) ( $st['dirty_hashes'] ?? array() );
			$missingByLang[ $lc ] = $dh;
			foreach ( $dh as $h ) {
				$unionMap[ $h ] = true;
			}
		}

		// Clean internal `leaf_hashes` helper field from external output list while keeping seg_hash/ctx/source.
		$cleanSegments = array();
		foreach ( $segments as $seg ) {
			$cleanSegments[] = array(
				'seg_hash' => $seg['seg_hash'],
				'ctx'      => $seg['ctx'],
				'track'    => in_array( $seg['ctx'], array( 'title', 'meta_desc', 'jsonld' ), true ) ? 'transcreation' : 'semantic',
				'source'   => $seg['source'],
			);
		}

		$result = array(
			'post_id'             => $post_id,
			'source_url'          => $srcUrl,
			'source_lang'         => Router::sourceLang(),
			'indexation_gate_pct' => $gate,
			'brand_context'       => (string) Options::get( 'brand_context', '' ),
			'protected'           => Glossary::protectedTerms(),
			'fetch_ok'            => $effectiveFetchOk,
			'fetch_source'        => $fetchSource,
			'fetch_http_code'     => $fetchHttpCode,
			'fetch_error'         => $fetchError,
			'suspicious_drop'     => $suspiciousDrop,
			'coverage_written'    => $canWriteCoverage,
			'segment_count'       => count( $cleanSegments ),
			'segments'            => $cleanSegments,
			'media_assets'        => $mediaAssets,
			'lang_status'         => $langStatus,
			'dirty_hashes_union'  => array_keys( $unionMap ),
			'missing_by_lang'     => $missingByLang,
		);
		if ( ! empty( $options['return_html'] ) ) {
			$result['raw_html'] = $html;
		}
		return $result;
	}

	/**
	 * Build the compact segment index `[seg_hash => [ctx, source]]` (third element = leaf hashes when present).
	 *
	 * @param array<string,array<string,mixed>> $segments Output of `scanHtmlSegments()` (+ merged js_ui strings).
	 * @return array<string,array<int,mixed>>
	 */
	public static function buildSegIndex( array $segments ): array {
		$index = array();
		foreach ( $segments as $hash => $seg ) {
			if ( ! is_array( $seg ) ) {
				continue;
			}
			$h = (string) ( $seg['seg_hash'] ?? $hash );
			if ( 1 !== preg_match( '/^[a-f0-9]{40}$/', $h ) ) {
				continue;
			}
			$row = array( (string) ( $seg['ctx'] ?? 'body' ), (string) ( $seg['source'] ?? '' ) );
			if ( ! empty( $seg['leaf_hashes'] ) && is_array( $seg['leaf_hashes'] ) ) {
				$row[] = array_values( $seg['leaf_hashes'] );
			}
			$index[ $h ] = $row;
		}
		return $index;
	}

	/**
	 * Persist `_evot_seg_index` (+ `_evot_seg_index_at` freshness stamp and `_evot_seg_index_source`) only when changed.
	 * Also persists `_evot_last_total_segments` baseline for verified full-page (`loopback` / `public`) renders so
	 * Mode A `/work` + `/work/submit` pages always gain suspicious-drop protection.
	 *
	 * @param int                               $post_id        Post ID (> 0).
	 * @param array<string,array<string,mixed>> $segments       Extracted segments.
	 * @param string                            $source         Fetch source (`loopback`, `public`, `raw_html`, `local_scheduled`, etc.).
	 * @param bool                              $updateBaseline Whether to update `_evot_last_total_segments` baseline.
	 * @return bool True when meta was (re)written.
	 */
	public static function storeSegIndex( int $post_id, array $segments, string $source = '', bool $updateBaseline = true ): bool {
		if ( $post_id <= 0 || ! function_exists( 'update_post_meta' ) ) {
			return false;
		}
		$index = self::buildSegIndex( $segments );
		if ( empty( $index ) ) {
			return false;
		}
		$now = function_exists( 'current_time' ) ? (string) current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );
		$old = function_exists( 'get_post_meta' ) ? get_post_meta( $post_id, '_evot_seg_index', true ) : '';
		// Always refresh the freshness stamp and source (cheap scalars) so `/work` knows the index reflects the latest render.
		update_post_meta( $post_id, '_evot_seg_index_at', $now );
		if ( '' !== $source ) {
			update_post_meta( $post_id, '_evot_seg_index_source', $source );
			if ( $updateBaseline && ! self::isPartialIndexSource( $source ) && 'raw_html' !== $source ) {
				update_post_meta( $post_id, '_evot_last_total_segments', count( $index ) );
			}
		}
		if ( is_array( $old ) && $old === $index ) {
			return false;
		}
		update_post_meta( $post_id, '_evot_seg_index', $index );
		return true;
	}

	/**
	 * Load the stored segment index source (`loopback` | `public` | `raw_html` | `local_scheduled` | `local_fallback` | '').
	 */
	public static function loadSegIndexSource( int $post_id ): string {
		if ( 0 === $post_id ) {
			$post_id = (int) get_option( 'page_on_front', 0 );
		}
		if ( $post_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return '';
		}
		return (string) get_post_meta( $post_id, '_evot_seg_index_source', true );
	}

	/**
	 * Whether a segment index source represents partial/local HTML that MUST NOT be used to write `coverage.php`
	 * or satisfy full-page checks for published posts.
	 */
	public static function isPartialIndexSource( string $source ): bool {
		return in_array( $source, array( 'local_scheduled', 'local_fallback' ), true );
	}

	/**
	 * Load the stored compact segment index for a post (front-page alias aware). Empty array when never indexed.
	 *
	 * @return array<string,array<int,mixed>>
	 */
	public static function loadSegIndex( int $post_id ): array {
		if ( 0 === $post_id ) {
			$post_id = (int) get_option( 'page_on_front', 0 );
		}
		if ( $post_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return array();
		}
		$idx = get_post_meta( $post_id, '_evot_seg_index', true );
		return is_array( $idx ) ? $idx : array();
	}

	/**
	 * Per-language dirty hash lists computed purely from the stored index + compiled render maps (0 HTTP, 0 DOM scan).
	 *
	 * @param int               $post_id Post ID.
	 * @param array<int,string> $langs   Target languages.
	 * @return array{total:int,dirty:array<string,array<int,string>>,translated:array<string,int>}|null Null when no index.
	 */
	public static function dirtyFromIndex( int $post_id, array $langs ): ?array {
		$index = self::loadSegIndex( $post_id );
		if ( empty( $index ) ) {
			return null;
		}
		$dirty = array();
		$done  = array();
		foreach ( $langs as $lang ) {
			$lang           = (string) $lang;
			$map            = BundleStore::loadRenderMap( $lang, $post_id );
			$dirty[ $lang ] = array();
			$done[ $lang ]  = 0;
			foreach ( $index as $hash => $row ) {
				$hash = (string) $hash;
				if ( isset( $map[ $hash ] ) && '' !== trim( (string) $map[ $hash ] ) ) {
					++$done[ $lang ];
				} elseif ( ! empty( $row[2] ) && is_array( $row[2] ) && self::areAllLeavesTranslated( $row[2], $map ) ) {
					++$done[ $lang ];
				} else {
					$dirty[ $lang ][] = $hash;
				}
			}
		}
		return array(
			'total'      => count( $index ),
			'dirty'      => $dirty,
			'translated' => $done,
		);
	}

	/**
	 * C6: Coverage for `(post_id, lang)` computed from `_evot_seg_index` without refetching the page.
	 *
	 * @return array{total:int,translated:int,pct:float,dirty:int}|null Null when the post was never indexed.
	 */
	public static function coverageFromIndex( int $post_id, string $lang ): ?array {
		$lang = sanitize_key( $lang );
		$res  = self::dirtyFromIndex( $post_id, array( $lang ) );
		if ( null === $res || $res['total'] <= 0 ) {
			return null;
		}
		$total = (int) $res['total'];
		$done  = (int) ( $res['translated'][ $lang ] ?? 0 );
		return array(
			'total'      => $total,
			'translated' => $done,
			'pct'        => round( ( $done / $total ) * 100, 1 ),
			'dirty'      => max( 0, $total - $done ),
		);
	}

	/**
	 * Recompute coverage from the stored index and persist it into `coverage.php` (no refetch).
	 *
	 * @param int               $post_id Post ID.
	 * @param array<int,string> $langs   Languages (empty = all target languages).
	 * @return array<string,array{total:int,translated:int,pct:float,dirty:int}> Per-language results (langs without index omitted).
	 */
	public static function updateCoverageFromIndex( int $post_id, array $langs = array() ): array {
		$langs = $langs ? $langs : Options::targetLangs();
		$out   = array();
		if ( 0 === $post_id ) {
			$post_id = (int) get_option( 'page_on_front', 0 );
		}
		if ( $post_id <= 0 || self::isPartialIndexSource( self::loadSegIndexSource( $post_id ) ) ) {
			return $out;
		}
		foreach ( $langs as $lang ) {
			$cov = self::coverageFromIndex( $post_id, (string) $lang );
			if ( null === $cov ) {
				continue;
			}
			BundleStore::updateCoverage( (string) $lang, $post_id, (float) $cov['pct'] );
			$out[ (string) $lang ] = $cov;
		}
		return $out;
	}

	/**
	 * Check if every leaf fragment of a compound block already exists in `$map` (smooth TRP fallback).
	 *
	 * @param array<int,string>    $leafHashes Leaf SHA-1 list.
	 * @param array<string,string> $map        Loaded render dictionary.
	 */
	private static function areAllLeavesTranslated( array $leafHashes, array $map ): bool {
		if ( empty( $leafHashes ) ) {
			return false;
		}
		foreach ( $leafHashes as $lh ) {
			if ( ! isset( $map[ $lh ] ) || '' === trim( $map[ $lh ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Detect whether the live theme template suppresses the WordPress `post_title` heading
	 * (e.g. GeneratePress Disable Content Title, Astra/Kadence/Neve title toggles, or an explicit `<h1>` in body).
	 */
	private static function isPostTitleHidden( int $postId, string $renderedBody ): bool {
		if ( preg_match( '#<h1\b#i', $renderedBody ) ) {
			return true;
		}
		if ( $postId <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return false;
		}
		$gp = get_post_meta( $postId, '_generate-disable-headline', true );
		if ( ! empty( $gp ) && 'false' !== strtolower( (string) $gp ) ) {
			return true;
		}
		if ( 'disabled' === strtolower( (string) get_post_meta( $postId, 'site-post-title', true ) ) ) {
			return true;
		}
		if ( 'hide' === strtolower( (string) get_post_meta( $postId, '_kad_post_title', true ) ) ) {
			return true;
		}
		if ( 'on' === strtolower( (string) get_post_meta( $postId, 'neve_meta_disable_title', true ) ) ) {
			return true;
		}
		$generic = get_post_meta( $postId, 'hide_page_title', true );
		if ( ! empty( $generic ) && 'false' !== strtolower( (string) $generic ) ) {
			return true;
		}
		$elSettings = get_post_meta( $postId, '_elementor_page_settings', true );
		if ( is_array( $elSettings ) && isset( $elSettings['hide_title'] ) && 'yes' === strtolower( (string) $elSettings['hide_title'] ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Build lightweight local HTML directly from a WP_Post object (zero HTTP loopback, < 5ms).
	 *
	 * Returns empty string for custom PHP template pages or empty/shortcode-only `post_content`
	 * so local recalculation never overwrites real live-template coverage with false `0%` or `100%`.
	 *
	 * @param object $post WordPress post object (`WP_Post` or stdClass in unit tests).
	 */
	public static function buildLocalPostHtml( $post ): string {
		if ( ! is_object( $post ) ) {
			return '';
		}
		$postId  = isset( $post->ID ) ? (int) $post->ID : 0;
		$rmTitle = '';
		$rmDesc  = '';
		if ( $postId > 0 && function_exists( 'get_post_meta' ) ) {
			foreach ( array( 'rank_math_title', '_yoast_wpseo_title', '_aioseo_title' ) as $tKey ) {
				$cand = trim( (string) get_post_meta( $postId, $tKey, true ) );
				if ( '' !== $cand && ! preg_match( '/(?:%%?[a-z0-9_]+%%?|#[a-z0-9_]+)/i', $cand ) ) {
					$rmTitle = $cand;
					break;
				}
			}
			foreach ( array( 'rank_math_description', '_yoast_wpseo_metadesc', '_aioseo_description' ) as $dKey ) {
				$cand = trim( (string) get_post_meta( $postId, $dKey, true ) );
				if ( '' !== $cand && ! preg_match( '/(?:%%?[a-z0-9_]+%%?|#[a-z0-9_]+)/i', $cand ) ) {
					$rmDesc = $cand;
					break;
				}
			}
		}

		$pTitle = isset( $post->post_title ) ? trim( (string) $post->post_title ) : '';
		$pBody  = isset( $post->post_content ) ? (string) $post->post_content : '';
		$body   = $pBody;

		// Render Gutenberg blocks / classic paragraphs inside an isolated output buffer so save_post
		// never leaks into REST JSON, never mutates global $post, and never crashes on faulty dynamic blocks.
		if ( '' !== trim( $body ) ) {
			$obLevel         = ob_get_level();
			$hadGlobalPost   = array_key_exists( 'post', $GLOBALS );
			$savedGlobalPost = $hadGlobalPost ? $GLOBALS['post'] : null;
			ob_start();
			try {
				if ( function_exists( 'strip_shortcodes' ) ) {
					$body = (string) strip_shortcodes( $body );
				}
				$hasBlocks = function_exists( 'has_blocks' ) && has_blocks( $body );
				if ( $hasBlocks && function_exists( 'do_blocks' ) ) {
					$body = (string) do_blocks( $body );
				}
				if ( function_exists( 'strip_shortcodes' ) ) {
					$body = (string) strip_shortcodes( $body );
				}
				if ( ! $hasBlocks && function_exists( 'wpautop' ) ) {
					$body = (string) wpautop( $body );
				}
			} catch ( \Throwable $e ) {
				$body = function_exists( 'strip_shortcodes' ) ? (string) strip_shortcodes( $pBody ) : $pBody;
			} finally {
				while ( ob_get_level() > $obLevel ) {
					ob_end_clean();
				}
				if ( $hadGlobalPost ) {
					$GLOBALS['post'] = $savedGlobalPost;
				} else {
					unset( $GLOBALS['post'] );
				}
			}
		}

		// Bail out cleanly for custom PHP template pages or empty/SKU-only bodies so real coverage is never clobbered.
		$bodySegments = self::scanHtmlSegments( $body );
		if ( empty( $bodySegments ) ) {
			return '';
		}

		$headHtml = ( '' !== $rmTitle ? '<title>' . esc_html( $rmTitle ) . '</title>' : '' )
			. ( '' !== $rmDesc ? '<meta name="description" content="' . esc_attr( $rmDesc ) . '">' : '' );
		$h1Html   = ( '' !== $pTitle && ! self::isPostTitleHidden( $postId, $body ) )
			? '<h1>' . esc_html( $pTitle ) . '</h1>'
			: '';

		return '<!doctype html><html><head>' . $headHtml . '</head><body>' . $h1Html . $body . '</body></html>';
	}

	/**
	 * Recalculate real post coverage locally on save/update (zero network latency) and persist into `coverage.php`.
	 * Ensures heavily edited pages immediately drop back behind the 95% Indexation Gate while minor edits
	 * keeping >= 95% stay indexed without false-positive de-indexation.
	 *
	 * @param object            $post  WP_Post object.
	 * @param array<int,string> $langs Target languages (empty = all configured target languages).
	 * @return array<string,array<string,mixed>> Per-language coverage status map.
	 */
	public static function recalcPostCoverageLocal( $post, array $langs = array() ): array {
		if ( ! is_object( $post ) || empty( $post->ID ) ) {
			return array();
		}
		$postId = (int) $post->ID;
		$langs  = $langs ? $langs : Options::targetLangs();
		if ( empty( $langs ) ) {
			return array();
		}
		// Never overwrite Elementor builder pages with partial post_content HTML.
		if ( function_exists( 'get_post_meta' ) && 'builder' === strtolower( (string) get_post_meta( $postId, '_elementor_edit_mode', true ) ) ) {
			return array();
		}
		$localHtml = self::buildLocalPostHtml( $post );
		if ( '' === trim( $localHtml ) ) {
			return array();
		}
		$localTotal = count( self::scanHtmlSegments( $localHtml ) );
		if ( $localTotal <= 0 ) {
			return array();
		}
		// Never overwrite coverage or falsely mark languages clean when a full-page rendered baseline is substantially larger than local post_content.
		$prevTotal = function_exists( 'get_post_meta' ) ? (int) get_post_meta( $postId, '_evot_last_total_segments', true ) : 0;
		if ( $prevTotal >= 10 && $prevTotal > (int) ceil( $localTotal * 1.5 ) ) {
			return array();
		}
		$bundle = self::extractBundle( $postId, '', $langs, $localHtml, true, array( 'update_baseline' => false ) );
		return isset( $bundle['lang_status'] ) && is_array( $bundle['lang_status'] ) ? $bundle['lang_status'] : array();
	}

	/**
	 * Verify that `$url` strictly belongs to this WordPress site's own host and uses HTTP/HTTPS (prevents SSRF).
	 */
	public static function isSameOriginUrl( string $url ): bool {
		$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}
		$host     = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
		$homeHost = strtolower( (string) parse_url( home_url( '/' ), PHP_URL_HOST ) );
		if ( '' === $host || '' === $homeHost ) {
			return false;
		}
		$stripWww = static function ( string $h ): string {
			return 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : $h;
		};
		return $host === $homeHost || $stripWww( $host ) === $stripWww( $homeHost );
	}

	/**
	 * Fetch clean unprefixed source-language HTML via fast local loopback (127.0.0.1 first to bypass CDN/WAF latency,
	 * with automatic fallback to public URL on non-standard ports/hosts). Strictly restricted to same-origin site URLs.
	 */
	public static function fetchSourceHtml( string $srcUrl, int $post_id = 0 ): string {
		$res = self::fetchSourceHtmlDetailed( $srcUrl, $post_id );
		return (string) ( $res['html'] ?? '' );
	}

	/**
	 * Fetch clean source-language HTML with explicit diagnostic metadata (`ok`, `source`, `http_code`, `error`) (v1.4.4).
	 *
	 * @return array{ok:bool,html:string,source:string,http_code:int,error:string}
	 */
	public static function fetchSourceHtmlDetailed( string $srcUrl, int $post_id = 0 ): array {
		return self::fetchInternalHtmlDetailed( $srcUrl, true, $post_id );
	}

	/**
	 * Fetch a rendered target-language page on the same site (keeps EvolutionTranslate active, bypasses page cache)
	 * for Class-B false-positive secondary verification (v1.4.2). Strictly restricted to same-origin site URLs.
	 */
	public static function fetchLocalizedHtml( string $langUrl ): string {
		$res = self::fetchInternalHtmlDetailed( $langUrl, false, 0 );
		return (string) ( $res['html'] ?? '' );
	}

	/**
	 * Verify that a fetched HTML document (loopback OR public) actually belongs to the expected host/post
	 * and is not an error404, WAF/Cloudflare challenge, login wall, wrong vhost, or silent homepage redirect (v1.4.4).
	 */
	public static function verifyFetchedIdentity( string $html, int $post_id, string $expectedUrl ): bool {
		if ( '' === trim( $html ) || false === stripos( $html, '<html' ) ) {
			return false;
		}
		// 0) Locate the real `<body>` opening tag (ignoring `<script>`/`<style>`/`<!-- -->` in `<head>`) and reject explicit error404, Cloudflare/WAF challenges, and wp-login walls.
		$bodyTag = '';
		$bodyPos = self::findBodyStartOffset( $html );
		if ( $bodyPos >= 0 && preg_match( '#^<body\b[^>]*>#i', substr( $html, $bodyPos ), $btMatch ) ) {
			$bodyTag = $btMatch[0];
		}
		if ( '' !== $bodyTag && preg_match( '#\bclass\s*=\s*(["\'])[^"\']*\berror404\b[^"\']*\1#i', $bodyTag ) ) {
			return false;
		}
		if (
			false !== stripos( $html, '/cdn-cgi/challenge-platform' )
			|| false !== stripos( $html, 'cf-browser-verification' )
			|| preg_match( '#<title\b[^>]*>\s*Just a moment\.{0,3}\s*</title>#i', $html )
		) {
			return false;
		}
		if ( false !== stripos( $html, 'id="loginform"' ) && false !== stripos( $html, 'wp-login.php' ) ) {
			return false;
		}

		$stripWww = static function ( string $h ): string {
			$h = strtolower( trim( $h ) );
			return 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : $h;
		};
		$normPath = static function ( string $rawPath ): string {
			$dec = rawurldecode( $rawPath );
			$p   = Router::stripHomePath( $dec );
			return '/' . trim( $p, '/' );
		};

		// 1) Check WP body classes first: mismatched `postid-N`/`page-id-N` is an immediate reject;
		//    exact match confirms identity even when Rank Math/Yoast sets a custom canonical path!
		$bodyIdConfirmed = false;
		if ( $post_id > 0 && '' !== $bodyTag && preg_match( '#\bclass\s*=\s*(["\'])([^"\']+)\1#i', $bodyTag, $bm ) ) {
			if ( preg_match( '/\b(?:postid|page-id)-(\d+)\b/', $bm[2], $idm ) ) {
				if ( (int) $idm[1] !== $post_id ) {
					return false;
				}
				$bodyIdConfirmed = true;
			}
		}

		$expHost = $stripWww( (string) parse_url( $expectedUrl, PHP_URL_HOST ) );
		$expPath = $normPath( (string) parse_url( $expectedUrl, PHP_URL_PATH ) );

		// 2) If `<link rel="canonical">` exists, ALWAYS verify host matches; verify path unless body postid already confirmed identity.
		if ( preg_match( '#<link\b[^>]*rel\s*=\s*(["\'])canonical\1[^>]*>#i', $html, $lm )
			&& preg_match( '#\bhref\s*=\s*(["\'])([^"\']+)\1#i', $lm[0], $hm )
		) {
			$canUrl  = html_entity_decode( trim( $hm[2] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$canHost = $stripWww( (string) parse_url( $canUrl, PHP_URL_HOST ) );
			if ( '' !== $expHost && '' !== $canHost && $canHost !== $expHost ) {
				return false;
			}
			if ( ! $bodyIdConfirmed ) {
				$canPath = $normPath( (string) parse_url( $canUrl, PHP_URL_PATH ) );
				$frontId = (int) get_option( 'page_on_front', 0 );
				$isHome  = ( '/' === $expPath || ( $post_id > 0 && $frontId > 0 && $post_id === $frontId ) );
				if ( ! $isHome && '/' !== $expPath && $canPath !== $expPath ) {
					// Allow language-prefixed canonical paths matching the same decoded slug path (either direction, never accepting homepage `/` for non-home).
					$canHasLang = (bool) preg_match( '#^/[a-z]{2}' . preg_quote( $expPath, '#' ) . '$#i', $canPath );
					$expHasLang = ( '/' !== $canPath ) && (bool) preg_match( '#^/[a-z]{2}' . preg_quote( $canPath, '#' ) . '$#i', $expPath );
					if ( ! $canHasLang && ! $expHasLang ) {
						return false;
					}
				}
			}
		}

		return true;
	}

	/**
	 * Compute the exact loopback/public fetch tiers (URL, headers, timeouts) used by the internal fetcher (v1.5.0).
	 * Single source of truth shared by `fetchInternalHtmlDetailed()` and `buildFetchRequest()` (curl_multi callers).
	 *
	 * @return array{fetch_url:string,tiers:array<int,array<string,mixed>>}
	 */
	private static function fetchPlan( string $targetUrl, bool $disableTranslation, int $post_id = 0 ): array {
		$qArgs = array( 'noec' => '1' );
		if ( $disableTranslation ) {
			$qArgs['noevot'] = '1';
		}
		$fetchUrl = add_query_arg( $qArgs, $targetUrl );

		$timeout = (int) Options::get( 'fetch_timeout', 30 );
		if ( function_exists( 'apply_filters' ) ) {
			$timeout = (int) apply_filters( 'evot_fetch_timeout', $timeout, $targetUrl, $post_id );
		}
		$timeout = max( 10, min( 120, $timeout ) );

		$host   = (string) parse_url( $fetchUrl, PHP_URL_HOST );
		$scheme = strtolower( (string) parse_url( $fetchUrl, PHP_URL_SCHEME ) );
		$port   = parse_url( $fetchUrl, PHP_URL_PORT );
		$path   = (string) parse_url( $fetchUrl, PHP_URL_PATH );
		$query  = (string) parse_url( $fetchUrl, PHP_URL_QUERY );
		$ua     = 'EvolutionTranslate-Extractor/' . EVOT_VERSION;

		$tiers        = array();
		$loopbackDown = function_exists( 'get_transient' ) && get_transient( 'evot_loopback_down' );
		if ( ! $loopbackDown && '' !== $host && null === $port && ! in_array( $host, array( '127.0.0.1', 'localhost' ), true ) ) {
			$tiers[] = array(
				'source'          => 'loopback',
				'url'             => 'http://127.0.0.1' . ( '' !== $path ? $path : '/' ) . ( '' !== $query ? '?' . $query : '' ),
				'headers'         => array(
					'Host'              => $host,
					'X-Forwarded-Proto' => '' !== $scheme ? $scheme : 'https',
					'User-Agent'        => $ua,
				),
				'timeout'         => $timeout,
				'connect_timeout' => 3,
				'redirection'     => 0,
				'sslverify'       => false,
			);
		}
		$tiers[] = array(
			'source'          => 'public',
			'url'             => $fetchUrl,
			'headers'         => array(
				'User-Agent' => $ua,
			),
			'timeout'         => max( 30, $timeout ),
			'connect_timeout' => 10,
			'redirection'     => 2,
			'sslverify'       => false,
		);
		foreach ( $tiers as &$t ) {
			$lines = array();
			foreach ( $t['headers'] as $hk => $hv ) {
				$lines[] = $hk . ': ' . $hv;
			}
			$t['curl_headers'] = $lines;
		}
		unset( $t );

		return array(
			'fetch_url' => $fetchUrl,
			'tiers'     => $tiers,
		);
	}

	/**
	 * Set the 5-minute loopback negative cache when a loopback transport error means the socket is unreachable.
	 * Public so concurrent (curl_multi) fetchers can report their own transport errors (v1.5.0).
	 */
	public static function noteLoopbackFailure( string $error ): void {
		if ( function_exists( 'set_transient' ) && preg_match( '/refused|could not connect|couldn\'t connect|failed to connect|connection timed out|network is unreachable|cannot assign/i', $error ) ) {
			set_transient( 'evot_loopback_down', 1, 300 );
		}
	}

	/**
	 * C6: Describe how to fetch a post's clean source-language HTML (same loopback/public tiers, headers and timeouts
	 * as the internal fetcher) so callers can run many fetches concurrently (e.g. curl_multi) and then hand each body
	 * to `acceptFetchedHtml()`. Try `tiers` in order; `url`/`headers` mirror the first tier.
	 *
	 * @return array<string,mixed> `ok`, `post_id`, `expected_url`, `url`, `headers`, `curl_headers`, `source`, `timeout`,
	 *                             `connect_timeout`, `redirection`, `sslverify`, `tiers`, `error`.
	 */
	public static function buildFetchRequest( int $post_id ): array {
		if ( 0 === $post_id ) {
			$frontId = (int) get_option( 'page_on_front', 0 );
			if ( $frontId > 0 ) {
				$post_id = $frontId;
			}
		}
		$url    = $post_id > 0 ? (string) get_permalink( $post_id ) : home_url( '/' );
		$srcUrl = Router::urlForLang( $url, Router::sourceLang() );
		$base   = array(
			'ok'           => false,
			'post_id'      => $post_id,
			'expected_url' => $srcUrl,
			'url'          => '',
			'headers'      => array(),
			'curl_headers' => array(),
			'source'       => 'failed',
			'tiers'        => array(),
			'error'        => '',
		);
		if ( '' === $url || ! self::isSameOriginUrl( $srcUrl ) ) {
			$base['error'] = 'Off-origin URL blocked by same-origin guard.';
			return $base;
		}
		$plan  = self::fetchPlan( $srcUrl, true, $post_id );
		$first = $plan['tiers'][0];
		return array_merge(
			$base,
			array(
				'ok'              => true,
				'url'             => $first['url'],
				'headers'         => $first['headers'],
				'curl_headers'    => $first['curl_headers'],
				'source'          => $first['source'],
				'timeout'         => $first['timeout'],
				'connect_timeout' => $first['connect_timeout'],
				'redirection'     => $first['redirection'],
				'sslverify'       => false,
				'tiers'           => $plan['tiers'],
			)
		);
	}

	/**
	 * C6: Validate an externally fetched (e.g. curl_multi) response with the same rules as the internal fetcher:
	 * HTTP 200, non-empty body, and full identity verification (404 / WAF challenge / login wall / wrong vhost / redirect).
	 *
	 * @param int    $post_id   Post ID the body is expected to belong to (0 = homepage).
	 * @param string $url       URL that was actually requested (loopback `127.0.0.1` or public).
	 * @param int    $http_code Final HTTP status code (0 for transport errors).
	 * @param string $body      Response body.
	 * @return array{ok:bool,html:string,source:string,error:string,http_code:int}
	 */
	public static function acceptFetchedHtml( int $post_id, string $url, int $http_code, string $body ): array {
		$host     = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
		$isLoop   = in_array( $host, array( '127.0.0.1', 'localhost' ), true );
		$source   = $isLoop ? 'loopback' : 'public';
		if ( 0 === $post_id ) {
			$post_id = (int) get_option( 'page_on_front', 0 );
		}
		if ( $post_id > 0 ) {
			$expected = Router::urlForLang( (string) get_permalink( $post_id ), Router::sourceLang() );
		} elseif ( $isLoop ) {
			$loopPath = (string) parse_url( $url, PHP_URL_PATH );
			$expected = home_url( '' !== $loopPath ? $loopPath : '/' );
		} else {
			$expected = (string) preg_replace( '/[?#].*$/', '', $url );
		}
		$fail = static function ( string $err ) use ( $source, $http_code ): array {
			return array(
				'ok'        => false,
				'html'      => '',
				'source'    => 'failed',
				'error'     => $source . ': ' . $err,
				'http_code' => $http_code,
			);
		};
		if ( ! $isLoop && ! self::isSameOriginUrl( $url ) ) {
			return $fail( 'off-origin URL blocked by same-origin guard' );
		}
		if ( 200 !== $http_code ) {
			return $fail( 'HTTP ' . $http_code );
		}
		if ( '' === trim( $body ) ) {
			return $fail( 'empty HTTP 200 body' );
		}
		if ( ! self::verifyFetchedIdentity( $body, $post_id, $expected ) ) {
			return $fail( 'identity mismatch (wrong vhost, error/challenge page, or unexpected redirect)' );
		}
		return array(
			'ok'        => true,
			'html'      => $body,
			'source'    => $source,
			'error'     => '',
			'http_code' => 200,
		);
	}

	/**
	 * Determine whether an HTTP 3xx `Location` header redirects to a genuinely different page/host
	 * (as opposed to benign http->https, www, or trailing-slash canonicalization of the same URL) (v1.5.2).
	 */
	public static function isDifferentRedirectTarget( string $expectedUrl, string $location ): bool {
		$loc = trim( $location );
		if ( '' === $loc ) {
			return false;
		}
		if ( 0 === strpos( $loc, '//' ) ) {
			$scheme = (string) parse_url( $expectedUrl, PHP_URL_SCHEME );
			$loc    = ( '' !== $scheme ? $scheme : 'https' ) . ':' . $loc;
		} elseif ( 0 === strpos( $loc, '/' ) ) {
			$scheme = (string) parse_url( $expectedUrl, PHP_URL_SCHEME );
			$host   = (string) parse_url( $expectedUrl, PHP_URL_HOST );
			$port   = parse_url( $expectedUrl, PHP_URL_PORT );
			$origin = ( '' !== $scheme ? $scheme : 'https' ) . '://' . $host . ( $port ? ':' . $port : '' );
			$loc    = $origin . $loc;
		}
		$stripWww = static function ( string $h ): string {
			$h = strtolower( trim( $h ) );
			return 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : $h;
		};
		$normPath = static function ( string $rawPath ): string {
			$dec = rawurldecode( $rawPath );
			$p   = Router::stripHomePath( $dec );
			return '/' . trim( $p, '/' );
		};
		$expHost = $stripWww( (string) parse_url( $expectedUrl, PHP_URL_HOST ) );
		$locHost = $stripWww( (string) parse_url( $loc, PHP_URL_HOST ) );
		if ( '' !== $expHost && '' !== $locHost && $locHost !== $expHost ) {
			return true;
		}
		$expPath = $normPath( (string) parse_url( $expectedUrl, PHP_URL_PATH ) );
		$locPath = $normPath( (string) parse_url( $loc, PHP_URL_PATH ) );
		return $locPath !== $expPath;
	}

	/**
	 * Shared same-origin internal HTML fetcher (loopback-first with fast 3s connect timeout, negative cache,
	 * identity verification on both tiers, 301/302 redirect classification, & public fallback) (v1.4.4 / v1.5.2).
	 *
	 * @return array{ok:bool,html:string,source:string,http_code:int,error:string,redirect_target?:string}
	 */
	private static function fetchInternalHtmlDetailed( string $targetUrl, bool $disableTranslation, int $post_id = 0 ): array {
		if ( ! self::isSameOriginUrl( $targetUrl ) ) {
			return array(
				'ok'        => false,
				'html'      => '',
				'source'    => 'failed',
				'http_code' => 0,
				'error'     => 'Off-origin URL blocked by same-origin guard.',
			);
		}
		if ( ! function_exists( 'wp_remote_get' ) ) {
			return array(
				'ok'        => false,
				'html'      => '',
				'source'    => 'failed',
				'http_code' => 0,
				'error'     => 'wp_remote_get unavailable.',
			);
		}

		$plan           = self::fetchPlan( $targetUrl, $disableTranslation, $post_id );
		$tiers          = array();
		foreach ( $plan['tiers'] as $tierDef ) {
			$tiers[ $tierDef['source'] ] = $tierDef;
		}
		$errors         = array();
		$lastCode       = 0;
		$redirectCode   = 0;
		$redirectTarget = '';

		// Tier 1: Fast internal container/Apache loopback when running on standard 80/443 without custom port
		// (skipped for 5 min if loopback connection was recently refused).
		if ( isset( $tiers['loopback'] ) ) {
			$loopTier  = $tiers['loopback'];
			$localUrl  = $loopTier['url'];
			$connTo    = (int) $loopTier['connect_timeout'];
			$curlCb    = static function ( $handle ) use ( $connTo ): void {
				if ( defined( 'CURLOPT_CONNECTTIMEOUT' ) && function_exists( 'curl_setopt' ) ) {
					@curl_setopt( $handle, CURLOPT_CONNECTTIMEOUT, $connTo );
				}
			};
			$hookedCurl = function_exists( 'add_action' ) && function_exists( 'remove_action' );
			if ( $hookedCurl ) {
				add_action( 'http_api_curl', $curlCb, 10, 1 );
			}
			try {
				$localResp = wp_remote_get(
					$localUrl,
					array(
						'timeout'     => $loopTier['timeout'],
						'redirection' => $loopTier['redirection'],
						'sslverify'   => false,
						'headers'     => $loopTier['headers'],
					)
				);
			} finally {
				if ( $hookedCurl ) {
					remove_action( 'http_api_curl', $curlCb, 10 );
				}
			}

			if ( is_wp_error( $localResp ) ) {
				$lErr     = $localResp->get_error_message();
				$errors[] = 'loopback: ' . $lErr;
				self::noteLoopbackFailure( $lErr );
			} else {
				$lastCode  = (int) wp_remote_retrieve_response_code( $localResp );
				$localBody = (string) wp_remote_retrieve_body( $localResp );
				if ( 200 === $lastCode && self::verifyFetchedIdentity( $localBody, $post_id, $targetUrl ) ) {
					return array(
						'ok'        => true,
						'html'      => $localBody,
						'source'    => 'loopback',
						'http_code' => 200,
						'error'     => '',
					);
				}
				if ( 200 === $lastCode ) {
					$errors[] = '' === trim( $localBody )
						? 'loopback: empty HTTP 200 body'
						: 'loopback: identity mismatch (wrong vhost, error/challenge page, or unexpected redirect)';
				} else {
					if ( in_array( $lastCode, array( 301, 302, 303, 307, 308 ), true ) ) {
						$locHdr = function_exists( 'wp_remote_retrieve_header' ) ? trim( (string) wp_remote_retrieve_header( $localResp, 'location' ) ) : '';
						if ( '' === $locHdr || self::isDifferentRedirectTarget( $targetUrl, $locHdr ) ) {
							$redirectCode   = $lastCode;
							$redirectTarget = $locHdr;
						}
					}
					$errors[] = 'loopback: HTTP ' . $lastCode;
				}
			}
		}

		// Tier 2: Public URL fallback with generous timeout & full identity verification.
		$pubTier         = $tiers['public'];
		$resp            = wp_remote_get(
			$pubTier['url'],
			array(
				'timeout'     => $pubTier['timeout'],
				'redirection' => $pubTier['redirection'],
				'sslverify'   => false,
				'headers'     => $pubTier['headers'],
			)
		);
		$pubMismatch     = false;
		if ( is_wp_error( $resp ) ) {
			$errors[] = 'public: ' . $resp->get_error_message();
		} else {
			$lastCode = (int) wp_remote_retrieve_response_code( $resp );
			$pubBody  = (string) wp_remote_retrieve_body( $resp );
			if ( 200 === $lastCode && self::verifyFetchedIdentity( $pubBody, $post_id, $targetUrl ) ) {
				return array(
					'ok'        => true,
					'html'      => $pubBody,
					'source'    => 'public',
					'http_code' => 200,
					'error'     => '',
				);
			}
			if ( 200 === $lastCode ) {
				if ( '' === trim( $pubBody ) ) {
					$errors[] = 'public: empty HTTP 200 body';
				} else {
					$pubMismatch = true;
					$errors[]    = 'public: identity mismatch (wrong vhost, error/challenge page, or unexpected redirect)';
				}
			} else {
				if ( in_array( $lastCode, array( 301, 302, 303, 307, 308 ), true ) ) {
					$pubLoc = function_exists( 'wp_remote_retrieve_header' ) ? trim( (string) wp_remote_retrieve_header( $resp, 'location' ) ) : '';
					if ( '' === $pubLoc || self::isDifferentRedirectTarget( $targetUrl, $pubLoc ) ) {
						$redirectCode   = $lastCode;
						$redirectTarget = $pubLoc;
					}
				}
				$errors[] = 'public: HTTP ' . $lastCode;
			}
		}

		// v1.5.2: Recognize genuine 301/302 redirected legacy posts cleanly (not a fetch failure!).
		if ( $redirectCode > 0 && ( $pubMismatch || in_array( $lastCode, array( 301, 302, 303, 307, 308 ), true ) ) ) {
			return array(
				'ok'              => false,
				'html'            => '',
				'source'          => 'redirected',
				'http_code'       => $redirectCode,
				'redirect_target' => $redirectTarget,
				'error'           => sprintf(
					'Redirected (%d) to %s',
					$redirectCode,
					'' !== $redirectTarget ? $redirectTarget : 'another URL'
				),
			);
		}

		$errStr = implode( '; ', $errors );
		if ( '' !== $errStr && function_exists( 'error_log' ) ) {
			@error_log( '[EvolutionTranslate] Source fetch failed for ' . $targetUrl . ' (' . $errStr . ')' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		return array(
			'ok'        => false,
			'html'      => '',
			'source'    => 'failed',
			'http_code' => $lastCode,
			'error'     => $errStr,
		);
	}

	/**
	 * Scan HTML for `<img src="...">` and downloadable `.pdf` links so Admin Studio can configure per-language overrides (Q13).
	 *
	 * @return array<int,array{media_type:string,source_url:string,label:string}>
	 */
	public static function scanHtmlMedia( string $html ): array {
		$assets = array();
		$seen   = array();
		if ( '' === $html ) {
			return $assets;
		}

		$bodyHtml = self::extractBodyInnerHtml( $html );

		// 1) PDF brochure / spec sheet links.
		if ( preg_match_all( '#<a\b([^>]*\bhref\s*=\s*(["\'])([^"\']+\.pdf(?:\?[^"\']*)?)\2[^>]*)>(.*?)</a>#is', $bodyHtml, $pm, PREG_SET_ORDER ) ) {
			foreach ( $pm as $m ) {
				$u = trim( $m[3] );
				if ( '' === $u || isset( $seen[ $u ] ) || 0 === strpos( $u, 'data:' ) ) {
					continue;
				}
				$seen[ $u ] = true;
				$lbl        = trim( wp_strip_all_tags( $m[4] ) );
				$assets[]   = array(
					'media_type' => 'pdf',
					'source_url' => $u,
					'label'      => '' !== $lbl ? $lbl : basename( (string) parse_url( $u, PHP_URL_PATH ) ),
				);
			}
		}

		// 2) Content images (`<img src="...">`, `<img data-src="...">`, `<img data-lazy-src="...">`).
		if ( preg_match_all( '#<img\b([^>]*)>#is', $bodyHtml, $im ) ) {
			foreach ( $im[1] as $attrs ) {
				$u = '';
				if ( preg_match( '#(?<![a-z0-9\-_])src\s*=\s*(["\'])([^"\']+)\1#i', $attrs, $sm ) ) {
					$cand = trim( $sm[2] );
					if ( '' !== $cand && 0 !== strpos( $cand, 'data:' ) ) {
						$u = $cand;
					}
				}
				if ( '' === $u && preg_match( '#(?<![a-z0-9\-_])(?:data-src|data-lazy-src)\s*=\s*(["\'])([^"\']+)\1#i', $attrs, $dsm ) ) {
					$cand = trim( $dsm[2] );
					if ( '' !== $cand && 0 !== strpos( $cand, 'data:' ) ) {
						$u = $cand;
					}
				}
				if ( '' === $u || isset( $seen[ $u ] ) ) {
					continue;
				}
				$seen[ $u ] = true;
				$alt        = '';
				if ( preg_match( '#\balt\s*=\s*(["\'])(.*?)\1#is', $attrs, $am ) ) {
					$alt = trim( $am[2] );
				}
				$assets[] = array(
					'media_type' => 'image',
					'source_url' => $u,
					'label'      => '' !== $alt ? $alt : basename( (string) parse_url( $u, PHP_URL_PATH ) ),
				);
			}
		}

		return $assets;
	}

	/**
	 * Try encoding a block element's inner HTML as a single Q11 compound sentence with `<b1>` / `<a1>` placeholders.
	 *
	 * Returns `null` if the block contains nested block elements, void media/inputs, scripts, or has no inline tags.
	 *
	 * @param string $innerHtml Raw inner HTML of `<p>`, `<li>`, `<td>`, `<h1-6>`, etc.
	 * @return array{encoded:string,tag_map:array<string,array{open:string,close:string,tag:string}>,leaf_hashes:array<int,string>}|null
	 */
	public static function encodeInlineBlock( string $innerHtml ): ?array {
		if ( false === strpos( $innerHtml, '<' ) ) {
			return null;
		}
		if ( false !== stripos( $innerHtml, '<!--' ) ) {
			return null;
		}

		$tokens     = preg_split( '/(<[^>]+>)/s', $innerHtml, -1, PREG_SPLIT_DELIM_CAPTURE );
		$stack      = array();
		$counters   = array();
		$tagMap     = array();
		$out            = '';
		$leafHashes     = array();
		$inlineSeen     = 0;
		$outerTextFound = false;

		foreach ( (array) $tokens as $tok ) {
			if ( '' === $tok ) {
				continue;
			}
			if ( '<' === $tok[0] ) {
				// Closing tag.
				if ( preg_match( '#^</\s*([a-zA-Z0-9:-]+)\s*>$#', $tok, $cm ) ) {
					$tName = strtolower( $cm[1] );
					if ( empty( $stack ) ) {
						return null;
					}
					$top = array_pop( $stack );
					if ( $top['tag'] !== $tName ) {
						return null;
					}
					$out .= '</' . $top['id'] . '>';
					continue;
				}
				// Opening tag: MUST be a non-self-closing whitelisted inline phrasing tag without `data-no-translate`.
				if ( preg_match( '#^<\s*([a-zA-Z0-9:-]+)(\s[^>]*?)?(/?)>$#s', $tok, $om ) ) {
					$tName       = strtolower( $om[1] );
					$attrs       = isset( $om[2] ) ? $om[2] : '';
					$selfClosing = ( '/' === $om[3] ) || isset( self::$voidTags[ $tName ] );
					if ( $selfClosing || ! isset( self::$inlineShortMap[ $tName ] ) || self::hasNoTranslateAttr( $attrs ) ) {
						return null;
					}
					$short              = self::$inlineShortMap[ $tName ];
					$counters[ $short ] = ( $counters[ $short ] ?? 0 ) + 1;
					$id                 = $short . $counters[ $short ];
					$tagMap[ $id ]      = array(
						'open'  => '<' . $tName . $attrs . '>',
						'close' => '</' . $tName . '>',
						'tag'   => $tName,
					);
					$stack[] = array(
						'tag' => $tName,
						'id'  => $id,
					);
					++$inlineSeen;
					$out .= '<' . $id . '>';
					continue;
				}
				return null;
			}

			// Visible text piece inside block.
			$out .= $tok;
			$ln   = BundleStore::normalize( $tok );
			if ( '' !== $ln && ! Glossary::isNonTranslatableToken( $ln ) ) {
				$leafHashes[] = sha1( $ln );
				if ( empty( $stack ) ) {
					$outerTextFound = true;
				}
			}
		}

		// Only use `<b1>`/`<a1>` compound block encoding when reordering is meaningful (>=2 inline tags OR text outside the single inline tag).
		if ( ! empty( $stack ) || 0 === $inlineSeen || ( 1 === $inlineSeen && ! $outerTextFound ) ) {
			return null;
		}

		// Require at least some real prose outside or across tags (if the entire block is just `<a href="...">Read</a>`, simple leaf is cleaner unless there's surrounding text or >=2 tags).
		$plainNorm = BundleStore::normalize( wp_strip_all_tags( $innerHtml ) );
		if ( '' === $plainNorm || Glossary::isNonTranslatableToken( $plainNorm ) ) {
			return null;
		}

		// Normalize whitespace while keeping `<b1>` / `</b1>` tags intact!
		$decoded = html_entity_decode( $out, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$encoded = trim( (string) preg_replace( '/\s+/u', ' ', $decoded ) );
		if ( '' === $encoded ) {
			return null;
		}

		return array(
			'encoded'     => $encoded,
			'tag_map'     => $tagMap,
			'leaf_hashes' => array_values( array_unique( $leafHashes ) ),
		);
	}

	/**
	 * Safely reconstruct HTML from a translated Q11 placeholder string (`<b1>...</b1>`, `<a1>...</a1>`).
	 * Zero XSS: plain text is `esc_html()`-escaped, unknown tags are escaped as text, internal `<a href>` is localized,
	 * and unclosed whitelisted placeholders are auto-closed in LIFO order.
	 *
	 * @param string                                                  $translated Translated string containing `<b1>`, `<a1>`, etc.
	 * @param array<string,array{open:string,close:string,tag:string}> $tagMap     Original tag map from `encodeInlineBlock()`.
	 * @param string                                                  $lang       Target language code.
	 * @param string                                                  $homeHost   Site host for internal link localization.
	 * @param bool                                                    $isRtl      Whether RTL `<bdi>` phone guard applies.
	 */
	public static function reconstructSafeInlineHtml(
		string $translated,
		array $tagMap,
		string $lang,
		string $homeHost,
		bool $isRtl = false,
		string $attrRegex = '',
		array $urlAttrs = array(),
		array $map = array(),
		?callable $lookup = null
	): string {
		$parts     = preg_split( '/(<\/?(?:b|em|a|span|u|mark|small|sup|sub|abbr)\d+>)/i', $translated, -1, PREG_SPLIT_DELIM_CAPTURE );
		$openStack = array();
		$openedSet = array();
		$html      = '';

		foreach ( (array) $parts as $piece ) {
			if ( '' === $piece ) {
				continue;
			}
			if ( preg_match( '/^<(\/?)((?:b|em|a|span|u|mark|small|sup|sub|abbr)\d+)>$/i', $piece, $pm ) ) {
				$isClose = ( '/' === $pm[1] );
				$id      = strtolower( $pm[2] );
				if ( isset( $tagMap[ $id ] ) ) {
					if ( ! $isClose && empty( $openedSet[ $id ] ) ) {
						$openTag = $tagMap[ $id ]['open'];
						if ( 'a' === $tagMap[ $id ]['tag'] && false === stripos( $openTag, 'data-evot-no-rewrite' ) ) {
							$openTag = self::rewriteLinkAttr( $openTag, 'href', $lang, $homeHost );
						}
						if ( null !== $lookup && preg_match( '#^(<\s*[a-zA-Z0-9:-]+)(.*?)(/?>)$#s', $openTag, $iom ) ) {
							$openTag = $iom[1] . self::translateTagAttrs( $iom[2], $attrRegex, $urlAttrs, $map, $lookup, $lang, $homeHost, false ) . $iom[3];
						}
						$html             .= $openTag;
						$openStack[]       = $id;
						$openedSet[ $id ]  = true;
						continue;
					}
					if ( $isClose && ! empty( $openStack ) && end( $openStack ) === $id ) {
						array_pop( $openStack );
						$html .= $tagMap[ $id ]['close'];
						continue;
					}
					if ( $isClose && in_array( $id, $openStack, true ) ) {
						// Gracefully unwind out-of-order nesting if an LLM crossed two inline tags.
						while ( ! empty( $openStack ) ) {
							$topId = array_pop( $openStack );
							$html .= $tagMap[ $topId ]['close'];
							if ( $topId === $id ) {
								break;
							}
						}
						continue;
					}
					// Duplicate or stray known placeholder tag: drop marker cleanly rather than printing raw `<b1>`.
					continue;
				}
			}

			$escaped = esc_html( $piece );
			if ( $isRtl ) {
				if ( false !== strpos( $escaped, '+' ) ) {
					$escaped = (string) preg_replace( '/(\+\d[\d\s\-()]{6,20}\d)/u', '<bdi dir="ltr">$1</bdi>', $escaped );
				}
				if ( false !== strpos( $escaped, '→' ) ) {
					$escaped = str_replace( '→', '←', $escaped );
				}
			}
			$html .= $escaped;
		}

		// Auto-close any remaining open inline tags cleanly.
		while ( ! empty( $openStack ) ) {
			$topId = array_pop( $openStack );
			$html .= $tagMap[ $topId ]['close'];
		}

		return $html;
	}

	/**
	 * Scan HTML and return deduplicated translatable segments keyed by `seg_hash`.
	 *
	 * @return array<string,array{seg_hash:string,ctx:string,source:string,leaf_hashes?:array<int,string>}>
	 */
	public static function scanHtmlSegments( string $html ): array {
		$out = array();
		if ( '' === $html ) {
			return $out;
		}

		$add = static function ( string $rawText, string $ctx, array $leafHashes = array(), bool $preNormalized = false ) use ( &$out ): void {
			$norm = $preNormalized ? trim( $rawText ) : BundleStore::normalize( $rawText );
			if ( '' === $norm || Glossary::isNonTranslatableToken( $norm ) ) {
				return;
			}
			$h = sha1( $norm );
			if ( ! isset( $out[ $h ] ) ) {
				$out[ $h ] = array(
					'seg_hash'    => $h,
					'ctx'         => $ctx,
					'source'      => $norm,
					'leaf_hashes' => $leafHashes,
				);
			}
		};

		// 1) <title> (Track A: Transcreation)
		if ( preg_match( '#<title\b[^>]*>(.*?)</title>#is', $html, $m ) ) {
			$add( wp_strip_all_tags( $m[1] ), 'title' );
		}

		// 2) Meta description & OpenGraph title/description (Track A: Transcreation)
		if ( preg_match_all( '#<meta\b[^>]+>#is', $html, $metas ) ) {
			foreach ( $metas[0] as $tag ) {
				if ( preg_match( '#\b(?:name|property)\s*=\s*(["\'])(description|og:title|og:description|twitter:title|twitter:description)\1#i', $tag, $nm )
					&& preg_match( '#\bcontent\s*=\s*(["\'])(.*?)\1#is', $tag, $cm )
				) {
					$ctx = ( false !== stripos( $nm[2], 'title' ) ) ? 'title' : 'meta_desc';
					$add( $cm[2], $ctx );
				}
			}
		}

		// 3) JSON-LD prose fields (`FAQPage`, `Product`, `BreadcrumbList` — Track A: Transcreation)
		if ( Options::get( 'seo_translate_jsonld', 1 )
			&& preg_match_all( '#<script\b[^>]*type\s*=\s*(["\'])application/ld\+json\1[^>]*>(.*?)</script>#is', $html, $lds )
		) {
			foreach ( $lds[2] as $jsonRaw ) {
				$decoded = json_decode( trim( $jsonRaw ), true );
				if ( is_array( $decoded ) ) {
					self::collectJsonLdStrings( $decoded, $add );
				}
			}
		}

		// 4) Body scan: First mask raw-text `<script>`, `<style>`, and non-opted-in `<template>` blocks atomically
		//    while explicitly allowing `<template data-evot-translate="1">` for server-side modal/drawer localization (v1.4.0).
		$bodyHtml = self::extractBodyInnerHtml( $html );
		$bodyHtml = (string) preg_replace_callback(
			'#<!--[\s\S]*?-->|<(script|style)\b[^>]*>[\s\S]*?</\1\s*>|<template\b([^>]*)>[\s\S]*?</template\s*>#i',
			static function ( array $m ): string {
				if ( 0 === strpos( $m[0], '<!--' ) ) {
					return $m[0];
				}
				if ( 0 === stripos( $m[0], '<template' ) && self::hasTranslateTemplateAttr( (string) ( $m[2] ?? '' ) ) ) {
					return $m[0];
				}
				return '';
			},
			$bodyHtml
		);

		$transAttrs    = self::translatableAttrs();
		$attrRegex     = self::buildAttrRegex( $transAttrs );
		$scanProtNonce = substr( md5( uniqid( 'evot_sp_', true ) ), 0, 8 );
		$scanProtMap   = array();
		$bodyMasked    = self::maskProtectedContainers( $bodyHtml, $scanProtNonce, $scanProtMap );
		$bodyForLeaf   = (string) preg_replace_callback(
			self::COMPOUND_BLOCK_REGEX,
			static function ( array $m ) use ( $add, $attrRegex ): string {
				$tagName = strtolower( $m[1] );
				$bAttrs  = $m[2];
				$inner   = $m[3];
				if ( self::hasNoTranslateAttr( $bAttrs ) ) {
					return $m[0];
				}
				$enc = self::encodeInlineBlock( $inner );
				if ( null === $enc ) {
					return $m[0];
				}
				$add( $enc['encoded'], 'block', $enc['leaf_hashes'], true );

				// Harvest whitelisted translatable attributes on the outer block tag AND inner inline tags before masking.
				if ( '' !== $attrRegex ) {
					foreach ( array( $bAttrs, $inner ) as $attrBlob ) {
						if ( false !== strpos( $attrBlob, '=' ) && preg_match_all( $attrRegex, $attrBlob, $am, PREG_SET_ORDER ) ) {
							foreach ( $am as $attrMatch ) {
								$add( $attrMatch[3], 'alt' === strtolower( $attrMatch[1] ) ? 'alt' : 'attr' );
							}
						}
					}
				}
				return '<' . $tagName . $bAttrs . ' data-no-translate="1"></' . $tagName . '>';
			},
			$bodyMasked
		);
		if ( ! empty( $scanProtMap ) ) {
			$bodyForLeaf = strtr( $bodyForLeaf, $scanProtMap );
		}

		// 5) Lexical scan for remaining leaf text nodes & whitelisted attributes (`alt`, `placeholder`, `aria-label`, `data-evot-*`, opt-in attrs, submit `value`).
		$tokens       = preg_split( '/(<script\b[^>]*>[\s\S]*?<\/script\s*>|<style\b[^>]*>[\s\S]*?<\/style\s*>|<!--[\s\S]*?-->|<[^>]+>)/is', $bodyForLeaf, -1, PREG_SPLIT_DELIM_CAPTURE );
		$skipStack    = array();
		$noTransRoot  = '';
		$noTransDepth = 0;

		foreach ( (array) $tokens as $tok ) {
			if ( '' === $tok ) {
				continue;
			}
			if ( '<' === $tok[0] ) {
				if ( 0 === strpos( $tok, '<!--' ) || 0 === strpos( $tok, '<!' ) ) {
					continue;
				}
				if ( preg_match( '#^<(?:script|style)\b[\s\S]*</(?:script|style)\s*>$#i', $tok ) ) {
					continue;
				}
				if ( preg_match( '#^</\s*([a-zA-Z0-9:-]+)#', $tok, $cm ) ) {
					$tName = strtolower( $cm[1] );
					if ( ! empty( $skipStack ) && end( $skipStack ) === $tName ) {
						array_pop( $skipStack );
					}
					if ( $noTransDepth > 0 && $tName === $noTransRoot ) {
						--$noTransDepth;
						if ( 0 === $noTransDepth ) {
							$noTransRoot = '';
						}
					}
					continue;
				}
				if ( preg_match( '#^<\s*([a-zA-Z0-9:-]+)(.*?)(/?)>$#s', $tok, $om ) ) {
					$tName       = strtolower( $om[1] );
					$attrs       = $om[2];
					$selfClosing = ( '/' === $om[3] ) || isset( self::$voidTags[ $tName ] );

					if ( ! empty( $skipStack ) ) {
						if ( ! $selfClosing && isset( self::$skipTags[ $tName ] ) ) {
							$skipStack[] = $tName;
						}
						continue;
					}

					if ( $noTransDepth > 0 && self::isImplicitlyClosedBy( $noTransRoot, $tName ) ) {
						$noTransRoot  = '';
						$noTransDepth = 0;
					}

					$isNoTrans  = self::hasNoTranslateAttr( $attrs );
					$shouldSkip = isset( self::$skipTags[ $tName ] ) && ! ( 'template' === $tName && self::hasTranslateTemplateAttr( $attrs ) );
					if ( ! $selfClosing ) {
						if ( $shouldSkip ) {
							// Keep `<textarea>` inner value untouched, while still extracting its opening-tag whitelisted attrs.
							if ( 'textarea' === $tName && '' !== $attrRegex && ! $isNoTrans && 0 === $noTransDepth
								&& false !== strpos( $attrs, '=' ) && preg_match_all( $attrRegex, $attrs, $am, PREG_SET_ORDER )
							) {
								foreach ( $am as $attrMatch ) {
									$add( $attrMatch[3], 'alt' === strtolower( $attrMatch[1] ) ? 'alt' : 'attr' );
								}
							}
							$skipStack[] = $tName;
							continue;
						}
						if ( $noTransDepth > 0 ) {
							if ( $tName === $noTransRoot ) {
								++$noTransDepth;
							}
							continue;
						}
						if ( $isNoTrans ) {
							$noTransRoot  = $tName;
							$noTransDepth = 1;
							continue;
						}
					} elseif ( $isNoTrans || $noTransDepth > 0 ) {
						continue;
					}

					if ( '' !== $attrRegex && false !== strpos( $attrs, '=' ) && preg_match_all( $attrRegex, $attrs, $am, PREG_SET_ORDER ) ) {
						foreach ( $am as $attrMatch ) {
							$add( $attrMatch[3], 'alt' === strtolower( $attrMatch[1] ) ? 'alt' : 'attr' );
						}
					}
					if ( 'input' === $tName && preg_match( '#\btype\s*=\s*(["\'])(?:submit|button)\1#i', $attrs )
						&& preg_match( '#\bvalue\s*=\s*(["\'])(.*?)\1#is', $attrs, $vm )
					) {
						$add( $vm[2], 'attr' );
					}
				}
				continue;
			}

			if ( ! empty( $skipStack ) || $noTransDepth > 0 ) {
				continue;
			}
			$add( $tok, 'body' );
		}

		return $out;
	}

	/**
	 * Render a translated HTML page in O(1) hash lookups (~1-2 ms) with <b1>/<a1> tag reordering,
	 * per-language media/PDF replacement, SEO/RTL guards, and link localization.
	 */
	public static function renderTranslatedPage( string $html, string $lang, int $post_id = 0 ): string {
		$map      = BundleStore::loadRenderMap( $lang, $post_id );
		$mediaMap = BundleStore::loadMediaMap( $lang, $post_id );
		$isRtl    = Languages::isRtl( $lang ) && (bool) Options::get( 'rtl_auto_fix', 1 );
		$info     = Languages::get( $lang );
		$href     = $info ? (string) $info['href'] : $lang;

		// 1) Ensure `<html lang="..." dir="...">`.
		$html = (string) preg_replace_callback(
			'#<html\b([^>]*)>#i',
			static function ( array $m ) use ( $href, $isRtl ): string {
				$a = preg_replace( '/\b(?:lang|dir)\s*=\s*(["\']).*?\1/i', '', $m[1] );
				$a = trim( (string) preg_replace( '/\s+/', ' ', (string) $a ) );
				return '<html lang="' . esc_attr( $href ) . '" dir="' . ( $isRtl ? 'rtl' : 'ltr' ) . '"' . ( '' !== $a ? ' ' . $a : '' ) . '>';
			},
			$html,
			1
		);

		$lookup = static function ( string $raw, bool $preNormalized = false ) use ( $map ): ?string {
			$norm = $preNormalized ? trim( $raw ) : BundleStore::normalize( $raw );
			if ( '' === $norm ) {
				return null;
			}
			$h = sha1( $norm );
			return ( isset( $map[ $h ] ) && '' !== $map[ $h ] ) ? $map[ $h ] : null;
		};

		// 2) Replace `<title>` and meta descriptions.
		if ( Options::get( 'seo_translate_meta', 1 ) && ! empty( $map ) ) {
			$html = (string) preg_replace_callback(
				'#(<title\b[^>]*>)(.*?)(</title>)#is',
				static function ( array $m ) use ( $lookup ): string {
					$tr = $lookup( wp_strip_all_tags( $m[2] ) );
					return null !== $tr ? $m[1] . esc_html( $tr ) . $m[3] : $m[0];
				},
				$html,
				1
			);

			$html = (string) preg_replace_callback(
				'#<meta\b[^>]+>#is',
				static function ( array $m ) use ( $lookup ): string {
					$tag = $m[0];
					if ( ! preg_match( '#\b(?:name|property)\s*=\s*(["\'])(description|og:title|og:description|twitter:title|twitter:description)\1#i', $tag ) ) {
						return $tag;
					}
					return (string) preg_replace_callback(
						'#(\bcontent\s*=\s*)(["\'])(.*?)\2#is',
						static function ( array $cm ) use ( $lookup ): string {
							$tr = $lookup( $cm[3] );
							return null !== $tr ? $cm[1] . $cm[2] . esc_attr( $tr ) . $cm[2] : $cm[0];
						},
						$tag,
						1
					);
				},
				$html
			);
		}

		// 3) Translate safe JSON-LD prose fields (`FAQPage`, `Product`, `BreadcrumbList`).
		if ( Options::get( 'seo_translate_jsonld', 1 ) && ! empty( $map ) ) {
			$html = (string) preg_replace_callback(
				'#(<script\b[^>]*type\s*=\s*(["\'])application/ld\+json\2[^>]*>)(.*?)(</script>)#is',
				static function ( array $m ) use ( $lookup, $lang ): string {
					$decoded = json_decode( trim( $m[3] ), true );
					if ( ! is_array( $decoded ) ) {
						return $m[0];
					}
					$changed = self::translateJsonLdNode( $decoded, $lookup, $lang );
					if ( ! $changed ) {
						return $m[0];
					}
					$encoded = wp_json_encode( $decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG );
					if ( ! is_string( $encoded ) || '' === $encoded ) {
						return $m[0];
					}
					return $m[1] . $encoded . $m[4];
				},
				$html
			);
		}

		// 4) Split `<head>` and `<body>` safely (skips `<body` inside `<head>` scripts/styles/comments; also supports standalone HTML fragments).
		if ( false === strpos( $html, '<' ) ) {
			return $html;
		}
		$bodyPos = self::findBodyStartOffset( $html );
		if ( $bodyPos < 0 ) {
			$headPart = '';
			$bodyPart = $html;
		} else {
			$headPart = substr( $html, 0, $bodyPos );
			$bodyPart = substr( $html, $bodyPos );
		}

		// Protect raw-text `<script>`, `<style>`, and non-opted-in `<template>` elements atomically before compound-block & lexical passes,
		// while leaving `<template data-evot-translate="1">` open for server-side semantic translation (v1.4.0).
		$rawNonce        = substr( md5( uniqid( 'evot_raw_', true ) ), 0, 8 );
		$rawPlaceholders = array();
		$bodyPart        = (string) preg_replace_callback(
			'#<!--[\s\S]*?-->|<(script|style)\b[^>]*>[\s\S]*?</\1\s*>|<template\b([^>]*)>[\s\S]*?</template\s*>#i',
			static function ( array $m ) use ( &$rawPlaceholders, $rawNonce ): string {
				if ( 0 === strpos( $m[0], '<!--' ) ) {
					return $m[0];
				}
				if ( 0 === stripos( $m[0], '<template' ) && self::hasTranslateTemplateAttr( (string) ( $m[2] ?? '' ) ) ) {
					return $m[0];
				}
				$key                     = '<!--evot_raw_' . $rawNonce . '_' . count( $rawPlaceholders ) . '-->';
				$rawPlaceholders[ $key ] = $m[0];
				return $key;
			},
			$bodyPart
		);

		$home       = rtrim( (string) get_option( 'home' ), '/' );
		$homeHost   = strtolower( (string) parse_url( $home, PHP_URL_HOST ) );
		$transAttrs = self::translatableAttrs();
		$attrRegex  = self::buildAttrRegex( $transAttrs );
		$urlAttrs   = self::urlAttrs();

		// 4A) Q11 First-pass: Compound `<b1>` / `<a1>` block replacement (respecting `data-no-translate` / `<pre>` / `<code>` / `<svg>`).
		if ( ! empty( $map ) ) {
			$protNonce = substr( md5( uniqid( 'evot_rp_', true ) ), 0, 8 );
			$protMap   = array();
			$bodyPart  = self::maskProtectedContainers( $bodyPart, $protNonce, $protMap );
			$bodyPart  = (string) preg_replace_callback(
				self::COMPOUND_BLOCK_REGEX,
				static function ( array $m ) use ( $lookup, $lang, $homeHost, $isRtl, $attrRegex, $urlAttrs, $map ): string {
					$tagName = $m[1];
					$bAttrs  = $m[2];
					$inner   = $m[3];
					if ( self::hasNoTranslateAttr( $bAttrs ) ) {
						return $m[0];
					}
					$enc = self::encodeInlineBlock( $inner );
					if ( null === $enc ) {
						return $m[0];
					}
					$tr = $lookup( $enc['encoded'], true );
					if ( null === $tr ) {
						// Miss at block level -> leave untouched so legacy leaf-node translations & link rewriter still apply!
						return $m[0];
					}
					$rebuilt = self::reconstructSafeInlineHtml( $tr, $enc['tag_map'], $lang, $homeHost, $isRtl, $attrRegex, $urlAttrs, $map, $lookup );
					$bAttrs  = self::translateTagAttrs( $bAttrs, $attrRegex, $urlAttrs, $map, $lookup, $lang, $homeHost, false );
					return '<' . $tagName . $bAttrs . '><!--evot_blk_on-->' . $rebuilt . '<!--evot_blk_off--></' . $tagName . '>';
				},
				$bodyPart
			);
			if ( ! empty( $protMap ) ) {
				$bodyPart = strtr( $bodyPart, $protMap );
			}
		}

		// 4B) Second-pass: Lexical walker for leaf text nodes, whitelisted attributes, internal links & Q13 media/PDF overrides.
		$tokens       = preg_split( '/(<script\b[^>]*>[\s\S]*?<\/script\s*>|<style\b[^>]*>[\s\S]*?<\/style\s*>|<!--[\s\S]*?-->|<[^>]+>)/is', $bodyPart, -1, PREG_SPLIT_DELIM_CAPTURE );
		$skipStack    = array();
		$inDoneBlock  = 0;
		$noTransRoot  = '';
		$noTransDepth = 0;
		$outTokens    = array();

		foreach ( (array) $tokens as $tok ) {
			if ( '' === $tok ) {
				continue;
			}
			if ( '<!--evot_blk_on-->' === $tok ) {
				++$inDoneBlock;
				continue;
			}
			if ( '<!--evot_blk_off-->' === $tok ) {
				if ( $inDoneBlock > 0 ) {
					--$inDoneBlock;
				}
				continue;
			}
			if ( '<' === $tok[0] ) {
				if ( 0 === strpos( $tok, '<!--' ) || 0 === strpos( $tok, '<!' ) ) {
					$outTokens[] = $tok;
					continue;
				}
				if ( preg_match( '#^<(?:script|style)\b[\s\S]*</(?:script|style)\s*>$#i', $tok ) ) {
					$outTokens[] = $tok;
					continue;
				}
				if ( preg_match( '#^</\s*([a-zA-Z0-9:-]+)#', $tok, $cm ) ) {
					$tName = strtolower( $cm[1] );
					if ( ! empty( $skipStack ) && end( $skipStack ) === $tName ) {
						array_pop( $skipStack );
					}
					if ( $noTransDepth > 0 && $tName === $noTransRoot ) {
						--$noTransDepth;
						if ( 0 === $noTransDepth ) {
							$noTransRoot = '';
						}
					}
					$outTokens[] = $tok;
					continue;
				}
				if ( preg_match( '#^(<\s*([a-zA-Z0-9:-]+))(.*?)(/?>)$#s', $tok, $om ) ) {
					$openStart   = $om[1];
					$tName       = strtolower( $om[2] );
					$attrs       = $om[3];
					$openEnd     = $om[4];
					$selfClosing = ( '/>' === $openEnd ) || isset( self::$voidTags[ $tName ] );

					if ( ! empty( $skipStack ) ) {
						if ( ! $selfClosing && isset( self::$skipTags[ $tName ] ) ) {
							$skipStack[] = $tName;
						}
						$outTokens[] = $tok;
						continue;
					}

					if ( $noTransDepth > 0 && self::isImplicitlyClosedBy( $noTransRoot, $tName ) ) {
						$noTransRoot  = '';
						$noTransDepth = 0;
					}

					$isNoTrans = self::hasNoTranslateAttr( $attrs );

					// Q13: Per-language image (`<img>`) or PDF brochure (`<a href="...pdf">`) replacement.
					if ( ! empty( $mediaMap ) ) {
						if ( 'img' === $tName ) {
							$attrs = self::applyImageOverride( $attrs, $mediaMap );
						} elseif ( 'a' === $tName ) {
							$attrs = self::applyPdfOverride( $attrs, $mediaMap );
						}
					}

					// Rewrite internal `<a href="...">`, `<form action="...">`, and whitelisted `data-evot-url` / `data-evot-href` attrs.
					if ( 0 === $inDoneBlock && false === stripos( $attrs, 'data-evot-no-rewrite' ) ) {
						if ( in_array( $tName, array( 'a', 'form' ), true ) ) {
							$attrName = ( 'a' === $tName ) ? 'href' : 'action';
							$attrs    = self::rewriteLinkAttr( $attrs, $attrName, $lang, $homeHost );
						}
						if ( ! empty( $urlAttrs ) && false !== strpos( $attrs, '=' ) ) {
							foreach ( $urlAttrs as $uAttr ) {
								if ( false !== stripos( $attrs, $uAttr ) ) {
									$attrs = self::rewriteLinkAttr( $attrs, $uAttr, $lang, $homeHost );
								}
							}
						}
					}

					$shouldSkip = isset( self::$skipTags[ $tName ] ) && ! ( 'template' === $tName && self::hasTranslateTemplateAttr( $attrs ) );
					if ( ! $selfClosing ) {
						if ( $shouldSkip ) {
							// Translate whitelisted opening-tag attrs on `<textarea>` while keeping inner value untouched.
							if ( 'textarea' === $tName && ! $isNoTrans && 0 === $noTransDepth ) {
								$attrs = self::translateTagAttrs( $attrs, $attrRegex, array(), $map, $lookup, $lang, $homeHost, false );
							}
							$skipStack[] = $tName;
							$outTokens[] = $openStart . $attrs . $openEnd;
							continue;
						}
						if ( $noTransDepth > 0 ) {
							if ( $tName === $noTransRoot ) {
								++$noTransDepth;
							}
							$outTokens[] = $openStart . $attrs . $openEnd;
							continue;
						}
						if ( $isNoTrans ) {
							$noTransRoot  = $tName;
							$noTransDepth = 1;
							$outTokens[]  = $openStart . $attrs . $openEnd;
							continue;
						}
					} elseif ( $isNoTrans || $noTransDepth > 0 ) {
						$outTokens[] = $openStart . $attrs . $openEnd;
						continue;
					}

					if ( 0 === $inDoneBlock ) {
						$attrs = self::translateTagAttrs( $attrs, $attrRegex, array(), $map, $lookup, $lang, $homeHost, false );
					}

					if ( 'input' === $tName && ! empty( $map ) && preg_match( '#\btype\s*=\s*(["\'])(?:submit|button)\1#i', $attrs ) ) {
						$attrs = (string) preg_replace_callback(
							'#(\bvalue\s*=\s*)(["\'])(.*?)\2#is',
							static function ( array $vm ) use ( $lookup ): string {
								$tr = $lookup( $vm[3] );
								return null !== $tr ? $vm[1] . $vm[2] . esc_attr( $tr ) . $vm[2] : $vm[0];
							},
							$attrs
						);
					}

					$outTokens[] = $openStart . $attrs . $openEnd;
					continue;
				}
				$outTokens[] = $tok;
				continue;
			}

			// Text node.
			if ( ! empty( $skipStack ) || $inDoneBlock > 0 || $noTransDepth > 0 || '' === trim( $tok ) ) {
				$outTokens[] = $tok;
				continue;
			}

			$lead  = '';
			$trail = '';
			if ( preg_match( '/^(\s+)([\s\S]*?)(\s*)$/u', $tok, $wm ) ) {
				$lead  = $wm[1];
				$trail = $wm[3];
			} elseif ( preg_match( '/^([\s\S]*?)(\s+)$/u', $tok, $wm2 ) ) {
				$trail = $wm2[2];
			}

			$tr = ! empty( $map ) ? $lookup( $tok ) : null;
			if ( null !== $tr ) {
				$rendered = esc_html( $tr );
			} else {
				$rendered = $tok;
				$lead     = '';
				$trail    = '';
			}

			if ( $isRtl ) {
				if ( false !== strpos( $rendered, '+' ) ) {
					$rendered = (string) preg_replace(
						'/(\+\d[\d\s\-()]{6,20}\d)/u',
						'<bdi dir="ltr">$1</bdi>',
						$rendered
					);
				}
				if ( false !== strpos( $rendered, '→' ) || false !== stripos( $rendered, '&rarr;' ) || false !== stripos( $rendered, '&#8594;' ) || false !== stripos( $rendered, '&#x2192;' ) ) {
					$rendered = str_ireplace( array( '→', '&rarr;', '&#8594;', '&#x2192;' ), '←', $rendered );
				}
			}

			$outTokens[] = $lead . $rendered . $trail;
		}

		$renderedBody = implode( '', $outTokens );
		if ( ! empty( $rawPlaceholders ) ) {
			$renderedBody = strtr( $renderedBody, $rawPlaceholders );
		}

		return $headPart . $renderedBody;
	}

	/**
	 * Resolve a media map match by exact URL or URL path.
	 *
	 * @param string               $rawUrl   Raw attribute URL.
	 * @param array<string,string> $mediaMap Loaded media map.
	 */
	private static function matchMediaOverride( string $rawUrl, array $mediaMap ): ?string {
		$u = trim( $rawUrl );
		if ( '' === $u ) {
			return null;
		}
		if ( isset( $mediaMap[ $u ] ) ) {
			return $mediaMap[ $u ];
		}
		$path = (string) parse_url( $u, PHP_URL_PATH );
		if ( '' !== $path && isset( $mediaMap[ $path ] ) ) {
			return $mediaMap[ $path ];
		}
		foreach ( $mediaMap as $k => $v ) {
			if ( '' !== $path && (string) parse_url( $k, PHP_URL_PATH ) === $path ) {
				return $v;
			}
		}
		return null;
	}

	/**
	 * Swap `<img src="...">`, `data-src`, and `data-lazy-src` (stripping stale English `srcset`/`data-srcset`)
	 * using backreference-safe `preg_replace_callback()` when a localized image override exists (Q13).
	 *
	 * @param string               $attrs    Image tag attributes.
	 * @param array<string,string> $mediaMap Media replacement map.
	 */
	private static function applyImageOverride( string $attrs, array $mediaMap ): string {
		$replacedAny = false;
		$updated     = (string) preg_replace_callback(
			'#((?<![a-z0-9\-_])(?:src|data-src|data-lazy-src)\s*=\s*)(["\'])([^"\']+)\2#i',
			static function ( array $m ) use ( $mediaMap, &$replacedAny ): string {
				$replacement = self::matchMediaOverride( $m[3], $mediaMap );
				if ( null === $replacement ) {
					return $m[0];
				}
				$replacedAny = true;
				return $m[1] . $m[2] . esc_url( $replacement ) . $m[2];
			},
			$attrs
		);
		if ( ! $replacedAny ) {
			return $attrs;
		}
		$updated = (string) preg_replace( '#(?<![a-z0-9\-_])(?:srcset|data-srcset)\s*=\s*(["\']).*?\1#is', '', $updated );
		return $updated;
	}

	/**
	 * Swap `<a href="...pdf">` using backreference-safe `preg_replace_callback()` when a localized PDF brochure override exists (Q13).
	 *
	 * @param string               $attrs    Anchor tag attributes.
	 * @param array<string,string> $mediaMap Media replacement map.
	 */
	private static function applyPdfOverride( string $attrs, array $mediaMap ): string {
		$replacedAny = false;
		$replaced    = (string) preg_replace_callback(
			'#((?<![a-z0-9\-_])href\s*=\s*)(["\'])([^"\']+)\2#i',
			static function ( array $m ) use ( $mediaMap, &$replacedAny ): string {
				$replacement = self::matchMediaOverride( $m[3], $mediaMap );
				if ( null === $replacement ) {
					return $m[0];
				}
				$replacedAny = true;
				return $m[1] . $m[2] . esc_url( $replacement ) . $m[2];
			},
			$attrs,
			1
		);
		if ( ! $replacedAny ) {
			return $attrs;
		}
		return $replaced . ' data-evot-no-rewrite="1"';
	}

	/**
	 * Check if an HTML tag's attributes explicitly opt out of translation.
	 */
	private static function hasNoTranslateAttr( string $attrs ): bool {
		if ( '' === $attrs ) {
			return false;
		}
		if ( preg_match( '#\b(?:data-no-translate|data-evot-ignore)\b#i', $attrs ) ) {
			return true;
		}
		if ( preg_match( '#\btranslate\s*=\s*(["\']?)no\1#i', $attrs ) ) {
			return true;
		}
		if ( preg_match( '#\bclass\s*=\s*(["\'])[^"\']*\b(?:notranslate|evot-switcher|trp-language-switcher)\b[^"\']*\1#i', $attrs ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Rewrite internal same-host `href` / `action` attribute to include `/<lang>/`.
	 */
	public static function rewriteLinkAttr( string $attrs, string $attrName, string $lang, string $homeHost ): string {
		return (string) preg_replace_callback(
			'#((?<![a-z0-9\-_])' . preg_quote( $attrName, '#' ) . '\s*=\s*)(["\'])(.*?)\2#is',
			static function ( array $m ) use ( $lang, $homeHost ): string {
				$raw = trim( $m[3] );
				if ( '' === $raw || '#' === $raw[0] || 0 === strpos( $raw, '?' ) ) {
					return $m[0];
				}
				if ( preg_match( '#^(mailto:|tel:|javascript:|data:|whatsapp:)#i', $raw ) ) {
					return $m[0];
				}
				if ( 0 === strpos( $raw, '//' ) || preg_match( '#^https?://#i', $raw ) ) {
					$h = strtolower( (string) parse_url( $raw, PHP_URL_HOST ) );
					if ( '' === $h || $h !== $homeHost ) {
						return $m[0];
					}
				} elseif ( '/' !== $raw[0] ) {
					return $m[0];
				}
				$localized = Router::urlForLang( $raw, $lang );
				return $m[1] . $m[2] . esc_attr( $localized ) . $m[2];
			},
			$attrs,
			1
		);
	}

	/**
	 * Recursively collect safe prose strings from JSON-LD (`FAQPage`, `Product`, `BreadcrumbList`).
	 *
	 * @param array<string,mixed> $node JSON-LD array.
	 * @param callable            $add  Collector callback.
	 */
	private static function collectJsonLdStrings( array $node, callable $add ): void {
		if ( isset( $node['@graph'] ) && is_array( $node['@graph'] ) ) {
			foreach ( $node['@graph'] as $child ) {
				if ( is_array( $child ) ) {
					self::collectJsonLdStrings( $child, $add );
				}
			}
			return;
		}

		$types = isset( $node['@type'] ) ? (array) $node['@type'] : array();
		if ( array_intersect( $types, array( 'Question', 'Answer', 'Product', 'ListItem', 'WebPage', 'AboutPage', 'FAQPage' ) ) ) {
			foreach ( array( 'name', 'description', 'text', 'headline' ) as $field ) {
				if ( isset( $node[ $field ] ) && is_string( $node[ $field ] ) ) {
					$add( wp_strip_all_tags( $node[ $field ] ), 'jsonld' );
				}
			}
		}

		foreach ( array( 'mainEntity', 'acceptedAnswer', 'itemListElement', 'additionalProperty', 'item' ) as $subKey ) {
			if ( isset( $node[ $subKey ] ) && is_array( $node[ $subKey ] ) ) {
				if ( 'item' === $subKey && ! isset( $node[ $subKey ]['@type'] ) ) {
					if ( isset( $node[ $subKey ]['name'] ) && is_string( $node[ $subKey ]['name'] ) ) {
						$add( wp_strip_all_tags( $node[ $subKey ]['name'] ), 'jsonld' );
					}
					continue;
				}
				foreach ( $node[ $subKey ] as $k => $v ) {
					if ( is_int( $k ) && is_array( $v ) ) {
						self::collectJsonLdStrings( $v, $add );
					}
				}
				if ( isset( $node[ $subKey ]['@type'] ) ) {
					self::collectJsonLdStrings( $node[ $subKey ], $add );
				}
			}
		}
	}

	/**
	 * Recursively translate safe JSON-LD prose fields in place.
	 *
	 * @param array<string,mixed> $node   JSON-LD node by reference.
	 * @param callable            $lookup Hash lookup function.
	 * @param string              $lang   Target language.
	 */
	private static function translateJsonLdNode( array &$node, callable $lookup, string $lang ): bool {
		$changed = false;

		if ( isset( $node['@graph'] ) && is_array( $node['@graph'] ) ) {
			foreach ( $node['@graph'] as &$child ) {
				if ( is_array( $child ) && self::translateJsonLdNode( $child, $lookup, $lang ) ) {
					$changed = true;
				}
			}
			unset( $child );
			return $changed;
		}

		if ( isset( $node['inLanguage'] ) && is_string( $node['inLanguage'] ) ) {
			$info               = Languages::get( $lang );
			$node['inLanguage'] = $info ? $info['href'] : $lang;
			$changed            = true;
		}

		$types = isset( $node['@type'] ) ? (array) $node['@type'] : array();
		if ( array_intersect( $types, array( 'Question', 'Answer', 'Product', 'ListItem', 'WebPage', 'AboutPage', 'FAQPage' ) ) ) {
			foreach ( array( 'name', 'description', 'text', 'headline' ) as $field ) {
				if ( isset( $node[ $field ] ) && is_string( $node[ $field ] ) ) {
					$tr = $lookup( wp_strip_all_tags( $node[ $field ] ) );
					if ( null !== $tr ) {
						$node[ $field ] = $tr;
						$changed        = true;
					}
				}
			}
		}

		foreach ( array( 'mainEntity', 'acceptedAnswer', 'itemListElement', 'additionalProperty', 'item' ) as $subKey ) {
			if ( isset( $node[ $subKey ] ) && is_array( $node[ $subKey ] ) ) {
				if ( 'item' === $subKey && ! isset( $node[ $subKey ]['@type'] ) ) {
					if ( isset( $node[ $subKey ]['name'] ) && is_string( $node[ $subKey ]['name'] ) ) {
						$tr = $lookup( wp_strip_all_tags( $node[ $subKey ]['name'] ) );
						if ( null !== $tr ) {
							$node[ $subKey ]['name'] = $tr;
							$changed                 = true;
						}
					}
					continue;
				}
				if ( isset( $node[ $subKey ]['@type'] ) ) {
					if ( self::translateJsonLdNode( $node[ $subKey ], $lookup, $lang ) ) {
						$changed = true;
					}
				} else {
					foreach ( $node[ $subKey ] as &$item ) {
						if ( is_array( $item ) && self::translateJsonLdNode( $item, $lookup, $lang ) ) {
							$changed = true;
						}
					}
					unset( $item );
				}
			}
		}

		return $changed;
	}
}
