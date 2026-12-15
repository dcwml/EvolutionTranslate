<?php
/**
 * v1.5.0 Mode B Engine & Concurrent Pipeline Tests (`engine` slice).
 *
 * Covers:
 *  - C4 Options defaults, range clamping, and form-checkbox uncheck sanitization.
 *  - LlmClient split `buildRequest` / `parseResponse` across DeepSeek/OpenAI, Gemini, Anthropic + SSRF guards.
 *  - Static cache-friendly system prompt (identical across chunks; page context in user message).
 *  - Character-budget chunking (`LlmClient::chunkItems`) for single-lang and multi-lang requests.
 *  - Mocked `WpOrg\Requests\Requests::request_multiple` concurrency cap + `follow_redirects => false`.
 *  - Adaptive concurrency halving & backoff retry on HTTP 429 / 5xx.
 *  - Multi-language chunk translation (`{"1":{"es":"..","fr":".."}}` + language-major transpose),
 *    per-language 5D integrity + targeted repair (only failing lang repaired), and TM `ref` hints.
 *  - Pipeline cross-page & cross-language dedupe, TranslationMemory autofill, once-per-lang snapshot compile,
 *    cache purge, and 0-extra-HTTP recheck.
 *  - `tick_time_budget` clean stop with partial persistence (zero wasted tokens, zero burned attempts)
 *    vs unbounded WP-CLI mode (`wp evot translate --pages=N --concurrency=N`).
 *  - C5 scheduled pre-translation (`future` enqueues `scheduled_prefetch` lowest priority, never purged as ghost,
 *    drafts skipped, local HTML with `write_coverage=false`, normal flow takes over on `future -> publish`).
 *  - Backward compatibility of `QueueWorker::processTick()`, `QueueWorker::cronTick()`, and `evolution-translate.php` wiring.
 */

declare(strict_types=1);

namespace {
	if ( ! class_exists( '\WpOrg\Requests\Requests' ) ) {
		// Provide a test double for WordPress 6.2+ Requests::request_multiple so the real concurrent path is exercised.
		eval(
			'namespace WpOrg\Requests;
			class Response {
				public $status_code = 200;
				public $body = "";
				public $url = "";
				public function __construct( int $code = 200, string $body = "", string $url = "" ) {
					$this->status_code = $code;
					$this->body = $body;
					$this->url = $url;
				}
			}
			class Requests {
				public static $handler = null;
				public static $calls = array();
				public static function request_multiple( array $requests, array $options = array() ): array {
					self::$calls[] = $requests;
					if ( is_callable( self::$handler ) ) {
						return (array) call_user_func( self::$handler, $requests, $options );
					}
					$out = array();
					foreach ( $requests as $k => $r ) {
						$out[ $k ] = new Response( 200, "{}" );
					}
					return $out;
				}
			}'
		);
	}

	if ( ! class_exists( '\WP_CLI_Command' ) ) {
		class WP_CLI_Command {}
	}
	if ( ! class_exists( '\WP_CLI' ) ) {
		class WP_CLI {
			public static $logs     = array();
			public static $commands = array();
			public static function log( string $msg ): void {
				self::$logs[] = array( 'type' => 'log', 'msg' => $msg );
			}
			public static function success( string $msg ): void {
				self::$logs[] = array( 'type' => 'success', 'msg' => $msg );
			}
			public static function warning( string $msg ): void {
				self::$logs[] = array( 'type' => 'warning', 'msg' => $msg );
			}
			public static function error( string $msg ): void {
				self::$logs[] = array( 'type' => 'error', 'msg' => $msg );
			}
			public static function add_command( string $name, $callable ): void {
				self::$commands[ $name ] = $callable;
			}
		}
	}
}

namespace EvolutionTranslate {
	// Guarded stub for TranslationMemory when running on branch `v150-engine` before `v150-memory` is merged.
	if ( ! class_exists( __NAMESPACE__ . '\\TranslationMemory' ) ) {
		class TranslationMemory {
			public static $backfillCalls = 0;
			public static $stubFillMap   = array(); // [lang][source] => translated
			public static $stubHintMap   = array(); // [lang][source] => ['src','dst','score']

			public static function backfill( int $limit = 500 ): array {
				++self::$backfillCalls;
				return array( 'scanned' => 0, 'indexed' => 0, 'done' => true );
			}

			public static function autofill( string $lang, array $items, array $opts = array() ): array {
				$filled    = array();
				$hints     = array();
				$remaining = array();
				foreach ( $items as $it ) {
					$h   = (string) ( $it['seg_hash'] ?? '' );
					$src = (string) ( $it['source'] ?? '' );
					if ( isset( self::$stubFillMap[ $lang ][ $src ] ) ) {
						$filled[ $h ] = (string) self::$stubFillMap[ $lang ][ $src ];
					} else {
						if ( isset( self::$stubHintMap[ $lang ][ $src ] ) ) {
							$hints[ $h ] = self::$stubHintMap[ $lang ][ $src ];
						}
						$remaining[] = $it;
					}
				}
				return array( 'filled' => $filled, 'hints' => $hints, 'remaining' => $remaining );
			}

			public static function autofillMulti( array $langs, array $items, array $opts = array() ): array {
				$out = array();
				foreach ( $langs as $l ) {
					$out[ $l ] = self::autofill( (string) $l, $items, $opts );
				}
				return $out;
			}
		}
	}
}

namespace {
	require_once EVOT_DIR . 'includes/Pipeline.php';
	require_once EVOT_DIR . 'includes/Cli.php';

	use EvolutionTranslate\BundleStore;
	use EvolutionTranslate\Cli;
	use EvolutionTranslate\DomExtractor;
	use EvolutionTranslate\LlmClient;
	use EvolutionTranslate\Options;
	use EvolutionTranslate\Pipeline;
	use EvolutionTranslate\QueueWorker;
	use EvolutionTranslate\TranslationMemory;

	// Save globals so this test file leaves zero state pollution for any subsequent test files.
	$engSavedOpts       = $GLOBALS['_evot_mock_options'] ?? array();
	$engSavedMeta       = $GLOBALS['_evot_mock_post_meta'] ?? array();
	$engSavedPostObjs   = $GLOBALS['_evot_mock_post_objects'] ?? array();
	$engSavedTransients = $GLOBALS['_evot_mock_transients'] ?? array();
	$engSavedSkipSleep  = $GLOBALS['_evot_skip_retry_sleep'] ?? null;
	$engSavedWpdb       = $GLOBALS['wpdb'] ?? null;
	$engSavedHttpBody   = $GLOBALS['_evot_mock_http_body'] ?? '';
	$engSavedHttpCalls  = $GLOBALS['_evot_mock_http_calls'] ?? array();
	$engSavedHttpQueue  = $GLOBALS['_evot_mock_http_queue'] ?? array();

	$GLOBALS['_evot_skip_retry_sleep'] = true;

	// Dedicated in-memory wpdb supporting published + future posts, evot_segments, evot_queue, and evot_tm.
	$engDb = new class() {
		public $prefix        = 'wp_';
		public $posts         = 'wp_posts';
		public $queue         = array();
		public $segments      = array();
		public $tm            = array();
		public $postsMap      = array();
		private $nextId       = 1;

		public function prepare( string $query, ...$args ): array {
			return evot_mock_wpdb_prepare( $query, $args );
		}

		public function get_var( $q ) {
			$sql  = is_array( $q ) ? $q['sql'] : (string) $q;
			$args = is_array( $q ) ? $q['args'] : array();
			if ( false !== strpos( $sql, 'COUNT(DISTINCT q.post_id)' ) ) {
				$pids = array();
				foreach ( $this->queue as $r ) {
					$st       = $this->postsMap[ $r['post_id'] ]['post_status'] ?? '';
					$attempts = (int) ( $r['attempts'] ?? 0 );
					$isActive = in_array( $r['status'], array( 'pending', 'failed' ), true ) && $attempts < 3;
					$isAllowed = ( 'publish' === $st ) || ( 'future' === $st && 'scheduled_prefetch' === (string) ( $r['reason'] ?? '' ) );
					if ( $isActive && $isAllowed && in_array( $r['lang'], $args, true ) ) {
						$pids[ $r['post_id'] ] = true;
					}
				}
				return count( $pids );
			}
			return 0;
		}

		public function get_results( $q, $output = ARRAY_A ): array {
			$sql  = is_array( $q ) ? $q['sql'] : (string) $q;
			$args = is_array( $q ) ? $q['args'] : array();

			if ( false !== strpos( $sql, 'evot_tm' ) && false !== strpos( $sql, 'INNER JOIN' ) ) {
				$lang  = (string) ( $args[0] ?? '' );
				$limit = (int) array_pop( $args );
				$skels = array_slice( $args, 1 );
				$out   = array();
				foreach ( $this->tm as $t ) {
					if ( $t['lang'] !== $lang || ! in_array( $t['skel_hash'], $skels, true ) ) {
						continue;
					}
					foreach ( $this->segments as $s ) {
						if ( $s['lang'] === $lang && $s['seg_hash'] === $t['seg_hash'] && (int) ( $s['status'] ?? 1 ) >= 1 && '' !== (string) ( $s['translated_text'] ?? '' ) ) {
							$out[] = array(
								'id'              => (int) ( $s['id'] ?? 0 ),
								'seg_hash'        => $s['seg_hash'],
								'source_text'     => $s['source_text'],
								'translated_text' => $s['translated_text'],
								'status'          => (int) ( $s['status'] ?? 1 ),
								'ctx'             => $s['ctx'] ?? 'body',
								'skel_hash'       => $t['skel_hash'],
							);
						}
					}
				}
				return array_slice( $out, 0, max( 1, $limit ) );
			}

			if ( false !== strpos( $sql, 'evot_queue' ) ) {
				$isClaim    = false !== strpos( $sql, 'attempts < 3' );
				$limit      = $isClaim ? (int) array_pop( $args ) : 9999;
				$onlyPostId = ( $isClaim && false !== strpos( $sql, 'AND post_id = %d' ) ) ? (int) array_pop( $args ) : 0;
				$out        = array();
				foreach ( $this->queue as $idx => $r ) {
					$attempts = (int) ( $r['attempts'] ?? 0 );
					if ( $isClaim && $attempts >= 3 ) {
						continue;
					}
					if ( $onlyPostId > 0 && (int) $r['post_id'] !== $onlyPostId ) {
						continue;
					}
					if ( in_array( $r['status'], array( 'pending', 'failed' ), true ) && in_array( $r['lang'], $args, true ) ) {
						$p     = $this->postsMap[ $r['post_id'] ] ?? array();
						$out[] = array(
							'id'          => (int) ( $r['id'] ?? ( $idx + 1 ) ),
							'post_id'     => (int) $r['post_id'],
							'lang'        => (string) $r['lang'],
							'reason'      => (string) ( $r['reason'] ?? 'publish' ),
							'status'      => (string) $r['status'],
							'attempts'    => $attempts,
							'updated_at'  => (string) ( $r['updated_at'] ?? '2026-12-09 01:00:00' ),
							'post_status' => $p['post_status'] ?? null,
							'post_type'   => $p['post_type'] ?? null,
							'post_title'  => $p['post_title'] ?? null,
						);
					}
				}
				return array_slice( $out, 0, $limit );
			}

			if ( false !== strpos( $sql, 'evot_segments' ) ) {
				if ( false !== strpos( $sql, 'SELECT id, lang, seg_hash, source_text' ) ) {
					$cursor = (int) ( $args[0] ?? 0 );
					$limit  = (int) ( $args[1] ?? 500 );
					$out    = array();
					foreach ( $this->segments as $s ) {
						if ( (int) ( $s['id'] ?? 0 ) > $cursor ) {
							$out[] = array(
								'id'          => (int) $s['id'],
								'lang'        => $s['lang'],
								'seg_hash'    => $s['seg_hash'],
								'source_text' => $s['source_text'],
							);
						}
					}
					return array_slice( $out, 0, $limit );
				}
				$out = array();
				foreach ( $this->segments as $s ) {
					if ( $s['lang'] !== (string) ( $args[0] ?? '' ) ) {
						continue;
					}
					if ( false !== strpos( $sql, 'seg_hash IN' ) ) {
						$hashes = array_slice( $args, 1 );
						if ( in_array( $s['seg_hash'], $hashes, true ) ) {
							$out[] = array(
								'seg_hash'        => $s['seg_hash'],
								'translated_text' => $s['translated_text'],
								'status'          => (int) ( $s['status'] ?? 1 ),
							);
						}
						continue;
					}
					if ( false !== strpos( $sql, 'post_id IN' ) ) {
						continue;
					}
					if ( false !== strpos( $sql, 'AND id > %d' ) && (int) ( $s['id'] ?? 0 ) <= (int) ( $args[1] ?? 0 ) ) {
						continue;
					}
					$out[] = array(
						'id'              => (int) ( $s['id'] ?? 0 ),
						'seg_hash'        => $s['seg_hash'],
						'translated_text' => $s['translated_text'],
					);
				}
				return $out;
			}
			return array();
		}

		public function update( string $tbl, array $data, array $where ): int {
			$cnt = 0;
			if ( false !== strpos( $tbl, 'evot_queue' ) ) {
				foreach ( $this->queue as $idx => &$qRow ) {
					$rowId = (int) ( $qRow['id'] ?? ( $idx + 1 ) );
					if ( $rowId === (int) $where['id'] ) {
						$qRow = array_merge( $qRow, $data );
						++$cnt;
					}
				}
			}
			return $cnt;
		}

		public function query( $q ): int {
			$sql  = is_array( $q ) ? $q['sql'] : (string) $q;
			$args = is_array( $q ) ? $q['args'] : array();
			if ( false !== strpos( $sql, 'INSERT INTO wp_evot_tm' ) ) {
				$n = intdiv( count( $args ), 3 );
				for ( $i = 0; $i < $n; $i++ ) {
					$lang = (string) $args[ $i * 3 ];
					$hash = (string) $args[ $i * 3 + 1 ];
					$skel = (string) $args[ $i * 3 + 2 ];
					$this->tm[ $lang . ':' . $hash ] = array( 'lang' => $lang, 'seg_hash' => $hash, 'skel_hash' => $skel );
				}
				return $n;
			}
			if ( false !== strpos( $sql, 'INSERT INTO wp_evot_segments' ) ) {
				$lang   = (string) ( $args[0] ?? '' );
				$hash   = (string) ( $args[1] ?? '' );
				$pid    = (int) ( $args[2] ?? 0 );
				$ctx    = (string) ( $args[3] ?? 'body' );
				$src    = (string) ( $args[4] ?? '' );
				$dst    = (string) ( $args[5] ?? '' );
				$stat   = (int) ( $args[6] ?? 1 );
				$nowStr = (string) ( $args[7] ?? '' );
				$prot   = ( false !== strpos( $sql, 'IF(status >= 2,' ) );
				foreach ( $this->segments as &$s ) {
					if ( $s['lang'] === $lang && $s['seg_hash'] === $hash ) {
						if ( $prot && (int) ( $s['status'] ?? 1 ) >= 2 ) {
							return 0;
						}
						$s['translated_text'] = $dst;
						$s['status']          = $prot ? max( (int) ( $s['status'] ?? 1 ), $stat ) : $stat;
						$s['updated_at']      = $nowStr;
						return 2;
					}
				}
				$this->segments[] = array(
					'id'              => $this->nextId++,
					'lang'            => $lang,
					'seg_hash'        => $hash,
					'post_id'         => $pid,
					'ctx'             => $ctx,
					'source_text'     => $src,
					'translated_text' => $dst,
					'status'          => $stat,
					'updated_at'      => $nowStr,
				);
				return 1;
			}
			if ( false !== strpos( $sql, 'INSERT INTO wp_evot_queue' ) ) {
				$pid    = (int) ( $args[0] ?? 0 );
				$lang   = (string) ( $args[1] ?? '' );
				$reason = (string) ( $args[2] ?? 'manual' );
				$sHash  = (string) ( $args[3] ?? '' );
				$nowStr = (string) ( $args[4] ?? '' );
				foreach ( $this->queue as &$r ) {
					if ( (int) $r['post_id'] === $pid && $r['lang'] === $lang ) {
						$r['reason']      = $reason;
						$r['source_hash'] = $sHash;
						$r['status']      = 'pending';
						$r['attempts']    = 0;
						$r['last_error']  = null;
						$r['updated_at']  = $nowStr;
						return 2;
					}
				}
				$this->queue[] = array(
					'id'          => $this->nextId++,
					'post_id'     => $pid,
					'lang'        => $lang,
					'reason'      => $reason,
					'source_hash' => $sHash,
					'status'      => 'pending',
					'attempts'    => 0,
					'last_error'  => null,
					'created_at'  => $nowStr,
					'updated_at'  => $nowStr,
				);
				return 1;
			}
			if ( false !== strpos( $sql, 'DELETE FROM wp_evot_queue' ) ) {
				$pid = (int) $args[0];
				$cnt = 0;
				foreach ( $this->queue as $k => $r ) {
					if ( (int) $r['post_id'] === $pid && in_array( $r['status'], array( 'pending', 'failed', 'processing' ), true ) ) {
						unset( $this->queue[ $k ] );
						++$cnt;
					}
				}
				$this->queue = array_values( $this->queue );
				return $cnt;
			}
			if ( false !== strpos( $sql, "UPDATE wp_evot_queue SET status = 'done'" ) ) {
				$pid  = (int) ( $args[1] ?? 0 );
				$lang = (string) ( $args[2] ?? '' );
				$cnt  = 0;
				foreach ( $this->queue as &$r ) {
					if ( (int) $r['post_id'] === $pid && $r['lang'] === $lang && in_array( $r['status'], array( 'pending', 'failed', 'processing' ), true ) ) {
						$r['status']     = 'done';
						$r['last_error'] = null;
						++$cnt;
					}
				}
				return $cnt;
			}
			return 0;
		}
	};

	// =========================================================================
	// 1. C4 Options defaults, range clamping, and form checkbox sanitization
	// =========================================================================
	$c4Defs = Options::defaults();
	evot_assert(
		10 === $c4Defs['pipeline_pages']
		&& 4 === $c4Defs['fetch_concurrency']
		&& 8 === $c4Defs['llm_concurrency']
		&& 1 === $c4Defs['multi_lang_requests']
		&& 1 === $c4Defs['prefetch_scheduled']
		&& 45 === $c4Defs['tick_time_budget'],
		'v1.5.0 C4 Options::defaults() exposes exact Mode B pipeline defaults'
	);

	$c4ClampLow = Options::sanitize(
		array(
			'pipeline_pages'    => 0,
			'fetch_concurrency' => -5,
			'llm_concurrency'   => 0,
			'tick_time_budget'  => 3,
		)
	);
	evot_assert(
		1 === $c4ClampLow['pipeline_pages']
		&& 1 === $c4ClampLow['fetch_concurrency']
		&& 1 === $c4ClampLow['llm_concurrency']
		&& 10 === $c4ClampLow['tick_time_budget'],
		'v1.5.0 C4 Options::sanitize() clamps below-min values cleanly'
	);

	$c4ClampHigh = Options::sanitize(
		array(
			'pipeline_pages'    => 999,
			'fetch_concurrency' => 99,
			'llm_concurrency'   => 99,
			'tick_time_budget'  => 999,
		)
	);
	evot_assert(
		30 === $c4ClampHigh['pipeline_pages']
		&& 8 === $c4ClampHigh['fetch_concurrency']
		&& 16 === $c4ClampHigh['llm_concurrency']
		&& 120 === $c4ClampHigh['tick_time_budget'],
		'v1.5.0 C4 Options::sanitize() clamps above-max values cleanly'
	);

	Options::patch( array( 'multi_lang_requests' => 1, 'prefetch_scheduled' => 1 ) );
	$c4Uncheck = Options::sanitize(
		array(
			'_evot_form_submit' => '1',
			'_evot_tab_fields'  => array( 'multi_lang_requests', 'prefetch_scheduled' ),
		)
	);
	evot_assert(
		0 === $c4Uncheck['multi_lang_requests'] && 0 === $c4Uncheck['prefetch_scheduled'],
		'v1.5.0 C4 unchecking multi_lang_requests & prefetch_scheduled in Admin Tab 5 saves 0'
	);
	Options::patch( array( 'multi_lang_requests' => 1, 'prefetch_scheduled' => 1 ) );

	// =========================================================================
	// 2. LlmClient::buildRequest() & parseResponse() across providers + SSRF guard
	// =========================================================================
	$reqDs = LlmClient::buildRequest(
		'StaticSys',
		'UserBody',
		array( 'llm_preset' => 'deepseek', 'llm_model' => 'deepseek-flash', 'llm_api_key' => 'evot-mock-k1' )
	);
	evot_assert(
		true === $reqDs['ok']
		&& 'openai' === $reqDs['preset']
		&& 'https://api.deepseek.com/v1/chat/completions' === $reqDs['url']
		&& 'Bearer evot-mock-k1' === ( $reqDs['headers']['Authorization'] ?? '' ),
		'v1.5.0 buildRequest() builds OpenAI/DeepSeek request cleanly'
	);
	$reqGem = LlmClient::buildRequest(
		'StaticSys',
		'UserBody',
		array( 'llm_preset' => 'gemini', 'llm_model' => 'gemini-3.6-flash', 'llm_api_key' => 'evot-mock-g1' )
	);
	$gemBody = json_decode( (string) $reqGem['body'], true );
	evot_assert(
		true === $reqGem['ok']
		&& 'gemini' === $reqGem['preset']
		&& 'evot-mock-g1' === ( $reqGem['headers']['x-goog-api-key'] ?? '' )
		&& 0 === (int) ( $gemBody['generationConfig']['thinkingConfig']['thinkingBudget'] ?? -1 ),
		'v1.5.0 buildRequest() builds Gemini request with thinkingBudget=0'
	);
	$reqAnt = LlmClient::buildRequest(
		'StaticSys',
		'UserBody',
		array( 'llm_preset' => 'anthropic', 'llm_model' => 'claude-sonnet-4-5', 'llm_api_key' => 'evot-mock-a1' )
	);
	evot_assert(
		true === $reqAnt['ok']
		&& 'anthropic' === $reqAnt['preset']
		&& 'https://api.anthropic.com/v1/messages' === $reqAnt['url'],
		'v1.5.0 buildRequest() builds Anthropic request cleanly'
	);
	$reqSsrf = LlmClient::buildRequest(
		'StaticSys',
		'UserBody',
		array( 'llm_preset' => 'custom', 'llm_base_url' => 'http://127.0.0.1:8080/v1', 'llm_api_key' => 'evot-mock-s1' )
	);
	evot_assert( false === $reqSsrf['ok'] && ! empty( $reqSsrf['no_retry'] ), 'v1.5.0 buildRequest() blocks SSRF/non-HTTPS base URLs with no_retry' );

	$pDs  = LlmClient::parseResponse( 'openai', 200, (string) wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => '{"1":"Hola"}' ) ) ), 'usage' => array( 'prompt_tokens' => 120, 'completion_tokens' => 30, 'prompt_cache_hit_tokens' => 90 ) ) ) );
	$pGem = LlmClient::parseResponse( 'gemini', 200, (string) wp_json_encode( array( 'candidates' => array( array( 'content' => array( 'parts' => array( array( 'text' => '{"1":"Bonjour"}' ) ) ) ) ), 'usageMetadata' => array( 'promptTokenCount' => 100, 'candidatesTokenCount' => 20, 'cachedContentTokenCount' => 80 ) ) ) );
	$pAnt = LlmClient::parseResponse( 'anthropic', 200, (string) wp_json_encode( array( 'content' => array( array( 'type' => 'text', 'text' => '{"1":"Hallo"}' ) ), 'usage' => array( 'input_tokens' => 110, 'output_tokens' => 25, 'cache_read_input_tokens' => 70 ) ) ) );
	evot_assert(
		true === $pDs['ok'] && 90 === (int) $pDs['usage']['cached_tokens']
		&& true === $pGem['ok'] && 80 === (int) $pGem['usage']['cached_tokens']
		&& true === $pAnt['ok'] && 70 === (int) $pAnt['usage']['cached_tokens'],
		'v1.5.0 parseResponse() extracts content and cached token telemetry for DeepSeek/OpenAI, Gemini, and Anthropic'
	);

	// =========================================================================
	// 3. Character-budget chunking & static system prompt (prefix caching)
	// =========================================================================
	$bigSegs = array();
	for ( $i = 1; $i <= 50; $i++ ) {
		$bigSegs[] = array( 'seg_hash' => sha1( 'seg-' . $i ), 'ctx' => 'body', 'source' => str_repeat( 'A', 200 ) . ' ' . $i );
	}
	$chunks1 = LlmClient::chunkItems( $bigSegs, 1 );
	$chunks5 = LlmClient::chunkItems( $bigSegs, 5 );
	evot_assert(
		count( $chunks1 ) >= 2 && count( $chunks1[0] ) <= 40 && count( $chunks5 ) > count( $chunks1 ),
		'v1.5.0 chunkItems() splits by char/segment budget (~6000c / 40 segs) and shrinks budget for multi-lang'
	);

	$shortSegs = array();
	for ( $i = 1; $i <= 45; $i++ ) {
		$shortSegs[] = array( 'seg_hash' => sha1( 'tiny-' . $i ), 'ctx' => 'body', 'source' => 'Word ' . $i );
	}
	$chunksCap = LlmClient::chunkItems( $shortSegs, 1 );
	evot_assert( 2 === count( $chunksCap ) && 40 === count( $chunksCap[0] ) && 5 === count( $chunksCap[1] ), 'v1.5.0 chunkItems() enforces 40-segment ceiling even for tiny segments' );

	// =========================================================================
	// 4. Mocked WpOrg\Requests\Requests::request_multiple: concurrency cap,
	//    identical static system prompt, page context in user msg, 429/5xx halving
	// =========================================================================
	Options::patch(
		array(
			'target_langs' => array( 'es', 'fr', 'de' ),
			'llm_preset'   => 'deepseek',
			'llm_base_url' => 'https://api.deepseek.com/v1',
			'llm_model'    => 'deepseek-flash',
			'llm_api_key'  => 'evot-v150-test-key',
		)
	);
	LlmClient::setTransport( null ); // Exercise real WpOrg\Requests\Requests::request_multiple path!

	$rmWaveSizes = array();
	$rmSysPrompts = array();
	$rmUserPrompts = array();
	$rmFollowRedirects = array();

	\WpOrg\Requests\Requests::$calls   = array();
	\WpOrg\Requests\Requests::$handler = static function ( array $requests ) use ( &$rmWaveSizes, &$rmSysPrompts, &$rmUserPrompts, &$rmFollowRedirects ): array {
		$rmWaveSizes[] = count( $requests );
		$out           = array();
		foreach ( $requests as $k => $r ) {
			$rmFollowRedirects[] = $r['options']['follow_redirects'] ?? null;
			$dec                 = json_decode( (string) ( $r['data'] ?? '' ), true );
			$rmSysPrompts[]      = (string) ( $dec['messages'][0]['content'] ?? '' );
			$rmUserPrompts[]     = (string) ( $dec['messages'][1]['content'] ?? '' );
			$out[ $k ]           = new \WpOrg\Requests\Response(
				200,
				(string) wp_json_encode(
					array(
						'choices' => array( array( 'message' => array( 'content' => '{"1":"Traducido OK"}' ) ) ),
						'usage'   => array( 'prompt_tokens' => 50, 'completion_tokens' => 10, 'prompt_cache_hit_tokens' => 40 ),
					)
				)
			);
		}
		return $out;
	};

	$capUnits = array();
	for ( $u = 1; $u <= 10; $u++ ) {
		$capUnits[] = array(
			'langs'   => array( 'es' ),
			'items'   => array( array( 'seg_hash' => sha1( 'Cap ' . $u ), 'ctx' => 'body', 'source' => 'Capacity check item ' . $u ) ),
			'summary' => 'Page Title ' . $u . ' (https://example.com/p' . $u . '/)',
		);
	}
	$capRun = LlmClient::translateUnits( $capUnits, array(), array( 'concurrency' => 3 ) );
	evot_assert(
		array( 3, 3, 3 ) === $rmWaveSizes && 10 === (int) $capRun['stats']['requests'],
		'v1.5.0 request_multiple enforces concurrency cap=3 across 10 units (waves 3,3,3 + final single)'
	);
	evot_assert(
		count( array_unique( $rmSysPrompts ) ) === 1
		&& false === strpos( $rmSysPrompts[0], 'Page Title' )
		&& false !== strpos( $rmUserPrompts[0], 'Page Context: Page Title 1' ),
		'v1.5.0 static system prompt is byte-identical across chunks while Page Context lives in user message'
	);
	evot_assert(
		! in_array( true, $rmFollowRedirects, true ),
		'v1.5.0 request_multiple strictly disables HTTP redirect following (SSRF protection)'
	);

	// Adaptive concurrency: start at 8, wave 1 hits 429 -> halves to 4; wave 2 hits 503 -> halves to 2; all 10 succeed!
	$adaptWaves = array();
	$adaptCallN = 0;
	\WpOrg\Requests\Requests::$handler = static function ( array $requests ) use ( &$adaptWaves, &$adaptCallN ): array {
		++$adaptCallN;
		$adaptWaves[] = count( $requests );
		$out          = array();
		$idx          = 0;
		foreach ( $requests as $k => $r ) {
			if ( 1 === $adaptCallN && $idx < 2 ) {
				$out[ $k ] = new \WpOrg\Requests\Response( 429, '{"error":{"message":"Rate limit exceeded"}}' );
			} elseif ( 2 === $adaptCallN && 2 === $idx ) {
				$out[ $k ] = new \WpOrg\Requests\Response( 503, '{"error":{"message":"Service temporarily overloaded"}}' );
			} else {
				$out[ $k ] = new \WpOrg\Requests\Response(
					200,
					(string) wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => '{"1":"Listo"}' ) ) ) ) )
				);
			}
			++$idx;
		}
		return $out;
	};
	$adaptRun = LlmClient::translateUnits( $capUnits, array(), array( 'concurrency' => 8 ) );
	$allAdaptOk = true;
	foreach ( $adaptRun['units'] as $au ) {
		if ( empty( $au['ok'] ) ) {
			$allAdaptOk = false;
		}
	}
	evot_assert(
		$allAdaptOk
		&& array( 8, 4 ) === array_slice( $adaptWaves, 0, 2 )
		&& 2 === (int) $adaptRun['stats']['concurrency']
		&& 2 === (int) $adaptRun['stats']['throttled'],
		'v1.5.0 adaptive concurrency halves 8 -> 4 on HTTP 429 and 4 -> 2 on HTTP 503 and retries cleanly'
	);
	\WpOrg\Requests\Requests::$handler = null;

	// =========================================================================
	// 5. Multi-language parsing, language-major transpose, targeted per-lang repair, TM hints
	// =========================================================================
	$mlCalls = array();
	$mlQueue = array(
		// Pass 1: es & de valid, fr has broken <b1> tag on item 1 -> repair ONLY fr item 1!
		array(
			'code' => 200,
			'body' => (string) wp_json_encode(
				array(
					'choices' => array(
						array(
							'message' => array(
								'content' => wp_json_encode(
									array(
										'1' => array(
											'es' => 'Hecho con <b1>madera maciza</b1> certificada.',
											'fr' => 'Fait avec <b1>bois massif certifié.',
											'de' => 'Gefertigt aus <b1>Massivholz</b1> zertifiziert.',
										),
										'2' => array(
											'es' => 'Solicitar presupuesto',
											'fr' => 'Demander un devis',
											'de' => 'Angebot anfordern',
										),
									)
								),
							),
						),
					),
				)
			),
		),
		// Repair Pass (single failing lang fr -> flat {"1": "..."}!)
		array(
			'code' => 200,
			'body' => (string) wp_json_encode(
				array(
					'choices' => array(
						array(
							'message' => array(
								'content' => wp_json_encode( array( '1' => 'Fait avec <b1>bois massif</b1> certifié.' ) ),
							),
						),
					),
				)
			),
		),
	);
	LlmClient::setTransport(
		static function ( array $reqs ) use ( &$mlCalls, &$mlQueue ): array {
			$out = array();
			foreach ( $reqs as $i => $r ) {
				$mlCalls[] = json_decode( (string) $r['body'], true );
				$out[ $i ] = array_shift( $mlQueue ) ?: array( 'code' => 500, 'body' => '', 'error' => '' );
			}
			return $out;
		}
	);
	$hBlock = sha1( 'Crafted with <b1>solid timber</b1> certified.' );
	$hBtn   = sha1( 'Request Quote' );
	$mlRun  = LlmClient::translateUnits(
		array(
			array(
				'langs'   => array( 'es', 'fr', 'de' ),
				'summary' => 'MultiLang Page',
				'items'   => array(
					array(
						'seg_hash' => $hBlock,
						'ctx'      => 'block',
						'source'   => 'Crafted with <b1>solid timber</b1> certified.',
						'hints'    => array(
							'es' => array( 'src' => 'Crafted with <b1>solid oak</b1> certified.', 'dst' => 'Hecho con <b1>roble macizo</b1> certificado.', 'score' => 0.91 ),
						),
					),
					array(
						'seg_hash' => $hBtn,
						'ctx'      => 'body',
						'source'   => 'Request Quote',
					),
				),
			),
		),
		array(),
		array( 'concurrency' => 4 )
	);
	$u0 = $mlRun['units'][0];
	evot_assert(
		true === $u0['ok']
		&& 2 === count( $mlCalls )
		&& 'Fait avec <b1>bois massif</b1> certifié.' === ( $u0['translations']['fr'][ $hBlock ] ?? '' )
		&& 1 === (int) $u0['repaired']['fr']
		&& 0 === (int) $u0['repaired']['es']
		&& false !== strpos( (string) ( $mlCalls[0]['messages'][1]['content'] ?? '' ), '"ref":' )
		&& false !== strpos( (string) ( $mlCalls[1]['messages'][1]['content'] ?? '' ), 'Target language code: fr' ),
		'v1.5.0 multi-lang unit translates 3 langs in 1 call, passes TM ref hints, and repairs ONLY failing fr item'
	);

	// Language-major response `{"es":{"1":".."},"fr":{"1":".."}}` is accepted via transpose.
	LlmClient::setTransport(
		static function ( array $reqs ): array {
			return array(
				array(
					'code' => 200,
					'body' => (string) wp_json_encode(
						array(
							'choices' => array(
								array(
									'message' => array(
										'content' => wp_json_encode(
											array(
												'es' => array( '1' => 'Hola mundo' ),
												'fr' => array( '1' => 'Bonjour monde' ),
											)
										),
									),
								),
							),
						)
					),
				),
			);
		}
	);
	$hLm   = sha1( 'Hello world' );
	$lmRun = LlmClient::translateUnits(
		array(
			array(
				'langs' => array( 'es', 'fr' ),
				'items' => array( array( 'seg_hash' => $hLm, 'ctx' => 'body', 'source' => 'Hello world' ) ),
			),
		)
	);
	evot_assert(
		'Hola mundo' === ( $lmRun['units'][0]['translations']['es'][ $hLm ] ?? '' )
		&& 'Bonjour monde' === ( $lmRun['units'][0]['translations']['fr'][ $hLm ] ?? '' ),
		'v1.5.0 multi-lang parser gracefully transposes language-major JSON objects'
	);

	// Permanently broken <b1> tag in one language of a multi-lang unit is rejected for that lang while sibling lang persists,
	// AND piggybacked `side` GET prefetch runs in the same wave as LLM POST.
	$sideWaveSeen = false;
	LlmClient::setTransport(
		static function ( array $reqs ) use ( &$sideWaveSeen ): array {
			$hasPost = false;
			$hasGet  = false;
			$out     = array();
			foreach ( $reqs as $i => $r ) {
				if ( 'GET' === strtoupper( (string) ( $r['type'] ?? 'POST' ) ) ) {
					$hasGet    = true;
					$out[ $i ] = array( 'code' => 200, 'body' => '<html><body>Prefetched</body></html>', 'error' => '' );
				} else {
					$hasPost   = true;
					$out[ $i ] = array(
						'code' => 200,
						'body' => (string) wp_json_encode(
							array(
								'choices' => array(
									array(
										'message' => array(
											'content' => wp_json_encode(
												array(
													'1' => array(
														'es' => 'Hecho con <b1>madera</b1>.',
														'fr' => 'Fait avec <b1>bois cassé.',
													),
												)
											),
										),
									),
								),
							)
						),
					);
				}
			}
			if ( $hasPost && $hasGet ) {
				$sideWaveSeen = true;
			}
			return $out;
		}
	);
	$hRej   = sha1( 'Made with <b1>wood</b1>.' );
	$rejRun = LlmClient::translateUnits(
		array(
			array(
				'langs' => array( 'es', 'fr' ),
				'items' => array( array( 'seg_hash' => $hRej, 'ctx' => 'block', 'source' => 'Made with <b1>wood</b1>.' ) ),
			),
		),
		array(),
		array(
			'concurrency' => 2,
			'side'        => array( 'pf:99' => array( 'url' => 'https://example.com/next/', 'headers' => array(), 'type' => 'GET', 'timeout' => 15 ) ),
		)
	);
	evot_assert(
		'Hecho con <b1>madera</b1>.' === ( $rejRun['units'][0]['translations']['es'][ $hRej ] ?? '' )
		&& ! isset( $rejRun['units'][0]['translations']['fr'][ $hRej ] )
		&& 1 === (int) $rejRun['units'][0]['rejected']['fr']
		&& $sideWaveSeen
		&& 200 === (int) ( $rejRun['side']['pf:99']['code'] ?? 0 ),
		'v1.5.0 multi-lang rejects broken <b1> per language without dropping sibling lang and piggybacks side GET prefetch in same wave'
	);

	// =========================================================================
	// 6. Pipeline: cross-page dedupe, TM autofill, once-per-lang compile, cache purge
	// =========================================================================
	$GLOBALS['wpdb'] = $engDb;
	$engDb->queue    = array();
	$engDb->segments = array();
	$engDb->tm       = array();
	$engDb->postsMap = array();
	$GLOBALS['_evot_mock_transients'] = array();
	Options::patch(
		array(
			'target_langs'        => array( 'es', 'fr' ),
			'pipeline_pages'      => 10,
			'fetch_concurrency'   => 4,
			'llm_concurrency'     => 4,
			'multi_lang_requests' => 1,
			'tick_time_budget'    => 45,
			'llm_api_key'         => 'evot-v150-pipe-key',
		)
	);
	BundleStore::flushCompiledSnapshots( '', true );

	// Seed 3 published pages sharing identical header/footer + 1 TM-fillable segment + 1 unique segment each.
	$pageHtmls = array(
		5101 => '<!doctype html><html><body><header><p>Shared Site Header Navigation</p></header><h1>Modular Sofa Alpha</h1><p>Delivery in 15 days for model M308</p><footer><p>Shared Copyright Notice</p></footer></body></html>',
		5102 => '<!doctype html><html><body><header><p>Shared Site Header Navigation</p></header><h1>Modular Sofa Beta</h1><p>Delivery in 15 days for model M308</p><footer><p>Shared Copyright Notice</p></footer></body></html>',
		5103 => '<!doctype html><html><body><header><p>Shared Site Header Navigation</p></header><h1>Modular Sofa Gamma</h1><p>Delivery in 15 days for model M308</p><footer><p>Shared Copyright Notice</p></footer></body></html>',
	);

	// Make TM autofill work whether running with our stub OR with the real v150-memory TranslationMemory!
	if ( property_exists( TranslationMemory::class, 'stubFillMap' ) ) {
		TranslationMemory::$stubFillMap = array(
			'es' => array( 'Delivery in 15 days for model M308' => 'Entrega en 15 días para el modelo M308' ),
			'fr' => array( 'Delivery in 15 days for model M308' => 'Livraison en 15 jours pour le modèle M308' ),
		);
	} else {
		// Real TranslationMemory loaded (post-merge): seed skeleton donors via BundleStore::saveSegments()!
		BundleStore::saveSegments(
			'es',
			array( array( 'ctx' => 'body', 'source' => 'Delivery in 10 days for model M205', 'translated' => 'Entrega en 10 días para el modelo M205' ) ),
			5000,
			2,
			true,
			false
		);
		BundleStore::saveSegments(
			'fr',
			array( array( 'ctx' => 'body', 'source' => 'Delivery in 10 days for model M205', 'translated' => 'Livraison en 10 jours pour le modèle M205' ) ),
			5000,
			2,
			true,
			false
		);
	}

	foreach ( $pageHtmls as $pid => $html ) {
		$GLOBALS['_evot_mock_post_objects'][ $pid ] = (object) array( 'ID' => $pid, 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Page ' . $pid );
		$engDb->postsMap[ $pid ]                    = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Page ' . $pid );
		QueueWorker::enqueuePost( $pid, array( 'es', 'fr' ), 'publish' );
	}

	// Route GET fetches (for both C6 buildFetchRequest and legacy wp_remote_get) & LLM POSTs cleanly.
	$pipeLlmCalls   = 0;
	$pipeLlmSources = array();
	LlmClient::setTransport(
		static function ( array $reqs ) use ( $pageHtmls, &$pipeLlmCalls, &$pipeLlmSources ): array {
			$out = array();
			foreach ( $reqs as $i => $r ) {
				if ( 'GET' === strtoupper( (string) ( $r['type'] ?? 'POST' ) ) ) {
					$matchedHtml = reset( $pageHtmls );
					foreach ( $pageHtmls as $pid => $h ) {
						if ( false !== strpos( (string) $r['url'], (string) $pid ) ) {
							$matchedHtml = $h;
							break;
						}
					}
					$out[ $i ] = array( 'code' => 200, 'body' => $matchedHtml, 'error' => '' );
					continue;
				}
				++$pipeLlmCalls;
				$dec = json_decode( (string) $r['body'], true );
				$usr = (string) ( $dec['messages'][1]['content'] ?? '' );
				$pos = strpos( $usr, "Segments to localize (JSON):\n" );
				$arr = false !== $pos ? json_decode( substr( $usr, $pos + strlen( "Segments to localize (JSON):\n" ) ), true ) : array();
				$ans = array();
				foreach ( (array) $arr as $seg ) {
					$pipeLlmSources[]       = (string) $seg['text'];
					$ans[ (string) $seg['id'] ] = array(
						'es' => 'ES_' . (string) $seg['text'],
						'fr' => 'FR_' . (string) $seg['text'],
					);
				}
				$out[ $i ] = array(
					'code'  => 200,
					'body'  => (string) wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => wp_json_encode( $ans ) ) ) ) ) ),
					'error' => '',
				);
			}
			return $out;
		}
	);
	// When C6 buildFetchRequest is not yet merged, DomExtractor::extractBundle calls wp_remote_get (returns $_evot_mock_http_body).
	// Use page-agnostic body fallback only if C6 is absent; for full multi-page differentiation when C6 is absent,
	// we still verify shared dedupe across 3 identical-header pages via $_evot_mock_http_body.
	$GLOBALS['_evot_mock_http_body'] = $pageHtmls[5101];
	WPSEO_Sitemaps_Cache::$calls     = array();

	$pipeRes = Pipeline::run( array( 'max_pages' => 10, 'llm_concurrency' => 4, 'multi_lang' => true ) );
	evot_assert(
		true === $pipeRes['ok']
		&& 6 === (int) $pipeRes['processed']
		&& 0 === (int) $pipeRes['remaining_jobs'],
		'v1.5.0 Pipeline processes all 3 pages x 2 langs (6 jobs) to done'
	);
	evot_assert(
		1 === $pipeLlmCalls,
		'v1.5.0 Pipeline translates 3 pages x 2 langs in exactly 1 multi-lang deduplicated LLM request (instead of 6)'
	);
	evot_assert(
		(int) $pipeRes['stats']['tm_filled'] >= 2
		&& ! in_array( 'Delivery in 15 days for model M308', $pipeLlmSources, true ),
		'v1.5.0 Pipeline runs TranslationMemory::autofillMulti first and skips sending TM-filled segments to LLM'
	);
	evot_assert(
		(int) $pipeRes['stats']['deduped_segments'] >= 4
		&& 1 === count( array_keys( $pipeLlmSources, 'Shared Site Header Navigation', true ) ),
		'v1.5.0 Pipeline deduplicates shared header/footer segments across pages (sent to LLM once, not 3x)'
	);
	evot_assert(
		2 === (int) $pipeRes['stats']['snapshots_compiled'],
		'v1.5.0 Pipeline compiles global.php snapshot exactly once per language (2 compiles for 6 jobs)'
	);
	evot_assert(
		100.0 === BundleStore::getCoverage( 'es', 5101 )
		&& 100.0 === BundleStore::getCoverage( 'fr', 5103 )
		&& in_array( 'invalidate_post:5101', WPSEO_Sitemaps_Cache::$calls, true ),
		'v1.5.0 Pipeline updates coverage to 100% and purges cache per page'
	);

	// 6b. Finding #1 (TM defensive integrity check + exact lang need filter) & Finding #2 (per-post post_id attribution).
	$engDb->queue    = array();
	$engDb->segments = array();
	$engDb->tm       = array();
	BundleStore::flushCompiledSnapshots( '', true );
	Options::patch( array( 'target_langs' => array( 'es', 'fr' ), 'multi_lang_requests' => 1 ) );

	// Two scheduled posts (so local HTML is distinct regardless of whether C6 is merged yet) to verify per-post post_id attribution.
	$attrPostA = (object) array(
		'ID'           => 5151,
		'post_status'  => 'future',
		'post_type'    => 'post',
		'post_title'   => 'Attribution Alpha',
		'post_content' => '<p>Unique alpha prose for first post.</p><p>Crafted with <strong>walnut frame</strong> today.</p><p>Delivery in 15 days for model M308</p>',
	);
	$attrPostB = (object) array(
		'ID'           => 5152,
		'post_status'  => 'future',
		'post_type'    => 'post',
		'post_title'   => 'Attribution Beta',
		'post_content' => '<p>Unique beta prose for second post.</p>',
	);
	$GLOBALS['_evot_mock_post_objects'][5151] = $attrPostA;
	$GLOBALS['_evot_mock_post_objects'][5152] = $attrPostB;
	$engDb->postsMap[5151]                    = array( 'post_status' => 'future', 'post_type' => 'post', 'post_title' => 'Attribution Alpha' );
	$engDb->postsMap[5152]                    = array( 'post_status' => 'future', 'post_type' => 'post', 'post_title' => 'Attribution Beta' );
	// Pre-translate the M308 line ONLY in `es` (so `es` does NOT need it, while `fr` DOES need it).
	BundleStore::saveSegments(
		'es',
		array( array( 'ctx' => 'body', 'source' => 'Delivery in 15 days for model M308', 'translated' => 'Entrega manual bloqueada M308' ) ),
		5151,
		2,
		true,
		true
	);
	if ( property_exists( TranslationMemory::class, 'stubFillMap' ) ) {
		TranslationMemory::$stubFillMap = array(
			'es' => array(
				'Delivery in 15 days for model M308'            => 'Entrega en 15 días para el modelo M308', // es is already clean -> MUST NOT be re-saved or counted!
				'Crafted with <b1>walnut frame</b1> today.'     => 'Hecho con <b1>marco de nogal hoy.',      // broken <b1> tag -> MUST be rejected defensively!
			),
			'fr' => array(
				'Delivery in 15 days for model M308'            => 'Livraison en 15 jours pour le modèle M308',
				'Crafted with <b1>walnut frame</b1> today.'     => 'Fait avec <b1>cadre en noyer aujourd hui.', // broken <b1> tag -> rejected!
			),
		);
	} else {
		// Real TranslationMemory: seed skeleton donor for `fr` & `es` so `es` would match if not filtered!
		BundleStore::saveSegments(
			'es',
			array( array( 'ctx' => 'body', 'source' => 'Delivery in 10 days for model M205', 'translated' => 'Entrega en 10 días para el modelo M205' ) ),
			5000,
			2,
			true,
			false
		);
		BundleStore::saveSegments(
			'fr',
			array( array( 'ctx' => 'body', 'source' => 'Delivery in 10 days for model M205', 'translated' => 'Livraison en 10 jours pour le modèle M205' ) ),
			5000,
			2,
			true,
			false
		);
	}
	QueueWorker::enqueuePost( 5151, array( 'es', 'fr' ), 'scheduled_prefetch' );
	QueueWorker::enqueuePost( 5152, array( 'es', 'fr' ), 'scheduled_prefetch' );

	$attrLlmSeen = array();
	LlmClient::setTransport(
		static function ( array $reqs ) use ( &$attrLlmSeen ): array {
			$out = array();
			foreach ( $reqs as $i => $r ) {
				$dec = json_decode( (string) $r['body'], true );
				$usr = (string) ( $dec['messages'][1]['content'] ?? '' );
				$pos = strpos( $usr, "Segments to localize (JSON):\n" );
				$arr = false !== $pos ? json_decode( substr( $usr, $pos + strlen( "Segments to localize (JSON):\n" ) ), true ) : array();
				$isMulti = false !== strpos( $usr, 'Target languages' );
				$ans = array();
				foreach ( (array) $arr as $seg ) {
					$txt = (string) $seg['text'];
					$attrLlmSeen[] = $txt;
					if ( $isMulti ) {
						$ans[ (string) $seg['id'] ] = array( 'es' => 'ES_' . $txt, 'fr' => 'FR_' . $txt );
					} elseif ( false !== strpos( $usr, 'Target language code: fr' ) ) {
						$ans[ (string) $seg['id'] ] = 'FR_' . $txt;
					} else {
						$ans[ (string) $seg['id'] ] = 'ES_' . $txt;
					}
				}
				$out[ $i ] = array(
					'code'  => 200,
					'body'  => (string) wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => wp_json_encode( $ans ) ) ) ) ) ),
					'error' => '',
				);
			}
			return $out;
		}
	);
	$attrRes = Pipeline::run( array( 'max_pages' => 5, 'llm_concurrency' => 4, 'multi_lang' => true ) );
	$pidForAlpha = 0;
	$pidForBeta  = 0;
	$hAlpha      = BundleStore::hash( 'Unique alpha prose for first post.' );
	$hBeta       = BundleStore::hash( 'Unique beta prose for second post.' );
	foreach ( $engDb->segments as $sRow ) {
		if ( 'es' === $sRow['lang'] && $hAlpha === $sRow['seg_hash'] ) {
			$pidForAlpha = (int) $sRow['post_id'];
		}
		if ( 'es' === $sRow['lang'] && $hBeta === $sRow['seg_hash'] ) {
			$pidForBeta = (int) $sRow['post_id'];
		}
	}
	evot_assert(
		4 === (int) $attrRes['processed']
		&& 1 === (int) $attrRes['stats']['tm_filled']
		&& in_array( 'Crafted with <b1>walnut frame</b1> today.', $attrLlmSeen, true ),
		'v1.5.0 Finding #1: TM fills only count/save needed (lang,hash) pairs (tm_filled=1 for fr only) and reject broken <b1> fills defensively'
	);
	evot_assert(
		5151 === $pidForAlpha && 5152 === $pidForBeta && 2 === (int) $attrRes['stats']['snapshots_compiled'],
		'v1.5.0 Finding #2: Pipeline attributes saved segments to each segment\'s true post_id while still compiling global.php once per lang'
	);
	if ( property_exists( TranslationMemory::class, 'stubFillMap' ) ) {
		TranslationMemory::$stubFillMap = array();
	}

	// 6c. Finding #3 (GET redirection honored 0..2 + final URL returned; POST/safe_check strictly follow_redirects=false)
	//     and Finding #5 (429 backoff sleep respects tick deadline).
	LlmClient::setTransport( null );
	$redirCaptured = array();
	\WpOrg\Requests\Requests::$handler = static function ( array $requests ) use ( &$redirCaptured ): array {
		$out = array();
		foreach ( $requests as $k => $r ) {
			$redirCaptured[] = array(
				'type'             => $r['type'],
				'follow_redirects' => $r['options']['follow_redirects'] ?? null,
				'redirects'        => $r['options']['redirects'] ?? null,
			);
			$finalUrl  = ( 'GET' === $r['type'] && ! empty( $r['options']['follow_redirects'] ) ) ? 'https://www.example.com/canonical/' : $r['url'];
			$out[ $k ] = new \WpOrg\Requests\Response( 200, '<html><body>OK</body></html>', $finalUrl );
		}
		return $out;
	};
	$rawGetRes = LlmClient::sendRaw(
		array(
			'loop' => array( 'url' => 'http://127.0.0.1/page/', 'headers' => array(), 'type' => 'GET', 'redirection' => 0 ),
			'pub'  => array( 'url' => 'https://example.com/page', 'headers' => array(), 'type' => 'GET', 'redirection' => 5 ),
			'llm'  => array( 'url' => 'https://api.deepseek.com/v1/chat/completions', 'headers' => array(), 'type' => 'POST', 'body' => '{}', 'redirection' => 2, 'safe_check' => true ),
		),
		4
	);
	\WpOrg\Requests\Requests::$handler = null;
	evot_assert(
		false === $redirCaptured[0]['follow_redirects'] && 0 === $redirCaptured[0]['redirects']
		&& true === $redirCaptured[1]['follow_redirects'] && 2 === $redirCaptured[1]['redirects']
		&& 'https://www.example.com/canonical/' === ( $rawGetRes['pub']['url'] ?? '' )
		&& false === $redirCaptured[2]['follow_redirects'] && 0 === $redirCaptured[2]['redirects'],
		'v1.5.0 Finding #3: sendRaw honors GET redirection (capped 0..2), returns final redirected URL, and locks POST/safe_check to 0 redirects'
	);

	// Finding #5: when 429 occurs right as deadline is reached, backoffSleep does NOT sleep past deadline.
	$deadClock = 2000.0;
	$GLOBALS['_evot_skip_retry_sleep'] = false; // Actually test real sleep is skipped when deadline already expired!
	LlmClient::setTransport(
		static function ( array $reqs ) use ( &$deadClock ): array {
			$deadClock += 5.0; // Jump past deadline!
			return array( array( 'code' => 429, 'body' => '{"error":{"message":"Rate limited"}}', 'error' => '' ) );
		}
	);
	$tStart5 = microtime( true );
	$deadRes = LlmClient::dispatchMany(
		array( 'u1' => array( 'sys' => 'S', 'user' => 'U' ) ),
		array(),
		array(
			'concurrency' => 2,
			'deadline'    => 2003.0,
			'clock'       => static function () use ( &$deadClock ): float {
				return $deadClock;
			},
		)
	);
	$tElapsed5 = microtime( true ) - $tStart5;
	$GLOBALS['_evot_skip_retry_sleep'] = true;
	evot_assert(
		$tElapsed5 < 0.4 && true === (bool) $deadRes['stats']['budget_stopped'] && 1 === (int) $deadRes['stats']['throttled'],
		'v1.5.0 Finding #5: 429 backoff sleep is skipped when tick deadline is already reached'
	);

	// =========================================================================
	// 7. Time-budget stop: partial persistence (zero wasted tokens, zero burned attempts)
	//    vs unbounded WP-CLI mode
	// =========================================================================
	$engDb->queue    = array();
	$engDb->segments = array();
	BundleStore::flushCompiledSnapshots( '', true );
	Options::patch( array( 'target_langs' => array( 'es' ), 'multi_lang_requests' => 1, 'tick_time_budget' => 10 ) );

	// 45 segments -> 2 chunks (40 + 5). Letter-only unique words (no digits!) so real TranslationMemory
	// never skeleton-autofills paragraphs 41..45 on the resume tick!
	$budWords = array(
		'alpha', 'bravo', 'charlie', 'delta', 'echo', 'foxtrot', 'golf', 'hotel', 'india', 'juliet',
		'kilo', 'lima', 'mike', 'november', 'oscar', 'papa', 'quebec', 'romeo', 'sierra', 'tango',
		'uniform', 'victor', 'whiskey', 'xray', 'yankee', 'zulu', 'amber', 'basalt', 'cedar', 'drift',
		'ember', 'flint', 'granite', 'harbor', 'ivory', 'jasper', 'kelp', 'linen', 'marble', 'nickel',
		'olive', 'pebble', 'quartz', 'redwood', 'slate',
	);
	$budLines = array();
	foreach ( $budWords as $bw ) {
		$budLines[] = '<p>Budget verification paragraph featuring ' . $bw . ' fabric weave details.</p>';
	}
	$budHtml                                = '<!doctype html><html><body>' . implode( '', $budLines ) . '</body></html>';
	$GLOBALS['_evot_mock_http_body']        = $budHtml;
	$GLOBALS['_evot_mock_post_objects'][5201] = (object) array( 'ID' => 5201, 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Budget Page' );
	$engDb->postsMap[5201]                  = array( 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Budget Page' );
	QueueWorker::enqueuePost( 5201, array( 'es' ), 'publish' );

	$fakeClock   = 1000.0;
	$budLlmCalls = 0;
	LlmClient::setTransport(
		static function ( array $reqs ) use ( &$fakeClock, &$budLlmCalls, $budHtml ): array {
			$out = array();
			foreach ( $reqs as $i => $r ) {
				if ( 'GET' === strtoupper( (string) ( $r['type'] ?? 'POST' ) ) ) {
					$out[ $i ] = array( 'code' => 200, 'body' => $budHtml, 'error' => '' );
					continue;
				}
				++$budLlmCalls;
				$fakeClock += 12.0; // Exceed 10s tick_time_budget right after wave 1 completes!
				$dec = json_decode( (string) $r['body'], true );
				$usr = (string) ( $dec['messages'][1]['content'] ?? '' );
				$pos = strpos( $usr, "Segments to localize (JSON):\n" );
				$arr = false !== $pos ? json_decode( substr( $usr, $pos + strlen( "Segments to localize (JSON):\n" ) ), true ) : array();
				$ans = array();
				foreach ( (array) $arr as $seg ) {
					$ans[ (string) $seg['id'] ] = 'ES_B_' . (string) $seg['text'];
				}
				$out[ $i ] = array(
					'code'  => 200,
					'body'  => (string) wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => wp_json_encode( $ans ) ) ) ) ) ),
					'error' => '',
				);
			}
			return $out;
		}
	);
	$budRes = Pipeline::run(
		array(
			'max_pages'       => 5,
			'llm_concurrency' => 1,
			'time_budget'     => 10,
			'unbounded'       => false,
			'clock'           => static function () use ( &$fakeClock ): float {
				return $fakeClock;
			},
		)
	);
	evot_assert(
		true === $budRes['ok']
		&& true === (bool) $budRes['stats']['budget_stopped']
		&& 1 === $budLlmCalls
		&& 'pending' === $engDb->queue[0]['status']
		&& 0 === (int) $engDb->queue[0]['attempts']
		&& 40 === (int) ( $budRes['details'][0]['saved'] ?? 0 )
		&& BundleStore::getCoverage( 'es', 5201 ) > 85.0,
		'v1.5.0 tick_time_budget stops before wave 2, persists chunk 1 (40 segs), and releases row back to pending with 0 burned attempts'
	);

	// Next tick (unbounded WP-CLI mode) finishes ONLY the remaining 5 dirty segments without re-translating chunk 1!
	$budLlmCalls = 0;
	$unbRes      = Pipeline::run(
		array(
			'max_pages'       => 5,
			'llm_concurrency' => 1,
			'time_budget'     => 10,
			'unbounded'       => true,
			'clock'           => static function () use ( &$fakeClock ): float {
				return $fakeClock;
			},
		)
	);
	evot_assert(
		true === $unbRes['ok']
		&& 1 === (int) $unbRes['processed']
		&& 1 === $budLlmCalls
		&& 5 === (int) ( $unbRes['details'][0]['saved'] ?? 0 )
		&& 'done' === $engDb->queue[0]['status']
		&& 100.0 === BundleStore::getCoverage( 'es', 5201 ),
		'v1.5.0 unbounded WP-CLI mode resumes cleanly and translates only the remaining 5 segments to reach 100%'
	);

	// =========================================================================
	// 8. C5 Scheduled pre-translation (`future` vs `draft` vs `publish`)
	// =========================================================================
	$engDb->queue    = array();
	$engDb->segments = array();
	BundleStore::flushCompiledSnapshots( '', true );
	Options::patch(
		array(
			'target_langs'         => array( 'es' ),
			'auto_translate_posts' => 1,
			'auto_translate_types' => array( 'post', 'page' ),
			'prefetch_scheduled'   => 1,
		)
	);

	// 8a. Drafts MUST NOT be pre-translated.
	$draftPost = (object) array(
		'ID'           => 5301,
		'post_status'  => 'draft',
		'post_type'    => 'post',
		'post_title'   => 'Secret Draft Post',
		'post_content' => '<p>Draft body text that must never be queued.</p>',
	);
	$engDb->postsMap[5301] = array( 'post_status' => 'draft', 'post_type' => 'post', 'post_title' => 'Secret Draft Post' );
	QueueWorker::onTransitionPostStatus( 'draft', 'new', $draftPost );
	QueueWorker::onSavePost( 5301, $draftPost, false );
	evot_assert( empty( $engDb->queue ), 'v1.5.0 C5 draft posts are NEVER enqueued for pre-translation' );

	// 8b. Scheduled (`future`) post enqueues with reason='scheduled_prefetch', does NOT touch coverage.php or _evot_content_hash.
	$futurePost = (object) array(
		'ID'           => 5302,
		'post_status'  => 'future',
		'post_type'    => 'post',
		'post_title'   => 'Scheduled Launch Announcement',
		'post_content' => '<p>Upcoming factory collection launches next week.</p>',
	);
	$GLOBALS['_evot_mock_post_objects'][5302] = $futurePost;
	$engDb->postsMap[5302]                    = array( 'post_status' => 'future', 'post_type' => 'post', 'post_title' => 'Scheduled Launch Announcement' );
	QueueWorker::onTransitionPostStatus( 'future', 'draft', $futurePost );
	QueueWorker::onSavePost( 5302, $futurePost, true ); // Same-request save_post deduplicates via _evot_prefetch_hash.
	evot_assert(
		1 === count( $engDb->queue )
		&& 5302 === (int) $engDb->queue[0]['post_id']
		&& 'scheduled_prefetch' === $engDb->queue[0]['reason']
		&& '' === (string) get_post_meta( 5302, '_evot_content_hash', true )
		&& 0.0 === BundleStore::getCoverage( 'es', 5302 ),
		'v1.5.0 C5 future post enqueues with reason=scheduled_prefetch without writing coverage or _evot_content_hash'
	);

	// 8c. getPendingSummary() includes scheduled_prefetch (NEVER purged as ghost), while a stray draft row IS purged as ghost.
	$engDb->queue[] = array(
		'id' => 999, 'post_id' => 5301, 'lang' => 'es', 'reason' => 'publish', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-09 01:00:00',
	);
	$pendC5 = QueueWorker::getPendingSummary( 20 );
	evot_assert(
		1 === (int) $pendC5['pending_posts']
		&& 5302 === (int) ( $pendC5['items'][0]['post_id'] ?? 0 )
		&& 'scheduled_prefetch' === (string) ( $pendC5['items'][0]['reason'] ?? '' )
		&& 1 === count( $engDb->queue ),
		'v1.5.0 C5 getPendingSummary() retains future scheduled_prefetch (never purged) and purges draft ghost row'
	);

	// 8d. Lowest priority: published post runs BEFORE older scheduled_prefetch post when processTick(1) runs!
	$livePost = (object) array(
		'ID'           => 5303,
		'post_status'  => 'publish',
		'post_type'    => 'post',
		'post_title'   => 'Live Urgent Post',
		'post_content' => '<p>Live urgent article body.</p>',
	);
	$GLOBALS['_evot_mock_post_objects'][5303] = $livePost;
	$engDb->postsMap[5303]                    = array( 'post_status' => 'publish', 'post_type' => 'post', 'post_title' => 'Live Urgent Post' );
	$engDb->queue[0]['updated_at']            = '2026-12-09 00:01:00'; // Older timestamp for scheduled_prefetch!
	$engDb->queue[]                           = array(
		'id' => 1001, 'post_id' => 5303, 'lang' => 'es', 'reason' => 'publish', 'status' => 'pending', 'attempts' => 0, 'updated_at' => '2026-12-09 01:00:00',
	);
	$liveHtml                        = '<!doctype html><html><body><h1>Live Urgent Post</h1><p>Live urgent article body.</p></body></html>';
	$GLOBALS['_evot_mock_http_body'] = $liveHtml;
	$c5GetCalls                      = 0;
	LlmClient::setTransport(
		static function ( array $reqs ) use ( $liveHtml, &$c5GetCalls ): array {
			$out = array();
			foreach ( $reqs as $i => $r ) {
				if ( 'GET' === strtoupper( (string) ( $r['type'] ?? 'POST' ) ) ) {
					++$c5GetCalls;
					$out[ $i ] = array( 'code' => 200, 'body' => $liveHtml, 'error' => '' );
					continue;
				}
				$dec = json_decode( (string) $r['body'], true );
				$usr = (string) ( $dec['messages'][1]['content'] ?? '' );
				$pos = strpos( $usr, "Segments to localize (JSON):\n" );
				$arr = false !== $pos ? json_decode( substr( $usr, $pos + strlen( "Segments to localize (JSON):\n" ) ), true ) : array();
				$ans = array();
				foreach ( (array) $arr as $seg ) {
					$ans[ (string) $seg['id'] ] = 'ES_' . (string) $seg['text'];
				}
				$out[ $i ] = array(
					'code'  => 200,
					'body'  => (string) wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => wp_json_encode( $ans ) ) ) ) ) ),
					'error' => '',
				);
			}
			return $out;
		}
	);
	$prioC5 = QueueWorker::processTick( 1 );
	evot_assert(
		1 === (int) $prioC5['processed']
		&& 5303 === (int) ( $prioC5['details'][0]['post_id'] ?? 0 )
		&& 'pending' === $engDb->queue[0]['status'],
		'v1.5.0 C5 published post takes priority over older scheduled_prefetch post'
	);

	// 8e. Next tick processes scheduled_prefetch using locally rendered HTML (0 HTTP GETs) and write_coverage=false!
	$c5GetCalls = 0;
	$GLOBALS['_evot_mock_get_count'] = 0;
	$futTick = QueueWorker::processTick( 2 );
	$esMap5302 = BundleStore::loadRenderMap( 'es', 5302 );
	evot_assert(
		1 === (int) $futTick['processed']
		&& 'done' === $engDb->queue[0]['status']
		&& 0 === $c5GetCalls
		&& 0 === (int) $GLOBALS['_evot_mock_get_count']
		&& 0.0 === BundleStore::getCoverage( 'es', 5302 )
		&& isset( $esMap5302[ BundleStore::hash( 'Upcoming factory collection launches next week.' ) ] ),
		'v1.5.0 C5 Mode B translates scheduled_prefetch via local HTML (0 HTTP GETs), persists to global.php, and keeps write_coverage=false'
	);

	// 8f. On publish (`future -> publish`), bypass partial local coverage recalc and enqueue full-page publish fetch (v1.5.1 P0-1).
	$futurePost->post_status                  = 'publish';
	$engDb->postsMap[5302]['post_status']     = 'publish';
	QueueWorker::onTransitionPostStatus( 'publish', 'future', $futurePost );
	evot_assert(
		0.0 === BundleStore::getCoverage( 'es', 5302 )
		&& 'publish' === (string) ( $engDb->queue[0]['reason'] ?? '' )
		&& 'pending' === (string) ( $engDb->queue[0]['status'] ?? '' )
		&& '' === (string) get_post_meta( 5302, '_evot_prefetch_hash', true )
		&& '' !== (string) get_post_meta( 5302, '_evot_content_hash', true ),
		'v1.5.1 P0-1 C5 future -> publish bypasses partial local coverage, enqueues reason=publish, and keeps coverage=0.0 until full-page fetch'
	);
	$c5PubTick = QueueWorker::processTick( 2 );
	evot_assert(
		1 === (int) $c5PubTick['processed']
		&& 'done' === $engDb->queue[0]['status']
		&& 100.0 === BundleStore::getCoverage( 'es', 5302 ),
		'v1.5.1 P0-1 C5 full-page tick after future -> publish writes real 100% coverage and marks row done'
	);

	// 8g. Moving a future post back to draft purges its pending scheduled_prefetch row.
	$futureUnpub = (object) array(
		'ID'           => 5304,
		'post_status'  => 'future',
		'post_type'    => 'post',
		'post_title'   => 'Cancelled Scheduled Post',
		'post_content' => '<p>Cancelled future announcement.</p>',
	);
	$engDb->postsMap[5304] = array( 'post_status' => 'future', 'post_type' => 'post', 'post_title' => 'Cancelled Scheduled Post' );
	QueueWorker::onTransitionPostStatus( 'future', 'draft', $futureUnpub );
	evot_assert( 1 === QueueWorker::countPendingPosts( true ), 'v1.5.0 C5 countPendingPosts includes active future scheduled_prefetch post' );
	$futureUnpub->post_status              = 'draft';
	$engDb->postsMap[5304]['post_status']  = 'draft';
	QueueWorker::onTransitionPostStatus( 'draft', 'future', $futureUnpub );
	evot_assert( 0 === QueueWorker::countPendingPosts( true ), 'v1.5.0 C5 moving future post back to draft purges scheduled_prefetch row' );

	// =========================================================================
	// 9. QueueWorker::cronTick() + Cli::translate() + evolution-translate.php wiring
	// =========================================================================
	if ( property_exists( TranslationMemory::class, 'backfillCalls' ) ) {
		$bfBefore = TranslationMemory::$backfillCalls;
		QueueWorker::cronTick();
		evot_assert( TranslationMemory::$backfillCalls > $bfBefore, 'v1.5.0 QueueWorker::cronTick() invokes TranslationMemory::backfill()' );
	} else {
		QueueWorker::cronTick();
		evot_assert( true, 'v1.5.0 QueueWorker::cronTick() delegates cleanly with real TranslationMemory' );
	}

	// Verify Cli::translate runs cleanly with --pages and --concurrency flags.
	\WP_CLI::$logs = array();
	$cliObj        = new Cli();
	$cliObj->translate( array(), array( 'pages' => '5', 'concurrency' => '4' ) );
	$cliHasSuccess = false;
	foreach ( \WP_CLI::$logs as $cl ) {
		if ( 'success' === $cl['type'] ) {
			$cliHasSuccess = true;
		}
	}
	evot_assert( $cliHasSuccess && method_exists( Cli::class, 'translate' ), 'v1.5.0 wp evot translate CLI command executes Pipeline cleanly' );

	// Verify evolution-translate.php requires all three new v1.5.0 classes.
	$mainBootSrc = (string) file_get_contents( EVOT_DIR . 'evolution-translate.php' );
	evot_assert(
		false !== strpos( $mainBootSrc, "includes/TranslationMemory.php" )
		&& false !== strpos( $mainBootSrc, "includes/Pipeline.php" )
		&& false !== strpos( $mainBootSrc, "includes/WorkPackages.php" ),
		'v1.5.0 evolution-translate.php requires TranslationMemory, Pipeline, and WorkPackages'
	);

	// Restore globals cleanly so subsequent test files see pristine state.
	LlmClient::setTransport( null );
	if ( class_exists( '\WpOrg\Requests\Requests' ) && property_exists( '\WpOrg\Requests\Requests', 'handler' ) ) {
		\WpOrg\Requests\Requests::$handler = null;
	}
	$GLOBALS['_evot_mock_options']      = $engSavedOpts;
	$GLOBALS['_evot_mock_post_meta']    = $engSavedMeta;
	$GLOBALS['_evot_mock_post_objects'] = $engSavedPostObjs;
	$GLOBALS['_evot_mock_transients']   = $engSavedTransients;
	$GLOBALS['_evot_mock_http_body']    = $engSavedHttpBody;
	$GLOBALS['_evot_mock_http_calls']   = $engSavedHttpCalls;
	$GLOBALS['_evot_mock_http_queue']   = $engSavedHttpQueue;
	unset( $GLOBALS['_evot_mock_get_count'] );
	if ( null === $engSavedSkipSleep ) {
		unset( $GLOBALS['_evot_skip_retry_sleep'] );
	} else {
		$GLOBALS['_evot_skip_retry_sleep'] = $engSavedSkipSleep;
	}
	if ( null === $engSavedWpdb ) {
		unset( $GLOBALS['wpdb'] );
	} else {
		$GLOBALS['wpdb'] = $engSavedWpdb;
	}
	Options::flushRuntimeCache();
}
