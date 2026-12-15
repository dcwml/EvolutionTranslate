<?php
/**
 * Brand term protector, SKU/number & <b1>/<a1> placeholder integrity verifier, and dual-track LLM prompt builder.
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class Glossary {

	/**
	 * Return list of brand/proper terms that must remain verbatim in translations.
	 *
	 * @return array<int,string>
	 */
	public static function protectedTerms(): array {
		$raw   = (string) Options::get( 'protected_terms', '' );
		$lines = preg_split( '/\r?\n/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		$out   = array();
		foreach ( (array) $lines as $ln ) {
			$t = trim( (string) $ln );
			if ( '' !== $t && ! in_array( $t, $out, true ) ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	/**
	 * Return structured glossary overrides for a target language.
	 *
	 * @param string $lang Target language code.
	 * @return array<string,string>
	 */
	public static function pairsForLang( string $lang ): array {
		$raw  = (string) Options::get( 'glossary_json', '{}' );
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$out = array();
		foreach ( $data as $term => $val ) {
			if ( is_array( $val ) && isset( $val[ $lang ] ) && is_string( $val[ $lang ] ) && '' !== trim( $val[ $lang ] ) ) {
				$out[ (string) $term ] = trim( $val[ $lang ] );
			} elseif ( is_string( $val ) && '' !== trim( $val ) ) {
				$out[ (string) $term ] = trim( $val );
			}
		}
		return $out;
	}

	/**
	 * Language-specific commercial register & anti-translationese guidelines (v1.2.0).
	 */
	public static function languageStyleGuide( string $lang ): string {
		$guides = array(
			'es' => 'Use formal commercial Spanish (usted / impersonal infinitive for CTAs; NEVER informal "tú"). Use authentic industry terminology rather than English calques.',
			'fr' => 'Use formal commercial French ("vous" / infinitive CTAs). Keep brand names intact even in concise SEO titles and use idiomatic native trade wording.',
			'de' => 'Use formal German business register ("Sie" / clear nominalized CTAs). Follow standard German compound-noun orthography without English word-order calques.',
			'it' => 'Use refined Italian commercial register ("Lei" / infinitive CTAs) with natural showroom & architectural phrasing.',
			'pt' => 'Dialect Standard: European Portuguese (pt-PT) unless context specifies pt-BR. Use formal commercial tone without awkward English syntax.',
			'ru' => 'Use formal Russian commercial register ("вы" / infinitive CTAs). Strictly avoid English literal calques (e.g., render "full-grain leather" as "натуральная лицевая кожа", not "кожа полного зернения").',
			'ar' => 'Dialect Standard: Polished Modern Standard Arabic (MSA) for high-end commercial & architectural trade. Maintain one consistent noun for core product concepts across the entire page, and preserve Latin model codes, certifications, emails, and measurements cleanly.',
			'ja' => 'Use polite business Japanese (丁寧語 です/ます) with natural katakana/kanji balance for B2B buyers; avoid stiff literal English passive structures.',
			'ko' => 'Use polite commercial Korean (합쇼체/해요체 consistently) with concise buyer-oriented terminology.',
		);
		return $guides[ $lang ] ?? 'Write idiomatic, natural commercial copy in the target language with consistent terminology across the entire page and zero literal translationese.';
	}

	/**
	 * Editorial tone presets selectable in Admin Tab 5 (v1.2.0).
	 */
	public static function toneInstruction( string $tone ): string {
		$map = array(
			'editorial'  => 'Editorial Tone: Restrained, architectural, factual luxury brand copy (comparable to Apple or flagship European showrooms). Short crisp sentences, zero hype clichés, zero literal translationese.',
			'b2b_trade'  => 'Editorial Tone: Authoritative B2B manufacturing & export trade register. Emphasize specifications, compliance certifications, MOQ, container loading, lead times, and direct procurement clarity.',
			'conversion' => 'Editorial Tone: Engaging, customer-centric brand storytelling with clear value propositions and persuasive yet tasteful calls to action.',
			'literal'    => 'Editorial Tone: Precise, faithful, low-embellishment technical/legal translation prioritizing exact factual correspondence over stylistic rewriting.',
		);
		return $map[ $tone ] ?? $map['editorial'];
	}

	/**
	 * Build strict dual-track (Q8 Transcreation + Q11 <b1>/<a1> Block Reordering + v1.2.0 Register & Tone) instructions.
	 *
	 * v1.5.0 token diet: when `$relevantText` is non-empty (e.g. the concatenated sources of the current request),
	 * only protected terms / glossary pairs that occur in it (case-insensitive) are listed. With `$relevantText === ''`
	 * the output is byte-identical to v1.4.x.
	 *
	 * @param string              $lang         Target language code.
	 * @param array<string,mixed> $overrides    Optional unsaved UI overrides (`llm_tone`, `llm_custom_prompt`, `brand_context`).
	 * @param string              $relevantText Optional source text used to filter protected terms & glossary pairs.
	 */
	public static function buildPromptRules( string $lang, array $overrides = array(), string $relevantText = '' ): string {
		$info          = Languages::get( $lang );
		$langLabel     = $info ? "{$info['name_en']} ({$info['native']}, locale {$info['locale']})" : $lang;
		$brandCtx      = trim( (string) ( $overrides['brand_context'] ?? Options::get( 'brand_context', '' ) ) );
		$tone          = (string) ( $overrides['llm_tone'] ?? Options::get( 'llm_tone', 'editorial' ) );
		$customPrompt  = trim( (string) ( $overrides['llm_custom_prompt'] ?? Options::get( 'llm_custom_prompt', '' ) ) );
		$protected     = self::filterTermsForText( self::protectedTerms(), $relevantText );
		$pairs         = self::filterPairsForText( self::pairsForLang( $lang ), $relevantText );
		$transcreation = (bool) Options::get( 'transcreation_seo', 1 );

		$lines   = array();
		$lines[] = "Target Language: {$langLabel}.";
		$lines[] = 'Language Register & Idiom Guide: ' . self::languageStyleGuide( $lang );
		$lines[] = self::toneInstruction( $tone );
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
	}

	/**
	 * Build ONE rule block for a multi-language request (v1.5.0): shared rules (tone, brand context, Track A/B,
	 * SKU rule, filtered protected terms, owner notes) appear once, followed by a compact per-language block
	 * (label, register guide, filtered glossary pairs). Deterministic: identical inputs => byte-identical output,
	 * so provider-side prompt prefix caching keeps hitting.
	 *
	 * @param array<int,string>   $langs        Target language codes (deduplicated, order preserved).
	 * @param array<string,mixed> $overrides    Optional unsaved UI overrides (`llm_tone`, `llm_custom_prompt`, `brand_context`).
	 * @param string              $relevantText Optional source text used to filter protected terms & glossary pairs.
	 */
	public static function buildMultiLangPromptRules( array $langs, array $overrides = array(), string $relevantText = '' ): string {
		$codes = array();
		foreach ( $langs as $lc ) {
			$lc = sanitize_key( (string) $lc );
			if ( '' !== $lc && ! in_array( $lc, $codes, true ) ) {
				$codes[] = $lc;
			}
		}
		if ( empty( $codes ) ) {
			return '';
		}

		$brandCtx      = trim( (string) ( $overrides['brand_context'] ?? Options::get( 'brand_context', '' ) ) );
		$tone          = (string) ( $overrides['llm_tone'] ?? Options::get( 'llm_tone', 'editorial' ) );
		$customPrompt  = trim( (string) ( $overrides['llm_custom_prompt'] ?? Options::get( 'llm_custom_prompt', '' ) ) );
		$protected     = self::filterTermsForText( self::protectedTerms(), $relevantText );
		$transcreation = (bool) Options::get( 'transcreation_seo', 1 );

		$labels = array();
		foreach ( $codes as $lc ) {
			$labels[] = $lc . ' = ' . self::langLabel( $lc );
		}

		$lines   = array();
		$lines[] = 'Target Languages: ' . implode( '; ', $labels ) . '.';
		$lines[] = self::toneInstruction( $tone );
		if ( '' !== $brandCtx ) {
			$lines[] = "Site & Brand Context: {$brandCtx}";
		}
		$lines[] = 'Dual-Track Localization Rules (apply to EVERY target language):';
		if ( $transcreation ) {
			$lines[] = '1. TRACK A (SEO/GEO Transcreation — role = title | meta_desc | jsonld): Do NOT translate literally word-for-word. Rewrite using high-intent native buyer search keywords in the target market while STRICTLY respecting Google display limits (title <= 65 characters, meta_desc <= 158 characters) AND ALWAYS keeping the brand name intact if present in the source.';
		} else {
			$lines[] = '1. Keep SEO title <= 65 characters (preserving brand name if present) and meta_desc <= 158 characters.';
		}
		$lines[] = '2. TRACK B (Whole-Sentence Block & Inline Tag Reordering — role = block | body | alt | attr | js_ui): Perform idiomatic page-context semantic localization with consistent core terminology across every segment. When an input contains numbered inline placeholders like `<b1>...</b1>`, `<a1>...</a1>`, `<em1>...</em1>`, or `<span1>...</span1>`, you MUST preserve every placeholder tag pair intact, and you MAY freely reorder them to produce 100% natural target-language sentence word order. Never invent, drop, or rename HTML tags. Keep `{count}`-style placeholders intact.';
		$lines[] = '3. Preserve ALL model/SKU codes (e.g. M205, B100, CT01, 40HQ, 20GP), percentages, certifications (ISO 9001, FSC-C000000, BS 5852, CAL 117), dimensions, emails, and phone numbers verbatim.';
		if ( $protected ) {
			$lines[] = '4. Protected Brand/Entity Terms (MUST keep verbatim whenever present in source): ' . implode( ', ', $protected ) . '.';
		}
		$lines[] = 'Per-Language Register & Glossary:';
		foreach ( $codes as $lc ) {
			$lines[] = '[' . $lc . ']';
			$lines[] = '- Language Register & Idiom Guide: ' . self::languageStyleGuide( $lc );
			$pairs = self::filterPairsForText( self::pairsForLang( $lc ), $relevantText );
			if ( $pairs ) {
				$gParts = array();
				foreach ( $pairs as $k => $v ) {
					$gParts[] = "\"{$k}\" => \"{$v}\"";
				}
				$lines[] = '- Mandatory Domain Glossary: ' . implode( '; ', $gParts ) . '.';
			}
		}
		if ( '' !== $customPrompt ) {
			$lines[] = 'Site Owner Custom Style & Correction Notes (highest priority, all languages): ' . $customPrompt;
		}

		return implode( "\n", $lines );
	}

	/**
	 * Human-readable language label used in prompt rules (`Spanish (Español, locale es_ES)`).
	 */
	public static function langLabel( string $lang ): string {
		$info = Languages::get( $lang );
		return $info ? "{$info['name_en']} ({$info['native']}, locale {$info['locale']})" : $lang;
	}

	/**
	 * Keep only terms that occur (case-insensitive substring) in `$text`. Empty `$text` = no filtering.
	 *
	 * @param array<int,string> $terms Terms.
	 * @param string            $text  Relevant source text.
	 * @return array<int,string>
	 */
	public static function filterTermsForText( array $terms, string $text ): array {
		if ( '' === $text ) {
			return $terms;
		}
		$hay = self::foldForMatch( $text );
		$out = array();
		foreach ( $terms as $t ) {
			$t = (string) $t;
			$n = self::foldForMatch( $t );
			if ( '' !== $n && false !== strpos( $hay, $n ) ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	/**
	 * Keep only glossary pairs whose source term occurs (case-insensitive substring) in `$text`. Empty `$text` = no filtering.
	 *
	 * @param array<string,string> $pairs Glossary `[term => translation]`.
	 * @param string               $text  Relevant source text.
	 * @return array<string,string>
	 */
	public static function filterPairsForText( array $pairs, string $text ): array {
		if ( '' === $text ) {
			return $pairs;
		}
		$hay = self::foldForMatch( $text );
		$out = array();
		foreach ( $pairs as $k => $v ) {
			$n = self::foldForMatch( (string) $k );
			if ( '' !== $n && false !== strpos( $hay, $n ) ) {
				$out[ (string) $k ] = $v;
			}
		}
		return $out;
	}

	/**
	 * Case-fold + entity-decode + whitespace-collapse a string for substring matching.
	 */
	private static function foldForMatch( string $text ): string {
		$t = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$t = (string) preg_replace( '/\s+/u', ' ', trim( $t ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $t, 'UTF-8' ) : strtolower( $t );
	}

	/**
	 * Decide if a raw text string should NOT be sent for translation (pure numbers, SKU codes, URLs, emails, symbols).
	 */
	public static function isNonTranslatableToken( string $text ): bool {
		$t = trim( $text );
		if ( '' === $t || mb_strlen( $t, 'UTF-8' ) < 2 ) {
			return true;
		}
		if ( preg_match( '#^(https?://|mailto:|tel:|www\.)\S+$#i', $t ) ) {
			return true;
		}
		if ( filter_var( $t, FILTER_VALIDATE_EMAIL ) ) {
			return true;
		}
		if ( preg_match( '/^[+\-$€£¥0-9\s.,:\/×xX%°()–—|&]+$/u', $t ) ) {
			return true;
		}
		if ( preg_match( '/^[A-Z]{1,4}\d{2,6}[A-Z0-9\-]*$/', $t ) ) {
			return true;
		}
		foreach ( self::protectedTerms() as $pt ) {
			if ( 0 === strcasecmp( $t, $pt ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 5-dimensional translation integrity verifier (v1.2.0):
	 *  1) SKU / container / trade codes (`M2059`, `40HQ`, `20GP`, `ISO 9001`, `FSC-C...`, `BS 5852`, `CAL 117`)
	 *  2) Numbered inline placeholders (`<b1>...</b1>`, `<a1>...</a1>`, ...) with zero invented/dropped tags
	 *  3) Protected brand / entity terms from `Options::get('protected_terms')`
	 *  4) SEO character limits (`title <= 65`, `meta_desc <= 158`)
	 *  5) Untranslated echo guard (flags >= 6-word prose copied verbatim from English source)
	 *
	 * @return array{
	 *   valid:bool,
	 *   missing:array<int,string>,
	 *   missing_tags:array<int,string>,
	 *   missing_protected:array<int,string>,
	 *   length_error:string,
	 *   untranslated:bool,
	 *   reasons:array<int,string>
	 * }
	 */
	public static function validateIntegrity( string $source, string $translated, string $ctx = 'body' ): array {
		$missing          = array();
		$missingTags      = array();
		$missingProtected = array();
		$lengthError      = '';
		$untranslated     = false;
		$reasons          = array();

		$srcTrim = trim( $source );
		$dstTrim = trim( $translated );

		// 1. SKU, container, and compliance certifications.
		$codePattern = '/\b[A-Z]{1,3}\d{2,5}[A-Z0-9]*\b|\b(?:20GP|40GP|40HQ)\b|\b(?:ISO\s*\d{4,5}(?::\d{4})?|FSC-C\d{5,8}|BS\s*5852|CAL\s*117|OEKO-TEX)\b/';
		if ( preg_match_all( $codePattern, $srcTrim, $m ) ) {
			foreach ( array_unique( $m[0] ) as $sku ) {
				if ( false === stripos( $dstTrim, $sku ) ) {
					$missing[] = $sku;
					$reasons[] = 'missing_code:' . $sku;
				}
			}
		}

		// 2. Numbered inline placeholder tags (real stack validation: exact nesting, no inverted/stray/duplicate/invented tags).
		$tagTokenPattern = '/<(\/?)((?:b|em|a|span|u|mark|small|sup|sub|abbr)\d+)>/i';
		$srcOpenCounts   = array();
		if ( preg_match_all( $tagTokenPattern, $srcTrim, $stm, PREG_SET_ORDER ) ) {
			foreach ( $stm as $tok ) {
				if ( '' === $tok[1] ) {
					$tid                   = strtolower( $tok[2] );
					$srcOpenCounts[ $tid ] = ( $srcOpenCounts[ $tid ] ?? 0 ) + 1;
				}
			}
		}

		$dstOpenCounts  = array();
		$dstCloseCounts = array();
		$tagStack       = array();
		if ( preg_match_all( $tagTokenPattern, $dstTrim, $dtm, PREG_SET_ORDER ) ) {
			foreach ( $dtm as $tok ) {
				$isClose = ( '/' === $tok[1] );
				$tid     = strtolower( $tok[2] );
				if ( ! $isClose ) {
					$dstOpenCounts[ $tid ] = ( $dstOpenCounts[ $tid ] ?? 0 ) + 1;
					if ( ! isset( $srcOpenCounts[ $tid ] ) ) {
						$missingTags[] = $tid;
						$reasons[]     = 'unexpected_tag:' . $tid;
					} else {
						if ( $dstOpenCounts[ $tid ] > $srcOpenCounts[ $tid ] ) {
							$missingTags[] = $tid;
							$reasons[]     = 'duplicate_tag:' . $tid;
						}
						$tagStack[] = $tid;
					}
				} else {
					$dstCloseCounts[ $tid ] = ( $dstCloseCounts[ $tid ] ?? 0 ) + 1;
					if ( ! isset( $srcOpenCounts[ $tid ] ) ) {
						$missingTags[] = $tid;
						$reasons[]     = 'stray_close_tag:' . $tid;
					} elseif ( empty( $tagStack ) ) {
						$missingTags[] = $tid;
						$reasons[]     = 'inverted_or_stray_tag:' . $tid;
					} else {
						$top = array_pop( $tagStack );
						if ( $top !== $tid ) {
							$missingTags[] = $tid;
							$missingTags[] = $top;
							$reasons[]     = 'mismatched_tag_order:' . $tid;
						}
					}
				}
			}
		}
		foreach ( $tagStack as $unclosedTag ) {
			$missingTags[] = $unclosedTag;
			$reasons[]     = 'unclosed_tag:' . $unclosedTag;
		}
		foreach ( $srcOpenCounts as $tagId => $expCnt ) {
			if ( ( $dstOpenCounts[ $tagId ] ?? 0 ) < $expCnt || ( $dstCloseCounts[ $tagId ] ?? 0 ) < $expCnt ) {
				$missingTags[] = $tagId;
				$reasons[]     = 'missing_tag:' . $tagId;
			}
		}

		// 2b. JS/template `{placeholder}` tokens (e.g. `{count}`, `{v1}`): exact case-sensitive multiplicity must match.
		$phPattern   = '/\{[a-zA-Z_][a-zA-Z0-9_]*\}/';
		$srcPhCounts = array();
		if ( preg_match_all( $phPattern, $srcTrim, $sphm ) ) {
			foreach ( $sphm[0] as $ph ) {
				$srcPhCounts[ $ph ] = ( $srcPhCounts[ $ph ] ?? 0 ) + 1;
			}
		}
		if ( ! empty( $srcPhCounts ) || 'js_ui' === $ctx ) {
			$dstPhCounts = array();
			if ( preg_match_all( $phPattern, $dstTrim, $dphm ) ) {
				foreach ( $dphm[0] as $ph ) {
					$dstPhCounts[ $ph ] = ( $dstPhCounts[ $ph ] ?? 0 ) + 1;
				}
			}
			foreach ( $srcPhCounts as $ph => $expCnt ) {
				$gotCnt = $dstPhCounts[ $ph ] ?? 0;
				if ( $gotCnt < $expCnt ) {
					$missingTags[] = $ph;
					$reasons[]     = 'missing_placeholder:' . $ph;
				} elseif ( $gotCnt > $expCnt ) {
					$missingTags[] = $ph;
					$reasons[]     = 'duplicate_placeholder:' . $ph;
				}
			}
			foreach ( $dstPhCounts as $ph => $gotCnt ) {
				if ( ! isset( $srcPhCounts[ $ph ] ) ) {
					$missingTags[] = $ph;
					$reasons[]     = 'unexpected_placeholder:' . $ph;
				}
			}
		}

		// 3. Protected brand & entity terms present in source must survive in translation.
		foreach ( self::protectedTerms() as $pt ) {
			if ( mb_strlen( $pt, 'UTF-8' ) < 2 ) {
				continue;
			}
			$pat = '/(?<![A-Za-z0-9])' . preg_quote( $pt, '/' ) . '(?![A-Za-z0-9])/iu';
			if ( 1 === preg_match( $pat, $srcTrim ) && false === mb_stripos( $dstTrim, $pt, 0, 'UTF-8' ) ) {
				$missingProtected[] = $pt;
				$reasons[]          = 'missing_protected:' . $pt;
			}
		}

		// 4. SEO character-length guard for Track A.
		$dstLen = mb_strlen( $dstTrim, 'UTF-8' );
		if ( 'title' === $ctx && $dstLen > 65 ) {
			$lengthError = "title_too_long:{$dstLen}>65";
			$reasons[]   = $lengthError;
		} elseif ( 'meta_desc' === $ctx && $dstLen > 158 ) {
			$lengthError = "meta_too_long:{$dstLen}>158";
			$reasons[]   = $lengthError;
		}

		// 5. Untranslated verbatim echo check on multi-word English prose (>= 6 lowercase prose words;
		//    skips addresses, proper-noun lists, certifications, and numeric contact lines).
		$plainSrc     = trim( (string) preg_replace( '/<[^>]+>/', ' ', $srcTrim ) );
		$proseScan    = (string) preg_replace( '#(?:https?://\S+|\S+@\S+)#i', ' ', $plainSrc );
		$wordCount    = count( preg_split( '/\s+/u', $plainSrc, -1, PREG_SPLIT_NO_EMPTY ) ?: array() );
		$lowercaseCnt = (int) preg_match_all( '/\b[a-z]{2,}\b/', $proseScan );
		if ( $wordCount >= 6 && $lowercaseCnt >= 6 && 0 === strcasecmp( $srcTrim, $dstTrim ) ) {
			$untranslated = true;
			$reasons[]    = 'untranslated_echo';
		}

		return array(
			'valid'             => empty( $missing ) && empty( $missingTags ) && empty( $missingProtected ) && '' === $lengthError && ! $untranslated,
			'missing'           => $missing,
			'missing_tags'      => array_values( array_unique( $missingTags ) ),
			'missing_protected' => $missingProtected,
			'length_error'      => $lengthError,
			'untranslated'      => $untranslated,
			'reasons'           => array_values( array_unique( $reasons ) ),
		);
	}
}
