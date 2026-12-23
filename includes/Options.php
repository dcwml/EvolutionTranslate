<?php
/**
 * Strongly-typed settings schema, sanitization, snapshot rollback, and API key management.
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class Options {

	const OPT          = 'evolution_translate_settings';
	const SNAPSHOT_OPT = 'evolution_translate_snapshot';

	/**
	 * Safe opt-in generic HTML attributes administrators may enable in Tab 4 (v1.4.0).
	 * Explicitly excludes technical/business attributes like `data-id`, `data-slug`, `data-sku`, `data-json`.
	 */
	const OPTIONAL_EXTRA_ATTRS = array(
		'data-title',
		'data-desc',
		'data-tooltip',
		'data-caption',
		'data-label',
		'data-spec',
		'title',
	);

	/**
	 * Cached runtime options array.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $cache = null;

	/**
	 * Canonical defaults (Locked to Evolution Suite VI 2.0 & /grill-me Q1-Q13 decisions).
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'enabled'                 => 1,
			'source_lang'             => 'en',
			'target_langs'            => array( 'fr', 'es', 'ru', 'ar', 'pt' ),

			// Frontend switcher design & placement (Q3 & Q10: V1 0px Flag+Code default, 0 server-side 302).
			'switcher_preset'         => 'v1',       // v1 (white 1px flag+code dropdown) | v2 (inline bar) | v3 (dark glass) | v4 (floating pill) | v5 (mobile 2-col grid)
			'switcher_style'          => 'dropdown', // legacy alias synced with switcher_preset
			'switcher_show_flags'     => 1,
			'switcher_label_mode'     => 'code',     // code (EN/FR/ES) | native | both
			'switcher_theme'          => 'light',    // light | dark | auto
			'switcher_radius'         => 0,          // 0..12 px (0px locked per VI 2.0 decision)
			'switcher_width'          => 114,        // px min-width for dropdown trigger
			'switcher_auto_menu'      => 0,          // 1 = auto-append to primary nav menu
			'switcher_menu_location'  => '',         // empty = first available nav menu
			'switcher_floating_on'           => 0,          // 1 = also render corner floating switcher (desktop+mobile)
			'switcher_floating_pos'          => 'bottom-left', // bottom-left | bottom-right (avoids WhatsApp widget)
			'switcher_mobile_mode'           => 'none',     // none | header (left of burger) | bottom-left | bottom-right (mobile-only)
			'switcher_mobile_breakpoint'     => 1024,       // px max-width triggering mobile placement (480..1280)
			'switcher_mobile_bottom_offset'  => 18,         // px bottom safe offset for mobile corner dock (8..160)
			'switcher_mobile_header_selector' => '',        // optional custom CSS selector for mobile burger/header target
			'browser_lang_hint'       => 0,          // Q10: optional client-side non-intrusive language suggestion micro-bubble (never server 302!)
			'compat_trp_shortcode'    => 1,          // Q3: register [language-switcher] alias for 0-code TRP drop-in

			// Semantic context, block tag reordering & glossary locks (Q11).
			'brand_context'           => 'High-end B2B/B2C brand website. Localize with idiomatic native industry terminology and local buyer search intent. Never translate literally word-for-word.',
			'protected_terms'         => "ISO 9001\nFSC\nBS 5852",
			'glossary_json'           => '{}',
			'exclude_paths'           => "/wp-admin\n/wp-json\n/wp-login.php\n/xmlrpc.php\n/feed/",
			'exclude_selectors'       => ".evot-switcher\n[data-no-translate]\n[translate=\"no\"]\ncode\npre",

			// SEO, GEO, 95% Indexation Gate, Transcreation, Forms & RTL standards (Q5, Q7, Q8, Q9).
			'indexation_gate_pct'     => 95,         // Q7: < 95% outputs noindex,follow & hides from hreflang/Sitemap; >= 95% unlocks indexation!
			'transcreation_seo'       => 1,          // Q8: dedicated native buyer keyword Transcreation for Title (<=65c), Meta (<=158c) & FAQ JSON-LD
			'cf7_attribution'         => 1,          // Q9: localize CF7 AJAX messages, inject window.EVOT_LANG, append Visitor Language to inquiries
			'seo_hreflang'            => 1,
			'seo_translate_meta'      => 1,
			'seo_translate_jsonld'    => 1,
			'seo_translate_alt'        => 1,
			'extra_translatable_attrs' => array(),    // v1.4.0 opt-in generic attrs (empty by default to avoid breaking business data-*)
			'ignored_data_attrs'       => array(),    // v1.4.2 user-ignored Class-B technical data-* attrs
			'sitemap_multilang'        => 1,
			'sitemap_exclude_cpts'    => 'ps_item',
			'llms_txt_multilang'      => 1,
			'rtl_auto_fix'            => 1,

			// v1.5.3 Archive (term taxonomy & CPT archive) translation & indexation channel.
			'translate_archives'      => 0,          // 1 = scan/translate archive pages & unlock indexation via 95% gate
			'archive_taxonomies'      => array(),    // manual taxonomy whitelist; empty = all public taxonomies (minus blocked internals)

			// Legacy TRP migration hygiene (Q12).
			'trp_import_mode'         => 'human_only', // human_only (status=2 only, rejects machine slop) | all (include status=1)

			// Automatic daily post / page / CPT translation engine (LLM API).
			'auto_translate_posts'    => 1,
			'auto_translate_types'    => array( 'post', 'page' ),
			'llm_preset'              => 'deepseek', // deepseek | openai | gemini | anthropic | custom
			'llm_base_url'            => 'https://api.deepseek.com/v1',
			'llm_model'               => 'deepseek-flash',
			'llm_api_key'             => '',
			'llm_tone'                => 'editorial', // editorial | b2b_trade | conversion | literal
			'llm_effort'              => 'low',       // low (fast/cost-saving) | high (deep reasoning)
			'llm_custom_prompt'       => '',
			'queue_batch_size'        => 2,
			'fetch_timeout'           => 30, // v1.4.4 configurable internal HTML fetch timeout (10..120s, helps slow Elementor/heavy sites)

			// v1.5.0 Mode B token diet + concurrent pipeline.
			'pipeline_pages'          => 10, // 1..30 pages claimed per pipeline iteration (all pending langs of each page)
			'fetch_concurrency'       => 4,  // 1..8 parallel source-HTML fetches
			'llm_concurrency'         => 8,  // 1..16 parallel LLM requests (auto-halved on HTTP 429/5xx)
			'multi_lang_requests'     => 1,  // 1 = one LLM request returns every pending language for a chunk
			'prefetch_scheduled'      => 1,  // 1 = pre-translate scheduled (`future`) posts before they go live
			'tick_time_budget'        => 45, // 10..120 s wall-clock budget per cron/HTTP pipeline tick (WP-CLI is unbounded)

			// Mode A zero-API-key untranslated change email digest (v1.1.0).
			'notify_mode'             => 'daily', // daily | debounce_30m | off
			'notify_email'            => '',      // empty = auto fallback to WP site admin_email

			// Lifecycle, security hardening, updates & AI takeover key (Q6 & v1.3.0).
			'remote_api_enabled'      => 1,  // 1 = allow X-EvolutionTranslate-Key takeover; 0 = admin-session only
			'remote_api_ip_allowlist' => '', // optional comma/newline IPv4/IPv6/CIDR allowlist for remote key requests
			'trust_cloudflare_ip'     => 0,  // 1 = trust CF-Connecting-IP header (enable ONLY when origin is strictly behind Cloudflare)
			'cache_synergy'           => 1,
			'github_updates'          => 1,
			'wipe_on_uninstall'       => 0,
			'api_key'                 => '',
		);
	}

	/**
	 * Ensure stored settings exist and have a valid 48-char API key.
	 */
	public static function ensureDefaults(): void {
		$raw = get_option( self::OPT, null );
		if ( ! is_array( $raw ) ) {
			$defs            = self::defaults();
			$defs['api_key'] = self::generateKey();
			update_option( self::OPT, $defs, true );
			self::$cache = $defs;
			return;
		}
		if ( empty( $raw['api_key'] ) || strlen( (string) $raw['api_key'] ) < 32 ) {
			$raw['api_key'] = self::generateKey();
			update_option( self::OPT, self::sanitize( $raw ), true );
		}
		self::$cache = null;
	}

	/**
	 * Return merged settings array.
	 *
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$stored = get_option( self::OPT, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$merged = array_merge( self::defaults(), $stored );
		if ( empty( $merged['api_key'] ) ) {
			$merged['api_key'] = self::generateKey();
		}
		self::$cache = $merged;
		return self::$cache;
	}

	/**
	 * Flush runtime cache after direct updates.
	 */
	public static function flushRuntimeCache(): void {
		self::$cache = null;
	}

	/**
	 * Read a single option key.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function get( string $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Return active target language codes (excluding source_lang).
	 *
	 * @return array<int,string>
	 */
	public static function targetLangs(): array {
		$s       = self::all();
		$src     = strtolower( (string) $s['source_lang'] );
		$catalog = Languages::catalog();
		$out     = array();
		foreach ( (array) $s['target_langs'] as $code ) {
			$c = strtolower( trim( (string) $code ) );
			if ( '' !== $c && $c !== $src && isset( $catalog[ $c ] ) && ! in_array( $c, $out, true ) ) {
				$out[] = $c;
			}
		}
		return $out;
	}

	/**
	 * v1.5.0 Mode B pipeline integer settings with inclusive `[min, max]` ranges (C4 contract).
	 *
	 * @return array<string,array{0:int,1:int}>
	 */
	public static function pipelineIntRanges(): array {
		return array(
			'pipeline_pages'    => array( 1, 30 ),
			'fetch_concurrency' => array( 1, 8 ),
			'llm_concurrency'   => array( 1, 16 ),
			'tick_time_budget'  => array( 10, 120 ),
		);
	}

	/**
	 * Read a v1.5.0 pipeline integer setting clamped to its contract range (defensive against stale/invalid stored values).
	 *
	 * @param string $key Setting key (`pipeline_pages` | `fetch_concurrency` | `llm_concurrency` | `tick_time_budget`).
	 */
	public static function pipelineInt( string $key ): int {
		$ranges   = self::pipelineIntRanges();
		$defaults = self::defaults();
		$val      = (int) self::get( $key, $defaults[ $key ] ?? 1 );
		if ( ! isset( $ranges[ $key ] ) ) {
			return $val;
		}
		return max( $ranges[ $key ][0], min( $ranges[ $key ][1], $val ) );
	}

	/**
	 * Strict sanitizer for WP Settings API & REST partial updates.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ): array {
		$prev    = self::all();
		$in      = is_array( $input ) ? $input : array();
		$catalog = Languages::catalog();
		$clean   = $prev;

		$boolKeys = array(
			'enabled',
			'switcher_show_flags',
			'switcher_auto_menu',
			'switcher_floating_on',
			'browser_lang_hint',
			'compat_trp_shortcode',
			'transcreation_seo',
			'cf7_attribution',
			'seo_hreflang',
			'seo_translate_meta',
			'seo_translate_jsonld',
			'seo_translate_alt',
			'sitemap_multilang',
			'llms_txt_multilang',
			'rtl_auto_fix',
			'auto_translate_posts',
			'remote_api_enabled',
			'trust_cloudflare_ip',
			'cache_synergy',
			'github_updates',
			'wipe_on_uninstall',
			'multi_lang_requests',
			'prefetch_scheduled',
			'translate_archives',
		);

		$isFormPost = ! empty( $in['_evot_form_submit'] );
		if ( $isFormPost && ! empty( $prev ) ) {
			update_option( self::SNAPSHOT_OPT, $prev, false );
		}
		foreach ( $boolKeys as $bk ) {
			if ( array_key_exists( $bk, $in ) ) {
				$clean[ $bk ] = ! empty( $in[ $bk ] ) ? 1 : 0;
			} elseif ( $isFormPost && isset( $in['_evot_tab_fields'] ) && is_array( $in['_evot_tab_fields'] ) && in_array( $bk, $in['_evot_tab_fields'], true ) ) {
				$clean[ $bk ] = 0;
			} elseif ( $isFormPost && ! isset( $in['_evot_tab_fields'] ) ) {
				$clean[ $bk ] = 0;
			}
		}

		if ( isset( $in['source_lang'] ) ) {
			$sl = strtolower( trim( (string) $in['source_lang'] ) );
			if ( isset( $catalog[ $sl ] ) ) {
				$clean['source_lang'] = $sl;
			}
		}

		if ( array_key_exists( 'target_langs', $in ) ) {
			$rawLangs = is_array( $in['target_langs'] )
				? $in['target_langs']
				: preg_split( '/[\s,]+/', (string) $in['target_langs'], -1, PREG_SPLIT_NO_EMPTY );
			$tOut     = array();
			foreach ( (array) $rawLangs as $lc ) {
				$c = strtolower( trim( (string) $lc ) );
				if ( isset( $catalog[ $c ] ) && $c !== $clean['source_lang'] && ! in_array( $c, $tOut, true ) ) {
					$tOut[] = $c;
				}
			}
			$clean['target_langs'] = $tOut;
		} elseif ( $isFormPost && isset( $in['_evot_tab_fields'] ) && is_array( $in['_evot_tab_fields'] ) && in_array( 'target_langs', $in['_evot_tab_fields'], true ) ) {
			$clean['target_langs'] = array();
		}

		if ( isset( $in['switcher_preset'] ) && in_array( $in['switcher_preset'], array( 'v1', 'v2', 'v3', 'v4', 'v5' ), true ) ) {
			$clean['switcher_preset'] = $in['switcher_preset'];
			if ( 'v2' === $in['switcher_preset'] ) {
				$clean['switcher_style'] = 'inline';
			} elseif ( 'v4' === $in['switcher_preset'] ) {
				$clean['switcher_style'] = 'floating';
			} else {
				$clean['switcher_style'] = 'dropdown';
			}
		} elseif ( isset( $in['switcher_style'] ) && in_array( $in['switcher_style'], array( 'dropdown', 'inline', 'floating' ), true ) ) {
			$clean['switcher_style']  = $in['switcher_style'];
			$clean['switcher_preset'] = ( 'inline' === $in['switcher_style'] ) ? 'v2' : ( 'floating' === $in['switcher_style'] ? 'v4' : 'v1' );
		}

		if ( isset( $in['switcher_label_mode'] ) && in_array( $in['switcher_label_mode'], array( 'code', 'native', 'both' ), true ) ) {
			$clean['switcher_label_mode'] = $in['switcher_label_mode'];
		}
		if ( isset( $in['switcher_theme'] ) && in_array( $in['switcher_theme'], array( 'light', 'dark', 'auto' ), true ) ) {
			$clean['switcher_theme'] = $in['switcher_theme'];
		}
		if ( isset( $in['switcher_floating_pos'] ) && in_array( $in['switcher_floating_pos'], array( 'bottom-left', 'bottom-right' ), true ) ) {
			$clean['switcher_floating_pos'] = $in['switcher_floating_pos'];
		}
		if ( isset( $in['switcher_mobile_mode'] ) && in_array( $in['switcher_mobile_mode'], array( 'none', 'header', 'bottom-left', 'bottom-right' ), true ) ) {
			$clean['switcher_mobile_mode'] = $in['switcher_mobile_mode'];
		}
		if ( isset( $in['switcher_mobile_breakpoint'] ) ) {
			$clean['switcher_mobile_breakpoint'] = max( 480, min( 1280, (int) $in['switcher_mobile_breakpoint'] ) );
		}
		if ( isset( $in['switcher_mobile_bottom_offset'] ) ) {
			$clean['switcher_mobile_bottom_offset'] = max( 8, min( 160, (int) $in['switcher_mobile_bottom_offset'] ) );
		}
		if ( isset( $in['switcher_mobile_header_selector'] ) ) {
			$rawSel = sanitize_text_field( (string) $in['switcher_mobile_header_selector'] );
			$rawSel = preg_replace( '/[<>{};`\\\\]+/', '', $rawSel );
			$clean['switcher_mobile_header_selector'] = substr( trim( (string) $rawSel ), 0, 160 );
		}
		if ( isset( $in['switcher_radius'] ) ) {
			$clean['switcher_radius'] = max( 0, min( 16, (int) $in['switcher_radius'] ) );
		}
		if ( isset( $in['switcher_width'] ) ) {
			$clean['switcher_width'] = max( 84, min( 240, (int) $in['switcher_width'] ) );
		}
		if ( isset( $in['switcher_menu_location'] ) ) {
			$clean['switcher_menu_location'] = sanitize_key( (string) $in['switcher_menu_location'] );
		}
		if ( isset( $in['indexation_gate_pct'] ) ) {
			$clean['indexation_gate_pct'] = max( 0, min( 100, (int) $in['indexation_gate_pct'] ) );
		}
		if ( isset( $in['trp_import_mode'] ) && in_array( $in['trp_import_mode'], array( 'human_only', 'all' ), true ) ) {
			$clean['trp_import_mode'] = $in['trp_import_mode'];
		}

		$textAreas = array( 'brand_context', 'protected_terms', 'exclude_paths', 'exclude_selectors', 'sitemap_exclude_cpts' );
		foreach ( $textAreas as $tk ) {
			if ( isset( $in[ $tk ] ) ) {
				$rawTxt       = wp_strip_all_tags( (string) $in[ $tk ] );
				$rawTxt       = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $rawTxt );
				$clean[ $tk ] = trim( $rawTxt );
			}
		}

		if ( isset( $in['glossary_json'] ) ) {
			$gj                     = trim( (string) $in['glossary_json'] );
			$decoded                = json_decode( $gj, true );
			$clean['glossary_json'] = is_array( $decoded )
				? (string) wp_json_encode( $decoded, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT )
				: '{}';
		}

		if ( array_key_exists( 'auto_translate_types', $in ) ) {
			$rawTypes = is_array( $in['auto_translate_types'] )
				? $in['auto_translate_types']
				: preg_split( '/[\s,]+/', (string) $in['auto_translate_types'], -1, PREG_SPLIT_NO_EMPTY );
			$ptOut    = array();
			foreach ( (array) $rawTypes as $pt ) {
				$k = sanitize_key( (string) $pt );
				if ( '' !== $k && ! in_array( $k, $ptOut, true ) ) {
					$ptOut[] = $k;
				}
			}
			$clean['auto_translate_types'] = $ptOut;
		} elseif ( $isFormPost && isset( $in['_evot_tab_fields'] ) && is_array( $in['_evot_tab_fields'] ) && in_array( 'auto_translate_types', $in['_evot_tab_fields'], true ) ) {
			$clean['auto_translate_types'] = array();
		}

		if ( array_key_exists( 'archive_taxonomies', $in ) ) {
			$rawTax = is_array( $in['archive_taxonomies'] )
				? $in['archive_taxonomies']
				: preg_split( '/[\s,]+/', (string) $in['archive_taxonomies'], -1, PREG_SPLIT_NO_EMPTY );
			$taxOut = array();
			foreach ( (array) $rawTax as $tax ) {
				$k = sanitize_key( (string) $tax );
				if ( '' !== $k && ! in_array( $k, $taxOut, true ) ) {
					$taxOut[] = $k;
				}
			}
			$clean['archive_taxonomies'] = $taxOut;
		} elseif ( $isFormPost && isset( $in['_evot_tab_fields'] ) && is_array( $in['_evot_tab_fields'] ) && in_array( 'archive_taxonomies', $in['_evot_tab_fields'], true ) ) {
			$clean['archive_taxonomies'] = array();
		}

		if ( isset( $in['llm_preset'] ) && in_array( $in['llm_preset'], array( 'deepseek', 'openai', 'gemini', 'anthropic', 'custom' ), true ) ) {
			$clean['llm_preset'] = $in['llm_preset'];
		}
		if ( isset( $in['llm_base_url'] ) ) {
			$rawUrl = trim( (string) $in['llm_base_url'] );
			$u      = esc_url_raw( $rawUrl, array( 'https' ) );
			if ( '' !== $u && self::isSafeHttpsUrl( $u ) ) {
				$clean['llm_base_url'] = rtrim( $u, '/' );
			}
		}
		if ( isset( $in['llm_model'] ) ) {
			$clean['llm_model'] = preg_replace( '/[^a-zA-Z0-9._:\-\/]/', '', trim( (string) $in['llm_model'] ) );
		}
		$providedNewLlmKey = false;
		if ( isset( $in['llm_api_key'] ) ) {
			$k = trim( (string) $in['llm_api_key'] );
			// Preserve existing secret when masked placeholder (`••••` or `****`) is submitted from Admin UI.
			if ( '' === $k ) {
				$clean['llm_api_key'] = '';
			} elseif ( false === strpos( $k, '•' ) && false === strpos( $k, '***' ) ) {
				$sanKey               = sanitize_text_field( $k );
				$clean['llm_api_key'] = $sanKey;
				if ( '' !== $sanKey ) {
					$providedNewLlmKey = true;
				}
			}
		}
		// Normalize stored Base URL for official presets so stale cross-provider URLs never linger in DB/UI.
		$prevPreset    = (string) ( $prev['llm_preset'] ?? 'deepseek' );
		$prevUrl       = (string) ( $prev['llm_base_url'] ?? 'https://api.deepseek.com/v1' );
		$presetChanged = ( (string) $clean['llm_preset'] !== $prevPreset );
		if (
			in_array( (string) $clean['llm_preset'], array( 'gemini', 'anthropic' ), true )
			|| ( $presetChanged && in_array( (string) $clean['llm_preset'], array( 'openai', 'deepseek' ), true ) )
		) {
			$clean['llm_base_url'] = self::normalizeLlmBaseUrl( (string) $clean['llm_preset'], (string) $clean['llm_base_url'] );
		}
		// Security guard (P0-1): clear stored API key whenever provider preset or endpoint host/scheme changes
		// without an explicit new non-masked key (prevents 2-step key exfiltration & cross-provider key leakage).
		$prevOrigin    = self::llmEndpointOrigin( $prevPreset, $prevUrl );
		$nextOrigin    = self::llmEndpointOrigin( (string) $clean['llm_preset'], (string) $clean['llm_base_url'] );
		$originChanged = ( $nextOrigin !== $prevOrigin );
		if ( ( $presetChanged || $originChanged ) && ! $providedNewLlmKey ) {
			$clean['llm_api_key'] = '';
		}
		if ( isset( $in['queue_batch_size'] ) ) {
			$clean['queue_batch_size'] = max( 1, min( 10, (int) $in['queue_batch_size'] ) );
		}
		if ( isset( $in['fetch_timeout'] ) ) {
			$clean['fetch_timeout'] = max( 10, min( 120, (int) $in['fetch_timeout'] ) );
		}
		foreach ( self::pipelineIntRanges() as $pk => $range ) {
			if ( isset( $in[ $pk ] ) && is_scalar( $in[ $pk ] ) ) {
				$clean[ $pk ] = max( $range[0], min( $range[1], (int) $in[ $pk ] ) );
			}
		}
		if ( isset( $in['llm_tone'] ) && in_array( $in['llm_tone'], array( 'editorial', 'b2b_trade', 'conversion', 'literal' ), true ) ) {
			$clean['llm_tone'] = $in['llm_tone'];
		}
		if ( isset( $in['llm_effort'] ) && in_array( $in['llm_effort'], array( 'low', 'high' ), true ) ) {
			$clean['llm_effort'] = $in['llm_effort'];
		}
		if ( isset( $in['llm_custom_prompt'] ) ) {
			$clean['llm_custom_prompt'] = mb_substr( trim( wp_strip_all_tags( (string) $in['llm_custom_prompt'] ) ), 0, 1200, 'UTF-8' );
		}

		if ( isset( $in['notify_mode'] ) && in_array( $in['notify_mode'], array( 'daily', 'debounce_30m', 'off' ), true ) ) {
			$clean['notify_mode'] = $in['notify_mode'];
		}
		if ( isset( $in['notify_email'] ) ) {
			$clean['notify_email'] = self::sanitizeEmailList( (string) $in['notify_email'] );
		}
		if ( isset( $in['remote_api_ip_allowlist'] ) ) {
			$clean['remote_api_ip_allowlist'] = self::sanitizeIpAllowlist( (string) $in['remote_api_ip_allowlist'] );
		}
		if ( array_key_exists( 'extra_translatable_attrs', $in ) ) {
			$rawAttrs = is_array( $in['extra_translatable_attrs'] )
				? $in['extra_translatable_attrs']
				: preg_split( '/[\s,]+/', (string) $in['extra_translatable_attrs'], -1, PREG_SPLIT_NO_EMPTY );
			$aOut     = array();
			foreach ( (array) $rawAttrs as $attr ) {
				$k = strtolower( trim( (string) $attr ) );
				if ( in_array( $k, self::OPTIONAL_EXTRA_ATTRS, true ) && ! in_array( $k, $aOut, true ) ) {
					$aOut[] = $k;
				}
			}
			$clean['extra_translatable_attrs'] = $aOut;
		} elseif ( $isFormPost && isset( $in['_evot_tab_fields'] ) && is_array( $in['_evot_tab_fields'] ) && in_array( 'extra_translatable_attrs', $in['_evot_tab_fields'], true ) ) {
			$clean['extra_translatable_attrs'] = array();
		}
		if ( array_key_exists( 'ignored_data_attrs', $in ) ) {
			$rawIgn = is_array( $in['ignored_data_attrs'] )
				? $in['ignored_data_attrs']
				: preg_split( '/[\s,]+/', (string) $in['ignored_data_attrs'], -1, PREG_SPLIT_NO_EMPTY );
			$iOut   = array();
			foreach ( (array) $rawIgn as $attr ) {
				$k = strtolower( trim( (string) $attr ) );
				if ( 1 === preg_match( '/^data-[a-z0-9\-_]{1,48}$/', $k ) && ! in_array( $k, $iOut, true ) ) {
					$iOut[] = $k;
				}
			}
			$clean['ignored_data_attrs'] = array_slice( $iOut, 0, 200 );
		}

		if ( empty( $clean['api_key'] ) || strlen( (string) $clean['api_key'] ) < 32 ) {
			$clean['api_key'] = ! empty( $prev['api_key'] ) ? $prev['api_key'] : self::generateKey();
		}

		self::$cache = $clean;
		return $clean;
	}

	/**
	 * Validate that an LLM endpoint URL strictly uses `https://` and targets a public non-loopback/non-private host.
	 */
	public static function isSafeHttpsUrl( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url ) {
			return false;
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return false;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( rtrim( (string) ( $parts['host'] ?? '' ), '.' ) );
		if ( 'https' !== $scheme || '' === $host ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		if (
			in_array( $host, array( 'localhost', 'ip6-localhost', 'ip6-loopback', 'metadata.google.internal' ), true )
			|| preg_match( '/\.(?:localhost|local|internal)$/i', $host )
		) {
			return false;
		}
		$ip = trim( $host, '[]' );
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		// Enforce RFC 3696 DNS labels and a valid non-numeric TLD (blocks octal/hex/short IPv4 SSRF bypasses like 0177.0.0.1, 127.1, 0x7f.0.0.1, 169.254.43518).
		$labels = explode( '.', $host );
		if ( count( $labels ) < 2 ) {
			return false;
		}
		foreach ( $labels as $label ) {
			if ( '' === $label || ! preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label ) ) {
				return false;
			}
		}
		$tld = $labels[ count( $labels ) - 1 ];
		if ( ! preg_match( '/^(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})$/', $tld ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Check whether a parsed hostname strictly equals or is a subdomain of `$domain`.
	 */
	private static function hostMatchesDomain( string $host, string $domain ): bool {
		$host   = strtolower( rtrim( $host, '.' ) );
		$domain = strtolower( ltrim( $domain, '.' ) );
		if ( '' === $host || '' === $domain ) {
			return false;
		}
		if ( $host === $domain ) {
			return true;
		}
		$suffix = '.' . $domain;
		return strlen( $host ) > strlen( $suffix ) && substr( $host, -strlen( $suffix ) ) === $suffix;
	}

	/**
	 * Normalize an LLM Base URL for official presets, preventing cross-provider URL bleed.
	 */
	public static function normalizeLlmBaseUrl( string $preset, string $baseUrl ): string {
		$baseUrl = rtrim( trim( $baseUrl ), '/' );
		if ( 'gemini' === $preset ) {
			return 'https://generativelanguage.googleapis.com/v1beta';
		}
		if ( 'anthropic' === $preset ) {
			return 'https://api.anthropic.com/v1';
		}
		$host = strtolower( (string) parse_url( $baseUrl, PHP_URL_HOST ) );
		if ( 'openai' === $preset ) {
			if (
				'' === $baseUrl
				|| self::hostMatchesDomain( $host, 'deepseek.com' )
				|| self::hostMatchesDomain( $host, 'googleapis.com' )
				|| self::hostMatchesDomain( $host, 'anthropic.com' )
			) {
				return 'https://api.openai.com/v1';
			}
		} elseif ( 'deepseek' === $preset ) {
			if (
				'' === $baseUrl
				|| self::hostMatchesDomain( $host, 'openai.com' )
				|| self::hostMatchesDomain( $host, 'googleapis.com' )
				|| self::hostMatchesDomain( $host, 'anthropic.com' )
			) {
				return 'https://api.deepseek.com/v1';
			}
		}
		return $baseUrl;
	}

	/**
	 * Return canonical `scheme://host[:port]` origin for an LLM preset + base URL pair.
	 */
	public static function llmEndpointOrigin( string $preset, string $baseUrl ): string {
		$eff   = self::normalizeLlmBaseUrl( $preset, $baseUrl );
		$parts = parse_url( $eff );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$origin = strtolower( (string) $parts['scheme'] ) . '://' . strtolower( rtrim( (string) $parts['host'], '.' ) );
		if ( isset( $parts['port'] ) ) {
			$origin .= ':' . (int) $parts['port'];
		}
		return $origin;
	}

	/**
	 * Sanitize a comma/newline-separated allowlist of IPv4/IPv6 addresses or CIDR ranges.
	 */
	public static function sanitizeIpAllowlist( string $raw ): string {
		$parts = preg_split( '/[\s,;]+/', trim( $raw ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $parts ) || empty( $parts ) ) {
			return '';
		}
		$valid = array();
		foreach ( $parts as $entry ) {
			$entry = trim( (string) $entry );
			if ( '' === $entry ) {
				continue;
			}
			if ( false !== strpos( $entry, '/' ) ) {
				$seg = explode( '/', $entry, 2 );
				$ip  = trim( $seg[0] );
				$pfx = $seg[1];
				if ( ! ctype_digit( $pfx ) ) {
					continue;
				}
				$bits = (int) $pfx;
				if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && $bits >= 0 && $bits <= 32 ) {
					$norm = $ip . '/' . $bits;
				} elseif ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) && $bits >= 0 && $bits <= 128 ) {
					$norm = strtolower( $ip ) . '/' . $bits;
				} else {
					continue;
				}
			} elseif ( false !== filter_var( $entry, FILTER_VALIDATE_IP ) ) {
				$norm = strtolower( $entry );
			} else {
				continue;
			}
			if ( ! in_array( $norm, $valid, true ) ) {
				$valid[] = $norm;
			}
		}
		return implode( ', ', $valid );
	}

	/**
	 * Check whether `$clientIp` matches a sanitized IPv4/IPv6/CIDR allowlist string (empty allowlist = allow all).
	 */
	public static function ipMatchesAllowlist( string $clientIp, string $allowlist ): bool {
		$clean = self::sanitizeIpAllowlist( $allowlist );
		if ( '' === $clean ) {
			return true;
		}
		$ipBin = @inet_pton( trim( $clientIp ) );
		if ( false === $ipBin ) {
			return false;
		}
		$entries = array_filter( array_map( 'trim', explode( ',', $clean ) ) );
		foreach ( $entries as $rule ) {
			if ( false === strpos( $rule, '/' ) ) {
				$ruleBin = @inet_pton( $rule );
				if ( false !== $ruleBin && $ruleBin === $ipBin ) {
					return true;
				}
				continue;
			}
			list( $net, $bitsStr ) = explode( '/', $rule, 2 );
			$netBin               = @inet_pton( $net );
			if ( false === $netBin || strlen( $netBin ) !== strlen( $ipBin ) ) {
				continue;
			}
			$bits      = (int) $bitsStr;
			$fullBytes = intdiv( $bits, 8 );
			$remBits   = $bits % 8;
			if ( $fullBytes > 0 && substr( $ipBin, 0, $fullBytes ) !== substr( $netBin, 0, $fullBytes ) ) {
				continue;
			}
			if ( $remBits > 0 ) {
				$mask = ( 0xFF << ( 8 - $remBits ) ) & 0xFF;
				if ( ( ord( $ipBin[ $fullBytes ] ) & $mask ) !== ( ord( $netBin[ $fullBytes ] ) & $mask ) ) {
					continue;
				}
			}
			return true;
		}
		return false;
	}

	/**
	 * Normalize a comma/semicolon/newline-separated email list into valid unique addresses.
	 */
	public static function sanitizeEmailList( string $raw ): string {
		$parts = preg_split( '/[\s,;]+/', trim( $raw ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $parts ) || empty( $parts ) ) {
			return '';
		}
		$valid = array();
		foreach ( $parts as $item ) {
			$e  = function_exists( 'sanitize_email' ) ? sanitize_email( $item ) : filter_var( trim( $item ), FILTER_SANITIZE_EMAIL );
			$ok = function_exists( 'is_email' ) ? (bool) is_email( $e ) : (bool) filter_var( $e, FILTER_VALIDATE_EMAIL );
			if ( $ok && '' !== $e && ! in_array( strtolower( $e ), array_map( 'strtolower', $valid ), true ) ) {
				$valid[] = $e;
			}
		}
		return implode( ', ', $valid );
	}

	/**
	 * Resolve effective alert recipient emails (custom `notify_email`, falling back to WP `admin_email`).
	 *
	 * @param string $override Optional comma-separated override list (e.g. for test email).
	 * @return array<int,string>
	 */
	public static function notifyRecipients( string $override = '' ): array {
		$hasOverride = '' !== trim( $override );
		$raw         = $hasOverride ? $override : (string) self::get( 'notify_email', '' );
		$clean       = self::sanitizeEmailList( $raw );
		if ( '' === $clean ) {
			if ( $hasOverride ) {
				return array();
			}
			$adminEmail = (string) get_option( 'admin_email', '' );
			$clean      = self::sanitizeEmailList( $adminEmail );
		}
		if ( '' === $clean ) {
			return array();
		}
		return array_values( array_filter( array_map( 'trim', explode( ',', $clean ) ) ) );
	}

	/**
	 * Update a subset of options atomically (saving pre-change snapshot for 1-click rollback).
	 *
	 * @param array<string,mixed> $patch Partial key-value updates.
	 * @return array<string,mixed>
	 */
	public static function patch( array $patch ): array {
		$current = self::all();
		update_option( self::SNAPSHOT_OPT, $current, false );
		$next = self::sanitize( $patch );
		update_option( self::OPT, $next, true );
		self::$cache = $next;
		if ( class_exists( CacheBridge::class ) && method_exists( CacheBridge::class, 'syncLangPrefixes' ) ) {
			CacheBridge::syncLangPrefixes();
		}
		return $next;
	}

	/**
	 * Roll back to the last saved settings snapshot.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function rollback(): ?array {
		$snap = get_option( self::SNAPSHOT_OPT, null );
		if ( ! is_array( $snap ) || empty( $snap ) ) {
			return null;
		}
		$clean = self::sanitize( $snap );
		update_option( self::OPT, $clean, true );
		self::$cache = $clean;
		return $clean;
	}

	/**
	 * Rotate the 48-char REST `X-EvolutionTranslate-Key`.
	 */
	public static function rotateKey(): string {
		$all            = self::all();
		$newKey         = self::generateKey();
		$all['api_key'] = $newKey;
		update_option( self::OPT, $all, true );
		self::$cache = $all;
		return $newKey;
	}

	/**
	 * Generate a cryptographically random 48-character hex API key (`evot_` + 43 hex chars).
	 */
	public static function generateKey(): string {
		try {
			return 'evot_' . substr( bin2hex( random_bytes( 24 ) ), 0, 43 );
		} catch ( \Throwable $e ) {
			return 'evot_' . substr( wp_generate_password( 48, false, false ), 0, 43 );
		}
	}
}
