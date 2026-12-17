<?php
/**
 * High-craft frontend language switcher (5 presets, V1 0px crisp vector SVG flag + uppercase code default)
 * and optional non-intrusive client-side browser language suggestion micro-bubble (Q3 & Q10).
 *
 * Accessibility & Modern Web Guidance (`menu` pattern):
 *  - Language options are `<a href="...">` navigation destinations, so this component uses a semantic
 *    disclosure button (`aria-expanded`, `aria-controls`) + `<ul>` link list WITHOUT `role="menu"`/`role="menuitem"`.
 *  - Supports Escape key dismissal (restoring focus to trigger button) and outside-click dismissal.
 *  - Registers both `[evolution_lang_switcher]` and `[language-switcher]` for 0-code TranslatePress replacement.
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class FrontendSwitcher {

	/**
	 * Instance counter for unique `aria-controls` IDs when multiple switchers render on one page.
	 *
	 * @var int
	 */
	private static $instanceId = 0;

	/**
	 * Whether inline CSS/JS assets have already been queued for output in `wp_footer`.
	 *
	 * @var bool
	 */
	private static $assetsNeeded = false;

	/**
	 * Boot shortcodes, optional nav menu auto-append, and footer switcher/hint assets.
	 */
	public static function boot(): void {
		if ( ! Options::get( 'enabled', 1 ) ) {
			return;
		}

		add_shortcode( 'evolution_lang_switcher', array( __CLASS__, 'shortcode' ) );
		if ( Options::get( 'compat_trp_shortcode', 1 ) && ! shortcode_exists( 'language-switcher' ) ) {
			add_shortcode( 'language-switcher', array( __CLASS__, 'shortcode' ) );
		}

		if ( Options::get( 'switcher_auto_menu', 0 ) ) {
			add_filter( 'wp_nav_menu_items', array( __CLASS__, 'appendToNavMenu' ), 20, 2 );
		}

		add_action( 'wp_footer', array( __CLASS__, 'renderFooterWidgetsAndAssets' ), 20 );
	}

	/**
	 * Shortcode handler `[evolution_lang_switcher preset="v1" radius="0" flags="1" label="code"]`.
	 *
	 * @param array<string,mixed>|string $atts Shortcode attributes.
	 */
	public static function shortcode( $atts = array() ): string {
		$a = shortcode_atts(
			array(
				'preset' => '',
				'style'  => '',
				'theme'  => '',
				'flags'  => '',
				'label'  => '',
				'radius' => '',
			),
			is_array( $atts ) ? $atts : array(),
			'evolution_lang_switcher'
		);

		$overrides = array();
		if ( '' !== $a['preset'] ) {
			$overrides['switcher_preset'] = strtolower( (string) $a['preset'] );
		} elseif ( '' !== $a['style'] ) {
			$overrides['switcher_preset'] = ( 'inline' === $a['style'] ) ? 'v2' : ( 'floating' === $a['style'] ? 'v4' : 'v1' );
		}
		if ( '' !== $a['theme'] ) {
			$overrides['switcher_theme'] = strtolower( (string) $a['theme'] );
		}
		if ( '' !== $a['flags'] ) {
			$overrides['switcher_show_flags'] = (int) $a['flags'];
		}
		if ( '' !== $a['label'] ) {
			$overrides['switcher_label_mode'] = strtolower( (string) $a['label'] );
		}
		if ( '' !== $a['radius'] ) {
			$overrides['switcher_radius'] = (int) $a['radius'];
		}

		return self::render( $overrides );
	}

	/**
	 * Auto-append switcher to the chosen (or first) WordPress navigation menu.
	 *
	 * @param string $items HTML menu items.
	 * @param object $args  wp_nav_menu args.
	 */
	public static function appendToNavMenu( string $items, $args ): string {
		$targetLoc = (string) Options::get( 'switcher_menu_location', '' );
		$curLoc    = is_object( $args ) && isset( $args->theme_location ) ? (string) $args->theme_location : '';
		if ( '' !== $targetLoc && $targetLoc !== $curLoc ) {
			return $items;
		}
		return $items . '<li class="menu-item evot-menu-item" data-no-translate="1">' . self::render() . '</li>';
	}

	/**
	 * Format visible language label (`code` = `EN`, `native` = `Español`, `both` = `ES · Español`).
	 *
	 * @param array<string,mixed> $meta Language catalog entry.
	 * @param string              $mode Label mode.
	 */
	private static function formatLabel( array $meta, string $mode ): string {
		if ( 'native' === $mode ) {
			return (string) $meta['native'];
		}
		if ( 'both' === $mode ) {
			return (string) $meta['upper'] . ' · ' . (string) $meta['native'];
		}
		return (string) $meta['upper'];
	}

	/**
	 * Render language switcher HTML (`V1`..`V5` presets).
	 *
	 * @param array<string,mixed> $overrides Optional runtime overrides.
	 */
	public static function render( array $overrides = array() ): string {
		$targets = Options::targetLangs();
		if ( empty( $targets ) ) {
			return '';
		}

		self::$assetsNeeded = true;
		++self::$instanceId;

		$opts      = array_merge( Options::all(), $overrides );
		$preset    = strtolower( (string) ( $opts['switcher_preset'] ?? 'v1' ) );
		$showFlags = ! empty( $opts['switcher_show_flags'] );
		$labelMode = (string) ( $opts['switcher_label_mode'] ?? 'code' );
		$radius    = max( 0, min( 16, (int) ( $opts['switcher_radius'] ?? 0 ) ) );
		$minWidth  = max( 68, min( 240, (int) ( $opts['switcher_width'] ?? 114 ) ) );
		$theme     = (string) ( $opts['switcher_theme'] ?? 'light' );

		$srcLang  = Router::sourceLang();
		$curLang  = Router::currentLang();
		$srcUrl   = Router::currentSourceUrl();
		$allCodes = array_merge( array( $srcLang ), $targets );

		$items = array();
		foreach ( $allCodes as $code ) {
			$meta = Languages::get( $code );
			if ( ! $meta ) {
				continue;
			}
			$indexable      = ( $code === $srcLang ) || SeoHead::currentIndexableForLang( $code );
			$items[ $code ] = array(
				'code'      => $code,
				'href'      => $meta['href'],
				'label'     => self::formatLabel( $meta, $labelMode ),
				'native'    => $meta['native'],
				'flag'      => $showFlags ? Languages::flagSvg( $code ) : '',
				'url'       => Router::urlForLang( $srcUrl, $code ),
				'active'    => ( $code === $curLang ),
				'indexable' => $indexable,
			);
		}

		if ( ! isset( $items[ $curLang ] ) ) {
			$curLang = $srcLang;
		}
		$curItem = $items[ $curLang ];
		$listId  = 'evot-sw-list-' . self::$instanceId;

		// V2: Minimal Architectural Inline Bar (EN / FR / ES / RU / AR / PT)
		if ( 'v2' === $preset ) {
			$links = array();
			foreach ( $items as $it ) {
				$actCls  = $it['active'] ? ' is-active' : '';
				$ariaCur = $it['active'] ? ' aria-current="page"' : '';
				$relAttr = ( ! $it['active'] && empty( $it['indexable'] ) ) ? ' rel="nofollow"' : '';
				$links[] = '<a class="evot-sw-inline__link' . $actCls . '" href="' . esc_url( $it['url'] ) . '" hreflang="' . esc_attr( $it['href'] ) . '"' . $relAttr . ' data-evot-no-rewrite="1"' . $ariaCur . '>'
					. $it['flag'] . '<span>' . esc_html( $it['label'] ) . '</span></a>';
			}
			return '<nav class="evot-switcher evot-sw-inline" aria-label="Language switcher" data-no-translate="1" translate="no" style="border-radius:' . $radius . 'px;">'
				. implode( '<span class="evot-sw-inline__sep" aria-hidden="true">/</span>', $links )
				. '</nav>';
		}

		// V5: Mobile Drawer Full-Width 2-Column Touch Grid (44px ergonomic target)
		if ( 'v5' === $preset ) {
			$cards = '';
			foreach ( $items as $it ) {
				$actCls  = $it['active'] ? ' is-active' : '';
				$ariaCur = $it['active'] ? ' aria-current="page"' : '';
				$relAttr = ( ! $it['active'] && empty( $it['indexable'] ) ) ? ' rel="nofollow"' : '';
				$cards  .= '<a class="evot-sw-grid__item' . $actCls . '" href="' . esc_url( $it['url'] ) . '" hreflang="' . esc_attr( $it['href'] ) . '"' . $relAttr . ' data-evot-no-rewrite="1" style="border-radius:' . $radius . 'px;"' . $ariaCur . '>'
					. $it['flag'] . '<span>' . esc_html( $it['label'] ) . '</span></a>';
			}
			return '<nav class="evot-switcher evot-sw-grid" aria-label="Language switcher" data-no-translate="1" translate="no">' . $cards . '</nav>';
		}

		// V1 (Flagship Screenshot White 1px Dropdown), V3 (Dark Hero Glass Dropdown), V4 (Floating Pill Dropdown)
		$isDark   = ( 'v3' === $preset || 'dark' === $theme );
		$isFloat  = ( 'v4' === $preset );
		$effRad   = ( $isFloat && 0 === $radius ) ? 999 : $radius;
		$listRad  = min( 12, $effRad );
		$themeCls = $isDark ? ' evot-sw--dark' : ' evot-sw--light';
		$floatCls = $isFloat ? ' evot-sw--pill' : '';

		$optionsHtml = '';
		foreach ( $items as $it ) {
			if ( $it['active'] ) {
				continue;
			}
			$relAttr      = empty( $it['indexable'] ) ? ' rel="nofollow"' : '';
			$optionsHtml .= '<li class="evot-sw__item">'
				. '<a class="evot-sw__link" href="' . esc_url( $it['url'] ) . '" hreflang="' . esc_attr( $it['href'] ) . '"' . $relAttr . ' title="' . esc_attr( $it['native'] ) . '" data-evot-no-rewrite="1">'
				. $it['flag'] . '<span class="evot-sw__txt">' . esc_html( $it['label'] ) . '</span>'
				. '</a></li>';
		}

		return '<div class="evot-switcher evot-sw-dd' . $themeCls . $floatCls . '" data-evot-dd="1" data-no-translate="1" translate="no">'
			. '<button type="button" class="evot-sw__btn" aria-expanded="false" aria-controls="' . esc_attr( $listId ) . '" aria-label="Language: ' . esc_attr( $curItem['native'] ) . '" style="min-width:' . $minWidth . 'px;border-radius:' . $effRad . 'px;">'
			. '<span class="evot-sw__cur">' . $curItem['flag'] . '<span class="evot-sw__txt">' . esc_html( $curItem['label'] ) . '</span></span>'
			. '<svg class="evot-sw__caret" viewBox="0 0 12 12" width="11" height="11" fill="none" aria-hidden="true"><path d="M2.5 4.5L6 8l3.5-3.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>'
			. '</button>'
			. '<ul id="' . esc_attr( $listId ) . '" class="evot-sw__list" style="border-radius:' . $listRad . 'px;" hidden>'
			. $optionsHtml
			. '</ul>'
			. '</div>';
	}

	/**
	 * Render dedicated mobile switcher container when `switcher_mobile_mode` is enabled
	 * (`header` | `bottom-left` | `bottom-right`). Strictly hidden above `switcher_mobile_breakpoint`
	 * so desktop layouts never duplicate the switcher.
	 *
	 * @param array<string,mixed> $overrides Optional runtime overrides (e.g. from unit tests).
	 */
	public static function renderMobilePlacement( array $overrides = array() ): string {
		$opts = array_merge( Options::all(), $overrides );
		$mode = (string) ( $opts['switcher_mobile_mode'] ?? 'none' );
		if ( ! in_array( $mode, array( 'header', 'bottom-left', 'bottom-right' ), true ) ) {
			return '';
		}

		$targets = Options::targetLangs();
		if ( empty( $targets ) ) {
			return '';
		}

		$basePreset = strtolower( (string) ( $opts['switcher_preset'] ?? 'v1' ) );
		$offset     = max( 8, min( 160, (int) ( $opts['switcher_mobile_bottom_offset'] ?? 18 ) ) );

		if ( 'header' === $mode ) {
			$headerPreset = ( 'v3' === $basePreset ) ? 'v3' : 'v1';
			$customSel    = trim( (string) ( $opts['switcher_mobile_header_selector'] ?? '' ) );
			$inner        = self::render(
				array_merge(
					$overrides,
					array(
						'switcher_preset' => $headerPreset,
						'switcher_width'  => 74,
					)
				)
			);
			if ( '' === $inner ) {
				return '';
			}
			return '<div class="evot-mobile-header-slot" data-evot-mobile-header="1" data-ec-live="1" data-evot-target="' . esc_attr( $customSel ) . '" data-no-translate="1" translate="no" style="--evot-mb-bottom:' . $offset . 'px;">'
				. $inner
				. '</div>';
		}

		$dockPreset = in_array( $basePreset, array( 'v1', 'v3', 'v4' ), true ) ? $basePreset : 'v1';
		$posCls     = ( 'bottom-right' === $mode ) ? 'is-right' : 'is-left';
		$inner      = self::render(
			array_merge(
				$overrides,
				array(
					'switcher_preset' => $dockPreset,
					'switcher_width'  => 86,
				)
			)
		);
		if ( '' === $inner ) {
			return '';
		}
		return '<div class="evot-mobile-dock ' . esc_attr( $posCls ) . '" data-evot-mobile-dock="1" data-ec-live="1" data-no-translate="1" translate="no" style="--evot-mb-bottom:' . $offset . 'px;">'
			. $inner
			. '</div>';
	}

	/**
	 * Output optional corner floating widget, optional mobile placement widget (`header` / `bottom-left` / `bottom-right`),
	 * optional Q10 client-side language hint bubble, and minimal zero-dependency switcher CSS/JS in `wp_footer`.
	 */
	public static function renderFooterWidgetsAndAssets(): void {
		if ( is_admin() ) {
			return;
		}

		$mobileMode = (string) Options::get( 'switcher_mobile_mode', 'none' );
		$mobileBp   = max( 480, min( 1280, (int) Options::get( 'switcher_mobile_breakpoint', 1024 ) ) );
		$mobileHtml = self::renderMobilePlacement();
		$hasMobile  = ( '' !== $mobileHtml );

		if ( Options::get( 'switcher_floating_on', 0 ) ) {
			$pos          = 'bottom-right' === Options::get( 'switcher_floating_pos', 'bottom-left' ) ? 'is-right' : 'is-left';
			$hideMobileCl = ( 'bottom-left' === $mobileMode || 'bottom-right' === $mobileMode ) ? ' evot-hide-mobile' : '';
			echo '<div class="evot-floating-dock ' . esc_attr( $pos . $hideMobileCl ) . '" data-no-translate="1" translate="no">'
				. self::render( array( 'switcher_preset' => 'v4' ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				. '</div>';
		}

		if ( $hasMobile ) {
			echo $mobileHtml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		$hintOn = (bool) Options::get( 'browser_lang_hint', 0 ) && ! Router::isTranslatedRequest();
		if ( ! self::$assetsNeeded && ! $hintOn ) {
			return;
		}

		$desktopMin = $mobileBp + 1;

		echo '<style id="evot-switcher-css" data-ec-keep="1">'
			. '.evot-switcher,.evot-switcher *{box-sizing:border-box}'
			. '.evot-flag{display:inline-block;width:20px;height:14px;vertical-align:middle;flex-shrink:0}'
			. '.evot-sw-dd{position:relative;display:inline-block;text-align:left;font-family:-apple-system,BlinkMacSystemFont,"Inter","Segoe UI",sans-serif;z-index:999}'
			. '.evot-sw__btn{appearance:none;display:inline-flex;align-items:center;justify-content:space-between;gap:9px;height:40px;padding:0 13px;background:#FFFFFF;color:#000000;border:1px solid #E2E5EA;font-size:13px;font-weight:700;letter-spacing:.04em;line-height:1;cursor:pointer;transition:border-color .16s cubic-bezier(.22,1,.36,1),background-color .16s cubic-bezier(.22,1,.36,1)}'
			. '.evot-sw__btn:hover,.evot-sw__btn:focus-visible{border-color:#09090B;background:#FAFAFA;color:#000000;outline:none}'
			. '.evot-sw__btn:focus-visible{box-shadow:0 0 0 2px rgba(9,9,11,.18)}'
			. '.evot-sw__cur{display:inline-flex;align-items:center;gap:8px}'
			. '.evot-sw__caret{width:11px !important;height:11px !important;display:block;overflow:visible;transition:transform .16s cubic-bezier(.22,1,.36,1);flex-shrink:0}'
			. '.evot-sw__btn[aria-expanded="true"] .evot-sw__caret{transform:rotate(180deg)}'
			. '.evot-sw__list{position:absolute;top:calc(100% + 2px);inset-inline-start:0;min-width:100%;margin:0;padding:4px 0;list-style:none;background:#FFFFFF;color:#000000;border:1px solid #E2E5EA;border-top:2px solid #000000;box-shadow:0 12px 28px rgba(9,9,11,.1);z-index:1002}'
			. '.evot-sw__list[hidden]{display:none !important}'
			. '.evot-sw__item{margin:0;padding:0;list-style:none}'
			. '.evot-sw__link{display:flex;align-items:center;gap:9px;padding:8px 13px;color:inherit;text-decoration:none;font-size:12.5px;font-weight:700;letter-spacing:.03em;white-space:nowrap;transition:background-color .14s}'
			. '.evot-sw__link:hover,.evot-sw__link:focus-visible{background:#F4F4F5;color:#000000;outline:none}'
			. '.evot-sw--dark .evot-sw__btn{background:rgba(255,255,255,.12);color:#FFFFFF;border-color:rgba(255,255,255,.28);backdrop-filter:blur(10px)}'
			. '.evot-sw--dark .evot-sw__btn:hover{background:rgba(255,255,255,.2);color:#FFFFFF;border-color:rgba(255,255,255,.5)}'
			. '.evot-sw--dark .evot-sw__list{background:#09090B;color:#FFFFFF;border-color:rgba(255,255,255,.22);border-top-color:#FFFFFF}'
			. '.evot-sw--dark .evot-sw__link:hover{background:rgba(255,255,255,.12);color:#FFFFFF}'
			. '.evot-sw--pill .evot-sw__btn{box-shadow:0 10px 26px rgba(9,9,11,.12)}'
			. '.evot-sw-inline{display:inline-flex;align-items:center;gap:4px;flex-wrap:wrap;padding:5px 10px;background:#FFFFFF;border:1px solid #E4E4E7}'
			. '.evot-sw-inline__link{display:inline-flex;align-items:center;gap:5px;padding:3px 6px;color:#52525B;text-decoration:none;font-size:12.5px;font-weight:600;border-bottom:2px solid transparent}'
			. '.evot-sw-inline__link.is-active,.evot-sw-inline__link:hover{color:#09090B;font-weight:700;border-bottom-color:#09090B}'
			. '.evot-sw-inline__sep{opacity:.3;font-size:11px}'
			. '.evot-sw-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px;width:100%;max-width:360px}'
			. '.evot-sw-grid__item{display:flex;align-items:center;gap:8px;min-height:44px;padding:8px 12px;background:#FFFFFF;color:#09090B;border:1px solid #E4E4E7;text-decoration:none;font-size:13px;font-weight:600}'
			. '.evot-sw-grid__item.is-active{border-color:#09090B;background:#F4F4F5;font-weight:700}'
			. '.evot-floating-dock{position:fixed;bottom:22px;z-index:99980}'
			. '.evot-floating-dock.is-left{inset-inline-start:22px}'
			. '.evot-floating-dock.is-right{inset-inline-end:22px}'
			. '.evot-floating-dock .evot-sw__list,.evot-mobile-dock .evot-sw__list,.evot-mobile-header-slot.is-fallback-dock .evot-sw__list{top:auto;bottom:calc(100% + 6px)}'
			. '.evot-mobile-dock{position:fixed;bottom:max(var(--evot-mb-bottom,18px),env(safe-area-inset-bottom,18px));z-index:99982}'
			. '.evot-mobile-dock.is-left{inset-inline-start:16px}'
			. '.evot-mobile-dock.is-right{inset-inline-end:16px}'
			. '.evot-mobile-dock.is-right .evot-sw__list{inset-inline-start:auto;inset-inline-end:0}'
			. '.evot-mobile-dock .evot-sw__btn{height:38px;padding:0 11px;font-size:12.5px;min-width:86px;box-shadow:0 8px 22px rgba(9,9,11,.12)}'
			. '.evot-mobile-header-slot{display:none;align-items:center;flex-shrink:0;z-index:1005}'
			. '.evot-mobile-header-slot.is-mounted{display:inline-flex;margin-inline-start:auto;margin-inline-end:10px}'
			. '.evot-mobile-header-slot.is-mounted .evot-sw__btn{height:34px;padding:0 9px;gap:6px;font-size:12px;min-width:74px !important}'
			. '.evot-mobile-header-slot.is-mounted .evot-flag{width:18px;height:13px}'
			. '.evot-mobile-header-slot.is-mounted .evot-sw__list{inset-inline-start:auto;inset-inline-end:0;top:calc(100% + 4px);min-width:112px}'
			. '.evot-mobile-header-slot.is-fallback-dock{display:inline-flex;position:fixed;bottom:max(var(--evot-mb-bottom,18px),env(safe-area-inset-bottom,18px));inset-inline-start:16px;z-index:99982}'
			. '.evot-mobile-header-slot.is-fallback-dock .evot-sw__btn{height:38px;padding:0 11px;font-size:12.5px;box-shadow:0 8px 22px rgba(9,9,11,.12)}'
			. '@media (min-width:' . $desktopMin . 'px){.evot-mobile-dock,.evot-mobile-header-slot,.evot-mobile-header-slot.is-mounted,.evot-mobile-header-slot.is-fallback-dock{display:none !important}}'
			. '@media (max-width:' . $mobileBp . 'px){.evot-floating-dock.evot-hide-mobile{display:none !important}}'
			. '.evot-lang-hint{position:fixed;bottom:20px;inset-inline-start:20px;z-index:99979;display:inline-flex;align-items:center;gap:10px;padding:9px 14px;background:#FFFFFF;color:#09090B;border:1px solid rgba(9,9,11,.14);border-radius:999px;box-shadow:0 14px 34px rgba(9,9,11,.12);font-size:12.5px}'
			. '.evot-lang-hint a{color:#09090B;font-weight:700;text-decoration:underline;text-underline-offset:3px}'
			. '.evot-lang-hint button{appearance:none;border:0;background:transparent;color:#71717A;font-size:15px;line-height:1;cursor:pointer;padding:2px 4px}'
			. '@media (prefers-reduced-motion:reduce){.evot-sw__btn,.evot-sw__caret,.evot-sw__link{transition:none}}'
			. '</style>' . "\n";

		$hintMap = array();
		if ( $hintOn ) {
			$srcUrl = Router::currentSourceUrl();
			foreach ( Options::targetLangs() as $lc ) {
				$m = Languages::get( $lc );
				if ( $m ) {
					$hintMap[ $lc ] = array(
						'native' => $m['native'],
						'url'    => Router::urlForLang( $srcUrl, $lc ),
					);
				}
			}
		}

		// Note: zero bare `&&` inside inline script (strictly nested `if`s for WordPress entity hygiene).
		echo '<script id="evot-switcher-js" data-ec-keep="1">(function(){'
			. 'function closeAll(except){var boxes=document.querySelectorAll("[data-evot-dd]");for(var i=0;i<boxes.length;i++){if(boxes[i]===except)continue;var b=boxes[i].querySelector(".evot-sw__btn"),l=boxes[i].querySelector(".evot-sw__list");if(b)b.setAttribute("aria-expanded","false");if(l)l.hidden=true;}}'
			. 'document.addEventListener("click",function(e){var btn=e.target.closest?e.target.closest(".evot-sw__btn"):null;if(btn){var box=btn.closest("[data-evot-dd]");if(box){var list=box.querySelector(".evot-sw__list");var open=btn.getAttribute("aria-expanded")==="true";closeAll(box);btn.setAttribute("aria-expanded",open?"false":"true");if(list)list.hidden=open;return;}}if(!e.target.closest||!e.target.closest("[data-evot-dd]"))closeAll(null);});'
			. 'document.addEventListener("keydown",function(e){if(e.key==="Escape"){var openBtn=document.querySelector(".evot-sw__btn[aria-expanded=\"true\"]");closeAll(null);if(openBtn)openBtn.focus();}});';

		if ( 'header' === $mobileMode && $hasMobile ) {
			echo 'function mountMobileHeader(){var slot=document.querySelector("[data-evot-mobile-header]");if(!slot)return;var custom=slot.getAttribute("data-evot-target")||"";var sels=[];if(custom){sels.push(custom);}sels=sels.concat([".nvh-burger",".evc-burger",".evg-burger",".nv-menu-toggle",".site-menu-toggle",".mobile-toggle","#mobileToggleBtn",".menu-toggle",".mobile-menu-toggle",".nav-toggle",".ast-mobile-menu-trigger-minimal",".elementor-menu-toggle",".ct-header-trigger","header button[aria-controls*=\"nav\" i]","header button[aria-controls*=\"menu\" i]","header button[aria-controls*=\"drawer\" i]","header button[aria-label*=\"menu\" i]","header .hamburger","button.menu-toggle"]);var target=null;for(var s=0;s<sels.length;s++){try{var el=document.querySelector(sels[s]);if(el){if(el!==slot){target=el;break;}}}catch(err){}}if(target){if(target.parentNode){target.parentNode.insertBefore(slot,target);slot.classList.add("is-mounted");return;}}slot.classList.add("is-fallback-dock");}if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",mountMobileHeader);}else{mountMobileHeader();}';
		}

		if ( $hintOn && ! empty( $hintMap ) ) {
			echo 'try{if(!localStorage.getItem("evot_hint_off")){var map=' . wp_json_encode( $hintMap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE ) . ';var nav=(navigator.language||"").slice(0,2).toLowerCase();if(map[nav]){var u=String(map[nav].url||"");if(u.indexOf("https://")===0||u.indexOf("http://")===0||u.indexOf("/")===0){var bar=document.createElement("div");bar.className="evot-lang-hint";bar.setAttribute("data-no-translate","1");var sp=document.createElement("span");sp.textContent=String(map[nav].native||"")+"?";var a=document.createElement("a");a.setAttribute("href",u);a.textContent="Switch / 切换";var btn=document.createElement("button");btn.setAttribute("type","button");btn.setAttribute("aria-label","Dismiss");btn.textContent="\u00d7";btn.onclick=function(){localStorage.setItem("evot_hint_off","1");bar.remove();};bar.appendChild(sp);bar.appendChild(a);bar.appendChild(btn);document.body.appendChild(bar);}}}}catch(err){}';
		}

		echo '})();</script>' . "\n";
	}
}
