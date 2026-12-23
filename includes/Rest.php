<?php
/**
 * Full-featured REST API (`/wp-json/evolutiontranslate/v1/*`) for:
 *  - Antigravity / Claude Code / Cursor zero-API-cost remote site takeover (`X-EvolutionTranslate-Key`)
 *  - WP Admin V3 Three-Column Translation Studio, Media/PDF Overrides, Queue & Settings management (`X-WP-Nonce`)
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class Rest {

	const NS                 = 'evolutiontranslate/v1';
	const RATE_LIMIT_MAX     = 15;
	const RATE_LIMIT_WINDOW  = 600; // 10 minutes.
	const RATE_LIMIT_LOCKOUT = 900; // 15 minutes.

	/**
	 * Register REST API routes and no-store security headers.
	 */
	public static function boot(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'registerRoutes' ) );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'addSecurityHeaders' ), 10, 3 );
	}

	/**
	 * Attach strict non-cacheable security headers to every EvolutionTranslate REST response
	 * so reverse proxies / CDNs never cache authenticated payloads or masked settings.
	 *
	 * @param \WP_HTTP_Response|\WP_REST_Response $result  Response object.
	 * @param \WP_REST_Server                     $server  REST server instance.
	 * @param \WP_REST_Request                    $request Request object.
	 * @return \WP_HTTP_Response|\WP_REST_Response
	 */
	public static function addSecurityHeaders( $result, $server, $request ) {
		if ( is_object( $request ) && method_exists( $request, 'get_route' ) && is_object( $result ) && method_exists( $result, 'header' ) ) {
			$route = (string) $request->get_route();
			if ( 0 === strpos( $route, '/' . self::NS ) ) {
				$result->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private' );
				$result->header( 'X-Content-Type-Options', 'nosniff' );
				$result->header( 'X-Robots-Tag', 'noindex, nofollow' );
			}
		}
		return $result;
	}

	/**
	 * Resolve client IP strictly: uses `REMOTE_ADDR` by default; trusts `CF-Connecting-IP` ONLY when
	 * explicitly enabled via `trust_cloudflare_ip` option (or `evot_trust_cloudflare_proxy` filter) alongside `CF-Ray`.
	 */
	public static function clientIp(): string {
		$remote  = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : '';
		$trustCf = (bool) Options::get( 'trust_cloudflare_ip', 0 );
		if ( function_exists( 'apply_filters' ) ) {
			$trustCf = (bool) apply_filters( 'evot_trust_cloudflare_proxy', $trustCf, $remote );
		}
		if ( $trustCf && ! empty( $_SERVER['HTTP_CF_RAY'] ) && ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			$cfIp = trim( (string) $_SERVER['HTTP_CF_CONNECTING_IP'] );
			if ( false !== filter_var( $cfIp, FILTER_VALIDATE_IP ) ) {
				return $cfIp;
			}
		}
		return false !== filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '0.0.0.0';
	}

	/**
	 * Strictly parse boolean REST query/JSON parameters (`"false"`, `"0"`, `"no"`, `"off"` -> `false`).
	 *
	 * @param mixed $val     Raw query or JSON value.
	 * @param bool  $default Fallback when null/empty/unrecognized.
	 */
	private static function parseBoolArg( $val, bool $default = false ): bool {
		if ( null === $val ) {
			return $default;
		}
		if ( is_bool( $val ) ) {
			return $val;
		}
		if ( is_int( $val ) || is_float( $val ) ) {
			return 0 != $val;
		}
		$s = strtolower( trim( (string) $val ) );
		if ( '' === $s ) {
			return $default;
		}
		if ( in_array( $s, array( '0', 'false', 'no', 'off', 'n' ), true ) ) {
			return false;
		}
		if ( in_array( $s, array( '1', 'true', 'yes', 'on', 'y' ), true ) ) {
			return true;
		}
		return $default;
	}

	/**
	 * Permission callback: allow logged-in `manage_options` admins OR hardened `X-EvolutionTranslate-Key` header
	 * (enforces remote toggle, optional IP/CIDR allowlist, brute-force 429 rate limiting, and `hash_equals`).
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public static function checkAuth( \WP_REST_Request $request ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		if ( ! Options::get( 'remote_api_enabled', 1 ) ) {
			return new \WP_Error(
				'evot_remote_disabled',
				'Remote X-EvolutionTranslate-Key takeover is disabled in plugin security settings.',
				array( 'status' => 403 )
			);
		}

		$ip        = self::clientIp();
		$allowlist = (string) Options::get( 'remote_api_ip_allowlist', '' );
		if ( '' !== trim( $allowlist ) && ! Options::ipMatchesAllowlist( $ip, $allowlist ) ) {
			return new \WP_Error(
				'evot_ip_forbidden',
				'Client IP is not permitted by EvolutionTranslate remote API allowlist.',
				array( 'status' => 403 )
			);
		}

		$rlKey  = 'evot_rl_' . substr( sha1( $ip ), 0, 16 );
		$rlData = function_exists( 'get_transient' ) ? get_transient( $rlKey ) : false;
		$now    = time();
		if ( is_array( $rlData ) && ! empty( $rlData['locked_until'] ) && (int) $rlData['locked_until'] > $now ) {
			$retryAfter = max( 1, (int) $rlData['locked_until'] - $now );
			return new \WP_Error(
				'evot_rate_limited',
				'Too many failed authentication attempts. Please retry later.',
				array(
					'status'      => 429,
					'retry_after' => $retryAfter,
				)
			);
		}

		$provided = trim( (string) $request->get_header( 'X-EvolutionTranslate-Key' ) );
		if ( '' === $provided ) {
			$auth = trim( (string) $request->get_header( 'Authorization' ) );
			if ( 0 === stripos( $auth, 'Bearer ' ) ) {
				$provided = trim( substr( $auth, 7 ) );
			}
		}

		$expected = (string) Options::get( 'api_key', '' );
		if ( '' !== $expected && strlen( $expected ) >= 32 && '' !== $provided && hash_equals( $expected, $provided ) ) {
			if ( is_array( $rlData ) && function_exists( 'delete_transient' ) ) {
				delete_transient( $rlKey );
			}
			return true;
		}

		// Record failed attempt in transient sliding window to stop brute-force probing.
		if ( function_exists( 'set_transient' ) ) {
			$fails = ( is_array( $rlData ) && (int) ( $rlData['window_start'] ?? 0 ) > ( $now - self::RATE_LIMIT_WINDOW ) )
				? ( (int) ( $rlData['fails'] ?? 0 ) + 1 )
				: 1;
			$windowStart = ( is_array( $rlData ) && $fails > 1 ) ? (int) ( $rlData['window_start'] ?? $now ) : $now;
			$lockedUntil = ( $fails >= self::RATE_LIMIT_MAX ) ? ( $now + self::RATE_LIMIT_LOCKOUT ) : 0;
			set_transient(
				$rlKey,
				array(
					'fails'        => $fails,
					'window_start' => $windowStart,
					'locked_until' => $lockedUntil,
				),
				max( self::RATE_LIMIT_WINDOW, self::RATE_LIMIT_LOCKOUT )
			);
		}

		return new \WP_Error(
			'evot_forbidden',
			'Missing or invalid X-EvolutionTranslate-Key header (or admin capability).',
			array( 'status' => 403 )
		);
	}

	/**
	 * Register all 29 REST endpoints.
	 */
	public static function registerRoutes(): void {
		$auth = array( __CLASS__, 'checkAuth' );

		register_rest_route(
			self::NS,
			'/status',
			array(
				'methods'             => 'GET',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'getStatus' ),
			)
		);

		register_rest_route(
			self::NS,
			'/settings',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $auth,
					'callback'            => array( __CLASS__, 'getSettings' ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $auth,
					'callback'            => array( __CLASS__, 'updateSettings' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/rollback',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postRollback' ),
			)
		);

		register_rest_route(
			self::NS,
			'/pages',
			array(
				'methods'             => 'GET',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'getPages' ),
			)
		);

		register_rest_route(
			self::NS,
			'/batches',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'getBatches' ),
			)
		);

		register_rest_route(
			self::NS,
			'/recheck',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postRecheck' ),
			)
		);

		register_rest_route(
			self::NS,
			'/inspector',
			array(
				'methods'             => 'GET',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'getInspector' ),
			)
		);

		register_rest_route(
			self::NS,
			'/push',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postPush' ),
			)
		);

		register_rest_route(
			self::NS,
			'/media',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postMediaOverrides' ),
			)
		);

		register_rest_route(
			self::NS,
			'/queue',
			array(
				'methods'             => 'GET',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'getQueue' ),
			)
		);

		register_rest_route(
			self::NS,
			'/queue/pending',
			array(
				'methods'             => 'GET',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'getQueuePending' ),
			)
		);

		register_rest_route(
			self::NS,
			'/notify/test',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postNotifyTest' ),
			)
		);

		register_rest_route(
			self::NS,
			'/queue/enqueue',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postQueueEnqueue' ),
			)
		);

		register_rest_route(
			self::NS,
			'/queue/run',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postQueueRun' ),
			)
		);

		register_rest_route(
			self::NS,
			'/queue/retranslate',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postQueueRetranslate' ),
			)
		);

		register_rest_route(
			self::NS,
			'/llm/preview',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postLlmPreview' ),
			)
		);

		register_rest_route(
			self::NS,
			'/snapshots/compile',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postCompileSnapshots' ),
			)
		);

		register_rest_route(
			self::NS,
			'/snapshots/rebuild',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postRebuildSnapshots' ),
			)
		);

		register_rest_route(
			self::NS,
			'/audit/run',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postAuditRun' ),
			)
		);

		register_rest_route(
			self::NS,
			'/audit/status',
			array(
				'methods'             => 'GET',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'getAuditStatus' ),
			)
		);

		register_rest_route(
			self::NS,
			'/audit/tick',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postAuditTick' ),
			)
		);

		register_rest_route(
			self::NS,
			'/audit/ignore-attr',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postAuditIgnoreAttr' ),
			)
		);

		register_rest_route(
			self::NS,
			'/import-trp',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $auth,
					'callback'            => array( __CLASS__, 'getImportTrpPreview' ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $auth,
					'callback'            => array( __CLASS__, 'postImportTrp' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/test-llm',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postTestLlm' ),
			)
		);

		register_rest_route(
			self::NS,
			'/profile/detect',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postDetectProfile' ),
			)
		);

		// v1.5.3 archive translation channel (term taxonomy & CPT archives).
		register_rest_route(
			self::NS,
			'/archives',
			array(
				'methods'             => 'GET',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'getArchives' ),
			)
		);

		register_rest_route(
			self::NS,
			'/archives/scan',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postArchivesScan' ),
			)
		);

		register_rest_route(
			self::NS,
			'/archives/work',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'getArchivesWork' ),
			)
		);

		register_rest_route(
			self::NS,
			'/archives/submit',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postArchivesSubmit' ),
			)
		);

		// v1.5.0 compact Mode A protocol (same 5-layer auth as every other route).
		register_rest_route(
			self::NS,
			'/work',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $auth,
					'callback'            => array( __CLASS__, 'getWork' ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $auth,
					'callback'            => array( __CLASS__, 'getWork' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/work/submit',
			array(
				'methods'             => 'POST',
				'permission_callback' => $auth,
				'callback'            => array( __CLASS__, 'postWorkSubmit' ),
			)
		);
	}

	/**
	 * Ensure the v1.5.0 WorkPackages class is loaded (bootstrap normally require_once's it).
	 */
	private static function loadWorkPackages(): void {
		if ( ! class_exists( __NAMESPACE__ . '\\WorkPackages' ) ) {
			require_once __DIR__ . '/WorkPackages.php';
		}
	}

	/**
	 * 6c) GET|POST `/work`: Claim a compact site-wide package of dirty items (deduped across queued pages and languages,
	 * short ids, TM autofill first, rules once, 10-minute lease so parallel agents get disjoint items) (v1.5.0).
	 */
	public static function getWork( \WP_REST_Request $request ): \WP_REST_Response {
		self::loadWorkPackages();
		$json   = (array) $request->get_json_params();
		$getArg = static function ( string $key, $default = null ) use ( $request, $json ) {
			if ( array_key_exists( $key, $json ) ) {
				return $json[ $key ];
			}
			$p = $request->get_param( $key );
			return null !== $p ? $p : $default;
		};
		$res    = WorkPackages::claim( WorkPackages::parseClaimArgs( $getArg ) );
		$status = ( empty( $res['ok'] ) && 'evot_work_busy' === (string) ( $res['code'] ?? '' ) ) ? 503 : 200;
		$resp   = new \WP_REST_Response( $res, $status );
		if ( 503 === $status && method_exists( $resp, 'header' ) ) {
			$resp->header( 'Retry-After', '2' );
		}
		return $resp;
	}

	/**
	 * 6d) POST `/work/submit`: `{"pkg":"..","t":{"<id>":{"<lang>":".."}}}` — server resolves source/ctx via the lease,
	 * validates integrity per item, saves status=2, recomputes coverage from `_evot_seg_index` (v1.5.0).
	 */
	public static function postWorkSubmit( \WP_REST_Request $request ): \WP_REST_Response {
		self::loadWorkPackages();
		$res    = WorkPackages::submit( (array) $request->get_json_params() );
		$status = (int) $res['status'];
		$resp   = new \WP_REST_Response( $res['body'], $status );
		if ( 503 === $status && method_exists( $resp, 'header' ) ) {
			$resp->header( 'Retry-After', '2' );
		}
		return $resp;
	}

	/**
	 * 1) GET `/status`: Telemetry, coverage, 95% gate summary, and sister plugin status.
	 */
	public static function getStatus(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'ok'              => true,
				'version'         => EVOT_VERSION,
				'enabled'         => (bool) Options::get( 'enabled', 1 ),
				'source_lang'     => Router::sourceLang(),
				'target_langs'    => Options::targetLangs(),
				'indexation_gate' => (int) Options::get( 'indexation_gate_pct', 95 ),
				'llm_configured'  => LlmClient::isConfigured(),
				'evolution_cache' => CacheBridge::isEvolutionCacheActive(),
				'notify_mode'     => (string) Options::get( 'notify_mode', 'daily' ),
				'pending_posts'   => QueueWorker::countPendingPosts(),
				'upgrade_audit'   => class_exists( __NAMESPACE__ . '\\UpgradeAuditor' ) ? UpgradeAuditor::getSummary() : array(),
				'stats'           => BundleStore::stats(),
			),
			200
		);
	}

	/**
	 * 2) GET `/settings`: Return sanitized settings with secrets masked.
	 */
	public static function getSettings(): \WP_REST_Response {
		$s = Options::all();
		if ( ! empty( $s['llm_api_key'] ) ) {
			$s['llm_api_key'] = 'sk-••••••••' . substr( (string) $s['llm_api_key'], -4 );
		}
		if ( ! empty( $s['api_key'] ) ) {
			$s['api_key_masked'] = substr( (string) $s['api_key'], 0, 10 ) . '••••••••' . substr( (string) $s['api_key'], -4 );
		}
		unset( $s['api_key'] );
		return new \WP_REST_Response( array( 'ok' => true, 'settings' => $s ), 200 );
	}

	/**
	 * 3) POST `/settings`: Atomically patch plugin settings (supports `rotate_api_key=1`).
	 */
	public static function updateSettings( \WP_REST_Request $request ): \WP_REST_Response {
		$params = (array) $request->get_json_params();
		if ( empty( $params ) ) {
			$params = (array) $request->get_body_params();
		}
		if ( ! empty( $params['rotate_api_key'] ) ) {
			$newKey = Options::rotateKey();
			return new \WP_REST_Response( array( 'ok' => true, 'rotated' => true, 'api_key' => $newKey ), 200 );
		}
		$updated = Options::patch( $params );
		unset( $updated['api_key'], $updated['llm_api_key'] );
		return new \WP_REST_Response( array( 'ok' => true, 'settings' => $updated ), 200 );
	}

	/**
	 * 4) POST `/rollback`: Restore previous settings snapshot.
	 */
	public static function postRollback(): \WP_REST_Response {
		$restored = Options::rollback();
		if ( null === $restored ) {
			return new \WP_REST_Response( array( 'ok' => false, 'error' => 'No snapshot available to roll back.' ), 404 );
		}
		unset( $restored['api_key'], $restored['llm_api_key'] );
		return new \WP_REST_Response( array( 'ok' => true, 'settings' => $restored ), 200 );
	}

	/**
	 * 5) GET `/pages`: List published pages/posts with per-language coverage & 95% gate status.
	 */
	public static function getPages( \WP_REST_Request $request ): \WP_REST_Response {
		$type   = sanitize_key( (string) $request->get_param( 'post_type' ) );
		$search = sanitize_text_field( (string) $request->get_param( 'search' ) );
		$limit  = max( 1, min( 100, (int) ( $request->get_param( 'limit' ) ?: 40 ) ) );
		$page   = max( 1, (int) ( $request->get_param( 'page' ) ?: 1 ) );

		$pubTypes = get_post_types( array( 'public' => true ), 'names' );
		unset( $pubTypes['attachment'] );
		$queryTypes = ( '' !== $type && isset( $pubTypes[ $type ] ) ) ? array( $type ) : array_values( $pubTypes );

		$q = new \WP_Query(
			array(
				'post_type'      => $queryTypes,
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'paged'          => $page,
				's'              => $search,
				'orderby'        => array(
					'post_type' => 'ASC',
					'modified'  => 'DESC',
				),
			)
		);

		$targets = Options::targetLangs();
		$gate    = (int) Options::get( 'indexation_gate_pct', 95 );
		$items   = array();

		foreach ( $q->posts as $p ) {
			$pid   = (int) $p->ID;
			$perm  = (string) get_permalink( $pid );
			$lInfo = array();
			foreach ( $targets as $lc ) {
				$pct          = BundleStore::getCoverage( $lc, $pid );
				$lInfo[ $lc ] = array(
					'coverage_pct' => $pct,
					'indexable'    => ( $gate <= 0 || $pct >= (float) $gate ),
					'url'          => Router::urlForLang( $perm, $lc ),
				);
			}
			$items[] = array(
				'post_id'   => $pid,
				'post_type' => $p->post_type,
				'title'     => '' !== $p->post_title ? $p->post_title : '(Untitled #' . $pid . ')',
				'url'       => $perm,
				'path'      => (string) parse_url( $perm, PHP_URL_PATH ),
				'modified'  => $p->post_modified,
				'languages' => $lInfo,
			);
		}

		return new \WP_REST_Response(
			array(
				'ok'          => true,
				'total'       => (int) $q->found_posts,
				'total_pages' => (int) $q->max_num_pages,
				'page'        => $page,
				'gate_pct'    => $gate,
				'items'       => $items,
			),
			200
		);
	}

	/**
	 * 6) GET / POST `/batches`: Pull structured page semantic bundles for bulk translation.
	 *
	 * v1.4.4 read-only & anti-deadlock guarantees:
	 *  - `recheck` defaults to `0` (strictly read-only; NEVER overwrites `coverage.php` unless `recheck=1` is passed).
	 *  - Supports caller-supplied `raw_html` / `source_html` (via POST JSON or param) when `post_id > 0` to bypass slow loopback fetches.
	 *  - Single-post queries (`post_id > 0`) default `only_dirty` to `0` when omitted so stuck/failed pages are always inspectable.
	 *  - Always exposes `failed_posts` and explicit `reason` (`fetch_failed` | `no_dirty`) when `bundles` is empty.
	 *  - Clarifies `limit` semantics (`bundle_limit`: max page bundles returned, 1..20, NOT segment count).
	 */
	public static function getBatches( \WP_REST_Request $request ): \WP_REST_Response {
		$json      = (array) $request->get_json_params();
		$getArg    = static function ( string $key, $default = null ) use ( $request, $json ) {
			if ( array_key_exists( $key, $json ) ) {
				return $json[ $key ];
			}
			$p = $request->get_param( $key );
			return null !== $p ? $p : $default;
		};

		$langReq    = sanitize_key( (string) $getArg( 'lang', '' ) );
		$postIdReq  = (int) $getArg( 'post_id', 0 );
		$rawPostIds = $getArg( 'post_ids', null );
		$limit      = max( 1, min( 20, (int) ( $getArg( 'limit', 5 ) ?: 5 ) ) );
		$rawOnlyD   = $getArg( 'only_dirty', null );
		// Single-post or explicit post_ids queries default to `only_dirty = false` when omitted so stuck/failed pages stay inspectable.
		$explicitIds = array();
		if ( null !== $rawPostIds && '' !== $rawPostIds ) {
			$idParts = is_array( $rawPostIds )
				? $rawPostIds
				: preg_split( '/[\s,]+/', (string) $rawPostIds, -1, PREG_SPLIT_NO_EMPTY );
			foreach ( (array) $idParts as $candId ) {
				$cid = (int) $candId;
				if ( $cid > 0 && ! in_array( $cid, $explicitIds, true ) ) {
					$explicitIds[] = $cid;
					if ( count( $explicitIds ) >= 50 ) {
						break;
					}
				}
			}
		}
		$hasExplicit = ( $postIdReq > 0 || ! empty( $explicitIds ) );
		$onlyDirty   = ( null === $rawOnlyD )
			? ( ! $hasExplicit )
			: self::parseBoolArg( $rawOnlyD, ! $hasExplicit );
		$recheck     = self::parseBoolArg( $getArg( 'recheck', 0 ), false );
		$includeJs   = self::parseBoolArg( $getArg( 'include_js', 0 ), false );
		$queueFirst  = self::parseBoolArg( $getArg( 'queue_first', 0 ), false );
		$pageNum     = max( 1, (int) ( $getArg( 'page', 1 ) ?: 1 ) );
		$rawOffset   = $getArg( 'offset', null );
		$rawHtmlIn   = (string) ( $getArg( 'raw_html', '' ) ?: $getArg( 'source_html', '' ) );
		$isAllLang   = ( '' === $langReq || 'all' === $langReq );

		$targets = ( ! $isAllLang && in_array( $langReq, Options::targetLangs(), true ) )
			? array( $langReq )
			: Options::targetLangs();

		$totalPosts = 0;
		$offset     = 0;
		if ( $postIdReq > 0 ) {
			$postIds    = array( $postIdReq );
			$totalPosts = 1;
		} elseif ( ! empty( $explicitIds ) ) {
			$totalPosts = count( $explicitIds );
			$offset     = ( null !== $rawOffset && '' !== (string) $rawOffset )
				? max( 0, (int) $rawOffset )
				: ( ( $pageNum - 1 ) * $limit );
			$postIds    = array_slice( $explicitIds, $offset );
		} else {
			$pubTypes = function_exists( 'get_post_types' ) ? get_post_types( array( 'public' => true ), 'names' ) : array( 'page' => 'page', 'post' => 'post' );
			unset( $pubTypes['attachment'] );

			$rawPt      = $getArg( 'post_type', '' );
			$queryTypes = array_values( $pubTypes );
			if ( ! empty( $rawPt ) ) {
				$ptParts = is_array( $rawPt )
					? $rawPt
					: preg_split( '/[\s,]+/', (string) $rawPt, -1, PREG_SPLIT_NO_EMPTY );
				$picked  = array();
				foreach ( (array) $ptParts as $pt ) {
					$k = sanitize_key( (string) $pt );
					if ( '' !== $k && isset( $pubTypes[ $k ] ) && ! in_array( $k, $picked, true ) ) {
						$picked[] = $k;
					}
				}
				if ( ! empty( $picked ) ) {
					$queryTypes = $picked;
				}
			}

			$allPostIds = function_exists( 'get_posts' )
				? array_map(
					'intval',
					(array) get_posts(
						array(
							'post_type'      => $queryTypes,
							'post_status'    => 'publish',
							'posts_per_page' => -1,
							'fields'         => 'ids',
							'no_found_rows'  => true,
							'orderby'        => 'ID',
							'order'          => 'ASC',
						)
					)
				)
				: array();

			if ( $queueFirst && ! empty( $allPostIds ) ) {
				$pendingSum = QueueWorker::getPendingSummary( 500 );
				$prioSet    = array();
				foreach ( (array) ( $pendingSum['items'] ?? array() ) as $pi ) {
					$ppid = (int) ( $pi['post_id'] ?? 0 );
					if ( $ppid > 0 ) {
						$prioSet[ $ppid ] = true;
					}
				}
				if ( ! empty( $prioSet ) ) {
					$inQ    = array();
					$notInQ = array();
					foreach ( $allPostIds as $apid ) {
						if ( isset( $prioSet[ $apid ] ) ) {
							$inQ[] = $apid;
						} else {
							$notInQ[] = $apid;
						}
					}
					$allPostIds = array_merge( $inQ, $notInQ );
				}
			}

			$totalPosts = count( $allPostIds );
			$scanWindow = max( 60, $limit * 4 );
			$offset     = ( null !== $rawOffset && '' !== (string) $rawOffset )
				? max( 0, (int) $rawOffset )
				: ( ( $pageNum - 1 ) * $limit );
			$postIds    = array_slice( $allPostIds, $offset, $scanWindow );
		}

		$bundles      = array();
		$failedPosts  = array();
		$clearedQueue = false;
		$scannedPosts = 0;
		$queueReasons = self::loadActiveQueueReasons( $postIds, $targets );
		foreach ( $postIds as $pid ) {
			++$scannedPosts;
			$pid     = (int) $pid;
			$useHtml = ( $postIdReq > 0 && $pid === $postIdReq ) ? $rawHtmlIn : '';
			$b       = DomExtractor::extractBundle( $pid, '', $targets, $useHtml, $recheck, '' !== $useHtml ? array( 'store_index' => true ) : array() );
			$fetchOk = ! empty( $b['fetch_ok'] );

			if ( ! $fetchOk ) {
				$failedPosts[] = array(
					'post_id'         => $pid,
					'fetch_source'    => (string) ( $b['fetch_source'] ?? 'failed' ),
					'fetch_http_code' => (int) ( $b['fetch_http_code'] ?? 0 ),
					'fetch_error'     => (string) ( $b['fetch_error'] ?? '' ),
				);
			}

			// Only self-heal queue rows when fetch genuinely succeeded (never drain queue on `local_fallback`, `suspicious_drop`, failed fetch,
			// or explicit `retranslate` / `retranslate_all` jobs!).
			if ( $fetchOk ) {
				foreach ( $b['lang_status'] as $lc => $st ) {
					$qReason = (string) ( $queueReasons[ $pid ][ (string) $lc ] ?? '' );
					if ( 'retranslate' === $qReason || 'retranslate_all' === $qReason ) {
						continue;
					}
					if ( (int) ( $st['total'] ?? 0 ) > 0 && 0 === (int) ( $st['dirty_count'] ?? 0 ) ) {
						if ( QueueWorker::markPostLangDone( $pid, (string) $lc ) > 0 ) {
							$clearedQueue = true;
						}
					}
				}
			}

			if ( $onlyDirty ) {
				$hasDirty = false;
				foreach ( $b['lang_status'] as $st ) {
					if ( ! empty( $st['dirty_count'] ) ) {
						$hasDirty = true;
						break;
					}
				}
				if ( ! $hasDirty ) {
					continue;
				}
			}
			$bundles[] = $b;
			if ( count( $bundles ) >= $limit ) {
				break;
			}
		}

		if ( $clearedQueue && QueueWorker::countPendingPosts( true ) === 0 && class_exists( __NAMESPACE__ . '\\Notifier' ) ) {
			Notifier::onQueueDrained();
		}

		// v1.4.0: If registered JS UI strings exist and weren't already covered via homepage bundle, append a virtual `post_id = 0` js_ui bundle (respecting bundle_limit unless include_js=1).
		$jsStrings = class_exists( __NAMESPACE__ . '\\FormBridge' ) ? FormBridge::allRegisteredStrings() : array();
		if ( ! empty( $jsStrings ) && ( ( ! $hasExplicit && count( $bundles ) < $limit ) || $includeJs ) ) {
			$alreadyHasJs = false;
			foreach ( $bundles as $eb ) {
				foreach ( (array) ( $eb['segments'] ?? array() ) as $eseg ) {
					if ( 'js_ui' === ( $eseg['ctx'] ?? '' ) ) {
						$alreadyHasJs = true;
						break 2;
					}
				}
			}
			if ( ! $alreadyHasJs ) {
				$jsSegs   = array();
				$jsStatus = array();
				foreach ( $jsStrings as $jsText ) {
					$norm = BundleStore::normalize( $jsText );
					if ( '' === $norm || Glossary::isNonTranslatableToken( $norm ) ) {
						continue;
					}
					$jh       = sha1( $norm );
					$jsSegs[] = array(
						'seg_hash' => $jh,
						'ctx'      => 'js_ui',
						'track'    => 'semantic',
						'source'   => $norm,
					);
				}
				if ( ! empty( $jsSegs ) ) {
					$hasDirtyJs = false;
					foreach ( $targets as $lc ) {
						$map   = BundleStore::loadRenderMap( $lc, 0 );
						$dirty = array();
						$done  = 0;
						foreach ( $jsSegs as $jseg ) {
							if ( isset( $map[ $jseg['seg_hash'] ] ) && '' !== trim( $map[ $jseg['seg_hash'] ] ) ) {
								++$done;
							} else {
								$dirty[] = $jseg['seg_hash'];
							}
						}
						if ( ! empty( $dirty ) ) {
							$hasDirtyJs = true;
						}
						$tot            = count( $jsSegs );
						$jsPct          = $tot > 0 ? round( ( $done / $tot ) * 100, 1 ) : 100.0;
						$jsStatus[ $lc ] = array(
							'total'               => $tot,
							'total_segments'      => $tot,
							'translated'          => $done,
							'translated_segments' => $done,
							'dirty_count'         => count( $dirty ),
							'coverage_pct'        => $jsPct,
							'stored_coverage_pct' => $jsPct,
							'indexable'           => true,
							'fetch_ok'            => true,
							'fetch_source'        => 'js_registry',
							'stale'               => false,
							'dirty_hashes'        => $dirty,
						);
					}
					if ( ! $onlyDirty || $hasDirtyJs ) {
						$jsUnion   = array();
						$jsMissing = array();
						foreach ( $jsStatus as $jlc => $jst ) {
							$jdh               = (array) ( $jst['dirty_hashes'] ?? array() );
							$jsMissing[ $jlc ] = $jdh;
							foreach ( $jdh as $jh ) {
								$jsUnion[ $jh ] = true;
							}
						}
						$bundles[] = array(
							'post_id'             => 0,
							'source_url'          => home_url( '/' ),
							'source_lang'         => Router::sourceLang(),
							'indexation_gate_pct' => (int) Options::get( 'indexation_gate_pct', 95 ),
							'brand_context'       => (string) Options::get( 'brand_context', '' ),
							'protected'           => Glossary::protectedTerms(),
							'fetch_ok'            => true,
							'fetch_source'        => 'js_registry',
							'fetch_http_code'     => 0,
							'fetch_error'         => '',
							'suspicious_drop'     => false,
							'coverage_written'    => false,
							'segment_count'       => count( $jsSegs ),
							'segments'            => $jsSegs,
							'media_assets'        => array(),
							'lang_status'         => $jsStatus,
							'dirty_hashes_union'  => array_keys( $jsUnion ),
							'missing_by_lang'     => $jsMissing,
						);
					}
				}
			}
		}

		$rules = array();
		$compact = ( 'compact' === sanitize_key( (string) $getArg( 'format', '' ) ) );
		foreach ( ( $compact ? array() : $targets ) as $lc ) {
			$rules[ $lc ] = Glossary::buildPromptRules( $lc );
		}

		$nextOffset = $offset + $scannedPosts;
		$hasMore    = ( 0 === $postIdReq && $nextOffset < $totalPosts );

		$emptyReason = '';
		if ( empty( $bundles ) ) {
			$emptyReason = ! empty( $failedPosts )
				? 'fetch_failed'
				: ( $hasMore ? 'window_clean_has_more' : 'no_dirty' );
		}

		// v1.5.0 token diet: `format=compact` returns dirty-only items with short ids and rules ONCE.
		if ( $compact ) {
			self::loadWorkPackages();
			return new \WP_REST_Response(
				WorkPackages::compactBatches(
					$bundles,
					$targets,
					array(
						'has_more'     => $hasMore,
						'next_offset'  => $hasMore ? $nextOffset : null,
						'failed_posts' => $failedPosts,
						'reason'       => $emptyReason,
					)
				),
				200
			);
		}

		return new \WP_REST_Response(
			array(
				'ok'            => true,
				'lang_mode'     => $isAllLang ? 'all' : ( $targets[0] ?? 'all' ),
				'recheck'       => $recheck,
				'only_dirty'    => $onlyDirty,
				'bundle_limit'  => $limit,
				'limit_note'    => 'limit caps the number of page bundles (1..20), not segment count.',
				'page'          => $pageNum,
				'offset'        => $offset,
				'scanned_posts' => $scannedPosts,
				'total_posts'   => $totalPosts,
				'has_more'      => $hasMore,
				'next_offset'   => $hasMore ? $nextOffset : null,
				'target_langs'  => $targets,
				'prompt_rules'  => $rules,
				'count'         => count( $bundles ),
				'reason'        => $emptyReason,
				'failed_posts'  => $failedPosts,
				'bundles'       => $bundles,
			),
			200
		);
	}

	/**
	 * 6b) POST `/recheck`: Explicitly recalculate & persist coverage.php for a post (optionally with caller-supplied `raw_html`/`source_html` or `force: true`) (v1.4.4).
	 */
	public static function postRecheck( \WP_REST_Request $request ): \WP_REST_Response {
		$data    = (array) $request->get_json_params();
		$postId  = isset( $data['post_id'] ) ? (int) $data['post_id'] : (int) $request->get_param( 'post_id' );
		$langReq = sanitize_key( (string) ( $data['lang'] ?? $request->get_param( 'lang' ) ?? 'all' ) );
		$force   = self::parseBoolArg( $data['force'] ?? $request->get_param( 'force' ), false );
		$rawHtml = '';
		if ( isset( $data['raw_html'] ) && is_string( $data['raw_html'] ) ) {
			$rawHtml = $data['raw_html'];
		} elseif ( isset( $data['source_html'] ) && is_string( $data['source_html'] ) ) {
			$rawHtml = $data['source_html'];
		}

		if ( $postId < 0 ) {
			return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Invalid post_id.' ), 400 );
		}

		$isAllLang = ( '' === $langReq || 'all' === $langReq );
		$targets   = ( ! $isAllLang && in_array( $langReq, Options::targetLangs(), true ) )
			? array( $langReq )
			: Options::targetLangs();

		if ( empty( $targets ) ) {
			return new \WP_REST_Response( array( 'ok' => false, 'error' => 'No active target languages configured.' ), 400 );
		}

		$bundle     = DomExtractor::extractBundle( $postId, '', $targets, $rawHtml, true, array( 'force' => $force ) );
		$resolvedId = (int) ( $bundle['post_id'] ?? $postId );

		$cleared = false;
		if ( ! empty( $bundle['fetch_ok'] ) ) {
			if ( $resolvedId > 0 ) {
				$queueReasons = self::loadActiveQueueReasons( array( $resolvedId ), $targets );
				foreach ( $bundle['lang_status'] as $lc => $st ) {
					$qReason = (string) ( $queueReasons[ $resolvedId ][ (string) $lc ] ?? '' );
					if ( 'retranslate' === $qReason || 'retranslate_all' === $qReason ) {
						continue;
					}
					if ( (int) ( $st['total'] ?? 0 ) > 0 && 0 === (int) ( $st['dirty_count'] ?? 0 ) ) {
						if ( QueueWorker::markPostLangDone( $resolvedId, (string) $lc ) > 0 ) {
							$cleared = true;
						}
					}
				}
				CacheBridge::purgePost( $resolvedId, $targets );
			} else {
				CacheBridge::purgeAll();
			}
			if ( ( $cleared || 0 === $resolvedId ) && QueueWorker::countPendingPosts( true ) === 0 ) {
				if ( class_exists( __NAMESPACE__ . '\\Notifier' ) ) {
					Notifier::onQueueDrained();
				}
				if ( class_exists( __NAMESPACE__ . '\\UpgradeAuditor' ) ) {
					UpgradeAuditor::markAutoRepairedIfClean();
				}
			}
		}

		return new \WP_REST_Response(
			array(
				'ok'                 => ! empty( $bundle['fetch_ok'] ),
				'post_id'            => $resolvedId,
				'source_url'         => $bundle['source_url'],
				'fetch_ok'           => (bool) $bundle['fetch_ok'],
				'fetch_source'       => (string) $bundle['fetch_source'],
				'fetch_http_code'    => (int) $bundle['fetch_http_code'],
				'fetch_error'        => (string) $bundle['fetch_error'],
				'suspicious_drop'    => (bool) $bundle['suspicious_drop'],
				'coverage_written'   => (bool) $bundle['coverage_written'],
				'segment_count'      => (int) $bundle['segment_count'],
				'lang_status'        => $bundle['lang_status'],
				'dirty_hashes_union' => $bundle['dirty_hashes_union'],
				'missing_by_lang'    => $bundle['missing_by_lang'],
			),
			! empty( $bundle['fetch_ok'] ) ? 200 : 502
		);
	}

	/**
	 * 7) GET `/inspector`: Detailed single-page payload for the V3 3-Column Admin Translation Studio.
	 */
	public static function getInspector( \WP_REST_Request $request ): \WP_REST_Response {
		$postId = (int) $request->get_param( 'post_id' );
		$lang   = sanitize_key( (string) $request->get_param( 'lang' ) );
		$langs  = Options::targetLangs();
		if ( '' === $lang || ! in_array( $lang, $langs, true ) ) {
			$lang = $langs ? $langs[0] : 'es';
		}

		// Inspector is a read-only studio view: never overwrite persisted coverage.php on inspect.
		$bundle     = DomExtractor::extractBundle( $postId, '', array( $lang ), '', false );
		$resolvedId = (int) ( $bundle['post_id'] ?? $postId );
		$map        = BundleStore::loadRenderMap( $lang, $resolvedId );
		$hashes     = array_column( $bundle['segments'], 'seg_hash' );
		$details    = BundleStore::getSegmentsDetail( $lang, $hashes );
		$mOver      = BundleStore::loadMediaMap( $lang, $resolvedId );

		$rows        = array();
		$skuHits     = array();
		$protectedLs = Glossary::protectedTerms();

		foreach ( $bundle['segments'] as $seg ) {
			$h   = $seg['seg_hash'];
			$src = (string) $seg['source'];
			$dst = isset( $details[ $h ] ) ? $details[ $h ]['translated'] : ( $map[ $h ] ?? '' );
			$st  = isset( $details[ $h ] ) ? (int) $details[ $h ]['status'] : ( '' !== $dst ? 1 : 0 );

			if ( preg_match_all( '/\b[A-Z]{1,3}\d{2,5}[A-Z0-9]*\b|\b(?:20GP|40GP|40HQ)\b/', $src, $sm ) ) {
				foreach ( $sm[0] as $sCode ) {
					$skuHits[ $sCode ] = true;
				}
			}
			foreach ( $protectedLs as $pt ) {
				if ( '' !== $pt && false !== stripos( $src, $pt ) ) {
					$skuHits[ $pt ] = true;
				}
			}

			$rows[] = array(
				'seg_hash'   => $h,
				'ctx'        => $seg['ctx'],
				'track'      => $seg['track'],
				'source'     => $src,
				'translated' => $dst,
				'status'     => $st,
			);
		}

		$mediaRows = array();
		foreach ( $bundle['media_assets'] as $asset ) {
			$sUrl        = $asset['source_url'];
			$mediaRows[] = array(
				'media_type' => $asset['media_type'],
				'label'      => $asset['label'],
				'source_url' => $sUrl,
				'target_url' => $mOver[ $sUrl ] ?? '',
			);
		}

		return new \WP_REST_Response(
			array(
				'ok'           => true,
				'post_id'      => $bundle['post_id'],
				'source_url'   => $bundle['source_url'],
				'target_url'   => Router::urlForLang( $bundle['source_url'], $lang ),
				'lang'         => $lang,
				'fetch_ok'     => (bool) ( $bundle['fetch_ok'] ?? false ),
				'fetch_source' => (string) ( $bundle['fetch_source'] ?? '' ),
				'fetch_error'  => (string) ( $bundle['fetch_error'] ?? '' ),
				'lang_status'  => $bundle['lang_status'][ $lang ] ?? array(),
				'gate_pct'     => $bundle['indexation_gate_pct'],
				'glossary_hit' => array_keys( $skuHits ),
				'rows'         => $rows,
				'media'        => $mediaRows,
			),
			200
		);
	}

	/**
	 * 8) POST `/push`: Save translations, recalculate 95% Gate coverage, compile O(1) snapshots & purge cache!
	 *
	 * Accepts either:
	 *  - Single-language payload: `{lang: "es", post_id: 12, status: 2, segments: [{seg_hash, ctx, source, translated, status}], raw_html?: "..."}`
	 *  - Multi-page/multi-lang batch: `{batches: [{lang: "es", post_id: 12, segments: [...]}]}`
	 */
	public static function postPush( \WP_REST_Request $request ): \WP_REST_Response {
		$data    = (array) $request->get_json_params();
		// v1.5.0 token diet: `{"post_id":N,"format":"compact","t":{"<id>":{"<lang>":".."}}}` resolved via `_evot_seg_index`.
		$pushFmt = isset( $data['format'] ) ? (string) $data['format'] : (string) $request->get_param( 'format' );
		if ( 'compact' === sanitize_key( $pushFmt ) ) {
			if ( ! isset( $data['post_id'] ) && null !== $request->get_param( 'post_id' ) ) {
				$data['post_id'] = (int) $request->get_param( 'post_id' );
			}
			self::loadWorkPackages();
			$res = WorkPackages::compactPush( $data );
			return new \WP_REST_Response( $res['body'], (int) $res['status'] );
		}
		$batches    = isset( $data['batches'] ) && is_array( $data['batches'] ) ? $data['batches'] : array( $data );
		$topRawHtml = '';
		if ( isset( $data['raw_html'] ) && is_string( $data['raw_html'] ) ) {
			$topRawHtml = $data['raw_html'];
		} elseif ( isset( $data['source_html'] ) && is_string( $data['source_html'] ) ) {
			$topRawHtml = $data['source_html'];
		}

		$sourceLang  = Router::sourceLang();
		$frontId     = (int) get_option( 'page_on_front', 0 );
		$validItems  = array();
		$skippedErrs = array();

		foreach ( $batches as $idx => $b ) {
			if ( ! is_array( $b ) ) {
				$skippedErrs[] = 'Batch #' . $idx . ': payload must be an object.';
				continue;
			}
			$lang   = sanitize_key( (string) ( $b['lang'] ?? '' ) );
			$postId = isset( $b['post_id'] ) ? (int) $b['post_id'] : 0;
			$status = isset( $b['status'] ) ? max( 1, min( 2, (int) $b['status'] ) ) : 2;
			$force  = ! isset( $b['force_overwrite'] ) || self::parseBoolArg( $b['force_overwrite'], true );
			$items  = isset( $b['segments'] ) && is_array( $b['segments'] ) ? $b['segments'] : array();
			$rawHtml = '';
			if ( isset( $b['raw_html'] ) && is_string( $b['raw_html'] ) ) {
				$rawHtml = $b['raw_html'];
			} elseif ( isset( $b['source_html'] ) && is_string( $b['source_html'] ) ) {
				$rawHtml = $b['source_html'];
			} elseif ( '' !== $topRawHtml ) {
				$rawHtml = $topRawHtml;
			}

			if ( '' === $lang || null === Languages::get( $lang ) ) {
				$skippedErrs[] = sprintf( 'Batch #%d: unknown or missing target language "%s".', $idx, $lang );
				continue;
			}
			if ( $lang === $sourceLang ) {
				$skippedErrs[] = sprintf( 'Batch #%d: cannot push translations into source_lang "%s".', $idx, $lang );
				continue;
			}
			if ( empty( $items ) ) {
				$skippedErrs[] = sprintf( 'Batch #%d: empty segments array (lang=%s, post_id=%d).', $idx, $lang, $postId );
				continue;
			}

			$resolvedId   = ( 0 === $postId && $frontId > 0 ) ? $frontId : max( 0, $postId );
			$validItems[] = array(
				'lang'        => $lang,
				'post_id'     => $postId,
				'resolved_id' => $resolvedId,
				'status'      => $status,
				'force'       => $force,
				'segments'    => $items,
				'raw_html'    => $rawHtml,
			);
		}

		if ( empty( $validItems ) ) {
			return new \WP_REST_Response(
				array(
					'ok'          => false,
					'error'       => ! empty( $skippedErrs ) ? implode( '; ', $skippedErrs ) : 'No valid translation batches supplied.',
					'skipped'     => $skippedErrs,
					'total_saved' => 0,
					'purged_urls' => array(),
					'results'     => array(),
				),
				400
			);
		}

		// O1: Phase 1 — Persist all DB segment rows without per-item snapshot recompiles.
		$totalSaved   = 0;
		$touchedLangs = array();
		foreach ( $validItems as &$vb ) {
			$res          = BundleStore::saveSegments( $vb['lang'], $vb['segments'], $vb['resolved_id'], $vb['status'], $vb['force'], false );
			$vb['save']   = $res;
			$totalSaved  += (int) $res['saved'];
			if ( (int) $res['saved'] > 0 ) {
				$touchedLangs[ $vb['lang'] ] = true;
			}
		}
		unset( $vb );

		// O1: Phase 2 — Compile authoritative `global.php` ONCE per affected language!
		foreach ( array_keys( $touchedLangs ) as $lc ) {
			BundleStore::compileSnapshot( (string) $lc, 0 );
		}

		// O2: Phase 3 — Recalculate coverage (caching fetched HTML per post_id across languages in this request), update queue & purge cache.
		$htmlFetchCache = array();
		$results        = array();
		$allPurgedUrls  = array();
		$purgedAllOnce  = false;

		foreach ( $validItems as $vb ) {
			$lang       = $vb['lang'];
			$resolvedId = $vb['resolved_id'];
			$rawHtml    = $vb['raw_html'];
			$res        = $vb['save'];

			$recheck     = array();
			$covInfo     = array();
			$recheckOk   = false;
			$recheckSrc  = '';
			$extractOpts = array();

			if ( '' !== $rawHtml ) {
				$recheck = DomExtractor::extractBundle( $resolvedId, '', array( $lang ), $rawHtml, true );
			} else {
				$isOnlyJs = true;
				foreach ( $vb['segments'] as $segItem ) {
					if ( 'js_ui' !== sanitize_key( (string) ( $segItem['ctx'] ?? 'body' ) ) ) {
						$isOnlyJs = false;
						break;
					}
				}
				if ( $resolvedId > 0 || ! $isOnlyJs ) {
					if ( ! array_key_exists( $resolvedId, $htmlFetchCache ) ) {
						$srcUrl                        = $resolvedId > 0 ? (string) get_permalink( $resolvedId ) : home_url( '/' );
						$htmlFetchCache[ $resolvedId ] = DomExtractor::fetchSourceHtmlDetailed( Router::urlForLang( $srcUrl, $sourceLang ), $resolvedId );
					}
					$cachedFetch = $htmlFetchCache[ $resolvedId ];
					$extractOpts = array(
						'fetch_source'    => (string) ( $cachedFetch['source'] ?? 'failed' ),
						'fetch_http_code' => (int) ( $cachedFetch['http_code'] ?? 0 ),
						'fetch_ok'        => ! empty( $cachedFetch['ok'] ),
						'fetch_error'     => (string) ( $cachedFetch['error'] ?? '' ),
					);
					$recheck = DomExtractor::extractBundle( $resolvedId, '', array( $lang ), (string) ( $cachedFetch['html'] ?? '' ), true, $extractOpts );
				} else {
					$recheckOk  = true;
					$recheckSrc = 'js_registry';
				}
			}

			if ( ! empty( $recheck ) ) {
				$covInfo    = $recheck['lang_status'][ $lang ] ?? array();
				$recheckOk  = ! empty( $recheck['fetch_ok'] );
				$recheckSrc = (string) ( $recheck['fetch_source'] ?? '' );
				$resolvedId = (int) ( $recheck['post_id'] ?? $resolvedId );
			}

			$hasJsUi = false;
			foreach ( $vb['segments'] as $segItem ) {
				if ( 'js_ui' === sanitize_key( (string) ( $segItem['ctx'] ?? 'body' ) ) ) {
					$hasJsUi = true;
					break;
				}
			}

			$purgedUrls = array();
			if ( $resolvedId > 0 ) {
				// N2: Queue completion strictly requires fetch_ok && total > 0 && dirty_count === 0.
				$canMarkDone = $recheckOk && (int) ( $covInfo['total'] ?? 0 ) > 0 && 0 === (int) ( $covInfo['dirty_count'] ?? 0 );
				if ( $canMarkDone ) {
					QueueWorker::markPostLangDone( $resolvedId, $lang );
				}
				$purgedUrls = CacheBridge::purgePost( $resolvedId, array( $lang ) );
				foreach ( $purgedUrls as $pu ) {
					$allPurgedUrls[] = $pu;
				}
				if ( $hasJsUi && ! $purgedAllOnce ) {
					CacheBridge::purgeAll();
					$purgedAllOnce = true;
				}
			} elseif ( ! $purgedAllOnce ) {
				CacheBridge::purgeAll();
				$purgedAllOnce = true;
			}

			$results[] = array(
				'lang'             => $lang,
				'post_id'          => $resolvedId,
				'saved'            => (int) $res['saved'],
				'skipped_locked'   => (int) $res['skipped_locked'],
				'fetch_ok'         => $recheckOk,
				'fetch_source'     => $recheckSrc,
				'fetch_error'      => (string) ( $recheck['fetch_error'] ?? '' ),
				'coverage_written' => (bool) ( $recheck['coverage_written'] ?? false ),
				'coverage'         => $covInfo,
				'purged_urls'      => $purgedUrls,
			);
		}

		// If the queue is now fully cleared, reset pending email debounce state and close open audit notice cleanly.
		if ( QueueWorker::countPendingPosts( true ) === 0 ) {
			if ( class_exists( __NAMESPACE__ . '\\Notifier' ) ) {
				Notifier::onQueueDrained();
			}
			if ( class_exists( __NAMESPACE__ . '\\UpgradeAuditor' ) ) {
				UpgradeAuditor::markAutoRepairedIfClean();
			}
		}

		$respBody = array(
			'ok'          => true,
			'total_saved' => $totalSaved,
			'purged_urls' => array_values( array_unique( $allPurgedUrls ) ),
			'results'     => $results,
		);
		if ( ! empty( $skippedErrs ) ) {
			$respBody['skipped'] = $skippedErrs;
		}
		return new \WP_REST_Response( $respBody, 200 );
	}

	/**
	 * 9) POST `/media`: Save per-language image / PDF brochure overrides (Q13) & purge page cache.
	 */
	public static function postMediaOverrides( \WP_REST_Request $request ): \WP_REST_Response {
		$data   = (array) $request->get_json_params();
		$lang   = sanitize_key( (string) ( $data['lang'] ?? '' ) );
		$postId = isset( $data['post_id'] ) ? (int) $data['post_id'] : 0;
		$items  = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();

		if ( '' === $lang || null === Languages::get( $lang ) ) {
			return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Invalid target language.' ), 400 );
		}

		$res = BundleStore::saveMediaOverrides( $lang, $postId, $items );
		if ( $postId > 0 ) {
			CacheBridge::purgePost( $postId, array( $lang ) );
		} else {
			CacheBridge::purgeAll();
		}

		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'lang'    => $lang,
				'post_id' => $postId,
				'saved'   => $res['saved'],
				'deleted' => $res['deleted'],
			),
			200
		);
	}

	/**
	 * 10) GET `/queue`: List recent translation queue jobs.
	 */
	public static function getQueue( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;
		$qTbl  = $wpdb->prefix . 'evot_queue';
		$limit = max( 1, min( 100, (int) ( $request->get_param( 'limit' ) ?: 25 ) ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$qTbl} ORDER BY updated_at DESC LIMIT %d", $limit ),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$pid          = (int) $r['post_id'];
			$r['title']   = (string) get_the_title( $pid );
			$r['url']     = (string) get_permalink( $pid );
			$out[]        = $r;
		}
		return new \WP_REST_Response( array( 'ok' => true, 'items' => $out ), 200 );
	}

	/**
	 * 10b) GET `/queue/pending`: Millisecond-fast incremental heartbeat for scheduled AI agents (Mode A).
	 * Returns grouped pending posts + missing languages without scanning full-site DOM.
	 */
	public static function getQueuePending( \WP_REST_Request $request ): \WP_REST_Response {
		// Lightweight (<5ms, 15-min throttled) theme PHP template fingerprint check so Mode A patrols catch new theme buttons/H1s.
		$themeCheck = QueueWorker::checkThemeFingerprint( false );
		$limit      = max( 1, min( 500, (int) ( $request->get_param( 'limit' ) ?: 100 ) ) );
		$summary    = QueueWorker::getPendingSummary( $limit );
		return new \WP_REST_Response(
			array(
				'ok'               => true,
				'site_url'         => home_url( '/' ),
				'source_lang'      => Router::sourceLang(),
				'target_langs'     => Options::targetLangs(),
				'pending_posts'    => (int) $summary['pending_posts'],
				'pending_jobs'     => (int) $summary['pending_jobs'],
				'exhausted_failed' => (int) ( $summary['exhausted_failed'] ?? 0 ),
				'digest_hash'      => (string) $summary['digest_hash'],
				'theme_changed'    => ! empty( $themeCheck['changed'] ),
				'upgrade_audit'    => class_exists( __NAMESPACE__ . '\\UpgradeAuditor' ) ? UpgradeAuditor::getSummary() : array(),
				'items'            => $summary['items'],
			),
			200
		);
	}

	/**
	 * 10c) POST `/notify/test`: Send a live test email to verify site SMTP / `wp_mail()` delivery.
	 */
	public static function postNotifyTest( \WP_REST_Request $request ): \WP_REST_Response {
		$data = (array) $request->get_json_params();
		if ( empty( $data ) ) {
			$data = (array) $request->get_body_params();
		}
		$email = isset( $data['email'] ) ? (string) $data['email'] : (string) $request->get_param( 'email' );
		$res   = Notifier::sendTestEmail( $email );
		return new \WP_REST_Response( $res, ! empty( $res['ok'] ) ? 200 : 400 );
	}

	/**
	 * 10d) GET `/archives` (v1.5.3): List every translatable archive view with per-language coverage
	 * and gate status (negative coverage keys). Empty list when `translate_archives` is off.
	 * Also reports the live `remaining` count and the unattended auto-run marker (`auto`).
	 */
	public static function getArchives( \WP_REST_Request $request ): \WP_REST_Response {
		$enabled   = ArchiveTranslator::isEnabled();
		$targets   = Options::targetLangs();
		$items     = array();
		$remaining = 0;
		if ( $enabled ) {
			foreach ( ArchiveTranslator::enumerate() as $arc ) {
				$coverage   = array();
				$indexable  = array();
				$allPass    = true;
				foreach ( $targets as $lc ) {
					$pct             = BundleStore::getCoverage( $lc, (int) $arc['key'] );
					$coverage[ $lc ] = $pct;
					$okIdx           = ArchiveTranslator::isArchiveIndexable( $lc, (int) $arc['key'] );
					$indexable[ $lc ] = $okIdx;
					if ( ! $okIdx ) {
						$allPass = false;
					}
				}
				if ( ! $allPass ) {
					++$remaining;
				}
				$items[] = array(
					'key'       => (int) $arc['key'],
					'url'       => (string) $arc['url'],
					'label'     => (string) $arc['label'],
					'kind'      => (string) $arc['kind'],
					'coverage'  => $coverage,
					'indexable' => $indexable,
					'complete'  => $allPass,
				);
			}
		}
		return new \WP_REST_Response(
			array(
				'ok'                  => true,
				'enabled'             => $enabled,
				'taxonomies'          => $enabled ? ArchiveTranslator::archiveTaxonomies() : array(),
				'cpt_types'           => $enabled ? ArchiveTranslator::cptTypes() : array(),
				'indexation_gate_pct' => (int) Options::get( 'indexation_gate_pct', 95 ),
				'target_langs'        => $targets,
				'items'               => $items,
				'remaining'           => $remaining,
				'auto'                => ArchiveTranslator::autoState(),
			),
			200
		);
	}

	/**
	 * 10e) POST `/archives/scan` (v1.5.3): Scan + translate archive views within a wall-clock budget.
	 * Body: `{ langs?: string[], budget?: 0..300 seconds (default 45), force?: bool,
	 *         auto?: bool (start the unattended WP-Cron continuation chain),
	 *         cancel?: bool (stop an active auto chain) }`.
	 * Manual mode returns partial stats + `remaining` so callers can re-invoke until drained.
	 */
	public static function postArchivesScan( \WP_REST_Request $request ): \WP_REST_Response {
		$data  = (array) $request->get_json_params();
		if ( empty( $data ) ) {
			$data = (array) $request->get_body_params();
		}
		$langs = isset( $data['langs'] ) && is_array( $data['langs'] ) ? array_map( 'strval', $data['langs'] ) : array();
		$force = self::parseBoolArg( $data['force'] ?? null, false );
		if ( self::parseBoolArg( $data['cancel'] ?? null, false ) ) {
			$had = ArchiveTranslator::autoCancel();
			return new \WP_REST_Response(
				array(
					'ok'        => true,
					'cancelled' => $had,
					'message'   => $had ? '自动推进已停止（已完成的部分保留）。' : '当前没有进行中的自动推进。',
				),
				200
			);
		}
		if ( self::parseBoolArg( $data['auto'] ?? null, false ) ) {
			$res = ArchiveTranslator::autoStart( $langs, $force );
			return new \WP_REST_Response( $res, ! empty( $res['ok'] ) ? 200 : 400 );
		}
		$budget = isset( $data['budget'] ) ? max( 0, min( 300, (int) $data['budget'] ) ) : 45;
		$res    = ArchiveTranslator::scanAll( $langs, $budget, $force );
		return new \WP_REST_Response( $res, ! empty( $res['ok'] ) ? 200 : 400 );
	}

	/**
	 * 10f) GET|POST `/archives/work` (v1.5.3 Mode A): Claim compact dirty-only translation work for an archive
	 * (`key=<neg_key>` or omit to auto-pick next incomplete archive; optional `raw_html`, `exclude_keys`). Zero LLM API key needed.
	 */
	public static function getArchivesWork( \WP_REST_Request $request ): \WP_REST_Response {
		$data    = (array) $request->get_json_params();
		$key     = isset( $data['key'] ) ? (int) $data['key'] : (int) $request->get_param( 'key' );
		$rawHtml = isset( $data['raw_html'] ) && is_string( $data['raw_html'] )
			? $data['raw_html']
			: ( isset( $data['source_html'] ) && is_string( $data['source_html'] ) ? $data['source_html'] : '' );
		$langRaw = $data['lang'] ?? $data['langs'] ?? $request->get_param( 'lang' ) ?? $request->get_param( 'langs' );
		$langs   = array();
		if ( is_array( $langRaw ) ) {
			$langs = array_map( 'strval', $langRaw );
		} elseif ( is_string( $langRaw ) && '' !== trim( $langRaw ) && 'all' !== strtolower( trim( $langRaw ) ) ) {
			$langs = preg_split( '/[\s,]+/', trim( $langRaw ), -1, PREG_SPLIT_NO_EMPTY );
		}
		$exRaw       = $data['exclude_keys'] ?? $request->get_param( 'exclude_keys' );
		$excludeKeys = array();
		if ( is_array( $exRaw ) ) {
			foreach ( $exRaw as $ek ) {
				$eki = (int) $ek;
				if ( $eki < 0 ) {
					$excludeKeys[] = $eki;
				}
			}
		} elseif ( is_string( $exRaw ) && '' !== trim( $exRaw ) ) {
			foreach ( (array) preg_split( '/[\s,]+/', trim( $exRaw ), -1, PREG_SPLIT_NO_EMPTY ) as $ek ) {
				$eki = (int) $ek;
				if ( $eki < 0 ) {
					$excludeKeys[] = $eki;
				}
			}
		}
		$res  = ArchiveTranslator::extractArchiveWork( $key, (array) $langs, $rawHtml, $excludeKeys );
		$code = ! empty( $res['ok'] ) ? 200 : ( 'translate_archives_disabled' === (string) ( $res['error'] ?? '' ) ? 403 : 400 );
		return new \WP_REST_Response( $res, $code );
	}

	/**
	 * 10g) POST `/archives/submit` (v1.5.3 Mode A): Submit compact archive translations (`{"key": <neg>, "t": {"<id>": {"<lang>": "..."}}}`),
	 * validate 5D integrity, save `status=2` into `post_id=0` global dictionary, compile snapshots once/lang, and update negative coverage key.
	 */
	public static function postArchivesSubmit( \WP_REST_Request $request ): \WP_REST_Response {
		$data  = (array) $request->get_json_params();
		if ( empty( $data ) ) {
			$data = (array) $request->get_body_params();
		}
		$key     = isset( $data['key'] ) ? (int) $data['key'] : 0;
		$tMap    = isset( $data['t'] ) && is_array( $data['t'] ) ? $data['t'] : array();
		$langRaw = $data['langs'] ?? $data['lang'] ?? null;
		$langs   = array();
		if ( is_array( $langRaw ) ) {
			$langs = array_map( 'strval', $langRaw );
		} elseif ( is_string( $langRaw ) && '' !== trim( $langRaw ) && 'all' !== strtolower( trim( $langRaw ) ) ) {
			$langs = (array) preg_split( '/[\s,]+/', trim( $langRaw ), -1, PREG_SPLIT_NO_EMPTY );
		}
		$res   = ArchiveTranslator::submitArchiveTranslations( $key, $tMap, $langs );
		$err   = (string) ( $res['error'] ?? '' );
		$code  = ! empty( $res['ok'] ) ? 200 : ( 'translate_archives_disabled' === $err ? 403 : ( 'all_rejected' === $err ? 422 : 400 ) );
		return new \WP_REST_Response( $res, $code );
	}

	/**
	 * 11) POST `/queue/enqueue`: Enqueue one post or all published posts/pages.
	 */
	public static function postQueueEnqueue( \WP_REST_Request $request ): \WP_REST_Response {
		$data   = (array) $request->get_json_params();
		$postId = isset( $data['post_id'] ) ? (int) $data['post_id'] : 0;
		$langs  = isset( $data['langs'] ) && is_array( $data['langs'] ) ? $data['langs'] : Options::targetLangs();
		$added  = 0;
		$types  = isset( $data['post_types'] ) && is_array( $data['post_types'] ) ? array_map( 'sanitize_key', $data['post_types'] ) : array();

		if ( ! empty( $data['untranslated_only'] ) ) {
			$res = QueueWorker::enqueueUntranslated( $types, $langs, true );
			return new \WP_REST_Response( $res, 200 );
		}

		if ( ! empty( $data['all'] ) ) {
			$res = QueueWorker::enqueueUntranslated( $types, $langs, false );
			return new \WP_REST_Response( $res, 200 );
		} elseif ( $postId > 0 ) {
			$added = QueueWorker::enqueuePost( $postId, $langs, 'manual' );
		}

		return new \WP_REST_Response( array( 'ok' => true, 'enqueued' => $added ), 200 );
	}

	/**
	 * 12) POST `/queue/run`: Process pending queue jobs immediately.
	 *
	 * When `limit` is omitted or <= 0, delegates to the v1.5 concurrent multi-page `Pipeline::run()` using `pipeline_pages`
	 * (or explicit `max_pages`). Explicit positive `limit` keeps legacy `QueueWorker::processTick($limit)` row-cap behavior.
	 */
	public static function postQueueRun( \WP_REST_Request $request ): \WP_REST_Response {
		$data     = (array) $request->get_json_params();
		$rawLimit = array_key_exists( 'limit', $data ) ? (int) $data['limit'] : 0;
		if ( $rawLimit > 0 ) {
			$res = QueueWorker::processTick( max( 1, min( 10, $rawLimit ) ) );
			return new \WP_REST_Response( $res, 200 );
		}
		if ( ! class_exists( __NAMESPACE__ . '\\Pipeline' ) && is_file( __DIR__ . '/Pipeline.php' ) ) {
			require_once __DIR__ . '/Pipeline.php';
		}
		$maxPages = isset( $data['max_pages'] ) && (int) $data['max_pages'] > 0
			? max( 1, min( 30, (int) $data['max_pages'] ) )
			: Options::pipelineInt( 'pipeline_pages' );
		$res = Pipeline::run(
			array(
				'max_pages' => $maxPages,
				'unbounded' => false,
			)
		);
		return new \WP_REST_Response( $res, 200 );
	}

	/**
	 * Load active (`pending`/`failed`/`processing`) queue reasons keyed by `[post_id][lang]` so read/recheck endpoints
	 * never auto-complete explicit `retranslate` / `retranslate_all` jobs.
	 *
	 * @param array<int,int>    $postIds Post IDs.
	 * @param array<int,string> $langs   Target language codes.
	 * @return array<int,array<string,string>>
	 */
	private static function loadActiveQueueReasons( array $postIds, array $langs ): array {
		global $wpdb;
		if ( empty( $postIds ) || empty( $langs ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return array();
		}
		$pids   = array_values( array_unique( array_filter( array_map( 'intval', $postIds ) ) ) );
		$lclean = array_values( array_unique( array_filter( array_map( 'sanitize_key', $langs ) ) ) );
		if ( empty( $pids ) || empty( $lclean ) ) {
			return array();
		}
		$qTbl = $wpdb->prefix . 'evot_queue';
		$pPh  = implode( ',', array_fill( 0, count( $pids ), '%d' ) );
		$lPh  = implode( ',', array_fill( 0, count( $lclean ), '%s' ) );
		$sql  = "SELECT post_id, lang, reason FROM {$qTbl} WHERE post_id IN ({$pPh}) AND lang IN ({$lPh}) AND status IN ('pending','failed','processing')";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $pids, $lclean ) ), ARRAY_A );
		$map  = array();
		foreach ( (array) $rows as $r ) {
			$rpid  = (int) ( $r['post_id'] ?? 0 );
			$rlang = sanitize_key( (string) ( $r['lang'] ?? '' ) );
			$rreas = (string) ( $r['reason'] ?? '' );
			if ( $rpid > 0 && '' !== $rlang ) {
				$map[ $rpid ][ $rlang ] = $rreas;
			}
		}
		return $map;
	}

	/**
	 * 12b) POST `/queue/retranslate`: Queue or immediately run semantic re-translation under updated style rules.
	 */
	public static function postQueueRetranslate( \WP_REST_Request $request ): \WP_REST_Response {
		$data          = (array) $request->get_json_params();
		$postId        = isset( $data['post_id'] ) ? (int) $data['post_id'] : 0;
		$langs         = isset( $data['langs'] ) && is_array( $data['langs'] ) ? $data['langs'] : ( ! empty( $data['lang'] ) ? array( (string) $data['lang'] ) : array() );
		$includeLocked = ! empty( $data['include_locked'] );
		$runNow        = ! empty( $data['run_now'] );

		if ( $runNow && ! LlmClient::isConfigured() ) {
			return new \WP_REST_Response(
				array(
					'ok'        => false,
					'enqueued'  => 0,
					'processed' => 0,
					'message'   => '未配置 LLM API Key，无法立即执行重翻（请先填写 API Key，或取消 run_now 仅入队等待接管）。',
				),
				400
			);
		}

		$res = QueueWorker::enqueueRetranslate( $postId, $langs, $includeLocked );
		if ( empty( $res['ok'] ) ) {
			return new \WP_REST_Response( $res, 400 );
		}

		if ( $runNow ) {
			if ( 0 === (int) ( $res['enqueued'] ?? 0 ) ) {
				$res['processed'] = 0;
				$res['details']   = array();
				$res['message']   = '未发现可重翻的已发布内容（入队 0 项）。';
				return new \WP_REST_Response( $res, 200 );
			}
			$targetLangs      = ! empty( $res['langs'] ) && is_array( $res['langs'] ) ? $res['langs'] : Options::targetLangs();
			$tickLimit        = max( 1, count( $targetLangs ) );
			$tick             = QueueWorker::processTick( $tickLimit, $postId, $targetLangs );
			$res['tick']      = $tick;
			$res['processed'] = (int) ( $tick['processed'] ?? 0 );
			$res['details']   = $tick['details'] ?? array();

			$detailErr   = '';
			$failedCount = 0;
			foreach ( (array) ( $tick['details'] ?? array() ) as $d ) {
				if ( is_array( $d ) && ! empty( $d['error'] ) ) {
					++$failedCount;
					if ( '' === $detailErr ) {
						$detailErr = (string) $d['error'];
					}
				}
			}
			if ( $failedCount > 0 ) {
				$res['failed'] = $failedCount;
			}

			if ( ! empty( $tick['ok'] ) && $res['processed'] > 0 ) {
				$res['ok'] = true;
				if ( $failedCount > 0 ) {
					$res['partial'] = true;
					$res['message'] = sprintf( '部分重翻完成：成功 %d 项，失败 %d 项（%s）。', $res['processed'], $failedCount, $detailErr );
				} else {
					$res['message'] = $postId > 0
						? sprintf( '已完成本页 AI 语义重翻（更新 %d 项，已自动刷新缓存）。', $res['processed'] )
						: sprintf( '已启动全站重翻并完成首批 %d 项（剩余待译 %d 项，后台将持续推进）。', $res['processed'], (int) ( $tick['remaining_jobs'] ?? 0 ) );
				}
				return new \WP_REST_Response( $res, 200 );
			}

			$res['ok'] = false;
			if ( ! empty( $tick['locked'] ) ) {
				$res['locked'] = true;
			}
			$errMsg         = '' !== $detailErr ? $detailErr : (string) ( $tick['message'] ?? '重翻执行失败（0 项成功）' );
			$res['error']   = $errMsg;
			$res['message'] = '重翻未完成：' . $errMsg;
			return new \WP_REST_Response( $res, '' !== $detailErr ? 502 : 400 );
		}

		return new \WP_REST_Response( $res, 200 );
	}

	/**
	 * 12c) POST `/llm/preview`: Live semantic translation quality sandbox (accepts unsaved UI overrides).
	 */
	public static function postLlmPreview( \WP_REST_Request $request ): \WP_REST_Response {
		$data      = (array) $request->get_json_params();
		$lang      = sanitize_key( (string) ( $data['lang'] ?? '' ) );
		$postId    = isset( $data['post_id'] ) ? (int) $data['post_id'] : 0;
		$overrides = self::extractLlmOverrides( $data );
		$segments  = array();

		if ( array_key_exists( 'segments', $data ) ) {
			if ( ! is_array( $data['segments'] ) || empty( $data['segments'] ) ) {
				return new \WP_REST_Response(
					array(
						'ok'         => false,
						'lang'       => $lang,
						'message'    => '请提供至少一段非空的源文本用于试翻预览。',
						'latency_ms' => 0.0,
					),
					400
				);
			}
			$segments = $data['segments'];
		} elseif ( $postId > 0 ) {
			// Preview sandbox is read-only: never overwrite coverage.php.
			$bundle = DomExtractor::extractBundle( $postId, '', array( '' !== $lang ? $lang : 'es' ), '', false );
			$picked = array();
			foreach ( (array) ( $bundle['segments'] ?? array() ) as $seg ) {
				if ( in_array( $seg['ctx'], array( 'title', 'meta_desc', 'block', 'body' ), true ) ) {
					$picked[] = $seg;
					if ( count( $picked ) >= 4 ) {
						break;
					}
				}
			}
			$segments = $picked;
		}

		$res = LlmClient::previewSample( $lang, $segments, $overrides );
		return new \WP_REST_Response( $res, ! empty( $res['ok'] ) ? 200 : 400 );
	}

	/**
	 * Safely parse optional unsaved LLM tuning parameters sent from Admin preview/test controls.
	 *
	 * @param array<string,mixed> $data JSON request payload.
	 * @return array<string,mixed>
	 */
	private static function extractLlmOverrides( array $data ): array {
		$ov = array();
		if ( ! empty( $data['llm_preset'] ) && in_array( (string) $data['llm_preset'], array( 'deepseek', 'openai', 'gemini', 'anthropic', 'custom' ), true ) ) {
			$ov['llm_preset'] = (string) $data['llm_preset'];
		}
		if ( isset( $data['llm_base_url'] ) && is_string( $data['llm_base_url'] ) && '' !== trim( $data['llm_base_url'] ) ) {
			// Preserve raw non-empty URL so LlmClient explicitly rejects unsafe schemes/private hosts instead of silently falling back.
			$rawU               = trim( $data['llm_base_url'] );
			$sanU               = esc_url_raw( $rawU, array( 'https', 'http' ) );
			$ov['llm_base_url'] = rtrim( '' !== $sanU ? $sanU : $rawU, '/' );
		}
		if ( ! empty( $data['llm_model'] ) && is_string( $data['llm_model'] ) ) {
			$ov['llm_model'] = preg_replace( '/[^a-zA-Z0-9._:\-\/]/', '', trim( $data['llm_model'] ) );
		}
		if ( ! empty( $data['llm_api_key'] ) && is_string( $data['llm_api_key'] ) ) {
			$k = trim( $data['llm_api_key'] );
			if ( '' !== $k && false === strpos( $k, '•' ) && false === strpos( $k, '***' ) ) {
				$ov['llm_api_key'] = sanitize_text_field( $k );
			}
		}
		if ( ! empty( $data['llm_tone'] ) && in_array( (string) $data['llm_tone'], array( 'editorial', 'b2b_trade', 'conversion', 'literal' ), true ) ) {
			$ov['llm_tone'] = (string) $data['llm_tone'];
		}
		if ( ! empty( $data['llm_effort'] ) && in_array( (string) $data['llm_effort'], array( 'low', 'high' ), true ) ) {
			$ov['llm_effort'] = (string) $data['llm_effort'];
		}
		if ( array_key_exists( 'llm_custom_prompt', $data ) && is_string( $data['llm_custom_prompt'] ) ) {
			$ov['llm_custom_prompt'] = mb_substr( trim( wp_strip_all_tags( $data['llm_custom_prompt'] ) ), 0, 1200, 'UTF-8' );
		}
		return $ov;
	}

	/**
	 * 13) POST `/snapshots/compile`: Recompile all O(1) PHP snapshots (+ optional coverage scan & cache purge).
	 */
	public static function postCompileSnapshots( \WP_REST_Request $request ): \WP_REST_Response {
		$data    = (array) $request->get_json_params();
		$rebuild = BundleStore::rebuildSnapshots( '' );
		$flushed = (int) ( $rebuild['flushed'] ?? 0 );
		$targets = (array) ( $rebuild['langs'] ?? Options::targetLangs() );

		$scanned = 0;
		if ( ! empty( $data['scan'] ) ) {
			$ids = get_posts(
				array(
					'post_type'      => array( 'page', 'post' ),
					'post_status'    => 'publish',
					'posts_per_page' => 100,
					'fields'         => 'ids',
				)
			);
			foreach ( $ids as $pid ) {
				DomExtractor::extractBundle( (int) $pid, '', $targets );
				++$scanned;
			}
			CacheBridge::purgeAll();
		}

		return new \WP_REST_Response(
			array(
				'ok'         => true,
				'flushed'    => $flushed,
				'recompiled' => (int) ( $rebuild['recompiled'] ?? 0 ),
				'scanned'    => $scanned,
				'langs'      => $targets,
			),
			200
		);
	}

	/**
	 * 13b) POST `/snapshots/rebuild`: Rebuild O(1) PHP snapshots (optional `lang`), invalidate OPcache & purge EvolutionCache (v1.4.0).
	 */
	public static function postRebuildSnapshots( \WP_REST_Request $request ): \WP_REST_Response {
		$data = (array) $request->get_json_params();
		$lang = isset( $data['lang'] ) ? sanitize_key( (string) $data['lang'] ) : sanitize_key( (string) $request->get_param( 'lang' ) );
		$res  = BundleStore::rebuildSnapshots( $lang );
		return new \WP_REST_Response( $res, ! empty( $res['ok'] ) ? 200 : 400 );
	}

	/**
	 * 13c) POST `/audit/run`: Trigger manual site-wide missing-translation audit (chunked async by default, optional `full_site` / `sync` / `notify`) (v1.4.0).
	 */
	public static function postAuditRun( \WP_REST_Request $request ): \WP_REST_Response {
		$data     = (array) $request->get_json_params();
		$fullSite = ! empty( $data['full_site'] );
		$sync     = ! empty( $data['sync'] );
		$notify   = ! empty( $data['notify'] );
		if ( ! empty( $data['dismiss'] ) ) {
			UpgradeAuditor::dismissNotice();
			return new \WP_REST_Response( array( 'ok' => true, 'dismissed' => true ), 200 );
		}
		$res = UpgradeAuditor::startManualAudit( $fullSite, $sync, $notify );
		return new \WP_REST_Response( $res, ! empty( $res['ok'] ) ? 200 : 400 );
	}

	/**
	 * 13d) GET `/audit/status`: Inspect current or latest post-upgrade / manual audit state & findings (v1.4.0).
	 */
	public static function getAuditStatus(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'summary' => UpgradeAuditor::getSummary(),
				'state'   => UpgradeAuditor::getState(),
			),
			200
		);
	}

	/**
	 * 13e) POST `/audit/tick`: Advance 1 bounded audit batch synchronously (browser AJAX helper or AI agent takeover) (v1.4.2).
	 */
	public static function postAuditTick( \WP_REST_Request $request ): \WP_REST_Response {
		$data = (array) $request->get_json_params();
		$st   = UpgradeAuditor::getState();
		if ( 'running' !== (string) $st['status'] && ! empty( $data['auto_start'] ) ) {
			$started = UpgradeAuditor::startManualAudit( ! empty( $data['full_site'] ), false, false );
			if ( empty( $started['ok'] ) ) {
				return new \WP_REST_Response( $started, 400 );
			}
		}
		$next = UpgradeAuditor::runTick();
		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'summary' => UpgradeAuditor::getSummary(),
				'state'   => $next,
			),
			200
		);
	}

	/**
	 * 13f) POST `/audit/ignore-attr`: Permanently ignore a technical `data-*` attribute from Class-B audit hints (v1.4.2).
	 */
	public static function postAuditIgnoreAttr( \WP_REST_Request $request ): \WP_REST_Response {
		$data = (array) $request->get_json_params();
		if ( empty( $data ) ) {
			$data = (array) $request->get_body_params();
		}
		$attr = isset( $data['attr'] ) ? (string) $data['attr'] : (string) $request->get_param( 'attr' );
		$res  = UpgradeAuditor::ignoreDataAttr( $attr );
		return new \WP_REST_Response( $res, ! empty( $res['ok'] ) ? 200 : 400 );
	}

	/**
	 * 14A) GET `/import-trp`: Preview legacy TRP `status=2` vs `status=1` counts before importing (Q12).
	 */
	public static function getImportTrpPreview(): \WP_REST_Response {
		$tables = MigratorTrp::discoverTables();
		return new \WP_REST_Response(
			array(
				'ok'           => true,
				'default_mode' => (string) Options::get( 'trp_import_mode', 'human_only' ),
				'tables'       => $tables,
			),
			200
		);
	}

	/**
	 * 14B) POST `/import-trp`: Execute selective TRP import (`mode = human_only | all`).
	 */
	public static function postImportTrp( \WP_REST_Request $request ): \WP_REST_Response {
		$data = (array) $request->get_json_params();
		$mode = isset( $data['mode'] ) && 'all' === $data['mode'] ? 'all' : 'human_only';
		$res  = MigratorTrp::import( $mode );
		CacheBridge::purgeAll();
		return new \WP_REST_Response( $res, 200 );
	}

	/**
	 * 15) POST `/test-llm`: Live LLM connectivity check from Admin console (supports unsaved UI overrides).
	 */
	public static function postTestLlm( \WP_REST_Request $request ): \WP_REST_Response {
		$data = (array) $request->get_json_params();
		$res  = LlmClient::testConnection( self::extractLlmOverrides( $data ) );
		return new \WP_REST_Response( $res, ! empty( $res['ok'] ) ? 200 : 400 );
	}

	/**
	 * 16) POST `/profile/detect`: Auto-detect brand context & protected terms from Home / About / Contact.
	 * Supports preview (`apply=false`, default for Admin UI) OR direct apply (`apply=true`, for AI agents),
	 * always merging with existing manual `protected_terms` when `merge_terms` is true.
	 */
	public static function postDetectProfile( \WP_REST_Request $request ): \WP_REST_Response {
		$data       = (array) $request->get_json_params();
		$useLlm     = ! empty( $data['use_llm'] );
		$apply      = ! empty( $data['apply'] );
		$mergeTerms = ! array_key_exists( 'merge_terms', $data ) || ! empty( $data['merge_terms'] );

		$res    = BrandProfiler::detect( $useLlm );
		$merged = $mergeTerms
			? BrandProfiler::mergeProtectedTerms( (string) Options::get( 'protected_terms', '' ), (array) ( $res['terms'] ?? array() ) )
			: (string) ( $res['protected_terms'] ?? '' );

		$res['merged_protected_terms'] = $merged;
		$res['applied']                = false;

		if ( $apply && '' !== trim( (string) ( $res['brand_context'] ?? '' ) ) ) {
			Options::patch(
				array(
					'brand_context'   => (string) $res['brand_context'],
					'protected_terms' => $merged,
				)
			);
			$res['applied'] = true;
		}

		return new \WP_REST_Response( $res, 200 );
	}
}
