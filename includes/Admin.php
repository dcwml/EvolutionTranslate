<?php
/**
 * Evolution Suite VI 2.0 WP Admin Console (`V5` Leica Silver & Pure Monochrome):
 *  - P01=V5 Architectural Hairline Seal Logo + 20x20 WP Sidebar Menu SVG
 *  - P02=V5 Leica Silver (`#F4F4F5` / `#FFFFFF` / `#09090B` / `#18181B`) + 1% Micro-Signal Dots
 *  - P03=V1 12px/8px Airy Floating Sheet + `tabular-nums`
 *  - P04=V1 Airy Precision Dot Matrix in Masthead Corner
 *  - P05=V2 Apple Segmented Pill Track (`modern-web-guidance` `tabs` compliant)
 *  - P06=V1 Asymmetric Bento Cockpit + 95% Indexation Gate Matrix
 *  - P07=V3 Three-Column Pro Translation & Media/PDF Override Studio
 *  - P08=V1 Dual-Engine Takeover (Antigravity 0-Cost Prompt + Unattended Daily LLM + TRP Clean Import)
 *  - P09=V1 Live Interactive Frontend Switcher Customizer
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class Admin {

	const MENU_SLUG = 'evolution-translate';

	/**
	 * Register WP Admin menu, Settings API, and scoped assets.
	 */
	public static function boot(): void {
		add_action( 'admin_menu', array( __CLASS__, 'registerMenu' ) );
		add_action( 'admin_init', array( __CLASS__, 'registerSettings' ) );
		add_action( 'admin_init', array( __CLASS__, 'registerPostColumns' ), 99 );
		add_action( 'admin_head-edit.php', array( __CLASS__, 'renderPostColumnsCss' ) );
		add_action( 'admin_notices', array( __CLASS__, 'renderUpgradeAuditNotice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueueAssets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( EVOT_FILE ), array( __CLASS__, 'pluginActionLinks' ) );
	}

	/**
	 * Render V5 Leica-Silver WP Admin notice banner after a post-upgrade or manual site-wide audit (v1.4.0).
	 */
	public static function renderUpgradeAuditNotice(): void {
		if ( ! current_user_can( 'manage_options' ) || ! class_exists( __NAMESPACE__ . '\\UpgradeAuditor' ) ) {
			return;
		}
		if ( ! empty( $_GET['evot_dismiss_audit'] ) && ! empty( $_GET['_wpnonce'] ) && function_exists( 'wp_verify_nonce' ) && wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_GET['_wpnonce'] ) ), 'evot_dismiss_audit' ) ) {
			UpgradeAuditor::dismissNotice();
			return;
		}

		$st = UpgradeAuditor::getState();
		if ( 'idle' === (string) $st['status'] ) {
			return;
		}
		$toVer = (string) ( $st['to_version'] ?: EVOT_VERSION );
		if ( $toVer === (string) ( $st['dismissed_version'] ?? '' ) && 'running' !== (string) $st['status'] ) {
			return;
		}

		$isRunning   = ( 'running' === (string) $st['status'] );
		$classAPages = (int) $st['class_a_pages'];
		$classADirty = (int) $st['class_a_dirty_segments'];
		$classBCount = (int) $st['class_b_count'];
		$scanned     = (int) $st['scanned'];
		$total       = (int) $st['total_targets'];
		$resolved    = ! empty( $st['resolved_at'] );
		// v1.4.2: Only Class-A untranslated pages trigger red alert; pure Class-B hints never flag red.
		$hasIssues   = ( $classAPages > 0 ) && ! $resolved;

		$dashUrl    = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=dashboard#evotAuditCard' );
		$takeUrl    = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=takeover' );
		$dismissUrl = function_exists( 'wp_nonce_url' )
			? wp_nonce_url( add_query_arg( 'evot_dismiss_audit', '1' ), 'evot_dismiss_audit' )
			: '';

		$dotColor = $isRunning ? '#D97706' : ( $hasIssues ? '#E11D48' : '#0284C7' );
		echo '<div class="notice" style="background:#FFFFFF;border:1px solid #E4E4E7;border-left:3px solid #09090B;border-radius:10px;padding:12px 16px;margin:12px 20px 8px 0;color:#09090B;box-shadow:0 1px 2px rgba(9,9,11,.04);">';
		echo '<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">';
		echo '<div style="display:flex;align-items:center;gap:8px;font-size:13px;">';
		echo '<span style="width:7px;height:7px;border-radius:50%;background:' . esc_attr( $dotColor ) . ';display:inline-block;flex:none;"></span>';
		if ( $isRunning ) {
			echo '<strong>EvolutionTranslate v' . esc_html( $toVer ) . ' 全站扫描中 (' . $scanned . '/' . max( $scanned, $total ) . ')</strong>'
				. ' · 完成后将生成完整 AI 接管指令（若开启缓存导致 WP-Cron 较慢，可前往体检中心一键前台加速跑完）。';
		} elseif ( $hasIssues ) {
			echo '<strong>EvolutionTranslate v' . esc_html( $toVer ) . ' 全站漏翻体检发现待处理项</strong>'
				. ' · 已扫 <strong>' . $scanned . '</strong> 页：<strong>' . $classAPages . '</strong> 页待补翻（' . $classADirty . ' 段已自动入队）'
				. ( $classBCount > 0 ? ' · <strong>' . $classBCount . '</strong> 条只读 <code>data-*</code> 提示' : '' ) . '。';
		} else {
			echo '<strong>EvolutionTranslate v' . esc_html( $toVer ) . ' 全站漏翻体检通过</strong>'
				. ' · 已扫 <strong>' . $scanned . '</strong> 页，未发现 A 类待补翻内容' . ( $resolved ? '（此前漏翻项已全部补齐）' : '' )
				. ( $classBCount > 0 ? ' · 另有 ' . $classBCount . ' 条只读 <code>data-*</code> 属性参考提示' : '' ) . '。';
		}
		echo '</div>';
		echo '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">';
		echo '<a href="' . esc_url( $dashUrl ) . '" style="display:inline-block;padding:5px 11px;border-radius:7px;background:#09090B;color:#FFFFFF;font-size:12px;font-weight:600;text-decoration:none;">' . ( $isRunning ? '查看进度 / 前台加速跑完' : '查看体检报告' ) . '</a>';
		if ( ! $isRunning && $hasIssues ) {
			echo '<a href="' . esc_url( $takeUrl ) . '" style="display:inline-block;padding:5px 11px;border-radius:7px;background:#F4F4F5;border:1px solid #D4D4D8;color:#09090B;font-size:12px;font-weight:600;text-decoration:none;">一键补翻 / 复制完整接管指令</a>';
		}
		if ( '' !== $dismissUrl ) {
			echo '<a href="' . esc_url( $dismissUrl ) . '" style="font-size:12px;color:#71717A;text-decoration:none;padding:4px 6px;">忽略</a>';
		}
		echo '</div></div></div>';
	}

	/**
	 * Register O(1) "多语言状态" column across posts, pages, and public custom post types.
	 */
	public static function registerPostColumns(): void {
		if ( ! function_exists( 'get_post_types' ) ) {
			return;
		}
		$publicTypes = get_post_types( array( 'public' => true ), 'names' );
		foreach ( (array) $publicTypes as $pt ) {
			$pt = sanitize_key( (string) $pt );
			if ( '' === $pt || 'attachment' === $pt ) {
				continue;
			}
			add_filter( "manage_{$pt}_posts_columns", array( __CLASS__, 'addPostListColumn' ) );
			add_action( "manage_{$pt}_posts_custom_column", array( __CLASS__, 'renderPostListColumn' ), 10, 2 );
		}
	}

	/**
	 * Insert "多语言状态" column right before the date column in WP post/page list tables.
	 *
	 * @param array<string,string> $columns Existing columns.
	 * @return array<string,string>
	 */
	public static function addPostListColumn( array $columns ): array {
		$out      = array();
		$inserted = false;
		foreach ( $columns as $k => $label ) {
			if ( 'date' === $k && ! $inserted ) {
				$out['evot_i18n'] = '多语言状态';
				$inserted         = true;
			}
			$out[ $k ] = $label;
		}
		if ( ! $inserted ) {
			$out['evot_i18n'] = '多语言状态';
		}
		return $out;
	}

	/**
	 * Render O(1) coverage badge (reads OPcache `coverage.php`, zero extra SQL) in WP post/page list tables.
	 */
	public static function renderPostListColumn( string $column, int $post_id ): void {
		if ( 'evot_i18n' !== $column || $post_id <= 0 ) {
			return;
		}
		$targets = Options::targetLangs();
		if ( empty( $targets ) ) {
			echo '<span class="evot-col-muted">未启目标语</span>';
			return;
		}

		$status = function_exists( 'get_post_status' ) ? (string) get_post_status( $post_id ) : 'publish';
		if ( 'publish' !== $status ) {
			echo '<span class="evot-col-muted">未发布</span>';
			return;
		}

		$gate       = (int) Options::get( 'indexation_gate_pct', 95 );
		$readyCount = 0;
		$tips       = array();
		foreach ( $targets as $lc ) {
			$pct = BundleStore::getCoverage( $lc, $post_id );
			if ( $gate <= 0 || $pct >= (float) $gate ) {
				++$readyCount;
			}
			$tips[] = strtoupper( $lc ) . ' ' . round( $pct ) . '%';
		}

		$total     = count( $targets );
		$studioUrl = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=studio&post_id=' . $post_id );
		$tipAttr   = esc_attr( implode( ' · ', $tips ) );

		if ( $readyCount >= $total ) {
			echo '<a class="evot-col-badge is-ok" href="' . esc_url( $studioUrl ) . '" title="' . $tipAttr . '"><span class="evot-col-dot"></span>' . (int) $readyCount . '/' . (int) $total . ' 完稿</a>';
		} elseif ( $readyCount > 0 ) {
			echo '<a class="evot-col-badge is-warn" href="' . esc_url( $studioUrl ) . '" title="' . $tipAttr . '"><span class="evot-col-dot"></span>' . (int) $readyCount . '/' . (int) $total . ' 待补翻</a>';
		} else {
			echo '<a class="evot-col-badge is-err" href="' . esc_url( $studioUrl ) . '" title="' . $tipAttr . '"><span class="evot-col-dot"></span>0/' . (int) $total . ' 未翻译</a>';
		}
	}

	/**
	 * Minimal Leica-Silver styles scoped to WP post/page list tables (`edit.php`).
	 */
	public static function renderPostColumnsCss(): void {
		echo '<style>'
			. '.column-evot_i18n{width:128px;}'
			. '.evot-col-badge{display:inline-flex;align-items:center;gap:6px;padding:2px 8px;border-radius:999px;border:1px solid #E4E4E7;background:#FFFFFF;color:#09090B;font-size:11.5px;font-weight:600;text-decoration:none;white-space:nowrap;font-variant-numeric:tabular-nums;}'
			. '.evot-col-badge:hover{border-color:#09090B;color:#09090B;}'
			. '.evot-col-dot{width:6px;height:6px;border-radius:50%;display:inline-block;flex:none;}'
			. '.evot-col-badge.is-ok .evot-col-dot{background:#0284C7;}'
			. '.evot-col-badge.is-warn .evot-col-dot{background:#D97706;}'
			. '.evot-col-badge.is-err .evot-col-dot{background:#E11D48;}'
			. '.evot-col-muted{color:#71717A;font-size:12px;}'
			. '</style>';
	}

	/**
	 * Optional quick link & pending badge in WP Top Admin Bar for instant jump to Translation Studio / Takeover.
	 */
	public static function bootToolbar(): void {
		add_action(
			'admin_bar_menu',
			static function ( $wp_admin_bar ): void {
				if ( ! current_user_can( 'manage_options' ) || ! is_object( $wp_admin_bar ) ) {
					return;
				}
				$pendingPosts = method_exists( QueueWorker::class, 'countPublishedPendingPosts' )
					? QueueWorker::countPublishedPendingPosts()
					: QueueWorker::countPendingPosts();
				$auditSum     = class_exists( __NAMESPACE__ . '\\UpgradeAuditor' ) ? UpgradeAuditor::getSummary() : array();
				$auditIssues  = ! empty( $auditSum['has_issues'] );
				$url          = admin_url( 'admin.php?page=' . self::MENU_SLUG );
				if ( ! is_admin() && is_singular() ) {
					$url = add_query_arg(
						array(
							'tab'     => 'studio',
							'post_id' => (int) get_queried_object_id(),
						),
						$url
					);
				} elseif ( $pendingPosts > 0 ) {
					$url = add_query_arg( array( 'tab' => 'takeover' ), $url );
				} elseif ( $auditIssues ) {
					$url = add_query_arg( array( 'tab' => 'dashboard' ), $url ) . '#evotAuditCard';
				}

				$title = 'EvoTranslate · ' . strtoupper( Router::currentLang() );
				if ( $pendingPosts > 0 ) {
					$title .= ' <span style="display:inline-block;margin-left:5px;padding:0 6px;border-radius:999px;background:#E11D48;color:#FFFFFF;font-size:11px;font-weight:700;line-height:16px;vertical-align:middle;">'
						. (int) $pendingPosts . ' 待补翻</span>';
				} elseif ( $auditIssues ) {
					$title .= ' <span style="display:inline-block;margin-left:5px;padding:0 6px;border-radius:999px;background:#D97706;color:#FFFFFF;font-size:11px;font-weight:700;line-height:16px;vertical-align:middle;">体检提示</span>';
				}

				$wp_admin_bar->add_node(
					array(
						'id'    => 'evolution-translate',
						'title' => $title,
						'href'  => $url,
					)
				);

				if ( $pendingPosts > 0 ) {
					$wp_admin_bar->add_node(
						array(
							'id'     => 'evolution-translate-pending',
							'parent' => 'evolution-translate',
							'title'  => sprintf( '待 AI 补翻：%d 篇变更 → 前往接管页', (int) $pendingPosts ),
							'href'   => admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=takeover' ),
						)
					);
					$wp_admin_bar->add_node(
						array(
							'id'     => 'evolution-translate-studio',
							'parent' => 'evolution-translate',
							'title'  => '打开双语校对台',
							'href'   => admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=studio' ),
						)
					);
				}
			},
			95
		);
	}

	/**
	 * Add "控制台" & "双语校对台" action links on WP Plugins list screen.
	 *
	 * @param array<int,string> $links Existing links.
	 * @return array<int,string>
	 */
	public static function pluginActionLinks( array $links ): array {
		$main   = '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ) . '"><strong>控制台</strong></a>';
		$studio = '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=studio' ) ) . '">双语校对台</a>';
		array_unshift( $links, $main, $studio );
		return $links;
	}

	/**
	 * V5 Architectural Hairline Seal SVG (20x20 base64 data URI for WP Admin left menu).
	 */
	private static function menuIconDataUri(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="none">'
			. '<rect x="2" y="2" width="16" height="16" stroke="#a7aaad" stroke-width="1.5"/>'
			. '<path d="M5.5 6.5h9M5.5 10h5.5M5.5 13.5h9" stroke="#a7aaad" stroke-width="1.5"/>'
			. '<rect x="12.5" y="8.5" width="3" height="3" fill="#a7aaad"/>'
			. '</svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	/**
	 * V5 Architectural Hairline Seal SVG (36x36 Masthead emblem).
	 */
	public static function brandSealSvg( int $size = 36 ): string {
		return '<svg viewBox="0 0 36 36" width="' . $size . '" height="' . $size . '" fill="none" aria-hidden="true">'
			. '<rect x="1.5" y="1.5" width="33" height="33" rx="4" fill="#FFFFFF" stroke="#09090B" stroke-width="1.6"/>'
			. '<path d="M9.5 11.8h17M9.5 18h10.5M9.5 24.2h17" stroke="#09090B" stroke-width="1.85"/>'
			. '<rect x="22.5" y="15.4" width="5.2" height="5.2" fill="#09090B"/>'
			. '</svg>';
	}

	/**
	 * Register top-level WP Admin menu entry.
	 */
	public static function registerMenu(): void {
		add_menu_page(
			'EvolutionTranslate — 整页语义多语言控制台',
			'EvoTranslate',
			'manage_options',
			self::MENU_SLUG,
			array( __CLASS__, 'renderPage' ),
			self::menuIconDataUri(),
			59
		);
	}

	/**
	 * Register WP Settings API option group.
	 */
	public static function registerSettings(): void {
		register_setting(
			'evot_settings_group',
			Options::OPT,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Options::class, 'sanitize' ),
				'default'           => Options::defaults(),
			)
		);
	}

	/**
	 * Enqueue VI 2.0 CSS & JS strictly on the EvolutionTranslate admin page.
	 */
	public static function enqueueAssets( string $hook ): void {
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'evot-admin-vi2',
			add_query_arg( 'evot_v', EVOT_VERSION, plugins_url( 'includes/Assets/admin.css', EVOT_FILE ) ),
			array(),
			EVOT_VERSION
		);

		wp_enqueue_script(
			'evot-admin-vi2',
			add_query_arg( 'evot_v', EVOT_VERSION, plugins_url( 'includes/Assets/admin.js', EVOT_FILE ) ),
			array(),
			EVOT_VERSION,
			true
		);

		$catalog = Languages::catalog();
		$flags   = array();
		foreach ( array_keys( $catalog ) as $code ) {
			$flags[ $code ] = Languages::flagSvg( $code );
		}

		wp_localize_script(
			'evot-admin-vi2',
			'EVOT_ADMIN',
			array(
				'restUrl'      => esc_url_raw( rest_url( Rest::NS ) ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'siteUrl'      => home_url( '/' ),
				'sourceLang'   => Router::sourceLang(),
				'targetLangs'  => Options::targetLangs(),
				'catalog'      => $catalog,
				'flags'        => $flags,
				'initPostId'   => isset( $_GET['post_id'] ) ? (int) $_GET['post_id'] : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'initTab'      => isset( $_GET['tab'] ) ? sanitize_key( (string) $_GET['tab'] ) : 'dashboard', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			)
		);
	}

	/**
	 * Render the 5-Tab Evolution Suite VI 2.0 Console.
	 */
	public static function renderPage(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$opts           = Options::all();
		$pendingSummary = QueueWorker::getPendingSummary( 30 );
		$pendingPosts   = (int) ( $pendingSummary['pending_posts'] ?? 0 );
		$pendingJobs    = (int) ( $pendingSummary['pending_jobs'] ?? 0 );
		$stats          = BundleStore::stats();
		$catalog        = Languages::catalog();
		$targets    = Options::targetLangs();
		$trpTables  = MigratorTrp::discoverTables();
		$cacheReady = CacheBridge::isEvolutionCacheActive();
		$initTab    = isset( $_GET['tab'] ) ? sanitize_key( (string) $_GET['tab'] ) : 'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$validTabs  = array( 'dashboard', 'studio', 'switcher', 'glossary', 'takeover' );
		if ( ! in_array( $initTab, $validTabs, true ) ) {
			$initTab = 'dashboard';
		}

		// Compute aggregate coverage across tracked languages.
		$totalLocked  = 0;
		$totalSegs    = 0;
		$sumAvg       = 0.0;
		$countedLangs = 0;
		foreach ( $stats['languages'] as $lStat ) {
			$totalSegs   += (int) $lStat['total'];
			$totalLocked += (int) $lStat['locked'];
			if ( (int) $lStat['tracked_pages'] > 0 ) {
				$sumAvg += (float) $lStat['avg_coverage'];
				++$countedLangs;
			}
		}
		$globalPct = $countedLangs > 0 ? round( $sumAvg / $countedLangs, 1 ) : ( $totalSegs > 0 ? 100.0 : 0.0 );
		$ringDash  = round( 138 - ( 138 * min( 100.0, $globalPct ) / 100.0 ), 1 );
		$footKb    = round( ( (int) $stats['db_bytes'] + (int) $stats['snapshot_bytes'] ) / 1024, 1 );
		$footLabel = $footKb >= 1024 ? round( $footKb / 1024, 2 ) . ' MB' : max( 0.1, $footKb ) . ' KB';

		$restBase       = rtrim( rest_url( Rest::NS ), '/' );
		$auditState     = class_exists( __NAMESPACE__ . '\\UpgradeAuditor' ) ? UpgradeAuditor::getState() : array();
		$notifyState    = Notifier::getState();
		$adminEmail     = (string) get_option( 'admin_email', '' );
		$effRecipients  = Options::notifyRecipients();

		$aiPrompt = sprintf(
			"请连接我的网站 EvolutionTranslate 接口 %s（请求头 X-EvolutionTranslate-Key: %s），按 v1.5.0 省 token 协议一次性全站补齐翻译（绝不遗漏任意语种尾巴）：\n1）先调用 GET %s/audit/status：若 status 为 running，循环调用 POST %s/audit/tick 直到 done；\n2）调用 GET %s/queue/pending 查看待译篇数；\n3）循环领取工作包 GET %s/work?lang=all：返回全站跨页去重后的缺失段落（id 短号、s 原文、c 场景（省略即 body）、l 缺失语种（省略即包内全部语种）、tm 记忆参考），翻译规则 rules 每包只给一次。严格按 rules 执行 Track A（title/meta_desc/jsonld 按当地母语买手搜索意图重构，title ≤ 65、meta ≤ 158 字符）与 Track B（<b1>/<a1> 等占位标签必须成对完整保留，可按目标语序重排），型号 SKU、认证、电话原样保留；有 tm 时在其基础上最小改动；\n4）POST %s/work/submit 提交 {\"pkg\":\"<pkg>\",\"t\":{\"<id>\":{\"<语种>\":\"<译文>\"}}}（无需回传原文、哈希或 ctx，服务端自动锁定 status=2 并重算覆盖率）；若返回 rejected，按原因修正后用同一 pkg 重新提交这些 id；\n5）重复 3–4 直到 items 为空且 remaining_posts=0。内容多时可并行开 2–5 个子代理，各自 GET /work 领取各自的包（10 分钟租约保证互不重复）；\n6）仅当 /work 不可用（404，旧版插件）时，退回 GET %s/batches?lang=all&only_dirty=1&format=compact + POST %s/push（format=compact）；\n7）全站完成后，在本机 AI 工具中为本站建立每日定时巡检：先 GET %s/queue/pending，pending_posts=0 则静默结束，否则执行第 3–5 步（需要刷新边缘 CDN 时在 submit 中加 \"urls\":1 取回 purged_urls）。",
			$restBase,
			(string) $opts['api_key'],
			$restBase,
			$restBase,
			$restBase,
			$restBase,
			$restBase,
			$restBase,
			$restBase,
			$restBase
		);

		$incPrompt = sprintf(
			'请连接我的网站 EvolutionTranslate 接口 %s（请求头 X-EvolutionTranslate-Key: %s）：先确认 GET %s/audit/status 已为 done（若仍在 running 则循环调用 POST %s/audit/tick 推进至 done），再调用 GET %s/queue/pending（当前 %d 篇待补翻），然后循环 GET %s/work?lang=all 领取跨页去重工作包（rules 每包只给一次；按 id 精翻 l 列出的全部缺失语种，保留 <b1>/<a1> 占位标签与型号 SKU），POST %s/work/submit 提交 {"pkg":"<pkg>","t":{"<id>":{"<语种>":"<译文>"}}}（自动锁定 status=2），rejected 条目修正后用同一 pkg 重提，直到 items 为空；内容多时可并行多个子代理各自领取。仅当 /work 不可用时退回 GET %s/batches?lang=all&only_dirty=1&format=compact + POST %s/push（format=compact）。',
			$restBase,
			(string) $opts['api_key'],
			$restBase,
			$restBase,
			$restBase,
			max( 1, $pendingPosts ),
			$restBase,
			$restBase,
			$restBase,
			$restBase
		);

		$tabs = array(
			'dashboard' => '概览与 95% 收录大盘',
			'studio'    => '按页三栏双语校对台',
			'switcher'  => '语种与前端切换器',
			'glossary'  => '品牌语义、术语锁与 SEO',
			'takeover'  => 'AI 接管 & 自动队列',
		);
		?>
		<div class="wrap evos-wrap" id="evosApp">
			<!-- P05=V2 Masthead + P04=V1 Airy Dot Matrix Corner + Apple Segmented Pill Track -->
			<header class="evos-masthead">
				<div class="evos-masthead__top">
					<div class="evos-brand">
						<?php echo self::brandSealSvg( 38 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<div>
							<div class="evos-brand__row">
								<h1 class="evos-brand__title">EvolutionTranslate</h1>
								<span class="evos-mono evos-ver">v<?php echo esc_html( EVOT_VERSION ); ?></span>
								<span class="evos-chip">
									<span class="evos-dot <?php echo ! empty( $opts['enabled'] ) ? 'evos-dot--ok' : 'evos-dot--warn'; ?>"></span>
									<?php echo ! empty( $opts['enabled'] ) ? 'O(1) 编译态引擎运行中' : '已暂停前台接管'; ?>
								</span>
								<?php if ( $cacheReady ) : ?>
									<span class="evos-chip"><span class="evos-dot evos-dot--ok"></span>EvolutionCache 已握手</span>
								<?php endif; ?>
							</div>
							<p class="evos-brand__sub">
								母本语言：<strong><?php echo esc_html( strtoupper( (string) $opts['source_lang'] ) ); ?></strong>
								· 已启用 <strong><?php echo count( $targets ); ?></strong> 个目标语种
								· Google 收录门禁：<strong>&ge;<?php echo (int) $opts['indexation_gate_pct']; ?>% 放行</strong>
							</p>
						</div>
					</div>
					<div class="evos-masthead__actions">
						<button type="button" class="evos-btn evos-btn--sec" id="evotBtnScanCompile">扫描覆盖率 &amp; 重编译快照</button>
						<button type="button" class="evos-btn evos-btn--pri" id="evotBtnRunQueue">
							推进待译队列 (<span class="evos-num" id="evotQueueBadge"><?php echo (int) $pendingJobs; ?></span>)
						</button>
					</div>
				</div>

				<!-- modern-web-guidance `tabs` compliant Apple Segmented Pill Track -->
				<div class="evos-pill-scroller">
					<div class="evos-tablist" role="tablist" aria-label="EvolutionTranslate 控制台导航" focusgroup="tablist nomemory">
						<?php foreach ( $tabs as $tKey => $tLabel ) : ?>
							<?php $isSel = ( $tKey === $initTab ); ?>
							<button
								type="button"
								role="tab"
								id="evot-tab-<?php echo esc_attr( $tKey ); ?>"
								class="evos-tab"
								data-tab="<?php echo esc_attr( $tKey ); ?>"
								aria-selected="<?php echo $isSel ? 'true' : 'false'; ?>"
								aria-controls="evot-panel-<?php echo esc_attr( $tKey ); ?>"
								tabindex="<?php echo $isSel ? '0' : '-1'; ?>"
								<?php echo $isSel ? 'focusgroupstart' : ''; ?>
							><?php echo esc_html( $tLabel ); ?></button>
						<?php endforeach; ?>
					</div>
				</div>
			</header>

			<div class="evos-panels-stack">
				<!-- ============================================================
				     TAB 1: P06=V1 Asymmetric Bento Cockpit + 95% Gate Matrix
				     ============================================================ -->
				<section
					role="tabpanel"
					id="evot-panel-dashboard"
					aria-labelledby="evot-tab-dashboard"
					class="evos-tabpanel"
					<?php echo 'dashboard' === $initTab ? '' : 'hidden="until-found"'; ?>
				>
					<div class="evos-panel-inner">
						<div class="evos-bento">
							<div class="evos-card evos-bento__hero">
								<div class="evos-flex-between">
									<div>
										<div class="evos-lbl">整站多语语义覆盖率 &amp; 收录门禁</div>
										<div class="evos-kpi evos-num"><?php echo esc_html( (string) $globalPct ); ?>%</div>
										<div class="evos-hint">&ge;<?php echo (int) $opts['indexation_gate_pct']; ?>% 自动开放 <code class="evos-mono">index,follow</code> 并入 Sitemap</div>
									</div>
									<svg viewBox="0 0 56 56" width="56" height="56" aria-hidden="true">
										<circle cx="28" cy="28" r="22" fill="none" stroke="var(--evos-surface-2)" stroke-width="5"/>
										<circle cx="28" cy="28" r="22" fill="none" stroke="var(--evos-ink)" stroke-width="5" stroke-dasharray="138" stroke-dashoffset="<?php echo esc_attr( (string) $ringDash ); ?>" stroke-linecap="round" transform="rotate(-90 28 28)"/>
										<text x="28" y="31.5" text-anchor="middle" font-size="11" font-weight="700" fill="var(--evos-ink)"><?php echo count( $targets ); ?> 语</text>
									</svg>
								</div>
							</div>

							<div class="evos-card">
								<div class="evos-flex-between">
									<span class="evos-icon-box">
										<svg viewBox="0 0 16 16" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"><rect x="3.2" y="7.2" width="9.6" height="6.5" rx="1.6"/><path d="M5.3 7.2V5.1a2.7 2.7 0 0 1 5.4 0v2.1"/></svg>
									</span>
									<span class="evos-chip"><span class="evos-dot evos-dot--ok"></span>SHA-1 锁定</span>
								</div>
								<div class="evos-lbl evos-mt-10">永久锁定与总译文段数</div>
								<div class="evos-kpi-sm evos-num"><?php echo (int) $totalLocked; ?> / <?php echo (int) $totalSegs; ?></div>
							</div>

							<div class="evos-card">
								<div class="evos-flex-between">
									<span class="evos-icon-box">
										<svg viewBox="0 0 16 16" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"><path d="M8.8 2L3.8 9h4l-.6 5 5-7h-4l.6-5z"/></svg>
									</span>
									<span class="evos-chip">已完成 <?php echo (int) $stats['queue']['done']; ?></span>
								</div>
								<div class="evos-lbl evos-mt-10">异步新文章待译队列</div>
								<div class="evos-kpi-sm evos-num"><?php echo (int) $pendingJobs; ?> 项（<?php echo (int) $pendingPosts; ?> 篇）</div>
							</div>

							<div class="evos-card">
								<div class="evos-flex-between">
									<span class="evos-icon-box">
										<svg viewBox="0 0 16 16" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="8" cy="4.2" rx="4.8" ry="2"/><path d="M3.2 4.2v7.6c0 1.1 2.15 2 4.8 2s4.8-.9 4.8-2V4.2"/><path d="M3.2 8c0 1.1 2.15 2 4.8 2s4.8-.9 4.8-2"/></svg>
									</span>
									<span class="evos-chip"><?php echo (int) $stats['snapshot_files']; ?> 个快照</span>
								</div>
								<div class="evos-lbl evos-mt-10">存储与快照净占用 (0 慢查询)</div>
								<div class="evos-kpi-sm evos-num"><?php echo esc_html( $footLabel ); ?></div>
							</div>
						</div>

						<div class="evos-card evos-mt-14">
							<div class="evos-card__head">
								<h2>目标语种覆盖率与 95% Google 收录门禁矩阵</h2>
								<span class="evos-hint">未达 <?php echo (int) $opts['indexation_gate_pct']; ?>% 完稿度的外语页自动输出 noindex 并从 hreflang / Sitemap 隔离</span>
							</div>
							<div class="evos-tbl-wrap">
								<table class="evos-tbl">
									<thead>
										<tr>
											<th>目标语种</th>
											<th>路径前缀</th>
											<th>平均完稿进度</th>
											<th>Google 收录门禁状态</th>
											<th class="evos-num-col">已放行页数</th>
											<th class="evos-num-col">门禁保护中</th>
											<th class="evos-num-col">已存段落 (永久锁)</th>
										</tr>
									</thead>
									<tbody>
										<?php foreach ( $targets as $lc ) : ?>
											<?php
											$meta  = Languages::get( $lc );
											$lStat = $stats['languages'][ $lc ] ?? array( 'total' => 0, 'locked' => 0, 'indexed_pages' => 0, 'guarded_pages' => 0, 'avg_coverage' => 0.0, 'tracked_pages' => 0 );
											$pct   = (float) $lStat['avg_coverage'];
											$isOk  = ( (int) $lStat['tracked_pages'] > 0 && $pct >= (float) $opts['indexation_gate_pct'] );
											?>
											<tr>
												<td>
													<span class="evos-lang-cell">
														<?php echo Languages::flagSvg( $lc ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
														<strong><?php echo esc_html( $meta ? $meta['native'] : $lc ); ?></strong>
														<span class="evos-muted">(<?php echo esc_html( $meta ? $meta['name_zh'] : $lc ); ?>)</span>
													</span>
												</td>
												<td class="evos-mono">
													/<?php echo esc_html( $lc ); ?>/
													<?php if ( Languages::isRtl( $lc ) ) : ?>
														<span class="evos-chip evos-chip--xs">RTL</span>
													<?php endif; ?>
												</td>
												<td style="min-width:160px;">
													<div class="evos-prog-row">
														<div class="evos-prog"><div class="evos-prog__bar" style="width:<?php echo esc_attr( (string) min( 100, $pct ) ); ?>%;"></div></div>
														<span class="evos-mono"><?php echo esc_html( (string) $pct ); ?>%</span>
													</div>
												</td>
												<td>
													<span class="evos-chip">
														<span class="evos-dot <?php echo $isOk ? 'evos-dot--ok' : 'evos-dot--warn'; ?>"></span>
														<?php
														if ( 0 === (int) $lStat['tracked_pages'] ) {
															echo '待首次扫描或接管';
														} elseif ( $isOk ) {
															echo '已放行 Sitemap · index';
														} else {
															echo '门禁保护中 · noindex';
														}
														?>
													</span>
												</td>
												<td class="evos-mono evos-num-col"><?php echo (int) $lStat['indexed_pages']; ?></td>
												<td class="evos-mono evos-num-col"><?php echo (int) $lStat['guarded_pages']; ?></td>
												<td class="evos-mono evos-num-col"><?php echo (int) $lStat['total']; ?> (<?php echo (int) $lStat['locked']; ?>)</td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							</div>
						</div>

						<!-- v1.5.2 Transparent Pending Queue Breakdown (shows WHY each post is queued & last modified time) -->
						<?php
						$pendingPreview = $pendingPosts > 0 ? QueueWorker::getPendingSummary( 15, true ) : array( 'items' => array(), 'pending_posts' => 0 );
						$pendingItems   = (array) ( $pendingPreview['items'] ?? array() );
						if ( ! empty( $pendingItems ) ) :
							$pubPendingCnt = QueueWorker::countPublishedPendingPosts();
							$schPendingCnt = max( 0, (int) $pendingPreview['pending_posts'] - $pubPendingCnt );
							?>
							<div class="evos-card evos-mt-14" id="evotPendingQueueCard">
								<div class="evos-card__head">
									<div>
										<h2>当前待补翻队列明细（变更透明溯源）</h2>
										<p class="evos-hint">每次换图改 <code>alt</code>、微调文案或发布新文章都会实时进入本队列；本机定时巡检或模式 B 队列会自动静默补齐，无需人工逐篇核查。</p>
									</div>
									<span class="evos-chip">
										<span class="evos-dot <?php echo $pubPendingCnt > 0 ? 'evos-dot--warn' : 'evos-dot--ok'; ?>"></span>
										<?php
										echo '已发布待补 ' . (int) $pubPendingCnt . ' 篇';
										if ( $schPendingCnt > 0 ) {
											echo ' · 定时预翻 ' . (int) $schPendingCnt . ' 篇';
										}
										?>
									</span>
								</div>
								<div class="evos-tbl-wrap evos-mt-10">
									<table class="evos-tbl">
										<thead>
											<tr>
												<th>页面 / 文章</th>
												<th>入队原因与变动详情</th>
												<th style="width:142px;">最后修改时间</th>
												<th class="evos-num-col" style="width:92px;">最低覆盖率</th>
											</tr>
										</thead>
										<tbody>
											<?php foreach ( $pendingItems as $pi ) : ?>
												<?php
												$piMod = (string) ( $pi['post_modified'] ?? '' );
												if ( '' === $piMod ) {
													$piMod = (string) ( $pi['updated_at'] ?? '' );
												}
												$piModShort = strlen( $piMod ) >= 16 ? substr( $piMod, 0, 16 ) : $piMod;
												?>
												<tr>
													<td>
														<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=studio&post_id=' . (int) ( $pi['post_id'] ?? 0 ) ) ); ?>" style="color:var(--evos-ink);font-weight:600;text-decoration:none;">
															<?php echo esc_html( '' !== trim( (string) ( $pi['title'] ?? '' ) ) ? (string) $pi['title'] : ( 'Post #' . (int) ( $pi['post_id'] ?? 0 ) ) ); ?>
														</a>
													</td>
													<td><?php echo esc_html( (string) ( $pi['change_summary'] ?? '待补翻' ) ); ?></td>
													<td class="evos-mono"><?php echo esc_html( $piModShort ); ?></td>
													<td class="evos-mono evos-num-col"><?php echo esc_html( (string) round( (float) ( $pi['min_coverage'] ?? 0 ), 1 ) ); ?>%</td>
												</tr>
											<?php endforeach; ?>
										</tbody>
									</table>
								</div>
							</div>
						<?php endif; ?>

						<!-- v1.4.0 Post-Upgrade / On-Demand Site-Wide Missing Translation Audit Card -->
						<?php
						$auStatus    = (string) ( $auditState['status'] ?? 'idle' );
						$auScanned   = (int) ( $auditState['scanned'] ?? 0 );
						$auTotal     = (int) ( $auditState['total_targets'] ?? 0 );
						$auClassA    = (int) ( $auditState['class_a_pages'] ?? 0 );
						$auDirtySeg  = (int) ( $auditState['class_a_dirty_segments'] ?? 0 );
						$auClassB    = (int) ( $auditState['class_b_count'] ?? 0 );
						$auFindingsA = (array) ( $auditState['findings_a'] ?? array() );
						$auFindingsB = (array) ( $auditState['findings_b'] ?? array() );
						$auResolved  = ! empty( $auditState['resolved_at'] );
						$auIsRunning = ( 'running' === $auStatus );
						// v1.4.2: Only Class-A missing translations flag red; Class-B read-only hints stay calm neutral/blue.
						$auDotCls    = $auIsRunning ? 'evos-dot--warn' : ( ( $auClassA > 0 && ! $auResolved ) ? 'evos-dot--err' : 'evos-dot--ok' );
						$auScanLabel = $auScanned . '/' . max( $auScanned, $auTotal );
						?>
						<div class="evos-card evos-mt-14" id="evotAuditCard" data-audit-status="<?php echo esc_attr( $auStatus ); ?>">
							<div class="evos-card__head">
								<div>
									<h2>全站漏翻与 data-* 属性体检中心（v1.5.3）</h2>
									<p class="evos-hint">插件升级后自动异步分片巡检（打开本页自动每 2 秒静默推进直至完成），仅 A 类待译页标红；B 类经外语页二次核验消误报并默认折叠展示。</p>
								</div>
								<span class="evos-chip" id="evotAuditStatusChip">
									<span class="evos-dot <?php echo esc_attr( $auDotCls ); ?>"></span>
									<?php
									if ( $auIsRunning ) {
										echo '扫描中 (' . esc_html( $auScanLabel ) . ')';
									} elseif ( 'done' === $auStatus ) {
										if ( $auClassA > 0 && ! $auResolved ) {
											echo 'A类待补翻 ' . $auClassA . ' 页';
										} else {
											echo '全站无未译内容';
										}
									} else {
										echo '待运行体检';
									}
									?>
								</span>
							</div>

							<div class="evos-btn-row evos-mt-10" style="flex-wrap:wrap;">
								<?php if ( $auIsRunning ) : ?>
									<button type="button" class="evos-btn evos-btn--pri" id="evotBtnAuditTickLoop">暂停自动推进</button>
									<button type="button" class="evos-btn evos-btn--sec" id="evotBtnCopyAuditPrompt" disabled title="全站扫描完成后将自动解锁完整接管指令">扫描中 (<?php echo esc_html( $auScanLabel ); ?>)，完成后可一键复制</button>
								<?php else : ?>
									<button type="button" class="evos-btn evos-btn--pri" id="evotBtnRunAudit">手动重跑全站体检</button>
									<button type="button" class="evos-btn evos-btn--sec" id="evotBtnRunAuditFull">深度全量体检（扩大上限）</button>
									<button type="button" class="evos-btn evos-btn--sec" id="evotBtnCopyAuditPrompt" data-prompt="<?php echo esc_attr( $incPrompt ); ?>">复制给 AI Agent 的一键接管指令</button>
								<?php endif; ?>
								<button type="button" class="evos-btn evos-btn--sec" id="evotBtnRebuildSnapshots">重建全部 O(1) 快照并清缓存</button>
							</div>
							<div id="evotAuditTickBox" style="<?php echo $auIsRunning ? 'display:block;' : 'display:none;'; ?>margin-top:10px;padding:10px 12px;border:1px solid var(--evos-border);border-radius:8px;background:var(--evos-page);font-size:12.5px;">
								<?php if ( $auIsRunning ) : ?>
									正在后台自动分片推进体检（<?php echo esc_html( $auScanLabel ); ?>），保持本页打开将每 2 秒静默推进一批直至完成…
								<?php endif; ?>
							</div>

							<?php
							$auFetchFailed     = (int) ( $auditState['fetch_failed_count'] ?? 0 );
							$auRedirectedCount = (int) ( $auditState['redirected_count'] ?? 0 );
							$auRedirectedUrls  = (array) ( $auditState['redirected_urls'] ?? array() );
							?>
							<?php if ( $auFetchFailed > 0 && ! $auIsRunning ) : ?>
								<p class="evos-hint evos-mt-10" style="color:#B45309;margin-bottom:0;">
									提示：本次扫描中有 <strong><?php echo $auFetchFailed; ?></strong> 个页面抓取失败或触发保护（已自动保留原覆盖率，未被降级）；可在「AI 接管 &amp; 自动队列」调高源页抓取超时或使用 <code>POST /recheck</code> 传入 HTML 精准复检。
								</p>
							<?php endif; ?>
							<?php if ( $auRedirectedCount > 0 && ! $auIsRunning ) : ?>
								<details class="evos-mt-10" style="border:1px solid var(--evos-border);border-radius:8px;padding:8px 12px;background:var(--evos-page);">
									<summary style="cursor:pointer;font-size:12px;color:#52525B;list-style:none;">
										已自动跳过 <strong><?php echo $auRedirectedCount; ?></strong> 个 301/302 重定向老页面（无需重复翻译，不影响收录 · 点击查看明细）
									</summary>
									<ul style="margin:8px 0 0 16px;font-size:12px;color:#52525B;">
										<?php foreach ( array_slice( $auRedirectedUrls, 0, 20 ) as $ru ) : ?>
											<li>
												<span class="evos-mono">[<?php echo (int) ( $ru['http_code'] ?? 301 ); ?>]</span>
												<?php echo esc_html( (string) ( $ru['title'] ?? ( '#' . (int) ( $ru['post_id'] ?? 0 ) ) ) ); ?>
												<?php if ( ! empty( $ru['target'] ) ) : ?>
													&rarr; <code class="evos-mono"><?php echo esc_html( (string) $ru['target'] ); ?></code>
												<?php endif; ?>
											</li>
										<?php endforeach; ?>
									</ul>
								</details>
							<?php endif; ?>

							<?php if ( $auResolved && ! $auIsRunning ) : ?>
								<?php $auResPages = (int) ( $auditState['resolved_pages'] ?? 0 ); ?>
								<p class="evos-hint evos-mt-10" style="margin-bottom:0;">
									此前检出的<?php echo $auResPages > 0 ? ' <strong>' . $auResPages . '</strong> 页' : ''; ?> A 类待补翻内容已全部翻译锁定并清零，当前无残留待翻项。
								</p>
							<?php elseif ( ! empty( $auFindingsA ) && $auClassA > 0 ) : ?>
								<div class="evos-mt-14">
									<div class="evos-lbl" style="margin-bottom:6px;">A 类 · 可直接补翻页面（共 <?php echo $auClassA; ?> 页 / <?php echo $auDirtySeg; ?> 段，已自动入队）</div>
									<div class="evos-tbl-wrap">
										<table class="evos-tbl">
											<thead>
												<tr>
													<th>页面 / 文章</th>
													<th>变动详情 / 最后修改</th>
													<th>待补翻语种</th>
													<th class="evos-num-col">脏段数</th>
													<th class="evos-num-col">最低覆盖率</th>
												</tr>
											</thead>
											<tbody>
												<?php foreach ( array_slice( $auFindingsA, 0, 20 ) as $fa ) : ?>
													<?php
													$faSum = (string) ( $fa['change_summary'] ?? '' );
													$faMod = (string) ( $fa['post_modified'] ?? '' );
													$faModShort = strlen( $faMod ) >= 16 ? substr( $faMod, 0, 16 ) : $faMod;
													?>
													<tr>
														<td>
															<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=studio&post_id=' . (int) ( $fa['post_id'] ?? 0 ) ) ); ?>" style="color:var(--evos-ink);font-weight:600;text-decoration:none;">
																<?php echo esc_html( (string) ( $fa['title'] ?? '#' ) ); ?>
															</a>
														</td>
														<td>
															<span><?php echo esc_html( '' !== $faSum ? $faSum : '待补翻' ); ?></span>
															<?php if ( '' !== $faModShort ) : ?>
																<span class="evos-muted evos-mono" style="margin-left:6px;font-size:11.5px;"><?php echo esc_html( $faModShort ); ?></span>
															<?php endif; ?>
														</td>
														<td class="evos-mono"><?php echo esc_html( implode( ', ', array_map( 'strtoupper', (array) ( $fa['langs'] ?? array() ) ) ) ); ?></td>
														<td class="evos-mono evos-num-col"><?php echo (int) ( $fa['dirty_count'] ?? 0 ); ?></td>
														<td class="evos-mono evos-num-col"><?php echo esc_html( (string) round( (float) ( $fa['min_coverage'] ?? 0 ), 1 ) ); ?>%</td>
													</tr>
												<?php endforeach; ?>
											</tbody>
										</table>
									</div>
								</div>
							<?php endif; ?>

							<?php if ( ! empty( $auFindingsB ) ) : ?>
								<details class="evos-mt-14" id="evotAuditClassBWrap" style="border:1px solid var(--evos-border);border-radius:10px;padding:10px 12px;background:var(--evos-page);">
									<summary style="cursor:pointer;font-size:12.5px;font-weight:600;color:#52525B;list-style:none;">
										开发者参考提示（不影响收录与翻译，共 <span id="evotAuditClassBCnt"><?php echo $auClassB; ?></span> 条 · 点击展开查看或一键忽略）
									</summary>
									<div class="evos-tbl-wrap evos-mt-10" style="background:#FFFFFF;border-radius:8px;">
										<table class="evos-tbl" id="evotAuditClassBTable">
											<thead>
												<tr>
													<th>所在页面</th>
													<th>属性名</th>
													<th>内容摘录（建议改用 data-evot-* 或直接忽略技术属性）</th>
													<th style="width:124px;">操作</th>
												</tr>
											</thead>
											<tbody>
												<?php foreach ( array_slice( $auFindingsB, 0, 15 ) as $fb ) : ?>
													<?php $fbAttr = (string) ( $fb['attr'] ?? '' ); ?>
													<tr data-classb-attr="<?php echo esc_attr( $fbAttr ); ?>">
														<td><?php echo esc_html( (string) ( $fb['title'] ?? '#' ) ); ?></td>
														<td class="evos-mono"><?php echo esc_html( $fbAttr ); ?></td>
														<td><?php echo esc_html( (string) ( $fb['sample'] ?? '' ) ); ?></td>
														<td>
															<button type="button" class="evos-btn evos-btn--sec" style="padding:4px 9px;font-size:11.5px;" data-ignore-attr="<?php echo esc_attr( $fbAttr ); ?>">忽略此类属性</button>
														</td>
													</tr>
												<?php endforeach; ?>
											</tbody>
										</table>
									</div>
								</details>
							<?php endif; ?>
						</div>
					</div>
				</section>

				<!-- ============================================================
				     TAB 2: P07=V3 Three-Column Pro Translation & Media Studio
				     ============================================================ -->
				<section
					role="tabpanel"
					id="evot-panel-studio"
					aria-labelledby="evot-tab-studio"
					class="evos-tabpanel"
					<?php echo 'studio' === $initTab ? '' : 'hidden="until-found"'; ?>
				>
					<div class="evos-panel-inner">
						<div class="evos-card evos-studio">
							<!-- Column 1: Page Directory -->
							<aside class="evos-studio__nav">
								<div class="evos-studio__head">
									<strong>① 页面与文章目录</strong>
								</div>
								<input type="search" id="evotStudioSearch" class="evos-input" placeholder="搜索标题或 URL 路径..." />
								<div class="evos-studio__langbar" id="evotStudioLangPills">
									<?php foreach ( $targets as $idx => $lc ) : ?>
										<button type="button" class="evos-lang-pill <?php echo 0 === $idx ? 'is-active' : ''; ?>" data-studio-lang="<?php echo esc_attr( $lc ); ?>">
											<?php echo esc_html( strtoupper( $lc ) ); ?>
										</button>
									<?php endforeach; ?>
								</div>
								<div class="evos-studio__list" id="evotStudioPageList">
									<div class="evos-muted" style="padding:12px 4px;">正在加载页面清单...</div>
								</div>
							</aside>

							<!-- Column 2: Bilingual Segment & Media Override Editor -->
							<div class="evos-studio__main">
								<div class="evos-flex-between evos-studio__toolbar">
									<div>
										<strong id="evotStudioCurTitle">② 选择左侧任意页面开始精校</strong>
										<span class="evos-mono evos-muted" id="evotStudioCurUrl" style="margin-inline-start:8px;"></span>
									</div>
									<div class="evos-seg">
										<button type="button" class="is-on" data-studio-sub="segments">双语整段 &amp; TDK</button>
										<button type="button" data-studio-sub="media">带字图 / 外语 PDF 替换</button>
									</div>
								</div>

								<div id="evotStudioEditorBody" class="evos-studio__body">
									<div class="evos-empty">点击左侧目录中的任意页面或文章，即可在此处编辑母语 SEO Title/Meta、带 <code>&lt;b1&gt;/&lt;a1&gt;</code> 标签重排的整句译文与外语专属 PDF 画册。</div>
								</div>
							</div>

							<!-- Column 3: Glossary Locks & 95% Gate Guardrail -->
							<aside class="evos-studio__rail">
								<div class="evos-studio__head"><strong>③ 门禁护栏 &amp; 术语锁</strong></div>
								<div class="evos-rail-block">
									<div class="evos-lbl">当前页 95% 收录门禁状态</div>
									<div id="evotStudioGateChip" class="evos-mt-6"><span class="evos-chip">未选定页面</span></div>
								</div>
								<div class="evos-rail-block">
									<div class="evos-lbl">本页命中禁译品牌 / SKU 锁</div>
									<div id="evotStudioSkuCloud" class="evos-sku-cloud evos-mt-6">
										<span class="evos-muted">自动检测型号代码</span>
									</div>
								</div>
								<div class="evos-rail-block">
									<button type="button" class="evos-btn evos-btn--pri evos-w-full" id="evotBtnSaveStudio" disabled>保存整页并刷缓存</button>
									<button type="button" class="evos-btn evos-btn--sec evos-w-full evos-mt-8" id="evotBtnRetranslatePage" disabled>AI 按当前规则重翻本页</button>
									<a href="#" target="_blank" rel="noopener" id="evotStudioPreviewLink" class="evos-btn evos-btn--sec evos-w-full evos-mt-8" style="justify-content:center;text-decoration:none;">新窗口预览外语页 &nearr;</a>
								</div>
							</aside>
						</div>
					</div>
				</section>

				<!-- ============================================================
				     TAB 3: P09=V1 Languages & Live Frontend Switcher Sandbox
				     ============================================================ -->
				<section
					role="tabpanel"
					id="evot-panel-switcher"
					aria-labelledby="evot-tab-switcher"
					class="evos-tabpanel"
					<?php echo 'switcher' === $initTab ? '' : 'hidden="until-found"'; ?>
				>
					<div class="evos-panel-inner">
						<form method="post" action="options.php" class="evos-form">
							<?php settings_fields( 'evot_settings_group' ); ?>
							<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_form_submit]" value="1" />
							<?php foreach ( array( 'enabled', 'target_langs', 'switcher_show_flags', 'switcher_auto_menu', 'switcher_floating_on', 'browser_lang_hint', 'compat_trp_shortcode' ) as $tf ) : ?>
								<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_tab_fields][]" value="<?php echo esc_attr( $tf ); ?>" />
							<?php endforeach; ?>

							<div class="evos-grid-2">
								<div class="evos-card">
									<div class="evos-card__head">
										<h2>启用目标语种（全语种保持干净英文 URL Slug）</h2>
										<label class="evos-toggle">
											<input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[enabled]" value="1" <?php checked( 1, (int) $opts['enabled'] ); ?> />
											<span>启用前台多语路由</span>
										</label>
									</div>
									<div class="evos-field">
										<label class="evos-lbl">网站母本默认语言（无前缀根路径）</label>
										<select name="<?php echo esc_attr( Options::OPT ); ?>[source_lang]" class="evos-select">
											<?php foreach ( $catalog as $cKey => $cMeta ) : ?>
												<option value="<?php echo esc_attr( $cKey ); ?>" <?php selected( $opts['source_lang'], $cKey ); ?>>
													<?php echo esc_html( $cMeta['upper'] . ' — ' . $cMeta['native'] . ' (' . $cMeta['name_zh'] . ')' ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</div>
									<div class="evos-lang-grid evos-mt-10">
										<?php foreach ( $catalog as $cKey => $cMeta ) : ?>
											<?php if ( $cKey === $opts['source_lang'] ) continue; ?>
											<label class="evos-lang-chk">
												<input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[target_langs][]" value="<?php echo esc_attr( $cKey ); ?>" <?php checked( in_array( $cKey, $targets, true ) ); ?> />
												<?php echo Languages::flagSvg( $cKey ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
												<span><strong><?php echo esc_html( $cMeta['upper'] ); ?></strong> · <?php echo esc_html( $cMeta['name_zh'] ); ?></span>
											</label>
										<?php endforeach; ?>
									</div>
								</div>

								<div class="evos-card">
									<div class="evos-card__head">
										<h2>前端 5 套语言切换器配置 &amp; 实时预览沙盒</h2>
										<span class="evos-chip">短代码 <code>[language-switcher]</code> 已兼容</span>
									</div>

									<div class="evos-fe-sandbox" id="evotFePreviewBox">
										<div class="evos-muted evos-mono" style="font-size:11.5px;">HOST HEADER PREVIEW</div>
										<div id="evotFePreviewMount"></div>
									</div>

									<div class="evos-grid-2 evos-mt-14">
										<div class="evos-field">
											<label class="evos-lbl">切换器预置形态</label>
											<select name="<?php echo esc_attr( Options::OPT ); ?>[switcher_preset]" id="evotSwPreset" class="evos-select">
												<option value="v1" <?php selected( $opts['switcher_preset'], 'v1' ); ?>>V1 · 白底细框矢量国旗+简称下拉 (定稿默认)</option>
												<option value="v2" <?php selected( $opts['switcher_preset'], 'v2' ); ?>>V2 · 极简建筑横排文字栏 (EN / FR / ES)</option>
												<option value="v3" <?php selected( $opts['switcher_preset'], 'v3' ); ?>>V3 · 深色海报顶栏磨砂反白下拉</option>
												<option value="v4" <?php selected( $opts['switcher_preset'], 'v4' ); ?>>V4 · 底角精致悬浮胶囊</option>
												<option value="v5" <?php selected( $opts['switcher_preset'], 'v5' ); ?>>V5 · 手机抽屉全宽双列大触控网格</option>
											</select>
										</div>
										<div class="evos-field">
											<label class="evos-lbl">文字标签模式</label>
											<select name="<?php echo esc_attr( Options::OPT ); ?>[switcher_label_mode]" id="evotSwLabel" class="evos-select">
												<option value="code" <?php selected( $opts['switcher_label_mode'], 'code' ); ?>>大写简称 (EN / FR / ES)</option>
												<option value="native" <?php selected( $opts['switcher_label_mode'], 'native' ); ?>>母语全称 (English / Español)</option>
												<option value="both" <?php selected( $opts['switcher_label_mode'], 'both' ); ?>>简称 + 母语 (ES · Español)</option>
											</select>
										</div>
									</div>

									<div class="evos-grid-2 evos-mt-10">
										<div class="evos-field">
											<label class="evos-lbl">圆角曲率 (<span class="evos-mono" id="evotSwRadiusVal"><?php echo (int) $opts['switcher_radius']; ?>px</span>)</label>
											<input type="range" min="0" max="12" name="<?php echo esc_attr( Options::OPT ); ?>[switcher_radius]" id="evotSwRadius" value="<?php echo (int) $opts['switcher_radius']; ?>" style="width:100%;" />
										</div>
										<div class="evos-field">
											<label class="evos-lbl">下拉框最小宽度 (px)</label>
											<input type="number" min="84" max="240" name="<?php echo esc_attr( Options::OPT ); ?>[switcher_width]" value="<?php echo (int) $opts['switcher_width']; ?>" class="evos-input evos-mono" />
										</div>
									</div>

									<div class="evos-checks-stack evos-mt-10">
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[switcher_show_flags]" id="evotSwFlags" value="1" <?php checked( 1, (int) $opts['switcher_show_flags'] ); ?> /> 显示内联矢量高清国旗（0 外部图片请求）</label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[compat_trp_shortcode]" value="1" <?php checked( 1, (int) $opts['compat_trp_shortcode'] ); ?> /> 原地接管 <code>[language-switcher]</code> 短代码（零代码替换 TRP）</label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[switcher_auto_menu]" value="1" <?php checked( 1, (int) $opts['switcher_auto_menu'] ); ?> /> 桌面端自动追加到主导航菜单末尾</label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[switcher_floating_on]" value="1" <?php checked( 1, (int) $opts['switcher_floating_on'] ); ?> /> 桌面+移动全局开启底角悬浮胶囊（仅移动端悬浮请用下方独立配置）</label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[browser_lang_hint]" value="1" <?php checked( 1, (int) $opts['browser_lang_hint'] ); ?> /> 开启首次访客非打扰母语切换轻提示气泡（严禁服务端 302 强跳，100% 保护 CF 缓存）</label>
									</div>
								</div>
							</div>

							<?php
							$mbMode   = (string) ( $opts['switcher_mobile_mode'] ?? 'none' );
							$mbBp     = (int) ( $opts['switcher_mobile_breakpoint'] ?? 1024 );
							$mbOffset = (int) ( $opts['switcher_mobile_bottom_offset'] ?? 18 );
							$mbSel    = (string) ( $opts['switcher_mobile_header_selector'] ?? '' );
							?>
							<div class="evos-card evos-mt-14">
								<div class="evos-card__head">
									<div>
										<h2>移动端独立展示位（不隐藏在汉堡菜单内）</h2>
										<div class="evos-muted" style="font-size:12px;margin-top:3px;">桌面端与移动端彻底解耦：仅在手机/平板视口生效，桌面端自动隐藏不重复。</div>
									</div>
									<span class="evos-chip"><span class="evos-dot evos-dot--ok"></span>适配 iPhone 安全区 &amp; RTL 自动镜像</span>
								</div>

								<div class="evos-mobile-cfg">
									<div>
										<div class="evos-mb-choices" id="evotMbModeGroup">
											<label class="evos-mb-card <?php echo 'header' === $mbMode ? 'is-selected' : ''; ?>">
												<input type="radio" name="<?php echo esc_attr( Options::OPT ); ?>[switcher_mobile_mode]" value="header" <?php checked( 'header', $mbMode ); ?> />
												<div class="evos-mb-card__title">① 顶部 Header 栏（汉堡左侧） <span class="evos-chip evos-chip--xs">推荐</span></div>
												<div class="evos-muted" style="font-size:11.5px;margin-top:3px;">自动插在主题汉堡按钮左侧，与 Logo 同排对齐；若极端主题无汉堡按钮则自动降级为左下角悬浮。</div>
											</label>
											<label class="evos-mb-card <?php echo 'bottom-left' === $mbMode ? 'is-selected' : ''; ?>">
												<input type="radio" name="<?php echo esc_attr( Options::OPT ); ?>[switcher_mobile_mode]" value="bottom-left" <?php checked( 'bottom-left', $mbMode ); ?> />
												<div class="evos-mb-card__title">② 左下角悬浮（仅移动端） <span class="evos-chip evos-chip--xs">推荐</span></div>
												<div class="evos-muted" style="font-size:11.5px;margin-top:3px;">悬浮于屏幕左下角（自动避开右下角 WhatsApp/客服与返回顶部按钮），下拉列表向上展开。</div>
											</label>
											<label class="evos-mb-card <?php echo 'bottom-right' === $mbMode ? 'is-selected' : ''; ?>">
												<input type="radio" name="<?php echo esc_attr( Options::OPT ); ?>[switcher_mobile_mode]" value="bottom-right" <?php checked( 'bottom-right', $mbMode ); ?> />
												<div class="evos-mb-card__title">③ 右下角悬浮（仅移动端）</div>
												<div class="evos-muted" style="font-size:11.5px;margin-top:3px;">适合左下角已有在线客服或促销入口的站点，列表自动右对齐向上展开。</div>
											</label>
											<label class="evos-mb-card <?php echo 'none' === $mbMode ? 'is-selected' : ''; ?>">
												<input type="radio" name="<?php echo esc_attr( Options::OPT ); ?>[switcher_mobile_mode]" value="none" <?php checked( 'none', $mbMode ); ?> />
												<div class="evos-mb-card__title">④ 仅随主题菜单折叠</div>
												<div class="evos-muted" style="font-size:11.5px;margin-top:3px;">不额外渲染移动端独立入口，完全交给主题自身导航或自定义短代码控制。</div>
											</label>
										</div>

										<div class="evos-grid-3 evos-mt-12">
											<div class="evos-field">
												<label class="evos-lbl">移动端触发断点 (px)</label>
												<input type="number" min="480" max="1280" step="1" name="<?php echo esc_attr( Options::OPT ); ?>[switcher_mobile_breakpoint]" id="evotMbBp" value="<?php echo (int) $mbBp; ?>" class="evos-input evos-mono" />
											</div>
											<div class="evos-field">
												<label class="evos-lbl">底角安全边距 (px)</label>
												<input type="number" min="8" max="160" step="1" name="<?php echo esc_attr( Options::OPT ); ?>[switcher_mobile_bottom_offset]" id="evotMbOffset" value="<?php echo (int) $mbOffset; ?>" class="evos-input evos-mono" />
											</div>
											<div class="evos-field">
												<label class="evos-lbl">Header 目标选择器（选填）</label>
												<input type="text" name="<?php echo esc_attr( Options::OPT ); ?>[switcher_mobile_header_selector]" id="evotMbSelector" value="<?php echo esc_attr( $mbSel ); ?>" placeholder="留空自动识别主流主题汉堡按钮" class="evos-input evos-mono" />
											</div>
										</div>

										<div class="evos-mt-14">
											<button type="submit" class="evos-btn evos-btn--pri">保存语种、桌面端与移动端配置</button>
										</div>
									</div>

									<div class="evos-phone-wrap">
										<div class="evos-phone-caption evos-mono">MOBILE 390px LIVE PREVIEW</div>
										<div class="evos-phone" id="evotMobilePhone">
											<div class="evos-phone__head">
												<span class="evos-phone__brand">BRAND</span>
												<span class="evos-phone__slot-head" id="evotPhoneHeadMount"></span>
												<span class="evos-phone__burger" aria-hidden="true"><span></span><span></span><span></span></span>
											</div>
											<div class="evos-phone__hero">
												<div class="evos-phone__hero-bar"></div>
												<div class="evos-phone__hero-sub"></div>
											</div>
											<div class="evos-phone__body">
												<div class="evos-phone__line"></div>
												<div class="evos-phone__line is-short"></div>
												<div class="evos-phone__slot-bl" id="evotPhoneBlMount"></div>
												<div class="evos-phone__slot-br" id="evotPhoneBrMount"></div>
												<div class="evos-phone__rtools" aria-hidden="true">
													<span>&uarr;</span>
													<span>&#9993;</span>
												</div>
											</div>
										</div>
									</div>
								</div>
							</div>
						</form>
					</div>
				</section>

				<!-- ============================================================
				     TAB 4: Brand Semantics, Glossary Locks & 95% SEO/GEO Gate
				     ============================================================ -->
				<section
					role="tabpanel"
					id="evot-panel-glossary"
					aria-labelledby="evot-tab-glossary"
					class="evos-tabpanel"
					<?php echo 'glossary' === $initTab ? '' : 'hidden="until-found"'; ?>
				>
					<div class="evos-panel-inner">
						<form method="post" action="options.php" class="evos-form">
							<?php settings_fields( 'evot_settings_group' ); ?>
							<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_form_submit]" value="1" />
							<?php foreach ( array( 'transcreation_seo', 'cf7_attribution', 'seo_hreflang', 'seo_translate_meta', 'seo_translate_jsonld', 'seo_translate_alt', 'extra_translatable_attrs', 'sitemap_multilang', 'rtl_auto_fix', 'cache_synergy', 'github_updates', 'wipe_on_uninstall' ) as $tf ) : ?>
								<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_tab_fields][]" value="<?php echo esc_attr( $tf ); ?>" />
							<?php endforeach; ?>

							<div class="evos-grid-2">
								<div class="evos-card">
									<div class="evos-card__head">
										<div>
											<h2>企业行业人设 &amp; 禁译品牌型号锁</h2>
											<div class="evos-muted" style="font-size:12px;margin-top:3px;">自动与手动兼容：可一键从首页 / About / Contact 自动提取，也可随时手动微调。</div>
										</div>
										<div class="evos-btn-row">
											<button type="button" class="evos-btn evos-btn--sec" id="evotBtnDetectBrand">从首页 / About / Contact 自动提取</button>
											<?php if ( '' !== trim( (string) ( $opts['llm_api_key'] ?? '' ) ) ) : ?>
												<button type="button" class="evos-btn evos-btn--sec" id="evotBtnDetectBrandLlm" title="使用 Tab 5 已配置的大模型进一步润色品牌人设">AI 深度润色</button>
											<?php endif; ?>
										</div>
									</div>
									<div id="evotBrandDetectMeta" class="evos-muted" style="font-size:12px;margin:-4px 0 10px;display:none;"></div>
									<div class="evos-field">
										<label class="evos-lbl">站点业务背景提示词（AI 翻译每次必读 · 支持自动生成与手动修改）</label>
										<textarea rows="3" id="evotBrandContext" name="<?php echo esc_attr( Options::OPT ); ?>[brand_context]" class="evos-textarea"><?php echo esc_textarea( (string) $opts['brand_context'] ); ?></textarea>
									</div>
									<div class="evos-field evos-mt-10">
										<label class="evos-lbl">禁译品牌词与认证专有名词（每行一个 · 自动提取时会保留并合并已有手工词条）</label>
										<textarea rows="4" id="evotProtectedTerms" name="<?php echo esc_attr( Options::OPT ); ?>[protected_terms]" class="evos-textarea evos-mono"><?php echo esc_textarea( (string) $opts['protected_terms'] ); ?></textarea>
									</div>
									<div class="evos-field evos-mt-10">
										<label class="evos-lbl">行业强制术语表 JSON（示例：<code>{"Modular Sofa": {"es": "Sofá modular a medida"}}</code>）</label>
										<textarea rows="4" name="<?php echo esc_attr( Options::OPT ); ?>[glossary_json]" class="evos-textarea evos-mono"><?php echo esc_textarea( (string) $opts['glossary_json'] ); ?></textarea>
									</div>
								</div>

								<div class="evos-card">
									<div class="evos-card__head"><h2>95% 完稿收录门禁、SEO 重构 &amp; 表单归因</h2></div>
									<div class="evos-grid-2">
										<div class="evos-field">
											<label class="evos-lbl">Google 放行收录最低完稿度 (%)</label>
											<input type="number" min="0" max="100" name="<?php echo esc_attr( Options::OPT ); ?>[indexation_gate_pct]" value="<?php echo (int) $opts['indexation_gate_pct']; ?>" class="evos-input evos-mono" />
										</div>
										<div class="evos-field">
											<label class="evos-lbl">Sitemap 排除 CPT（逗号分隔）</label>
											<input type="text" name="<?php echo esc_attr( Options::OPT ); ?>[sitemap_exclude_cpts]" value="<?php echo esc_attr( (string) $opts['sitemap_exclude_cpts'] ); ?>" class="evos-input evos-mono" />
										</div>
									</div>

									<div class="evos-checks-stack evos-mt-10">
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[transcreation_seo]" value="1" <?php checked( 1, (int) $opts['transcreation_seo'] ); ?> /> 开启 Track A 母语买家搜索词重构（严控 Title &le;65c / Meta &le;158c 防截断）</label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[cf7_attribution]" value="1" <?php checked( 1, (int) $opts['cf7_attribution'] ); ?> /> 开启 CF7 表单反馈语种本地化 + 销售询盘邮件自动追加访客语种标签</label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[seo_hreflang]" value="1" <?php checked( 1, (int) $opts['seo_hreflang'] ); ?> /> 自动注入达标语种 <code>hreflang</code> + <code>x-default</code> 与多语 Canonical</label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[seo_translate_meta]" value="1" <?php checked( 1, (int) $opts['seo_translate_meta'] ); ?> /> 自动翻译页面 <code>&lt;title&gt;</code>、<code>meta description</code> 与 OpenGraph 标题描述</label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[seo_translate_jsonld]" value="1" <?php checked( 1, (int) $opts['seo_translate_jsonld'] ); ?> /> 自动本地化 <code>FAQPage</code> / <code>Product</code> / <code>BreadcrumbList</code> JSON-LD</label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[seo_translate_alt]" value="1" <?php checked( 1, (int) $opts['seo_translate_alt'] ); ?> /> 自动母语化图片 <code>alt</code> 与输入框 <code>placeholder</code></label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[sitemap_multilang]" value="1" <?php checked( 1, (int) $opts['sitemap_multilang'] ); ?> /> 自动将完稿外语 URL 注入 Rank Math / Yoast SEO / 站点 XML Sitemap</label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[rtl_auto_fix]" value="1" <?php checked( 1, (int) $opts['rtl_auto_fix'] ); ?> /> 阿语/希伯来语自动开启 RTL 排版护栏（清零字距 + 国际电话 <code>&lt;bdi&gt;</code> 防倒置）</label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[cache_synergy]" value="1" <?php checked( 1, (int) $opts['cache_synergy'] ); ?> /> 译文更新后自动精准刷新 EvolutionCache 对应 URL 缓存</label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[github_updates]" value="1" <?php checked( 1, (int) $opts['github_updates'] ); ?> /> 启用 GitHub 官方 Release 免授权码一键自动更新</label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[wipe_on_uninstall]" value="1" <?php checked( 1, (int) $opts['wipe_on_uninstall'] ); ?> /> 卸载删除插件时同时清空全部译文数据库表（默认关闭防误删）</label>
									</div>

									<?php $extraAttrs = (array) ( $opts['extra_translatable_attrs'] ?? array() ); ?>
									<div class="evos-divider"></div>
									<div class="evos-field">
										<label class="evos-lbl">高级 · 额外允许翻译的 HTML 业务属性白名单（默认关闭防误翻；专用 <code>data-evot-*</code> 与 <code>&lt;template data-evot-translate="1"&gt;</code> 已始终默认支持）</label>
										<div class="evos-preset-bar evos-mt-6" style="gap:8px;flex-wrap:wrap;">
											<?php foreach ( Options::OPTIONAL_EXTRA_ATTRS as $optAttr ) : ?>
												<label class="evos-chip" style="cursor:pointer;gap:6px;padding:5px 10px;">
													<input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[extra_translatable_attrs][]" value="<?php echo esc_attr( $optAttr ); ?>" <?php checked( in_array( $optAttr, $extraAttrs, true ) ); ?> />
													<code style="font-size:11.5px;"><?php echo esc_html( $optAttr ); ?></code>
												</label>
											<?php endforeach; ?>
										</div>
										<p class="evos-hint evos-mt-6">硬保护：<code>data-id</code> / <code>data-slug</code> / <code>data-sku</code> / <code>data-json</code> 等技术属性永不翻译；动态 JS 文案请通过 <code>evot_register_js_strings()</code> + <code>window.EVOT_T()</code> 零 SQL 接入。</p>
									</div>

									<div class="evos-mt-14">
										<button type="submit" class="evos-btn evos-btn--pri">保存品牌语义与 SEO 门禁规则</button>
									</div>
								</div>
							</div>
						</form>
					</div>
				</section>

				<!-- ============================================================
				     TAB 5: P08=V1 Dual-Engine Takeover + Daily LLM + TRP Import
				     ============================================================ -->
				<section
					role="tabpanel"
					id="evot-panel-takeover"
					aria-labelledby="evot-tab-takeover"
					class="evos-tabpanel"
					<?php echo 'takeover' === $initTab ? '' : 'hidden="until-found"'; ?>
				>
					<div class="evos-panel-inner">
						<div class="evos-grid-2">
							<!-- Left Card: Mode A AI Agent 0-API-Cost Takeover -->
							<div class="evos-card">
								<div class="evos-card__head">
									<h2>模式 A · AI 助手零 API 费全程接管</h2>
									<span class="evos-chip"><span class="evos-dot evos-dot--ok"></span>会员主力省钱模式</span>
								</div>
								<p class="evos-hint">无需购买第三方翻译 API 额度，一键复制下方指令发给任意 AI 编程工具（Cursor / Claude Code / Codex / Antigravity 等），AI 将按整页上下文精翻全站并顺手建立本机定时增量巡检任务：</p>
								<pre class="evos-codebox evos-mono" id="evotTakeoverPrompt"><?php echo esc_html( $aiPrompt ); ?></pre>
								<div class="evos-btn-row evos-mt-10" style="flex-wrap:wrap;">
									<button type="button" class="evos-btn evos-btn--pri" id="evotBtnCopyPrompt">一键复制 AI 接管与定时巡检指令</button>
									<?php if ( $auIsRunning ) : ?>
										<button type="button" class="evos-btn evos-btn--sec" id="evotBtnCopyIncremental" disabled title="全站扫描完成后生成完整增量指令">全站扫描中 (<?php echo esc_html( $auScanLabel ); ?>)，完成后生成完整接管指令</button>
									<?php else : ?>
										<button type="button" class="evos-btn evos-btn--sec" id="evotBtnCopyIncremental" data-prompt="<?php echo esc_attr( $incPrompt ); ?>">复制增量补翻指令<?php echo $pendingPosts > 0 ? '（' . (int) $pendingPosts . ' 篇待翻）' : ''; ?></button>
									<?php endif; ?>
									<button type="button" class="evos-btn evos-btn--sec" id="evotBtnRotateKey">轮换 X-EvolutionTranslate-Key</button>
								</div>

								<!-- Mode A Zero-API-Key Untranslated Change Email Digest & Remote API Security Guard (v1.1.0 + v1.3.0) -->
								<div class="evos-divider"></div>
								<form method="post" action="options.php" class="evos-form">
									<?php settings_fields( 'evot_settings_group' ); ?>
									<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_form_submit]" value="1" />
									<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_tab_fields][]" value="notify_mode" />
									<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_tab_fields][]" value="remote_api_enabled" />
									<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_tab_fields][]" value="trust_cloudflare_ip" />

									<div class="evos-card__head">
										<h2>远程 API 安全护栏（防爆破限流 + IP 白名单）</h2>
										<label class="evos-toggle">
											<input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[remote_api_enabled]" value="1" <?php checked( 1, (int) ( $opts['remote_api_enabled'] ?? 1 ) ); ?> />
											<span>允许外部密钥远程接管</span>
										</label>
									</div>
									<p class="evos-hint">已内置 15 次/10 分钟防爆破 429 自动锁定、<code>Cache-Control: no-store</code> 与 <code>hash_equals()</code> 鉴权；纯用右侧模式 B 时可直接关闭上方开关将外部密钥入口彻底归零。</p>
									<div class="evos-field evos-mt-8">
										<label class="evos-lbl">可选来源 IP / CIDR 白名单（留空不限，支持逗号分隔，如 <code>1.2.3.4, 203.0.113.0/24</code>）</label>
										<input type="text" name="<?php echo esc_attr( Options::OPT ); ?>[remote_api_ip_allowlist]" value="<?php echo esc_attr( (string) ( $opts['remote_api_ip_allowlist'] ?? '' ) ); ?>" placeholder="留空则允许携带有效 X-EvolutionTranslate-Key 的任意来源 IP" class="evos-input evos-mono" />
									</div>
									<div class="evos-checks-stack evos-mt-8">
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[trust_cloudflare_ip]" value="1" <?php checked( 1, (int) ( $opts['trust_cloudflare_ip'] ?? 0 ) ); ?> /> 信任 Cloudflare <code>CF-Connecting-IP</code>（仅当源站已防火墙锁死、仅允许 Cloudflare 回源时开启）</label>
									</div>

									<div class="evos-divider"></div>
									<div class="evos-card__head">
										<h2>未翻译变更邮件兜底提醒</h2>
										<span class="evos-chip">
											<span class="evos-dot <?php echo 'off' === (string) $opts['notify_mode'] ? '' : ( $pendingPosts > 0 ? 'evos-dot--warn' : 'evos-dot--ok' ); ?>"></span>
											<?php
											if ( 'off' === (string) $opts['notify_mode'] ) {
												echo '已关闭提醒';
											} elseif ( $pendingPosts > 0 ) {
												echo '待补翻 ' . (int) $pendingPosts . ' 篇';
											} else {
												echo '队列已清零';
											}
											?>
										</span>
									</div>
									<p class="evos-hint">发新文章或修改老页面忘记通知 AI 补翻时自动发汇总邮件提醒；若本机 AI 定时任务已提前翻完，则自动静默不打扰（邮件正文永不包含明文密钥）。</p>

									<div class="evos-grid-2 evos-mt-10">
										<div class="evos-field">
											<label class="evos-lbl">提醒触发节奏</label>
											<select name="<?php echo esc_attr( Options::OPT ); ?>[notify_mode]" id="evotNotifyModeSelect" class="evos-select">
												<option value="daily" <?php selected( 'daily', (string) $opts['notify_mode'] ); ?>>每日定时汇总（推荐 · 留足 AI 自愈窗口）</option>
												<option value="debounce_30m" <?php selected( 'debounce_30m', (string) $opts['notify_mode'] ); ?>>变更后延迟 30 分钟合并发 1 封</option>
												<option value="off" <?php selected( 'off', (string) $opts['notify_mode'] ); ?>>关闭邮件提醒</option>
											</select>
										</div>
										<div class="evos-field">
											<label class="evos-lbl">接收提醒邮箱（留空默认站点管理员）</label>
											<input type="text" name="<?php echo esc_attr( Options::OPT ); ?>[notify_email]" id="evotNotifyEmailInput" value="<?php echo esc_attr( (string) $opts['notify_email'] ); ?>" placeholder="<?php echo esc_attr( '' !== $adminEmail ? '默认：' . $adminEmail . '（可填多个，逗号分隔）' : 'ops@yourdomain.com' ); ?>" class="evos-input evos-mono" />
										</div>
									</div>

									<p class="evos-hint evos-mt-8">
										当前生效收件箱：<code><?php echo esc_html( ! empty( $effRecipients ) ? implode( ', ', $effRecipients ) : '未配置' ); ?></code>
										<?php if ( ! empty( $notifyState['last_sent_at'] ) ) : ?>
											· 上次发信：<?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $notifyState['last_sent_at'] ) ); ?>（<?php echo (int) ( $notifyState['last_count'] ?? 0 ); ?> 篇）
										<?php endif; ?>
										<?php if ( ! empty( $notifyState['last_error'] ) ) : ?>
											· <span style="color:#E11D48;">最近发送失败：<?php echo esc_html( (string) $notifyState['last_error'] ); ?></span>
										<?php endif; ?>
									</p>

									<div class="evos-btn-row evos-mt-10">
										<button type="submit" class="evos-btn evos-btn--pri">保存邮件提醒设置</button>
										<button type="button" class="evos-btn evos-btn--sec" id="evotBtnTestNotify">发送测试邮件</button>
									</div>
								</form>

								<!-- Q12: Clean Selective Legacy TRP Import -->
								<div class="evos-divider"></div>
								<div class="evos-card__head">
									<h2>旧 TranslatePress 资产去芜存菁导入</h2>
									<span class="evos-chip">检出 <?php echo count( $trpTables ); ?> 张旧字典表</span>
								</div>
								<p class="evos-hint">默认仅提取旧库中 <code>status = 2</code> 的人工精修黄金译文，100% 拒收历史生硬机翻垃圾：</p>
								<div class="evos-flex-between evos-mt-8" style="flex-wrap:wrap;gap:10px;">
									<label style="font-size:12.5px;display:inline-flex;align-items:center;gap:6px;">
										<input type="checkbox" id="evotTrpIncludeAuto" value="1" />
										<span>连同旧机翻词条 (status=1) 一并导入做临时垫底</span>
									</label>
									<button type="button" class="evos-btn evos-btn--sec" id="evotBtnImportTrp">执行纯净清洗导入</button>
								</div>
							</div>

							<!-- Right Card: Mode B Daily New Article Unattended LLM Engine -->
							<div class="evos-card">
								<form method="post" action="options.php" class="evos-form">
									<?php settings_fields( 'evot_settings_group' ); ?>
									<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_form_submit]" value="1" />
									<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_tab_fields][]" value="auto_translate_posts" />
									<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_tab_fields][]" value="auto_translate_types" />
									<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_tab_fields][]" value="multi_lang_requests" />
									<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_tab_fields][]" value="prefetch_scheduled" />
									<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_tab_fields][]" value="translate_archives" />
									<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[_evot_tab_fields][]" value="archive_taxonomies" />

									<div class="evos-card__head">
										<h2>模式 B · 纯 API 全站托管 &amp; 语义自动引擎</h2>
										<label class="evos-toggle">
											<input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[auto_translate_posts]" value="1" <?php checked( 1, (int) $opts['auto_translate_posts'] ); ?> />
											<span>发文自动入队</span>
										</label>
									</div>
									<p class="evos-hint">不想用外部 AI 工具？直接填下方 API Key 即可从头到尾由 API 自动精翻全站存量页面 + 以后每篇新文章/改页自动补翻；提示：「发文自动入队」同时驱动左侧模式 A 的变更检测。</p>

									<div class="evos-field">
										<label class="evos-lbl">一键填充服务商接口预设（模型 ID 可随时手填最新版）</label>
										<div class="evos-preset-bar" id="evotLlmPresets">
											<button type="button" class="evos-btn evos-btn--sec" data-preset="deepseek" data-url="https://api.deepseek.com/v1" data-model="deepseek-flash">DeepSeek</button>
											<button type="button" class="evos-btn evos-btn--sec" data-preset="gemini" data-url="https://generativelanguage.googleapis.com/v1beta" data-model="gemini-3.6-flash">Gemini Flash</button>
											<button type="button" class="evos-btn evos-btn--sec" data-preset="gemini" data-url="https://generativelanguage.googleapis.com/v1beta" data-model="gemini-3.5-flash-lite">Gemini Lite (超省钱)</button>
											<button type="button" class="evos-btn evos-btn--sec" data-preset="openai" data-url="https://api.openai.com/v1" data-model="gpt-5-mini">OpenAI</button>
											<button type="button" class="evos-btn evos-btn--sec" data-preset="anthropic" data-url="https://api.anthropic.com/v1" data-model="claude-sonnet-4-5">Claude</button>
											<button type="button" class="evos-btn evos-btn--sec" data-preset="custom" data-url="" data-model="">自定义兼容接口</button>
										</div>
										<input type="hidden" name="<?php echo esc_attr( Options::OPT ); ?>[llm_preset]" id="evotLlmPresetInput" value="<?php echo esc_attr( (string) $opts['llm_preset'] ); ?>" />
									</div>

									<div class="evos-grid-2 evos-mt-10">
										<div class="evos-field">
											<label class="evos-lbl">API Base URL</label>
											<input type="url" name="<?php echo esc_attr( Options::OPT ); ?>[llm_base_url]" id="evotLlmUrlInput" value="<?php echo esc_attr( (string) $opts['llm_base_url'] ); ?>" class="evos-input evos-mono" />
										</div>
										<div class="evos-field">
											<label class="evos-lbl">模型名称 Model（自由手填最新 ID）</label>
											<input type="text" name="<?php echo esc_attr( Options::OPT ); ?>[llm_model]" id="evotLlmModelInput" value="<?php echo esc_attr( (string) $opts['llm_model'] ); ?>" placeholder="例如 deepseek-flash / 最新官方模型名" class="evos-input evos-mono" />
										</div>
									</div>

									<div class="evos-grid-3 evos-mt-10">
										<div class="evos-field">
											<label class="evos-lbl">API Key（已保存密钥自动掩码保护）</label>
											<input type="password" name="<?php echo esc_attr( Options::OPT ); ?>[llm_api_key]" id="evotLlmApiKeyInput" value="<?php echo ! empty( $opts['llm_api_key'] ) ? 'sk-••••••••••••••••' : ''; ?>" placeholder="sk-... / AQ..." class="evos-input evos-mono" autocomplete="new-password" />
										</div>
										<div class="evos-field">
											<label class="evos-lbl">单步兼容限行 (旧版 CLI · Cron/连续推进用下方流水线篇数)</label>
											<input type="number" min="1" max="10" name="<?php echo esc_attr( Options::OPT ); ?>[queue_batch_size]" value="<?php echo (int) $opts['queue_batch_size']; ?>" class="evos-input evos-mono" />
										</div>
										<div class="evos-field">
											<label class="evos-lbl">源页抓取超时上限 (10–120 秒)</label>
											<input type="number" min="10" max="120" name="<?php echo esc_attr( Options::OPT ); ?>[fetch_timeout]" value="<?php echo (int) ( $opts['fetch_timeout'] ?? 30 ); ?>" class="evos-input evos-mono" />
										</div>
									</div>

									<!-- v1.5.0 C4: Concurrent pipeline & token diet controls (V5 monochrome) -->
									<div class="evos-divider"></div>
									<div class="evos-card__head">
										<h2>并发流水线与省 token</h2>
										<span class="evos-chip"><span class="evos-dot evos-dot--ok"></span>v1.5.0</span>
									</div>
									<p class="evos-hint">一次推进多篇页面：并发抓取源页、并发调用模型，多语种合并为一次请求；单次推进有时间上限，超时自动留到下一轮继续。</p>
									<div class="evos-grid-2 evos-mt-10">
										<div class="evos-field">
											<label class="evos-lbl" for="evotPipelinePages">每轮流水线篇数 (1–30)</label>
											<input type="number" min="1" max="30" id="evotPipelinePages" name="<?php echo esc_attr( Options::OPT ); ?>[pipeline_pages]" value="<?php echo (int) ( $opts['pipeline_pages'] ?? 10 ); ?>" class="evos-input evos-mono" />
										</div>
										<div class="evos-field">
											<label class="evos-lbl" for="evotTickBudget">单轮时间上限 (10–120 秒)</label>
											<input type="number" min="10" max="120" id="evotTickBudget" name="<?php echo esc_attr( Options::OPT ); ?>[tick_time_budget]" value="<?php echo (int) ( $opts['tick_time_budget'] ?? 45 ); ?>" class="evos-input evos-mono" />
										</div>
										<div class="evos-field">
											<label class="evos-lbl" for="evotFetchConcurrency">源页并发抓取数 (1–8)</label>
											<input type="number" min="1" max="8" id="evotFetchConcurrency" name="<?php echo esc_attr( Options::OPT ); ?>[fetch_concurrency]" value="<?php echo (int) ( $opts['fetch_concurrency'] ?? 4 ); ?>" class="evos-input evos-mono" />
										</div>
										<div class="evos-field">
											<label class="evos-lbl" for="evotLlmConcurrency">模型并发请求数 (1–16)</label>
											<input type="number" min="1" max="16" id="evotLlmConcurrency" name="<?php echo esc_attr( Options::OPT ); ?>[llm_concurrency]" value="<?php echo (int) ( $opts['llm_concurrency'] ?? 8 ); ?>" class="evos-input evos-mono" />
										</div>
									</div>
									<div class="evos-checks-stack evos-mt-8">
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[multi_lang_requests]" value="1" <?php checked( 1, (int) ( $opts['multi_lang_requests'] ?? 1 ) ); ?> /> 多语种合并请求（一段原文一次请求返回全部目标语种，规则只发一次）</label>
										<label><input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[prefetch_scheduled]" value="1" <?php checked( 1, (int) ( $opts['prefetch_scheduled'] ?? 1 ) ); ?> /> 定时发布文章提前翻译（仅「定时 / 未来发布」的文章会预翻，草稿永不预翻）</label>
									</div>

									<!-- v1.5.3 Archive translation channel (term taxonomy & CPT archives) -->
									<?php
									$archEnabled     = ! empty( $opts['translate_archives'] );
									$archStoredTax   = (array) ( $opts['archive_taxonomies'] ?? array() );
									$archAutoList    = ArchiveTranslator::archiveTaxonomies();
									$archTextareaVal = ( $archEnabled || ! empty( $archStoredTax ) ) ? ArchiveTranslator::editorWhitelistLines() : '';
									$archPlaceholder = ! empty( $archAutoList )
										? '留空自动检测全部公开分类法（当前：' . implode( ', ', $archAutoList ) . '）'
										: "category\npost_tag\nproduct_cat";
									$archAutoState   = ArchiveTranslator::autoState();
									$archAutoActive  = is_array( $archAutoState ) && empty( $archAutoState['finished_at'] );
									$archAutoNote    = is_array( $archAutoState ) ? (string) ( $archAutoState['last_note'] ?? '' ) : '';
									?>
									<div class="evos-divider"></div>
									<div class="evos-card__head">
										<h2>归档页翻译与收录</h2>
										<label class="evos-toggle">
											<input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[translate_archives]" value="1" <?php checked( 1, (int) ( $opts['translate_archives'] ?? 0 ) ); ?> />
											<span>启用归档页通道</span>
										</label>
									</div>
									<p class="evos-hint">整页扫描分类 / 标签 / 自定义分类法与 CPT 归档页（含模板文案、term 名称描述、SEO 标题与描述），译文进全站词典后整页替换；达标自动放行收录并进 hreflang / 分类 Sitemap，未扫描的归档依旧严格 noindex 兜底。支持下方模式 B 自动推进，也支持模式 A 外部 AI 通过 <code>GET /archives/work</code> + <code>POST /archives/submit</code> 零 API 费接管。</p>
									<div class="evos-field evos-mt-8">
										<label class="evos-lbl">分类法白名单（留空自动探测全部公开分类法；启用后已填入当前列表，每行或逗号一个）</label>
										<textarea name="<?php echo esc_attr( Options::OPT ); ?>[archive_taxonomies]" rows="3" class="evos-input evos-mono" placeholder="<?php echo esc_attr( $archPlaceholder ); ?>"><?php echo esc_textarea( $archTextareaVal ); ?></textarea>
										<p class="evos-hint">保存非空清单后即固化为白名单；清空保存则恢复自动探测全部公开分类法。</p>
									</div>
									<div class="evos-btn-row evos-mt-10">
										<button type="button" class="evos-btn evos-btn--pri" id="evotBtnAutoArchives"<?php echo $archAutoActive ? ' disabled data-archive-auto-active="1"' : ''; ?><?php echo '' !== $archAutoNote ? ' data-archive-last-note="' . esc_attr( $archAutoNote ) . '"' : ''; ?>>自动全部翻译（后台推进）</button>
										<button type="button" class="evos-btn evos-btn--sec" id="evotBtnScanArchives">扫描并翻译归档页</button>
										<button type="button" class="evos-btn evos-btn--sec" id="evotBtnAutoArchivesStop"<?php echo $archAutoActive ? '' : ' hidden'; ?>>停止自动推进</button>
										<span class="evos-hint" id="evotScanArchivesHint"><?php echo esc_html( $archAutoNote ); ?></span>
									</div>

									<div class="evos-grid-2 evos-mt-10">
										<div class="evos-field">
											<label class="evos-lbl">语义翻译风格语气（效果不满意可随时切换调校）</label>
											<select name="<?php echo esc_attr( Options::OPT ); ?>[llm_tone]" id="evotLlmToneSelect" class="evos-select">
												<option value="editorial" <?php selected( 'editorial', (string) ( $opts['llm_tone'] ?? 'editorial' ) ); ?>>高定品牌克制风（推荐 · 短句利落去翻译腔）</option>
												<option value="b2b_trade" <?php selected( 'b2b_trade', (string) ( $opts['llm_tone'] ?? 'editorial' ) ); ?>>外贸工程 / 批发贸易风（强参数认证与询盘）</option>
												<option value="conversion" <?php selected( 'conversion', (string) ( $opts['llm_tone'] ?? 'editorial' ) ); ?>>B2C 品牌种草转化风（强场景感染力与 CTA）</option>
												<option value="literal" <?php selected( 'literal', (string) ( $opts['llm_tone'] ?? 'editorial' ) ); ?>>严谨直译风（适合合规条款与技术手册）</option>
											</select>
										</div>
										<div class="evos-field">
											<label class="evos-lbl">推理速度与成本档位</label>
											<select name="<?php echo esc_attr( Options::OPT ); ?>[llm_effort]" id="evotLlmEffortSelect" class="evos-select">
												<option value="low" <?php selected( 'low', (string) ( $opts['llm_effort'] ?? 'low' ) ); ?>>极速省钱（推荐 · 降思考开销提速 3–10 倍）</option>
												<option value="high" <?php selected( 'high', (string) ( $opts['llm_effort'] ?? 'low' ) ); ?>>深度精翻（核心首页 / 长文案高阶润色）</option>
											</select>
										</div>
									</div>

									<div class="evos-field evos-mt-10">
										<label class="evos-lbl">自定义翻译纠偏备注（可选 · 发现直译腔或敬称/术语不满意时直接写这里）</label>
										<textarea name="<?php echo esc_attr( Options::OPT ); ?>[llm_custom_prompt]" id="evotLlmCustomPrompt" rows="2" class="evos-input" placeholder="例：西语一律用 usted 尊称；full-grain leather 俄语固定译为 натуральная лицевая кожа；避免夸张营销词"><?php echo esc_textarea( (string) ( $opts['llm_custom_prompt'] ?? '' ) ); ?></textarea>
									</div>

									<?php
									$publicTypes   = get_post_types( array( 'public' => true ), 'objects' );
									$selectedTypes = (array) ( $opts['auto_translate_types'] ?? array( 'post', 'page' ) );
									?>
									<div class="evos-field evos-mt-10">
										<label class="evos-lbl">自动监听与存量入队范围（发布 / 更新自动触发，支持文章、页面与产品 CPT）</label>
										<div class="evos-preset-bar" id="evotAutoTypesBox" style="gap:10px;">
											<?php
											foreach ( $publicTypes as $ptSlug => $ptObj ) :
												if ( 'attachment' === $ptSlug ) {
													continue;
												}
												$ptLabel = ! empty( $ptObj->labels->singular_name ) ? (string) $ptObj->labels->singular_name : (string) $ptSlug;
												?>
												<label class="evos-chip" style="cursor:pointer;gap:6px;padding:6px 10px;">
													<input type="checkbox" name="<?php echo esc_attr( Options::OPT ); ?>[auto_translate_types][]" value="<?php echo esc_attr( $ptSlug ); ?>" <?php checked( in_array( $ptSlug, $selectedTypes, true ) ); ?> />
													<span><?php echo esc_html( $ptLabel ); ?></span>
													<code style="font-size:11px;opacity:.65;"><?php echo esc_html( $ptSlug ); ?></code>
												</label>
											<?php endforeach; ?>
										</div>
									</div>

									<div class="evos-btn-row evos-mt-14" style="flex-wrap:wrap;">
										<button type="submit" class="evos-btn evos-btn--pri">保存自动翻译引擎配置</button>
										<button type="button" class="evos-btn evos-btn--sec" id="evotBtnTestLlm">测试 API 连通性</button>
										<button type="button" class="evos-btn evos-btn--sec" id="evotBtnEnqueueBackfill">① 一键存量未满 95% 入队</button>
										<button type="button" class="evos-btn evos-btn--sec" id="evotBtnRunQueueLoop">② 连续推进直到翻完</button>
									</div>
									<div id="evotBatchProgressBox" style="display:none;margin-top:10px;padding:10px 12px;border:1px solid var(--evos-border);border-radius:8px;background:var(--evos-page);font-size:12.5px;"></div>
									<p class="evos-hint evos-mt-8">纯 API 全站托管流程：选好模型与语气 → 下方试翻预览满意后保存 → 点「① 一键存量入队」→ 点「② 连续推进直到翻完」（支持随时暂停，后续新文章/改页全自动静默补翻）。</p>

									<div class="evos-divider"></div>
									<div class="evos-card__head">
										<h2>实时语义质量试翻沙箱（不满意立刻改风格再试）</h2>
										<div style="display:inline-flex;align-items:center;gap:8px;">
											<select id="evotPreviewLang" class="evos-select" style="width:auto;min-width:92px;padding:4px 8px;">
												<?php foreach ( ( $targets ? $targets : array( 'es', 'fr', 'ar', 'ru' ) ) as $plc ) : ?>
													<option value="<?php echo esc_attr( $plc ); ?>"><?php echo esc_html( strtoupper( $plc ) ); ?></option>
												<?php endforeach; ?>
											</select>
											<button type="button" class="evos-btn evos-btn--sec" id="evotBtnPreviewLlm">按当前规则试翻 4 段</button>
										</div>
									</div>
									<div id="evotLlmPreviewOut" class="evos-mt-8" style="display:none;"></div>
								</form>
							</div>
						</div>
					</div>
				</section>
			</div>

			<div class="evos-toast" id="evotToast" role="status" aria-live="polite"></div>
		</div>
		<?php
	}
}
