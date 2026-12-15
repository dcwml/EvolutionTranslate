<?php
/**
 * Multi-provider LLM client for autonomous whole-page semantic translation (v1.2.0).
 *
 * Key upgrades in v1.2.0:
 *  - Short numeric index protocol (`"1".."25"`) mapped locally back to 40-char `seg_hash`
 *    (eliminates hash transcription errors & cuts ~30% prompt/completion token waste).
 *  - 5-dimensional integrity verification + automatic targeted Repair Pass for missing items,
 *    dropped brand/protected terms, broken `<b1>/<a1>` pairs, SEO over-length, or untranslated echoes.
 *  - Refuses to persist broken `<b1>/<a1>` tags that would corrupt frontend DOM rendering.
 *  - Reasoning-model safe token budget (`max_tokens = 16384`) + configurable `llm_effort` (`low` fast/cost-saving
 *    vs `high` deep reasoning; automatically adapts `reasoning_effort` on DeepSeek/OpenAI & `thinkingBudget: 0`
 *    on Gemini Flash with graceful 400 fallback for legacy/custom gateways).
 *  - Built-in live semantic preview sandbox (`previewSample()`) for instant quality tuning before full-site runs.
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class LlmClient {

	/**
	 * Determine whether runtime overrides switch the target provider preset or endpoint origin
	 * relative to the saved settings (requiring an explicit API key to prevent key exfiltration).
	 *
	 * @param array<string,mixed> $overrides Optional runtime overrides.
	 */
	public static function hasUnsavedOriginChange( array $overrides = array() ): bool {
		if ( empty( $overrides ) || ( ! isset( $overrides['llm_preset'] ) && ! isset( $overrides['llm_base_url'] ) ) ) {
			return false;
		}
		$savedPreset = (string) Options::get( 'llm_preset', 'deepseek' );
		$savedUrl    = (string) Options::get( 'llm_base_url', 'https://api.deepseek.com/v1' );
		$effPreset   = (string) ( $overrides['llm_preset'] ?? $savedPreset );
		$effUrl      = (string) ( $overrides['llm_base_url'] ?? $savedUrl );

		if ( isset( $overrides['llm_base_url'] ) && '' !== trim( (string) $overrides['llm_base_url'] ) && ! Options::isSafeHttpsUrl( $effUrl ) ) {
			return true;
		}
		$savedOrigin = Options::llmEndpointOrigin( $savedPreset, $savedUrl );
		$effOrigin   = Options::llmEndpointOrigin( $effPreset, $effUrl );
		if ( '' === $savedOrigin || '' === $effOrigin || $savedOrigin !== $effOrigin ) {
			return true;
		}
		if ( $effPreset !== $savedPreset && 'custom' !== $effPreset && 'custom' !== $savedPreset ) {
			return true;
		}
		return false;
	}

	/**
	 * Resolve effective API key while strictly preventing fallback to a saved key across different origins/providers.
	 *
	 * @param array<string,mixed> $overrides Optional runtime overrides.
	 */
	private static function resolveApiKey( array $overrides = array() ): string {
		if ( array_key_exists( 'llm_api_key', $overrides ) ) {
			return trim( (string) $overrides['llm_api_key'] );
		}
		if ( self::hasUnsavedOriginChange( $overrides ) ) {
			return '';
		}
		return trim( (string) Options::get( 'llm_api_key', '' ) );
	}

	/**
	 * Whether an autonomous LLM API key is configured (and valid for the effective origin).
	 *
	 * @param array<string,mixed> $overrides Optional runtime overrides.
	 */
	public static function isConfigured( array $overrides = array() ): bool {
		return '' !== self::resolveApiKey( $overrides );
	}

	/**
	 * General-purpose plain-text LLM chat helper (used by BrandProfiler::refineContextWithLlm()).
	 *
	 * @param string              $sysPrompt   System prompt.
	 * @param string              $userPrompt  User prompt.
	 * @param float               $temperature Sampling temperature (0.0 - 1.5).
	 * @param array<string,mixed> $overrides   Optional runtime overrides.
	 * @return array{ok:bool,content:string,error:string}
	 */
	public static function chat( string $sysPrompt, string $userPrompt, float $temperature = 0.2, array $overrides = array() ): array {
		if ( isset( $overrides['llm_base_url'] ) && '' !== trim( (string) $overrides['llm_base_url'] ) && ! Options::isSafeHttpsUrl( (string) $overrides['llm_base_url'] ) ) {
			return array(
				'ok'      => false,
				'content' => '',
				'error'   => 'Invalid LLM Base URL: must use https:// and a public non-private host.',
			);
		}
		if ( ! self::isConfigured( $overrides ) ) {
			return array(
				'ok'      => false,
				'content' => '',
				'error'   => self::hasUnsavedOriginChange( $overrides )
					? '更换服务商或自定义 API 地址时，请重新填写对应的 API Key（已阻止复用旧服务商密钥以防泄露）。'
					: 'LLM API Key is empty.',
			);
		}
		$res = self::dispatchHttpWithRetry( $sysPrompt, $userPrompt, $overrides, false, $temperature );
		return array(
			'ok'      => ! empty( $res['ok'] ),
			'content' => (string) ( $res['content'] ?? '' ),
			'error'   => (string) ( $res['error'] ?? '' ),
		);
	}

	/**
	 * Quick connectivity & JSON-output health test for the Admin panel.
	 *
	 * @param array<string,mixed> $overrides Optional unsaved UI overrides.
	 * @return array{ok:bool,message:string,latency_ms:float}
	 */
	public static function testConnection( array $overrides = array() ): array {
		$t0 = microtime( true );
		if ( isset( $overrides['llm_base_url'] ) && '' !== trim( (string) $overrides['llm_base_url'] ) && ! Options::isSafeHttpsUrl( (string) $overrides['llm_base_url'] ) ) {
			return array(
				'ok'         => false,
				'message'    => 'API Base URL 必须使用合法的公网 https:// 地址（已拦截非 HTTPS 或内网/回环地址）。',
				'latency_ms' => 0.0,
			);
		}
		if ( ! self::isConfigured( $overrides ) ) {
			$msg = self::hasUnsavedOriginChange( $overrides )
				? '检测到已切换服务商或自定义 Base URL，请重新填写对应服务商的 API Key（系统已阻止复用旧密钥）。'
				: '未填写 LLM API Key（你仍可随时使用「AI 助手接管」零 API 费模式）。';
			return array(
				'ok'         => false,
				'message'    => $msg,
				'latency_ms' => 0.0,
			);
		}

		$res = self::translateChunk(
			'es',
			array(
				array(
					'seg_hash' => sha1( 'Request Factory Quote' ),
					'ctx'      => 'body',
					'source'   => 'Request Factory Quote',
				),
			),
			'Connection verification test',
			$overrides
		);
		$ms = round( ( microtime( true ) - $t0 ) * 1000, 1 );
		if ( ! $res['ok'] ) {
			return array(
				'ok'         => false,
				'message'    => (string) $res['error'],
				'latency_ms' => $ms,
			);
		}
		$sample = reset( $res['translations'] );
		return array(
			'ok'         => true,
			'message'    => sprintf( '连接成功（%s ms）· 示例输出：%s', (string) $ms, (string) $sample ),
			'latency_ms' => $ms,
		);
	}

	/**
	 * Live semantic quality preview sandbox for Admin Tab 5 (lets site owners verify tone/prompt changes in seconds).
	 *
	 * @param string                                                      $lang       Target language code.
	 * @param array<int,array{seg_hash?:string,ctx:string,source:string}> $segments   Optional custom/real segments.
	 * @param array<string,mixed>                                         $overrides  Unsaved UI overrides (`llm_preset`, `llm_base_url`, `llm_model`, `llm_tone`, `llm_effort`, `llm_custom_prompt`).
	 * @return array<string,mixed>
	 */
	public static function previewSample( string $lang, array $segments = array(), array $overrides = array() ): array {
		$t0   = microtime( true );
		$lang = sanitize_key( $lang );
		if ( '' === $lang || null === Languages::get( $lang ) ) {
			$targets = Options::targetLangs();
			$lang    = ! empty( $targets ) ? $targets[0] : 'es';
		}
		if ( isset( $overrides['llm_base_url'] ) && '' !== trim( (string) $overrides['llm_base_url'] ) && ! Options::isSafeHttpsUrl( (string) $overrides['llm_base_url'] ) ) {
			return array(
				'ok'         => false,
				'lang'       => $lang,
				'message'    => 'API Base URL 必须使用合法的公网 https:// 地址（已拦截非 HTTPS 或内网/回环地址）。',
				'latency_ms' => 0.0,
			);
		}
		if ( ! self::isConfigured( $overrides ) ) {
			$msg = self::hasUnsavedOriginChange( $overrides )
				? '检测到已切换服务商或自定义 Base URL，请重新填写对应服务商的 API Key 再试翻预览。'
				: '请先填写并保存有效的 LLM API Key，再执行语义试翻预览。';
			return array(
				'ok'         => false,
				'lang'       => $lang,
				'message'    => $msg,
				'latency_ms' => 0.0,
			);
		}

		if ( empty( $segments ) ) {
			$brand    = trim( (string) ( $overrides['brand_name'] ?? get_bloginfo( 'name' ) ) );
			$brandTag = '' !== $brand ? $brand : 'BrandStudio';
			$segments = array(
				array(
					'ctx'    => 'title',
					'source' => 'Direct OEM & ODM Manufacturer for Global B2B Buyers — ' . $brandTag,
				),
				array(
					'ctx'    => 'meta_desc',
					'source' => 'Factory-direct production with ISO 9001:2015 certification, flexible MOQ, and 40HQ mixed container export. Request wholesale pricing today.',
				),
				array(
					'ctx'    => 'block',
					'source' => 'Crafted in our <b1>certified production base</b1>, model <a1>M205</a1> combines <em1>commercial-grade durability</em1> with 18-day sample turnaround.',
				),
				array(
					'ctx'    => 'body',
					'source' => 'Request Factory Quote',
				),
			);
		}

		$normalized = array();
		foreach ( array_slice( $segments, 0, 6 ) as $idx => $s ) {
			if ( ! is_array( $s ) ) {
				continue;
			}
			$ctx = sanitize_key( (string) ( $s['ctx'] ?? 'body' ) );
			if ( '' === $ctx ) {
				$ctx = 'body';
			}
			$src = mb_substr( trim( (string) ( $s['source'] ?? '' ) ), 0, 1000, 'UTF-8' );
			if ( '' === $src ) {
				continue;
			}
			$h            = ! empty( $s['seg_hash'] ) ? (string) $s['seg_hash'] : sha1( $ctx . "\x1f" . $src . '#' . $idx );
			$normalized[] = array(
				'seg_hash' => $h,
				'ctx'      => $ctx,
				'source'   => $src,
			);
		}

		if ( empty( $normalized ) ) {
			return array(
				'ok'         => false,
				'lang'       => $lang,
				'message'    => '请提供至少一段非空的源文本用于试翻预览。',
				'latency_ms' => 0.0,
			);
		}

		$res = self::translateChunk( $lang, $normalized, 'Live Semantic Quality Preview', $overrides );
		$ms  = round( ( microtime( true ) - $t0 ) * 1000, 1 );
		if ( ! $res['ok'] ) {
			return array(
				'ok'         => false,
				'lang'       => $lang,
				'message'    => (string) $res['error'],
				'latency_ms' => $ms,
			);
		}

		$rows = array();
		foreach ( $normalized as $item ) {
			$h   = $item['seg_hash'];
			$dst = (string) ( $res['translations'][ $h ] ?? '' );
			$chk = '' !== $dst ? Glossary::validateIntegrity( $item['source'], $dst, $item['ctx'] ) : array( 'valid' => false, 'reasons' => array( 'missing_output' ) );
			$rows[] = array(
				'ctx'        => $item['ctx'],
				'source'     => $item['source'],
				'translated' => $dst,
				'char_len'   => mb_strlen( $dst, 'UTF-8' ),
				'valid'      => ! empty( $chk['valid'] ),
				'issues'     => $chk['reasons'] ?? array(),
			);
		}

		return array(
			'ok'         => true,
			'lang'       => $lang,
			'latency_ms' => $ms,
			'repaired'   => (int) ( $res['repaired'] ?? 0 ),
			'rows'       => $rows,
			'message'    => sprintf( '试翻完成（%s ms · %s · 自动修复 %d 条）', (string) $ms, strtoupper( $lang ), (int) ( $res['repaired'] ?? 0 ) ),
		);
	}

	/**
	 * Optional injected HTTP batch transport (unit tests / custom gateways): `function(array $requests): array $responses`.
	 *
	 * @var callable|null
	 */
	private static $transport = null;

	/**
	 * Inject (or reset with null) a custom HTTP batch transport. Each request is
	 * `['url','headers','body','type','timeout']`; each response `['code'=>int,'body'=>string,'error'=>string]`.
	 *
	 * @param callable|null $fn Transport callable.
	 */
	public static function setTransport( ?callable $fn ): void {
		self::$transport = $fn;
	}

	/**
	 * Static, provider-cache-friendly system prompt (v1.5.0): byte-identical for every chunk, page and language set so
	 * DeepSeek / Gemini / OpenAI implicit prefix caching hits. All variable rules travel in the user message.
	 */
	public static function systemPrompt(): string {
		return "You are an elite native localization director and SEO/GEO strategist.\n"
			. "Follow every Localization Rule given in the user message exactly. The user message lists the target language code(s), optional page context, and a JSON array of segments (`id`, `role`, `text`, optional `ref`).\n"
			. "Output protocol: return ONLY a valid JSON object keyed by each short numeric string `id` (\"1\", \"2\", ...).\n"
			. "- ONE target language: map each id to its translated string, e.g. {\"1\": \"<translated text>\", \"2\": \"...\"}.\n"
			. "- SEVERAL target languages: map each id to an object keyed by language code, e.g. {\"1\": {\"es\": \"...\", \"fr\": \"...\"}, \"2\": {\"es\": \"...\", \"fr\": \"...\"}}.\n"
			. 'Do not wrap in markdown fences or add commentary.';
	}

	/**
	 * Resolve provider/model maximum output token cap (8192 for `anthropic` and `deepseek-chat`, 16384 for others).
	 *
	 * @param array<string,mixed> $overrides Optional runtime overrides.
	 */
	public static function maxOutputTokens( array $overrides = array() ): int {
		$preset = (string) ( $overrides['llm_preset'] ?? Options::get( 'llm_preset', 'deepseek' ) );
		$model  = trim( (string) ( $overrides['llm_model'] ?? Options::get( 'llm_model', 'deepseek-flash' ) ) );
		if ( 'anthropic' === $preset ) {
			return 8192;
		}
		if ( 'gemini' === $preset ) {
			return 16384;
		}
		$effModel       = '' !== $model ? $model : ( 'openai' === $preset ? 'gpt-5-mini' : 'deepseek-flash' );
		$isDeepSeekChat = ( false !== stripos( $effModel, 'deepseek-chat' ) && false === stripos( $effModel, 'flash' ) && false === stripos( $effModel, 'reasoner' ) );
		return $isDeepSeekChat ? 8192 : 16384;
	}

	/**
	 * Split segments into page-ordered chunks by source-character and segment-count budgets (v1.5.0+, scaled in v1.5.1).
	 * Multi-language requests scale BOTH character and segment budgets inversely with `$nLangs` and apply a tighter
	 * ceiling for 8192-max-output providers (`deepseek-chat`, `anthropic`) so 6+ target languages don't truncate JSON.
	 *
	 * @param array<int,array<string,mixed>> $items     Segments (`source` key required).
	 * @param int                            $nLangs    Number of target languages returned per request.
	 * @param int                            $maxChars  Optional explicit source-character budget (0 = auto).
	 * @param int                            $maxSegs   Maximum segments per chunk.
	 * @param array<string,mixed>            $overrides Optional runtime provider/model overrides.
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	public static function chunkItems( array $items, int $nLangs = 1, int $maxChars = 0, int $maxSegs = 40, array $overrides = array() ): array {
		$nLangs     = max( 1, $nLangs );
		$isSmallOut = self::maxOutputTokens( $overrides ) <= 8192;
		if ( $maxChars > 0 ) {
			$budget = $maxChars;
		} elseif ( 1 === $nLangs ) {
			$budget = $isSmallOut ? 4000 : 6000;
		} else {
			$pool   = $isSmallOut ? 5000 : 10000;
			$floor  = $isSmallOut ? 300 : 400;
			$ceil   = $isSmallOut ? 4000 : 6000;
			$budget = max( $floor, min( $ceil, intdiv( $pool, $nLangs ) ) );
		}
		$maxSegs = max( 1, $maxSegs );
		if ( $nLangs > 1 ) {
			$segPool = $isSmallOut ? 48 : 80;
			$maxSegs = min( $maxSegs, max( 4, intdiv( $segPool, $nLangs ) ) );
		} elseif ( $isSmallOut ) {
			$maxSegs = min( $maxSegs, 30 );
		}
		$chunks = array();
		$cur    = array();
		$curLen = 0;
		foreach ( array_values( $items ) as $item ) {
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( (string) ( $item['source'] ?? '' ), 'UTF-8' ) : strlen( (string) ( $item['source'] ?? '' ) );
			if ( ! empty( $cur ) && ( $curLen + $len > $budget || count( $cur ) >= $maxSegs ) ) {
				$chunks[] = $cur;
				$cur      = array();
				$curLen   = 0;
			}
			$cur[]   = $item;
			$curLen += $len;
		}
		if ( ! empty( $cur ) ) {
			$chunks[] = $cur;
		}
		return $chunks;
	}

	/**
	 * Translate an entire page's dirty segments in coherent page-aware chunks (concurrent since v1.5.0).
	 *
	 * @param string                                                  $lang              Target language code.
	 * @param array<int,array{seg_hash:string,ctx:string,source:string}> $dirtyItems     Untranslated segments.
	 * @param string                                                  $pageSummary       Page title / URL context.
	 * @param array<string,mixed>                                     $overrides         Optional runtime overrides.
	 * @param callable|null                                           $onChunkTranslated Optional `function(array $chunkTranslations, array $chunk): void` callback for incremental persistence.
	 * @return array{ok:bool,translations:array<string,string>,error:string,repaired?:int,rejected?:int}
	 */
	public static function translateBundle( string $lang, array $dirtyItems, string $pageSummary = '', array $overrides = array(), ?callable $onChunkTranslated = null ): array {
		if ( empty( $dirtyItems ) ) {
			return array( 'ok' => true, 'translations' => array(), 'error' => '', 'repaired' => 0, 'rejected' => 0 );
		}
		if ( ! self::isConfigured( $overrides ) ) {
			return array( 'ok' => false, 'translations' => array(), 'error' => 'LLM API Key is empty.' );
		}

		$units = array();
		foreach ( self::chunkItems( array_values( $dirtyItems ), 1, 0, 40, $overrides ) as $chunk ) {
			$units[] = array(
				'langs'   => array( $lang ),
				'items'   => $chunk,
				'summary' => $pageSummary,
			);
		}
		$cb = null;
		if ( null !== $onChunkTranslated ) {
			$cb = static function ( int $ui, array $byLang, array $unit ) use ( $onChunkTranslated, $lang ): void {
				if ( ! empty( $byLang[ $lang ] ) ) {
					$onChunkTranslated( $byLang[ $lang ], $unit['items'] );
				}
			};
		}
		$run = self::translateUnits( $units, $overrides, array( 'concurrency' => self::configuredConcurrency() ), $cb );

		$merged        = array();
		$totalRepaired = 0;
		$totalRejected = 0;
		$firstError    = '';
		$allOk         = true;
		foreach ( $run['units'] as $u ) {
			foreach ( (array) ( $u['translations'][ $lang ] ?? array() ) as $h => $tr ) {
				$merged[ $h ] = $tr;
			}
			$totalRepaired += (int) ( $u['repaired'][ $lang ] ?? 0 );
			$totalRejected += (int) ( $u['rejected'][ $lang ] ?? 0 );
			if ( empty( $u['ok'] ) ) {
				$allOk = false;
				if ( '' === $firstError ) {
					$firstError = (string) $u['error'];
				}
			}
		}

		if ( ! $allOk ) {
			return array(
				'ok'           => false,
				'translations' => $merged,
				'error'        => '' !== $firstError ? $firstError : 'All translated segments failed integrity verification.',
				'repaired'     => $totalRepaired,
				'rejected'     => $totalRejected,
			);
		}
		return array(
			'ok'           => ! empty( $merged ),
			'translations' => $merged,
			'error'        => empty( $merged ) ? 'All translated segments failed integrity verification.' : '',
			'repaired'     => $totalRepaired,
			'rejected'     => $totalRejected,
		);
	}

	/**
	 * Configured LLM concurrency (C4 `llm_concurrency`, 1..16).
	 */
	public static function configuredConcurrency(): int {
		return method_exists( Options::class, 'pipelineInt' ) ? Options::pipelineInt( 'llm_concurrency' ) : 1;
	}

	/**
	 * Translate one bounded single-language chunk (used by connection test \& live preview sandbox).
	 *
	 * @param string                                                  $lang        Target language.
	 * @param array<int,array{seg_hash:string,ctx:string,source:string}> $chunk       Segments chunk.
	 * @param string                                                  $pageSummary Page summary.
	 * @param array<string,mixed>                                     $overrides   Optional overrides.
	 * @return array{ok:bool,translations:array<string,string>,error:string,repaired?:int,rejected?:int}
	 */
	private static function translateChunk( string $lang, array $chunk, string $pageSummary, array $overrides = array() ): array {
		$run = self::translateUnits(
			array(
				array(
					'langs'   => array( $lang ),
					'items'   => array_values( $chunk ),
					'summary' => $pageSummary,
				),
			),
			$overrides,
			array( 'concurrency' => 1 )
		);
		$u = $run['units'][0] ?? array();
		return array(
			'ok'           => ! empty( $u['ok'] ),
			'translations' => (array) ( $u['translations'][ $lang ] ?? array() ),
			'error'        => (string) ( $u['error'] ?? '' ),
			'repaired'     => (int) ( $u['repaired'][ $lang ] ?? 0 ),
			'rejected'     => (int) ( $u['rejected'][ $lang ] ?? 0 ),
		);
	}

	/**
	 * Concurrent multi-unit translation engine (v1.5.0).
	 *
	 * Each unit = `['langs' => [..], 'items' => [['seg_hash','ctx','source', optional 'hints' => [lang => ['src','dst']]]], 'summary' => string]`.
	 * A unit with one language uses the flat `{"1":"..."}` protocol; several languages share ONE request returning
	 * `{"1":{"es":"..","fr":".."}}`. Every output passes the 5D `Glossary::validateIntegrity()` audit, failures get ONE
	 * targeted repair request per unit (only the failing id/language pairs), and broken `<b1>/<a1>` tags are never returned.
	 *
	 * @param array<int,array<string,mixed>> $units      Translation units.
	 * @param array<string,mixed>            $overrides  Optional LLM overrides.
	 * @param array<string,mixed>            $exec       `concurrency` (int), `deadline` (float microtime, 0 = none), `clock` (callable), `side` (raw HTTP requests piggybacked on waves), `side_concurrency` (int).
	 * @param callable|null                  $onUnitDone `function(int $unitIndex, array $translationsByLang, array $unit): void` — fired as soon as segments are final (may fire twice per unit: valid pass-1 items, then repaired items).
	 * @return array{units:array<int,array<string,mixed>>,stats:array<string,mixed>,side:array<string|int,array<string,mixed>>}
	 */
	public static function translateUnits( array $units, array $overrides = array(), array $exec = array(), ?callable $onUnitDone = null ): array {
		$sys   = self::systemPrompt();
		$state = array();
		$calls = array();
		foreach ( array_values( $units ) as $ui => $unit ) {
			$langs = array();
			foreach ( (array) ( $unit['langs'] ?? array() ) as $l ) {
				$l = sanitize_key( (string) $l );
				if ( '' !== $l && ! in_array( $l, $langs, true ) ) {
					$langs[] = $l;
				}
			}
			$idxMap = array();
			foreach ( array_values( (array) ( $unit['items'] ?? array() ) ) as $i => $item ) {
				$idxMap[ (string) ( $i + 1 ) ] = $item;
			}
			$state[ $ui ] = array(
				'langs'       => $langs,
				'idx'         => $idxMap,
				'unit'        => $unit,
				'cand'        => array_fill_keys( $langs, array() ),
				'repair'      => array(),
				'split_sids'  => array(),
				'split_error' => '',
				'error'       => '',
				'failed'      => false,
				'budget'      => false,
				'repaired'    => array_fill_keys( $langs, 0 ),
				'rejected'    => array_fill_keys( $langs, 0 ),
				'rep_hashes'  => array_fill_keys( $langs, array() ),
				'final'       => array_fill_keys( $langs, array() ),
				'emitted'     => array_fill_keys( $langs, array() ),
			);
			if ( empty( $langs ) || empty( $idxMap ) ) {
				continue;
			}
			$calls[ $ui ] = array(
				'sys'  => $sys,
				'user' => self::buildUserPrompt( $langs, $idxMap, (string) ( $unit['summary'] ?? '' ), $overrides ),
			);
		}

		$emit = static function ( int $ui, array $byLang ) use ( &$state, $onUnitDone ): void {
			if ( null !== $onUnitDone && ! empty( $byLang ) ) {
				$onUnitDone( $ui, $byLang, $state[ $ui ]['unit'] );
			}
		};

		$pass1Exec              = $exec;
		$pass1Exec['on_result'] = static function ( $ui, array $res ) use ( &$state, $emit ): void {
			self::evaluatePass1( $state[ $ui ], $res );
			$emit( (int) $ui, self::takeValidCandidates( $state[ $ui ] ) );
		};
		$run1  = self::dispatchMany( $calls, $overrides, $pass1Exec );
		$stats = $run1['stats'];

		// Automatic split-in-half retry for output-truncated chunks (max 4 rounds; stops at 1-item sub-chunks).
		$splitJobs = array();
		foreach ( $state as $ui => &$st ) {
			if ( empty( $st['split_sids'] ) ) {
				continue;
			}
			$sids             = array_values( $st['split_sids'] );
			$st['split_sids'] = array();
			if ( count( $sids ) > 1 ) {
				$mid         = intdiv( count( $sids ), 2 );
				$splitJobs[] = array( 'ui' => (int) $ui, 'sids' => array_slice( $sids, 0, $mid ) );
				$splitJobs[] = array( 'ui' => (int) $ui, 'sids' => array_slice( $sids, $mid ) );
			} else {
				$splitJobs[] = array( 'ui' => (int) $ui, 'sids' => $sids );
			}
		}
		unset( $st );

		for ( $splitRound = 0; $splitRound < 4 && ! empty( $splitJobs ); $splitRound++ ) {
			$splitCalls   = array();
			$splitJobMeta = array();
			foreach ( $splitJobs as $ji => $job ) {
				$ui     = (int) $job['ui'];
				$subIdx = array();
				$subMap = array();
				foreach ( array_values( $job['sids'] ) as $k => $origSid ) {
					$subSid            = (string) ( $k + 1 );
					$subIdx[ $subSid ] = $state[ $ui ]['idx'][ $origSid ];
					$subMap[ $subSid ] = (string) $origSid;
				}
				$splitCalls[ $ji ]   = array(
					'sys'  => $sys,
					'user' => self::buildUserPrompt( $state[ $ui ]['langs'], $subIdx, (string) ( $state[ $ui ]['unit']['summary'] ?? '' ), $overrides ),
				);
				$splitJobMeta[ $ji ] = array(
					'ui'      => $ui,
					'sids'    => array_values( $job['sids'] ),
					'sub_map' => $subMap,
				);
			}

			$nextSplitJobs            = array();
			$splitExec                = $exec;
			$splitExec['side']        = array();
			$splitExec['concurrency'] = (int) $stats['concurrency'];
			$splitExec['on_result']   = static function ( $ji, array $res ) use ( &$state, &$nextSplitJobs, $splitJobMeta, $emit, $splitRound ): void {
				$meta    = $splitJobMeta[ $ji ];
				$ui      = (int) $meta['ui'];
				$jobSids = (array) $meta['sids'];
				$subMap  = (array) $meta['sub_map'];
				$st      = &$state[ $ui ];

				if ( empty( $res['ok'] ) ) {
					if ( ! empty( $res['budget'] ) ) {
						$st['budget'] = true;
					}
					if ( '' === $st['error'] ) {
						$st['error'] = (string) ( $res['error'] ?? 'LLM split retry failed.' );
					}
					return;
				}
				$multi       = count( $st['langs'] ) > 1;
				$isTruncated = ! empty( $res['truncated'] );
				$parsed      = self::parseJsonObject( (string) $res['content'] );
				if ( is_array( $parsed ) && $multi ) {
					$parsed = self::normalizeMulti( $parsed, $st['langs'] );
				}
				if ( ! self::isValidIdMap( $parsed ) ) {
					if ( $isTruncated && count( $jobSids ) > 1 && $splitRound < 3 ) {
						$mid             = intdiv( count( $jobSids ), 2 );
						$nextSplitJobs[] = array( 'ui' => $ui, 'sids' => array_slice( $jobSids, 0, $mid ) );
						$nextSplitJobs[] = array( 'ui' => $ui, 'sids' => array_slice( $jobSids, $mid ) );
						return;
					}
					if ( '' === $st['error'] ) {
						$st['error'] = $isTruncated
							? 'LLM output truncated before completing JSON object.'
							: 'LLM returned invalid JSON object (expected 1-based short-ID map).';
					}
					return;
				}

				$missingInJob = array();
				foreach ( $subMap as $subSid => $origSid ) {
					$item = $st['idx'][ $origSid ];
					foreach ( $st['langs'] as $l ) {
						if ( isset( $st['emitted'][ $l ][ $origSid ] ) ) {
							continue;
						}
						$out = self::outputFor( $parsed, (string) $subSid, (string) $item['seg_hash'], $l, $multi );
						if ( '' === $out ) {
							$missingInJob[ $origSid ]       = true;
							$st['repair'][ $l ][ $origSid ] = array(
								'previous_output' => '',
								'fix_required'    => array( 'missing_from_response' ),
							);
							continue;
						}
						unset( $st['repair'][ $l ][ $origSid ] );
						$check = Glossary::validateIntegrity( (string) $item['source'], $out, (string) $item['ctx'] );
						if ( ! $check['valid'] ) {
							$st['repair'][ $l ][ $origSid ] = array(
								'previous_output' => $out,
								'fix_required'    => $check['reasons'],
							);
						}
						$st['cand'][ $l ][ $origSid ] = $out;
					}
				}
				foreach ( $st['langs'] as $l ) {
					if ( isset( $st['repair'][ $l ] ) && empty( $st['repair'][ $l ] ) ) {
						unset( $st['repair'][ $l ] );
					}
				}
				$emit( $ui, self::takeValidCandidates( $st ) );

				if ( $isTruncated && ! empty( $missingInJob ) && $splitRound < 3 ) {
					$missList = array_values( array_map( 'strval', array_keys( $missingInJob ) ) );
					foreach ( $missList as $msid ) {
						foreach ( $st['langs'] as $l ) {
							if ( isset( $st['repair'][ $l ][ $msid ] ) && '' === (string) ( $st['repair'][ $l ][ $msid ]['previous_output'] ?? '' ) ) {
								unset( $st['repair'][ $l ][ $msid ] );
							}
						}
					}
					foreach ( $st['langs'] as $l ) {
						if ( isset( $st['repair'][ $l ] ) && empty( $st['repair'][ $l ] ) ) {
							unset( $st['repair'][ $l ] );
						}
					}
					if ( count( $missList ) > 1 ) {
						$mid             = intdiv( count( $missList ), 2 );
						$nextSplitJobs[] = array( 'ui' => $ui, 'sids' => array_slice( $missList, 0, $mid ) );
						$nextSplitJobs[] = array( 'ui' => $ui, 'sids' => array_slice( $missList, $mid ) );
					} elseif ( count( $missList ) < count( $jobSids ) ) {
						$nextSplitJobs[] = array( 'ui' => $ui, 'sids' => $missList );
					}
				}
			};
			$runSplit             = self::dispatchMany( $splitCalls, $overrides, $splitExec );
			$stats['requests']   += (int) $runSplit['stats']['requests'];
			$stats['throttled']  += (int) $runSplit['stats']['throttled'];
			$stats['concurrency'] = (int) $runSplit['stats']['concurrency'];
			foreach ( $runSplit['stats']['usage'] as $uk => $uv ) {
				$stats['usage'][ $uk ] = (int) ( $stats['usage'][ $uk ] ?? 0 ) + (int) $uv;
			}
			if ( ! empty( $runSplit['stats']['budget_stopped'] ) ) {
				$stats['budget_stopped'] = true;
			}
			$splitJobs = $nextSplitJobs;
		}

		// Targeted Repair Pass (one request per unit, only failing id/language pairs).
		$repairCalls = array();
		foreach ( $state as $ui => $st ) {
			if ( ! $st['failed'] && ! empty( $st['repair'] ) ) {
				$repairCalls[ $ui ] = array(
					'sys'  => $sys,
					'user' => self::buildRepairPrompt( $st, $overrides ),
				);
			}
		}
		if ( ! empty( $repairCalls ) ) {
			$repExec                = $exec;
			$repExec['side']        = array();
			$repExec['concurrency'] = (int) $stats['concurrency'];
			$repExec['on_result']   = static function ( $ui, array $res ) use ( &$state ): void {
				self::applyRepair( $state[ $ui ], $res );
			};
			$run2                 = self::dispatchMany( $repairCalls, $overrides, $repExec );
			$stats['requests']   += (int) $run2['stats']['requests'];
			$stats['throttled']  += (int) $run2['stats']['throttled'];
			$stats['concurrency'] = (int) $run2['stats']['concurrency'];
			foreach ( $run2['stats']['usage'] as $uk => $uv ) {
				$stats['usage'][ $uk ] = (int) ( $stats['usage'][ $uk ] ?? 0 ) + (int) $uv;
			}
			if ( ! empty( $run2['stats']['budget_stopped'] ) ) {
				$stats['budget_stopped'] = true;
			}
		}

		$out = array();
		foreach ( $state as $ui => $st ) {
			$emit( (int) $ui, self::finalizeUnit( $state[ $ui ] ) );
			$st      = $state[ $ui ];
			$hasAny  = false;
			foreach ( $st['final'] as $map ) {
				if ( ! empty( $map ) ) {
					$hasAny = true;
					break;
				}
			}
			$err = (string) $st['error'];
			if ( ! $hasAny && '' === $err ) {
				$err = '' !== (string) ( $st['split_error'] ?? '' )
					? (string) $st['split_error']
					: ( empty( $st['idx'] ) ? '' : 'No valid translated segments passed integrity checks.' );
			}
			$out[ $ui ] = array(
				'ok'              => $hasAny || empty( $st['idx'] ),
				'langs'           => $st['langs'],
				'translations'    => $st['final'],
				'error'           => $hasAny ? '' : $err,
				'repaired'        => $st['repaired'],
				'rejected'        => $st['rejected'],
				'repaired_hashes' => $st['rep_hashes'],
				'budget'          => (bool) $st['budget'],
			);
		}

		return array(
			'units' => $out,
			'stats' => $stats,
			'side'  => $run1['side'],
		);
	}

	/**
	 * Build the user message: rules (chunk-filtered, deterministic) + target languages + page context + segments.
	 *
	 * @param array<int,string>                  $langs     Target languages.
	 * @param array<string,array<string,mixed>>  $idxMap    Short id => item.
	 * @param string                             $summary   Page context.
	 * @param array<string,mixed>                $overrides LLM/prompt overrides.
	 */
	private static function buildUserPrompt( array $langs, array $idxMap, string $summary, array $overrides ): string {
		$multi    = count( $langs ) > 1;
		$relevant = array();
		$payload  = array();
		$hasRef   = false;
		foreach ( $idxMap as $sid => $item ) {
			$relevant[] = (string) $item['source'];
			$row        = array(
				'id'   => (string) $sid,
				'role' => (string) $item['ctx'],
				'text' => (string) $item['source'],
			);
			$ref = self::hintRefs( $item, $langs );
			if ( ! empty( $ref ) ) {
				$row['ref'] = $multi ? $ref : reset( $ref );
				$hasRef     = true;
			}
			$payload[] = $row;
		}
		$rules = self::rulesFor( $langs, $overrides, implode( "\n", $relevant ) );

		return "Localization Rules:\n" . $rules . "\n\n"
			. ( $multi
				? 'Target languages (return EVERY code for EVERY id): ' . implode( ', ', $langs ) . "\n\n"
				: 'Target language code: ' . $langs[0] . "\n\n" )
			. ( '' !== $summary ? "Page Context: {$summary}\n\n" : '' )
			. ( $hasRef ? "Items with `ref` include a previously approved translation (`src` => `dst`) of a very similar source text: reuse its wording and terminology, editing only what differs.\n\n" : '' )
			. "Segments to localize (JSON):\n"
			. wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Collect Translation Memory minimal-edit references for an item (`[lang => ['src','dst']]`).
	 *
	 * @param array<string,mixed> $item  Segment item.
	 * @param array<int,string>   $langs Target languages.
	 * @return array<string,array{src:string,dst:string}>
	 */
	private static function hintRefs( array $item, array $langs ): array {
		$out = array();
		if ( empty( $item['hints'] ) || ! is_array( $item['hints'] ) ) {
			return $out;
		}
		foreach ( $langs as $l ) {
			$h = $item['hints'][ $l ] ?? null;
			if ( is_array( $h ) && '' !== trim( (string) ( $h['src'] ?? '' ) ) && '' !== trim( (string) ( $h['dst'] ?? '' ) ) ) {
				$out[ $l ] = array(
					'src' => (string) $h['src'],
					'dst' => (string) $h['dst'],
				);
			}
		}
		return $out;
	}

	/**
	 * Rules for one or several languages, filtered to terms that occur in the chunk (C1).
	 *
	 * @param array<int,string>   $langs        Target languages.
	 * @param array<string,mixed> $overrides    Prompt overrides.
	 * @param string              $relevantText Chunk source text.
	 */
	private static function rulesFor( array $langs, array $overrides, string $relevantText ): string {
		if ( count( $langs ) <= 1 ) {
			return Glossary::buildPromptRules( (string) ( $langs[0] ?? '' ), $overrides, $relevantText );
		}
		if ( method_exists( Glossary::class, 'buildMultiLangPromptRules' ) ) {
			return (string) Glossary::buildMultiLangPromptRules( $langs, $overrides, $relevantText );
		}
		$parts = array();
		foreach ( $langs as $l ) {
			$parts[] = '[' . $l . "]\n" . Glossary::buildPromptRules( $l, $overrides, $relevantText );
		}
		return implode( "\n\n", $parts );
	}

	/**
	 * Read a raw parsed value for `$sid` (short id, `#id`, or legacy full `seg_hash`).
	 *
	 * @param array<string,mixed> $parsed  Decoded JSON.
	 * @param string              $sid     Short id.
	 * @param string              $segHash Segment hash.
	 * @return mixed|null
	 */
	private static function lookupParsedRaw( array $parsed, string $sid, string $segHash ) {
		foreach ( array( $sid, '#' . $sid, $segHash ) as $k ) {
			if ( '' !== $k && array_key_exists( $k, $parsed ) ) {
				return $parsed[ $k ];
			}
		}
		return null;
	}

	/**
	 * Extract one language output for `$sid` from a flat (single-lang) or nested (multi-lang) response.
	 *
	 * @param array<string,mixed> $parsed  Decoded JSON (already transposed to id-major when needed).
	 * @param string              $sid     Short id.
	 * @param string              $segHash Segment hash.
	 * @param string              $lang    Language code.
	 * @param bool                $multi   Whether the request asked for several languages.
	 */
	private static function outputFor( array $parsed, string $sid, string $segHash, string $lang, bool $multi ): string {
		if ( ! $multi ) {
			return self::lookupParsedValue( $parsed, $sid, $segHash );
		}
		$raw = self::lookupParsedRaw( $parsed, $sid, $segHash );
		if ( is_array( $raw ) && isset( $raw[ $lang ] ) && is_string( $raw[ $lang ] ) ) {
			return trim( $raw[ $lang ] );
		}
		return '';
	}

	/**
	 * Accept language-major multi-lang answers (`{"es":{"1":".."},"fr":{..}}`) by transposing them to id-major.
	 *
	 * @param array<string,mixed> $parsed Decoded JSON.
	 * @param array<int,string>   $langs  Requested languages.
	 * @return array<string,mixed>
	 */
	private static function normalizeMulti( array $parsed, array $langs ): array {
		$langMajor = true;
		foreach ( $langs as $l ) {
			if ( ! isset( $parsed[ $l ] ) || ! is_array( $parsed[ $l ] ) ) {
				$langMajor = false;
				break;
			}
		}
		if ( ! $langMajor ) {
			return $parsed;
		}
		$out = array();
		foreach ( $langs as $l ) {
			foreach ( $parsed[ $l ] as $id => $txt ) {
				if ( is_string( $txt ) ) {
					$out[ (string) $id ][ $l ] = $txt;
				}
			}
		}
		return $out;
	}

	/**
	 * Whether a decoded LLM object is an acceptable 1-based short-id map.
	 *
	 * @param mixed $parsed Decoded JSON.
	 */
	private static function isValidIdMap( $parsed ): bool {
		return is_array( $parsed ) && ! empty( $parsed ) && ! array_key_exists( 0, $parsed ) && ! array_key_exists( '0', $parsed ) && ! array_key_exists( '#0', $parsed );
	}

	/**
	 * First-pass integrity audit for one unit; collects failing/missing id-language pairs for the repair pass.
	 *
	 * @param array<string,mixed> $st  Unit state (by reference).
	 * @param array<string,mixed> $res Dispatch result.
	 */
	private static function evaluatePass1( array &$st, array $res ): void {
		if ( empty( $res['ok'] ) ) {
			$st['failed'] = true;
			$st['budget'] = ! empty( $res['budget'] );
			$st['error']  = (string) ( $res['error'] ?? 'LLM request failed.' );
			return;
		}
		$multi       = count( $st['langs'] ) > 1;
		$isTruncated = ! empty( $res['truncated'] );
		$parsed      = self::parseJsonObject( (string) $res['content'] );
		if ( is_array( $parsed ) && $multi ) {
			$parsed = self::normalizeMulti( $parsed, $st['langs'] );
		}
		if ( ! self::isValidIdMap( $parsed ) ) {
			if ( $isTruncated && count( $st['idx'] ) > 1 ) {
				$st['split_sids']  = array_values( array_map( 'strval', array_keys( $st['idx'] ) ) );
				$st['split_error'] = 'LLM output truncated (max_tokens reached).';
				return;
			}
			$st['failed'] = true;
			$st['error']  = $isTruncated
				? 'LLM output truncated before completing JSON object.'
				: 'LLM returned invalid JSON object (expected 1-based short-ID map).';
			return;
		}
		$missingSids = array();
		foreach ( $st['idx'] as $sid => $item ) {
			$sid = (string) $sid;
			foreach ( $st['langs'] as $l ) {
				$out = self::outputFor( $parsed, $sid, (string) $item['seg_hash'], $l, $multi );
				if ( '' === $out ) {
					if ( $isTruncated ) {
						$missingSids[ $sid ] = true;
					} else {
						$st['repair'][ $l ][ $sid ] = array(
							'previous_output' => '',
							'fix_required'    => array( 'missing_from_response' ),
						);
					}
					continue;
				}
				$check = Glossary::validateIntegrity( (string) $item['source'], $out, (string) $item['ctx'] );
				if ( ! $check['valid'] ) {
					$st['repair'][ $l ][ $sid ] = array(
						'previous_output' => $out,
						'fix_required'    => $check['reasons'],
					);
				}
				$st['cand'][ $l ][ $sid ] = $out;
			}
		}
		if ( $isTruncated && ! empty( $missingSids ) ) {
			$st['split_sids']  = array_values( array_map( 'strval', array_keys( $missingSids ) ) );
			$st['split_error'] = 'LLM output truncated (max_tokens reached).';
		}
	}

	/**
	 * Pop candidates that already passed the 5D audit in pass 1 (final as-is) for early incremental persistence.
	 *
	 * @param array<string,mixed> $st Unit state (by reference).
	 * @return array<string,array<string,string>>
	 */
	private static function takeValidCandidates( array &$st ): array {
		$byLang = array();
		if ( $st['failed'] ) {
			return $byLang;
		}
		foreach ( $st['langs'] as $l ) {
			foreach ( $st['cand'][ $l ] as $sid => $txt ) {
				if ( isset( $st['repair'][ $l ][ $sid ] ) || isset( $st['emitted'][ $l ][ $sid ] ) ) {
					continue;
				}
				$item                        = $st['idx'][ $sid ];
				$h                           = (string) $item['seg_hash'];
				$st['final'][ $l ][ $h ]     = trim( (string) $txt );
				$st['emitted'][ $l ][ $sid ] = true;
				$byLang[ $l ][ $h ]          = trim( (string) $txt );
			}
		}
		return $byLang;
	}

	/**
	 * Build the targeted repair user message (single-language legacy shape or multi-language `fix` map).
	 *
	 * @param array<string,mixed> $st        Unit state.
	 * @param array<string,mixed> $overrides Prompt overrides.
	 */
	private static function buildRepairPrompt( array $st, array $overrides ): string {
		$failLangs = array_values( array_intersect( $st['langs'], array_keys( $st['repair'] ) ) );
		$relevant  = array();
		$entries   = array();
		if ( 1 === count( $failLangs ) ) {
			$l = $failLangs[0];
			foreach ( $st['repair'][ $l ] as $sid => $fix ) {
				$item       = $st['idx'][ $sid ];
				$relevant[] = (string) $item['source'];
				$entries[]  = array(
					'id'              => (string) $sid,
					'role'            => (string) $item['ctx'],
					'source'          => (string) $item['source'],
					'previous_output' => (string) $fix['previous_output'],
					'fix_required'    => $fix['fix_required'],
				);
			}
			return "Localization Rules:\n" . self::rulesFor( array( $l ), $overrides, implode( "\n", $relevant ) ) . "\n\n"
				. 'Target language code: ' . $l . "\n\n"
				. 'Fix ONLY the failed segments below so EVERY violation in `fix_required` is resolved '
				. '(strictly obey character limits, preserve ALL protected brand names, SKUs, certifications, and exact `<b1>/<a1>` placeholder tag pairs, and genuinely translate untranslated prose). '
				. "Return ONLY a valid JSON object mapping each `id` to its fixed translation:\n"
				. wp_json_encode( $entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		$bySid = array();
		foreach ( $failLangs as $l ) {
			foreach ( $st['repair'][ $l ] as $sid => $fix ) {
				$bySid[ (string) $sid ][ $l ] = array(
					'previous_output' => (string) $fix['previous_output'],
					'fix_required'    => $fix['fix_required'],
				);
			}
		}
		foreach ( $st['idx'] as $sid => $item ) {
			$sid = (string) $sid;
			if ( ! isset( $bySid[ $sid ] ) ) {
				continue;
			}
			$relevant[] = (string) $item['source'];
			$entries[]  = array(
				'id'     => $sid,
				'role'   => (string) $item['ctx'],
				'source' => (string) $item['source'],
				'fix'    => $bySid[ $sid ],
			);
		}
		return "Localization Rules:\n" . self::rulesFor( $failLangs, $overrides, implode( "\n", $relevant ) ) . "\n\n"
			. 'Target languages: ' . implode( ', ', $failLangs ) . "\n\n"
			. 'Fix ONLY the failed segments/languages below so EVERY violation in each `fix_required` is resolved '
			. '(strictly obey character limits, preserve ALL protected brand names, SKUs, certifications, and exact `<b1>/<a1>` placeholder tag pairs, and genuinely translate untranslated prose). '
			. "Return ONLY a valid JSON object mapping each `id` to an object keyed by language code containing the fixed translation for exactly the languages listed in its `fix`:\n"
			. wp_json_encode( $entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Apply a repair response: keep a fixed output only when it is strictly less severe than the pass-1 candidate.
	 *
	 * @param array<string,mixed> $st  Unit state (by reference).
	 * @param array<string,mixed> $res Dispatch result.
	 */
	private static function applyRepair( array &$st, array $res ): void {
		if ( empty( $res['ok'] ) ) {
			if ( ! empty( $res['budget'] ) ) {
				$st['budget'] = true;
			}
			return;
		}
		$failLangs = array_values( array_intersect( $st['langs'], array_keys( $st['repair'] ) ) );
		$multi     = count( $failLangs ) > 1;
		$parsed    = self::parseJsonObject( (string) $res['content'] );
		if ( is_array( $parsed ) && $multi ) {
			$parsed = self::normalizeMulti( $parsed, $failLangs );
		}
		if ( ! is_array( $parsed ) || array_key_exists( 0, $parsed ) || array_key_exists( '0', $parsed ) || array_key_exists( '#0', $parsed ) ) {
			return;
		}
		$failCountBySid = array();
		foreach ( $failLangs as $fl ) {
			foreach ( array_keys( $st['repair'][ $fl ] ) as $fsid ) {
				$failCountBySid[ (string) $fsid ] = ( $failCountBySid[ (string) $fsid ] ?? 0 ) + 1;
			}
		}
		foreach ( $failLangs as $l ) {
			foreach ( $st['repair'][ $l ] as $sid => $fix ) {
				$sid   = (string) $sid;
				$item  = $st['idx'][ $sid ];
				$fixed = self::outputFor( $parsed, $sid, (string) $item['seg_hash'], $l, $multi );
				if ( '' === $fixed && $multi && 1 === ( $failCountBySid[ $sid ] ?? 0 ) ) {
					// Tolerate a flat string answer when only one language failed for this specific segment id.
					$raw = self::lookupParsedRaw( $parsed, $sid, (string) $item['seg_hash'] );
					if ( is_string( $raw ) ) {
						$fixed = trim( $raw );
					}
				}
				if ( '' === $fixed ) {
					continue;
				}
				$prev       = $st['cand'][ $l ][ $sid ] ?? '';
				$wasMissing = '' === trim( (string) $prev );
				$oldChk     = ! $wasMissing
					? Glossary::validateIntegrity( (string) $item['source'], (string) $prev, (string) $item['ctx'] )
					: array( 'valid' => false, 'reasons' => array( 'missing' ) );
				$newChk     = Glossary::validateIntegrity( (string) $item['source'], $fixed, (string) $item['ctx'] );
				$oldSev     = self::integritySeverity( $oldChk, $wasMissing );
				$newSev     = self::integritySeverity( $newChk, false );
				if ( $newSev < $oldSev || ( $newSev === $oldSev && count( $newChk['reasons'] ) < count( $oldChk['reasons'] ) ) ) {
					$st['cand'][ $l ][ $sid ] = $fixed;
					if ( $newSev < 2 ) {
						++$st['repaired'][ $l ];
						$st['rep_hashes'][ $l ][ (string) $item['seg_hash'] ] = true;
					}
				}
			}
		}
	}

	/**
	 * Final gate: NEVER return broken `<b1>/<a1>` inline tags or untranslated echoes; append dropped SKU codes.
	 *
	 * @param array<string,mixed> $st Unit state (by reference).
	 * @return array<string,array<string,string>> Newly finalized (not yet emitted) translations by language.
	 */
	private static function finalizeUnit( array &$st ): array {
		$byLang = array();
		if ( $st['failed'] ) {
			return $byLang;
		}
		foreach ( $st['langs'] as $l ) {
			foreach ( $st['idx'] as $sid => $item ) {
				$sid = (string) $sid;
				if ( isset( $st['emitted'][ $l ][ $sid ] ) ) {
					continue;
				}
				$st['emitted'][ $l ][ $sid ] = true;
				if ( empty( $st['cand'][ $l ][ $sid ] ) ) {
					++$st['rejected'][ $l ];
					continue;
				}
				$candidate = trim( (string) $st['cand'][ $l ][ $sid ] );
				$finalChk  = Glossary::validateIntegrity( (string) $item['source'], $candidate, (string) $item['ctx'] );
				if ( ! empty( $finalChk['missing_tags'] ) || ! empty( $finalChk['untranslated'] ) ) {
					++$st['rejected'][ $l ];
					continue;
				}
				if ( ! empty( $finalChk['missing'] ) ) {
					foreach ( $finalChk['missing'] as $missSku ) {
						if ( false === stripos( $candidate, $missSku ) ) {
							$candidate .= ' (' . $missSku . ')';
						}
					}
				}
				$h                       = (string) $item['seg_hash'];
				$st['final'][ $l ][ $h ] = $candidate;
				$byLang[ $l ][ $h ]      = $candidate;
			}
		}
		return $byLang;
	}

	/**
	 * Grade 5D integrity check severity for Repair Pass comparisons:
	 *  3 = missing from response
	 *  2 = fatal (broken `<b1>/<a1>` tags or untranslated echo)
	 *  1 = soft warning (over-length, missing protected term, or missing SKU/cert code)
	 *  0 = clean pass
	 *
	 * @param array<string,mixed> $chk       Output from `Glossary::validateIntegrity()`.
	 * @param bool                $isMissing Whether pass-1 omitted this segment.
	 */
	private static function integritySeverity( array $chk, bool $isMissing = false ): int {
		if ( $isMissing ) {
			return 3;
		}
		if ( ! empty( $chk['missing_tags'] ) || ! empty( $chk['untranslated'] ) ) {
			return 2;
		}
		if ( empty( $chk['valid'] ) ) {
			return 1;
		}
		return 0;
	}

	/**
	 * Read translated string by short index (`"1"`) with fallback to legacy full `seg_hash`.
	 *
	 * @param array<string,mixed> $parsed  Decoded JSON object.
	 * @param string              $shortId Short numeric string key.
	 * @param string              $segHash 40-char SHA-1 fallback.
	 */
	private static function lookupParsedValue( array $parsed, string $shortId, string $segHash ): string {
		foreach ( array( $shortId, '#' . $shortId, $segHash ) as $k ) {
			if ( isset( $parsed[ $k ] ) && is_string( $parsed[ $k ] ) && '' !== trim( $parsed[ $k ] ) ) {
				return trim( $parsed[ $k ] );
			}
		}
		return '';
	}

	/**
	 * Perform SSRF-safe outbound HTTP POST (falls back to `wp_remote_post` only in standalone unit-test shims).
	 *
	 * @param string              $url  Endpoint URL.
	 * @param array<string,mixed> $args Request args.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function httpPost( string $url, array $args ) {
		if ( function_exists( 'wp_safe_remote_post' ) ) {
			return wp_safe_remote_post( $url, $args );
		}
		return wp_remote_post( $url, $args );
	}

	/**
	 * Sleep for a back-off interval (skipped in unit tests via `$GLOBALS['_evot_skip_retry_sleep']`).
	 *
	 * @param int $microseconds Back-off duration.
	 */
	private static function backoffSleep( int $microseconds ): void {
		if ( $microseconds > 0 && function_exists( 'usleep' ) && empty( $GLOBALS['_evot_skip_retry_sleep'] ) ) {
			usleep( $microseconds );
		}
	}

	/**
	 * First attempt of the resilient retry ladder.
	 *
	 * @param bool $jsonMode Whether JSON mode was requested.
	 * @return array{stage:string,effort:bool,json:bool}
	 */
	private static function firstStep( bool $jsonMode ): array {
		return array(
			'stage'  => 'first',
			'effort' => true,
			'json'   => $jsonMode,
		);
	}

	/**
	 * Decide the next attempt of the retry ladder (shared by sequential and concurrent dispatch):
	 *  - gateway rejects `response_format` / JSON mode  -> retry once without effort tuning \& JSON mode;
	 *  - generic HTTP 400 / unknown `reasoning_effort` / `thinking` -> retry without effort tuning, then (still 400) without JSON mode;
	 *  - transient 0 / 429 / 5xx / empty response -> back off and retry once with tuning intact (429 gets one more back-off retry).
	 *
	 * @param array<string,mixed> $step Current step.
	 * @param array<string,mixed> $res  Result of the current step.
	 * @return array<string,mixed>|null Next step or null when final.
	 */
	private static function nextAttempt( array $step, array $res ): ?array {
		if ( ! empty( $res['ok'] ) || ! empty( $res['no_retry'] ) ) {
			return null;
		}
		$code = (int) ( $res['http_code'] ?? 0 );
		$err  = strtolower( (string) ( $res['error'] ?? '' ) );
		switch ( $step['stage'] ) {
			case 'first':
				if ( $step['json'] && ( false !== strpos( $err, 'response_format' ) || false !== strpos( $err, 'json_object' ) || false !== strpos( $err, 'responsemimetype' ) ) ) {
					return array( 'stage' => 'rf_drop', 'effort' => false, 'json' => false );
				}
				if ( 400 === $code || false !== strpos( $err, 'reasoning_effort' ) || false !== strpos( $err, 'thinking' ) || false !== strpos( $err, 'unknown' ) ) {
					return array( 'stage' => 'effort_drop', 'effort' => false, 'json' => $step['json'] );
				}
				if ( in_array( $code, array( 0, 429, 500, 502, 503, 504 ), true ) || false !== strpos( $err, 'empty' ) ) {
					return array( 'stage' => 'transient', 'effort' => true, 'json' => $step['json'], 'sleep' => 600000 );
				}
				return null;
			case 'effort_drop':
				if ( $step['json'] && 400 === $code ) {
					return array( 'stage' => 'rf_drop', 'effort' => false, 'json' => false );
				}
				return null;
			case 'transient':
				if ( 429 === $code ) {
					return array( 'stage' => 'transient2', 'effort' => true, 'json' => $step['json'], 'sleep' => 2000000 );
				}
				return null;
			default:
				return null;
		}
	}

	/**
	 * Resilient sequential HTTP dispatch with automatic transient-error retry and parameter downgrade fallback.
	 *
	 * @param array<string,mixed> $overrides   Optional overrides.
	 * @param bool                $jsonMode    Whether to request strict JSON object output.
	 * @param float|null          $temperature Optional temperature override (null = default 0.25).
	 * @return array{ok:bool,content:string,error:string,http_code?:int,no_retry?:bool}
	 */
	private static function dispatchHttpWithRetry( string $sysPrompt, string $userPrompt, array $overrides = array(), bool $jsonMode = true, ?float $temperature = null ): array {
		$step = self::firstStep( $jsonMode );
		while ( true ) {
			$res  = self::dispatchHttp( $sysPrompt, $userPrompt, $overrides, (bool) $step['effort'], (bool) $step['json'], $temperature );
			$next = self::nextAttempt( $step, $res );
			if ( null === $next ) {
				return $res;
			}
			self::backoffSleep( (int) ( $next['sleep'] ?? 0 ) );
			$step = $next;
		}
	}

	/**
	 * Dispatch one HTTP call according to selected preset (`deepseek` / `openai` / `custom` / `gemini` / `anthropic`).
	 *
	 * @param array<string,mixed> $overrides        Optional unsaved overrides.
	 * @param bool                $useEffortTuning  Whether to include provider effort/thinking budget hints.
	 * @param bool                $jsonMode         Whether to request strict JSON object output.
	 * @param float|null          $temperature      Optional sampling temperature override.
	 * @return array{ok:bool,content:string,error:string,http_code?:int,no_retry?:bool}
	 */
	private static function dispatchHttp( string $sysPrompt, string $userPrompt, array $overrides = array(), bool $useEffortTuning = true, bool $jsonMode = true, ?float $temperature = null ): array {
		$req = self::buildRequest( $sysPrompt, $userPrompt, $overrides, $useEffortTuning, $jsonMode, $temperature );
		if ( empty( $req['ok'] ) ) {
			return $req;
		}
		$resp = self::httpPost(
			$req['url'],
			array(
				'timeout' => $req['timeout'],
				'headers' => $req['headers'],
				'body'    => $req['body'],
			)
		);
		if ( is_wp_error( $resp ) ) {
			return array( 'ok' => false, 'content' => '', 'error' => $resp->get_error_message(), 'http_code' => 0 );
		}
		return self::parseResponse( (string) $req['preset'], (int) wp_remote_retrieve_response_code( $resp ), (string) wp_remote_retrieve_body( $resp ) );
	}

	/**
	 * Build a provider-specific HTTP request (no network I/O) so many requests can be sent concurrently.
	 *
	 * @param array<string,mixed> $overrides       Optional unsaved overrides.
	 * @param bool                $useEffortTuning Whether to include provider effort/thinking budget hints.
	 * @param bool                $jsonMode        Whether to request strict JSON object output.
	 * @param float|null          $temperature     Optional sampling temperature override.
	 * @return array<string,mixed> `['ok'=>true,'preset','url','headers','body','timeout']` or an error result (`no_retry`).
	 */
	public static function buildRequest( string $sysPrompt, string $userPrompt, array $overrides = array(), bool $useEffortTuning = true, bool $jsonMode = true, ?float $temperature = null ): array {
		$preset  = (string) ( $overrides['llm_preset'] ?? Options::get( 'llm_preset', 'deepseek' ) );
		$rawBase = (string) ( $overrides['llm_base_url'] ?? Options::get( 'llm_base_url', 'https://api.deepseek.com/v1' ) );
		$model   = trim( (string) ( $overrides['llm_model'] ?? Options::get( 'llm_model', 'deepseek-flash' ) ) );
		$apiKey  = self::resolveApiKey( $overrides );
		$effort  = (string) ( $overrides['llm_effort'] ?? Options::get( 'llm_effort', 'low' ) );
		$temp    = null === $temperature ? 0.25 : max( 0.0, min( 1.5, $temperature ) );
		if ( ! in_array( $effort, array( 'low', 'high' ), true ) ) {
			$effort = 'low';
		}

		if ( isset( $overrides['llm_base_url'] ) && '' !== trim( (string) $overrides['llm_base_url'] ) && ! Options::isSafeHttpsUrl( (string) $overrides['llm_base_url'] ) ) {
			return array(
				'ok'        => false,
				'content'   => '',
				'error'     => 'Invalid LLM Base URL: must use https:// and a public non-private host.',
				'http_code' => 400,
				'no_retry'  => true,
			);
		}
		if ( '' === $apiKey ) {
			return array(
				'ok'        => false,
				'content'   => '',
				'error'     => self::hasUnsavedOriginChange( $overrides )
					? 'Refusing to send stored API key to a different provider or host; supply explicit llm_api_key.'
					: 'LLM API Key is empty.',
				'http_code' => 400,
				'no_retry'  => true,
			);
		}

		if ( 'gemini' === $preset ) {
			$gModel = '' !== $model ? $model : 'gemini-3.6-flash';
			$genCfg = array(
				'temperature'     => $temp,
				'maxOutputTokens' => 16384,
			);
			if ( $jsonMode ) {
				$genCfg['responseMimeType'] = 'application/json';
			}
			// Verified on Gemini 3.6 Flash: thinkingBudget=0 cuts latency 10x and eliminates excess reasoning tokens.
			if ( $useEffortTuning && 'low' === $effort && false !== stripos( $gModel, 'flash' ) && false === stripos( $gModel, 'lite' ) ) {
				$genCfg['thinkingConfig'] = array( 'thinkingBudget' => 0 );
			}
			$body = array(
				'systemInstruction' => array(
					'parts' => array( array( 'text' => $sysPrompt ) ),
				),
				'contents'          => array(
					array(
						'role'  => 'user',
						'parts' => array( array( 'text' => $userPrompt ) ),
					),
				),
				'generationConfig'  => $genCfg,
			);
			return array(
				'ok'      => true,
				'preset'  => 'gemini',
				'url'     => 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $gModel ) . ':generateContent',
				'headers' => array(
					'Content-Type'   => 'application/json',
					'x-goog-api-key' => $apiKey,
				),
				'body'    => (string) wp_json_encode( $body ),
				'timeout' => 90,
			);
		}

		if ( 'anthropic' === $preset ) {
			$body = array(
				'model'       => '' !== $model ? $model : 'claude-sonnet-4-5',
				'max_tokens'  => 8192,
				'temperature' => $temp,
				'system'      => $sysPrompt,
				'messages'    => array(
					array( 'role' => 'user', 'content' => $userPrompt ),
				),
			);
			return array(
				'ok'      => true,
				'preset'  => 'anthropic',
				'url'     => 'https://api.anthropic.com/v1/messages',
				'headers' => array(
					'Content-Type'      => 'application/json',
					'x-api-key'         => $apiKey,
					'anthropic-version' => '2023-06-01',
				),
				'body'    => (string) wp_json_encode( $body ),
				'timeout' => 90,
			);
		}

		// Default: OpenAI-compatible `/chat/completions` (DeepSeek, OpenAI, Custom).
		$baseUrl = Options::normalizeLlmBaseUrl( $preset, $rawBase );
		if ( ! Options::isSafeHttpsUrl( $baseUrl ) ) {
			return array(
				'ok'        => false,
				'content'   => '',
				'error'     => 'Invalid LLM Base URL: must use https:// and a public non-private host.',
				'http_code' => 400,
				'no_retry'  => true,
			);
		}
		$endpoint = ( false !== strpos( $baseUrl, '/chat/completions' ) )
			? $baseUrl
			: $baseUrl . '/chat/completions';

		$effModel          = '' !== $model ? $model : ( 'openai' === $preset ? 'gpt-5-mini' : 'deepseek-flash' );
		$isReasoningOpenAi = (bool) preg_match( '/(?:^|\/)(?:gpt-5|o1|o3|o4)/i', $effModel );
		$isDeepSeekChat    = ( false !== stripos( $effModel, 'deepseek-chat' ) && false === stripos( $effModel, 'flash' ) && false === stripos( $effModel, 'reasoner' ) );

		$body = array(
			'model'    => $effModel,
			'messages' => array(
				array( 'role' => 'system', 'content' => $sysPrompt ),
				array( 'role' => 'user', 'content' => $userPrompt ),
			),
		);
		if ( $isReasoningOpenAi ) {
			$body['max_completion_tokens'] = 16384;
			if ( $useEffortTuning ) {
				$body['reasoning_effort'] = $effort;
			}
		} else {
			$body['temperature'] = $temp;
			$body['max_tokens']  = $isDeepSeekChat ? 8192 : 16384;
			if ( $useEffortTuning && ( 'deepseek' === $preset || false !== stripos( $effModel, 'deepseek' ) ) ) {
				$body['reasoning_effort'] = $effort;
			}
		}
		if ( $jsonMode ) {
			$body['response_format'] = array( 'type' => 'json_object' );
		}
		return array(
			'ok'      => true,
			'preset'  => 'openai',
			'url'     => $endpoint,
			'headers' => array(
				'Content-Type'  => 'application/json',
				'Authorization' => 'Bearer ' . $apiKey,
			),
			'body'    => (string) wp_json_encode( $body ),
			'timeout' => 90,
		);
	}

	/**
	 * Parse a provider HTTP response into `['ok','content','error','http_code','usage']` (no network I/O).
	 *
	 * @param string $preset `gemini` | `anthropic` | `openai` (any OpenAI-compatible gateway).
	 * @param int    $code   HTTP status code.
	 * @param string $body   Raw response body.
	 * @return array<string,mixed>
	 */
	public static function parseResponse( string $preset, int $code, string $body ): array {
		$data  = json_decode( $body, true );
		$data  = is_array( $data ) ? $data : array();
		$label = 'gemini' === $preset ? 'Gemini' : ( 'anthropic' === $preset ? 'Anthropic' : 'LLM' );
		if ( $code < 200 || $code >= 300 ) {
			$msg = $data['error']['message'] ?? ( $label . ' HTTP ' . $code );
			return array( 'ok' => false, 'content' => '', 'error' => (string) $msg, 'http_code' => $code, 'truncated' => false );
		}
		$txt       = '';
		$truncated = false;
		$usage     = array( 'prompt_tokens' => 0, 'completion_tokens' => 0, 'cached_tokens' => 0 );
		if ( 'gemini' === $preset ) {
			$parts = $data['candidates'][0]['content']['parts'] ?? array();
			if ( is_array( $parts ) ) {
				foreach ( $parts as $part ) {
					if ( ! is_array( $part ) || ! empty( $part['thought'] ) ) {
						continue;
					}
					if ( isset( $part['text'] ) && is_string( $part['text'] ) ) {
						$txt .= $part['text'];
					}
				}
			}
			$truncated                  = ( 'MAX_TOKENS' === strtoupper( (string) ( $data['candidates'][0]['finishReason'] ?? '' ) ) );
			$um                         = (array) ( $data['usageMetadata'] ?? array() );
			$usage['prompt_tokens']     = (int) ( $um['promptTokenCount'] ?? 0 );
			$usage['completion_tokens'] = (int) ( $um['candidatesTokenCount'] ?? 0 );
			$usage['cached_tokens']     = (int) ( $um['cachedContentTokenCount'] ?? 0 );
			$empty                      = 'Empty Gemini response';
		} elseif ( 'anthropic' === $preset ) {
			$blocks = $data['content'] ?? array();
			if ( is_array( $blocks ) ) {
				foreach ( $blocks as $blk ) {
					if ( is_array( $blk ) && 'text' === ( $blk['type'] ?? '' ) && isset( $blk['text'] ) && is_string( $blk['text'] ) ) {
						$txt .= $blk['text'];
					}
				}
			}
			$truncated                  = ( 'max_tokens' === strtolower( (string) ( $data['stop_reason'] ?? '' ) ) );
			$um                         = (array) ( $data['usage'] ?? array() );
			$usage['prompt_tokens']     = (int) ( $um['input_tokens'] ?? 0 );
			$usage['completion_tokens'] = (int) ( $um['output_tokens'] ?? 0 );
			$usage['cached_tokens']     = (int) ( $um['cache_read_input_tokens'] ?? 0 );
			$empty                      = 'Empty Claude response';
		} else {
			$txt                        = (string) ( $data['choices'][0]['message']['content'] ?? '' );
			$truncated                  = ( 'length' === strtolower( (string) ( $data['choices'][0]['finish_reason'] ?? '' ) ) );
			$um                         = (array) ( $data['usage'] ?? array() );
			$usage['prompt_tokens']     = (int) ( $um['prompt_tokens'] ?? 0 );
			$usage['completion_tokens'] = (int) ( $um['completion_tokens'] ?? 0 );
			$usage['cached_tokens']     = (int) ( $um['prompt_cache_hit_tokens'] ?? ( $um['prompt_tokens_details']['cached_tokens'] ?? 0 ) );
			$empty                      = 'Empty LLM response';
		}
		$txt = trim( $txt );
		return array( 'ok' => '' !== $txt, 'content' => $txt, 'error' => '' === $txt ? $empty : '', 'http_code' => $code, 'usage' => $usage, 'truncated' => $truncated );
	}

	/**
	 * Run many LLM calls concurrently in waves of `concurrency` with the shared retry ladder (v1.5.0).
	 * Any HTTP 429 / 5xx / network failure in a wave halves the concurrency and backs off before retrying.
	 *
	 * @param array<int|string,array{sys:string,user:string,json?:bool,temperature?:float|null}> $calls     Calls keyed by caller id.
	 * @param array<string,mixed>                                                                $overrides Optional LLM overrides.
	 * @param array<string,mixed>                                                                $exec      `concurrency`, `deadline`, `clock`, `on_result`, `side`, `side_concurrency`.
	 * @return array{results:array<int|string,array<string,mixed>>,side:array<int|string,array<string,mixed>>,stats:array<string,mixed>}
	 */
	public static function dispatchMany( array $calls, array $overrides = array(), array $exec = array() ): array {
		$conc     = max( 1, (int) ( $exec['concurrency'] ?? 1 ) );
		$deadline = (float) ( $exec['deadline'] ?? 0 );
		$clock    = isset( $exec['clock'] ) && is_callable( $exec['clock'] ) ? $exec['clock'] : null;
		$onResult = isset( $exec['on_result'] ) && is_callable( $exec['on_result'] ) ? $exec['on_result'] : null;
		$sideConc = max( 1, (int) ( $exec['side_concurrency'] ?? 4 ) );
		$side     = array();
		foreach ( (array) ( $exec['side'] ?? array() ) as $sk => $sreq ) {
			$side[] = array( 'key' => $sk, 'req' => $sreq );
		}

		$queue = array();
		foreach ( $calls as $k => $c ) {
			$queue[] = array( 'k' => $k, 'step' => self::firstStep( ! array_key_exists( 'json', $c ) || ! empty( $c['json'] ) ) );
		}
		$results = array();
		$sideOut = array();
		$stats   = array(
			'requests'       => 0,
			'throttled'      => 0,
			'concurrency'    => $conc,
			'budget_stopped' => false,
			'usage'          => array( 'prompt_tokens' => 0, 'completion_tokens' => 0, 'cached_tokens' => 0 ),
		);
		$finish  = static function ( $k, array $res ) use ( &$results, $onResult ): void {
			$results[ $k ] = $res;
			if ( null !== $onResult ) {
				$onResult( $k, $res );
			}
		};

		while ( ! empty( $queue ) ) {
			$now = null !== $clock ? (float) call_user_func( $clock ) : microtime( true );
			if ( $deadline > 0 && $now >= $deadline ) {
				foreach ( $queue as $job ) {
					$finish(
						$job['k'],
						array( 'ok' => false, 'content' => '', 'error' => 'Deferred: tick time budget reached before dispatch.', 'http_code' => 0, 'no_retry' => true, 'budget' => true )
					);
				}
				$stats['budget_stopped'] = ! empty( $queue ) || $stats['budget_stopped'];
				break;
			}
			$wave     = array_splice( $queue, 0, $conc );
			$waveSide = array_splice( $side, 0, $sideConc );
			$http     = array();
			$map      = array();
			foreach ( $wave as $job ) {
				$c   = $calls[ $job['k'] ];
				$req = self::buildRequest( (string) $c['sys'], (string) $c['user'], $overrides, (bool) $job['step']['effort'], (bool) $job['step']['json'], $c['temperature'] ?? null );
				if ( empty( $req['ok'] ) ) {
					$finish( $job['k'], $req );
					continue;
				}
				$http[] = array(
					'url'        => $req['url'],
					'headers'    => $req['headers'],
					'body'       => $req['body'],
					'type'       => 'POST',
					'timeout'    => $req['timeout'],
					'safe_check' => true,
				);
				$map[]  = array( 'job' => $job, 'preset' => $req['preset'] );
			}
			foreach ( $waveSide as $s ) {
				$http[] = $s['req'];
				$map[]  = array( 'side' => $s['key'] );
			}
			if ( empty( $http ) ) {
				continue;
			}
			$resps     = self::sendHttpBatch( $http );
			$transient = 0;
			$retry     = array();
			foreach ( $map as $i => $m ) {
				$r = $resps[ $i ] ?? array( 'code' => 0, 'body' => '', 'error' => 'Missing transport response.' );
				if ( array_key_exists( 'side', $m ) ) {
					$sideOut[ $m['side'] ] = $r;
					continue;
				}
				++$stats['requests'];
				$job = $m['job'];
				if ( '' !== (string) ( $r['error'] ?? '' ) ) {
					$res = array( 'ok' => false, 'content' => '', 'error' => (string) $r['error'], 'http_code' => 0 );
					if ( ! empty( $r['no_retry'] ) ) {
						$res['no_retry'] = true;
					}
				} else {
					$res = self::parseResponse( (string) $m['preset'], (int) ( $r['code'] ?? 0 ), (string) ( $r['body'] ?? '' ) );
				}
				foreach ( (array) ( $res['usage'] ?? array() ) as $uk => $uv ) {
					$stats['usage'][ $uk ] = (int) ( $stats['usage'][ $uk ] ?? 0 ) + (int) $uv;
				}
				$next = self::nextAttempt( $job['step'], $res );
				if ( null === $next ) {
					$code = (int) ( $res['http_code'] ?? 0 );
					if ( 429 === $code || ( $code >= 500 && $code < 600 ) ) {
						$transient = max( $transient, 600000 );
					}
					$finish( $job['k'], $res );
					continue;
				}
				if ( ! empty( $next['sleep'] ) ) {
					$transient = max( $transient, (int) $next['sleep'] );
				}
				$retry[] = array( 'k' => $job['k'], 'step' => $next );
			}
			if ( $transient > 0 ) {
				++$stats['throttled'];
				$conc                 = max( 1, intdiv( $conc, 2 ) );
				$stats['concurrency'] = $conc;
				if ( ! empty( $retry ) || ! empty( $queue ) ) {
					$sleepUs = min( 8000000, $transient * ( 1 << min( 3, $stats['throttled'] - 1 ) ) );
					if ( $deadline > 0 ) {
						$nowAfter = null !== $clock ? (float) call_user_func( $clock ) : microtime( true );
						$remUs    = (int) floor( ( $deadline - $nowAfter ) * 1000000 );
						$sleepUs  = $remUs > 0 ? min( $sleepUs, $remUs ) : 0;
					}
					self::backoffSleep( $sleepUs );
				}
			}
			$queue = array_merge( $retry, $queue );
		}

		return array(
			'results' => $results,
			'side'    => $sideOut,
			'stats'   => $stats,
		);
	}

	/**
	 * Send raw HTTP requests (e.g. source-page GETs) concurrently in waves of `$concurrency`.
	 *
	 * @param array<int|string,array<string,mixed>> $requests    `['url','headers','body'?,'type'=>'GET'|'POST','timeout'?,'sslverify'?]`.
	 * @param int                                   $concurrency Max parallel requests.
	 * @return array<int|string,array{code:int,body:string,error:string}>
	 */
	public static function sendRaw( array $requests, int $concurrency = 4 ): array {
		$out  = array();
		$keys = array_keys( $requests );
		foreach ( array_chunk( $keys, max( 1, $concurrency ) ) as $waveKeys ) {
			$batch = array();
			foreach ( $waveKeys as $k ) {
				$batch[] = $requests[ $k ];
			}
			$resps = self::sendHttpBatch( $batch );
			foreach ( $waveKeys as $i => $k ) {
				$out[ $k ] = $resps[ $i ] ?? array( 'code' => 0, 'body' => '', 'error' => 'Missing transport response.' );
			}
		}
		return $out;
	}

	/**
	 * Whether a real concurrent transport is available (injected transport or WordPress Requests `request_multiple`).
	 */
	public static function multiTransportAvailable(): bool {
		return null !== self::$transport || '' !== self::requestsClass();
	}

	/**
	 * Resolve the WordPress bundled Requests class providing `request_multiple` (WP 6.2+ namespace first).
	 */
	private static function requestsClass(): string {
		if ( class_exists( '\WpOrg\Requests\Requests' ) && method_exists( '\WpOrg\Requests\Requests', 'request_multiple' ) ) {
			return '\WpOrg\Requests\Requests';
		}
		if ( class_exists( '\Requests' ) && method_exists( '\Requests', 'request_multiple' ) ) {
			return '\Requests';
		}
		return '';
	}

	/**
	 * Send one wave of HTTP requests: injected transport -> WordPress `request_multiple` (curl_multi) -> sequential fallback.
	 * LLM endpoints (`safe_check`) are re-validated with `wp_http_validate_url()` (DNS-level SSRF guard) and redirects are never followed.
	 *
	 * @param array<int,array<string,mixed>> $http Requests.
	 * @return array<int,array<string,mixed>> Responses aligned with `$http` order.
	 */
	private static function sendHttpBatch( array $http ): array {
		$http = array_values( $http );
		if ( null !== self::$transport ) {
			$raw = call_user_func( self::$transport, $http );
			$out = array();
			foreach ( $http as $i => $h ) {
				$r       = is_array( $raw ) && isset( $raw[ $i ] ) && is_array( $raw[ $i ] ) ? $raw[ $i ] : array( 'code' => 0, 'body' => '', 'error' => 'Transport returned no response.' );
				$out[ $i ] = array(
					'code'     => (int) ( $r['code'] ?? 0 ),
					'body'     => (string) ( $r['body'] ?? '' ),
					'error'    => (string) ( $r['error'] ?? '' ),
					'url'      => (string) ( $r['url'] ?? ( $h['url'] ?? '' ) ),
					'no_retry' => ! empty( $r['no_retry'] ),
				);
			}
			return $out;
		}
		$cls = self::requestsClass();
		if ( count( $http ) <= 1 || '' === $cls ) {
			$out = array();
			foreach ( $http as $i => $h ) {
				$out[ $i ] = self::sendSingle( $h );
			}
			return $out;
		}

		$out   = array();
		$multi = array();
		foreach ( $http as $i => $h ) {
			if ( ! empty( $h['safe_check'] ) && function_exists( 'wp_http_validate_url' ) && ! wp_http_validate_url( (string) $h['url'] ) ) {
				$out[ $i ] = array( 'code' => 0, 'body' => '', 'error' => 'Blocked unsafe LLM endpoint URL (SSRF guard).', 'no_retry' => true );
				continue;
			}
			$isGet     = 'GET' === strtoupper( (string) ( $h['type'] ?? 'POST' ) );
			$isSafe    = ! empty( $h['safe_check'] );
			$redirs    = ( $isGet && ! $isSafe ) ? max( 0, min( 2, (int) ( $h['redirection'] ?? 0 ) ) ) : 0;
			$verify    = array_key_exists( 'sslverify', $h ) ? (bool) $h['sslverify'] : true;
			$caFile    = ( defined( 'ABSPATH' ) && defined( 'WPINC' ) ) ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : '';
			$options   = array(
				'timeout'          => (float) ( $h['timeout'] ?? 90 ),
				'connect_timeout'  => (float) ( $h['connect_timeout'] ?? 10 ),
				'follow_redirects' => ( $redirs > 0 ),
				'redirects'        => $redirs,
				'verify'           => ( $verify && '' !== $caFile && is_file( $caFile ) ) ? $caFile : $verify,
				'verifyname'       => $verify,
			);
			if ( class_exists( '\WP_HTTP_Proxy' ) ) {
				$proxy = new \WP_HTTP_Proxy();
				if ( $proxy->is_enabled() && $proxy->send_through_proxy( (string) $h['url'] ) ) {
					$options['proxy'] = $proxy->use_authentication()
						? array( $proxy->host() . ':' . $proxy->port(), $proxy->username(), $proxy->password() )
						: $proxy->host() . ':' . $proxy->port();
				}
			}
			$multi[ $i ] = array(
				'url'     => (string) $h['url'],
				'headers' => (array) ( $h['headers'] ?? array() ),
				'data'    => $isGet ? array() : (string) ( $h['body'] ?? '' ),
				'type'    => $isGet ? 'GET' : 'POST',
				'options' => $options,
			);
		}
		if ( ! empty( $multi ) ) {
			try {
				$resps = call_user_func( array( ltrim( $cls, '\\' ), 'request_multiple' ), $multi, array() );
			} catch ( \Throwable $e ) {
				$resps = null;
			}
			foreach ( $multi as $i => $unused ) {
				if ( ! is_array( $resps ) ) {
					$out[ $i ] = self::sendSingle( $http[ $i ] );
					continue;
				}
				$r = $resps[ $i ] ?? null;
				if ( $r instanceof \Throwable || ! is_object( $r ) ) {
					$out[ $i ] = array( 'code' => 0, 'body' => '', 'error' => $r instanceof \Throwable ? $r->getMessage() : 'Concurrent request failed.' );
					continue;
				}
				$finalUrl  = ( isset( $r->url ) && is_string( $r->url ) && '' !== trim( $r->url ) ) ? (string) $r->url : (string) $http[ $i ]['url'];
				$out[ $i ] = array(
					'code'  => (int) ( $r->status_code ?? 0 ),
					'body'  => (string) ( $r->body ?? '' ),
					'error' => '',
					'url'   => $finalUrl,
				);
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Sequential single-request fallback (POST via SSRF-safe `wp_safe_remote_post`; internal same-origin GET via `wp_remote_get`).
	 *
	 * @param array<string,mixed> $h Request.
	 * @return array{code:int,body:string,error:string}
	 */
	private static function sendSingle( array $h ): array {
		$args = array(
			'timeout' => (float) ( $h['timeout'] ?? 90 ),
			'headers' => (array) ( $h['headers'] ?? array() ),
		);
		$connTo    = isset( $h['connect_timeout'] ) ? (int) $h['connect_timeout'] : 0;
		$curlCb    = null;
		$hookAdded = false;
		if ( $connTo > 0 && function_exists( 'add_action' ) && function_exists( 'remove_action' ) ) {
			$curlCb = static function ( $handle ) use ( $connTo ): void {
				if ( defined( 'CURLOPT_CONNECTTIMEOUT' ) && function_exists( 'curl_setopt' ) ) {
					@curl_setopt( $handle, CURLOPT_CONNECTTIMEOUT, $connTo );
				}
			};
			add_action( 'http_api_curl', $curlCb, 10, 1 );
			$hookAdded = true;
		}
		try {
			if ( 'GET' === strtoupper( (string) ( $h['type'] ?? 'POST' ) ) ) {
				$args['redirection'] = empty( $h['safe_check'] ) ? max( 0, min( 2, (int) ( $h['redirection'] ?? 0 ) ) ) : 0;
				if ( array_key_exists( 'sslverify', $h ) ) {
					$args['sslverify'] = (bool) $h['sslverify'];
				}
				$resp = function_exists( 'wp_remote_get' ) ? wp_remote_get( (string) $h['url'], $args ) : null;
			} else {
				$args['redirection'] = 0;
				$args['body']        = (string) ( $h['body'] ?? '' );
				$resp                = self::httpPost( (string) $h['url'], $args );
			}
		} finally {
			if ( $hookAdded && null !== $curlCb ) {
				remove_action( 'http_api_curl', $curlCb, 10 );
			}
		}
		if ( null === $resp || is_wp_error( $resp ) ) {
			return array( 'code' => 0, 'body' => '', 'error' => null === $resp ? 'HTTP API unavailable.' : (string) $resp->get_error_message(), 'url' => (string) ( $h['url'] ?? '' ) );
		}
		$finalUrl = (string) ( $h['url'] ?? '' );
		if ( is_array( $resp ) && isset( $resp['http_response'] ) && is_object( $resp['http_response'] ) && method_exists( $resp['http_response'], 'get_response_object' ) ) {
			$ro = $resp['http_response']->get_response_object();
			if ( is_object( $ro ) && isset( $ro->url ) && is_string( $ro->url ) && '' !== trim( $ro->url ) ) {
				$finalUrl = (string) $ro->url;
			}
		} elseif ( is_array( $resp ) && isset( $resp['url'] ) && is_string( $resp['url'] ) && '' !== trim( $resp['url'] ) ) {
			$finalUrl = (string) $resp['url'];
		}
		return array(
			'code'  => (int) wp_remote_retrieve_response_code( $resp ),
			'body'  => (string) wp_remote_retrieve_body( $resp ),
			'error' => '',
			'url'   => $finalUrl,
		);
	}

	/**
	 * Resilient JSON object extractor (strips optional ```json fences even with surrounding commentary;
	 * strictly rejects top-level JSON arrays).
	 *
	 * @return array<string,mixed>|null
	 */
	private static function parseJsonObject( string $raw ): ?array {
		$rawTrim    = trim( $raw );
		$candidates = array();
		if ( preg_match_all( '/```(?:json)?\s*([\s\S]*?)\s*```/i', $rawTrim, $matches ) && ! empty( $matches[1] ) ) {
			foreach ( $matches[1] as $block ) {
				$b = trim( (string) $block );
				if ( '' !== $b ) {
					$candidates[] = $b;
				}
			}
		}
		$candidates[] = $rawTrim;

		foreach ( $candidates as $cand ) {
			$objCheck = json_decode( $cand, false );
			if ( is_object( $objCheck ) ) {
				$decoded = json_decode( $cand, true );
				if ( is_array( $decoded ) ) {
					return $decoded;
				}
			}
			// Strictly reject top-level JSON arrays (including arrays of objects like `[{"1":"a"}]`); never carve `{...}` from them.
			if ( is_array( $objCheck ) ) {
				return null;
			}
		}

		// Fallback for prose commentary wrapping an unfenced JSON object.
		$first = strpos( $rawTrim, '{' );
		$last  = strrpos( $rawTrim, '}' );
		if ( false !== $first && false !== $last && $last > $first ) {
			$sub      = substr( $rawTrim, $first, $last - $first + 1 );
			$objCheck = json_decode( $sub, false );
			if ( is_object( $objCheck ) ) {
				$decoded = json_decode( $sub, true );
				if ( is_array( $decoded ) ) {
					return $decoded;
				}
			}
		}
		return null;
	}
}
