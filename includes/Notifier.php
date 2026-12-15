<?php
/**
 * Zero-API-key untranslated change email digest & self-healing notification scheduler (v1.1.0).
 *
 * Solves Mode A human forgetfulness without spamming inboxes or leaking secrets:
 *  - Supports three user-selectable modes: `daily` (default, leaves room for local AI auto-checks),
 *    `debounce_30m` (trailing 30-min batch debounce after publish/edit), and `off`.
 *  - Defaults to WordPress site `admin_email` when custom `notify_email` is empty; supports multiple recipients.
 *  - Self-healing silence: re-checks `QueueWorker::getPendingSummary()` right before sending—if the user's
 *    local AI scheduled task has already translated and cleared the queue, zero email is sent.
 *  - Never puts `X-EvolutionTranslate-Key` into plaintext emails; embeds a copy-ready incremental AI prompt
 *    pointing to `/wp-json/evolutiontranslate/v1/queue/pending`.
 *
 * @package EvolutionTranslate
 */

namespace EvolutionTranslate;

defined( 'ABSPATH' ) || exit;

final class Notifier {

	const DEBOUNCE_HOOK = 'evot_notify_debounce';
	const DAILY_HOOK    = 'evot_notify_daily';
	const STATE_OPT     = 'evot_notify_state';

	/**
	 * Boot WP-Cron callbacks and settings-change rescheduler.
	 */
	public static function boot(): void {
		add_action( self::DEBOUNCE_HOOK, array( __CLASS__, 'runDebounceDigest' ) );
		add_action( self::DAILY_HOOK, array( __CLASS__, 'runDailyDigest' ) );
		add_action( 'update_option_' . Options::OPT, array( __CLASS__, 'syncSchedule' ), 20, 0 );
		add_action( 'add_option_' . Options::OPT, array( __CLASS__, 'syncSchedule' ), 20, 0 );
	}

	/**
	 * Align WP-Cron events with the currently configured `notify_mode`.
	 */
	public static function syncSchedule(): void {
		$mode = (string) Options::get( 'notify_mode', 'daily' );
		if ( 'daily' === $mode ) {
			self::clearHook( self::DEBOUNCE_HOOK );
			if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) && ! wp_next_scheduled( self::DAILY_HOOK ) ) {
				$delay = defined( 'HOUR_IN_SECONDS' ) ? HOUR_IN_SECONDS : 3600;
				wp_schedule_event( time() + $delay, 'daily', self::DAILY_HOOK );
			}
		} elseif ( 'debounce_30m' === $mode ) {
			self::clearHook( self::DAILY_HOOK );
		} else {
			self::unscheduleAll();
		}
	}

	/**
	 * Unschedule all notification cron hooks (on mode=off or plugin deactivation).
	 */
	public static function unscheduleAll(): void {
		self::clearHook( self::DEBOUNCE_HOOK );
		self::clearHook( self::DAILY_HOOK );
	}

	/**
	 * Clear all scheduled timestamps for a specific WP-Cron hook.
	 */
	private static function clearHook( string $hook ): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( $hook );
			return;
		}
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_unschedule_event' ) ) {
			$ts = wp_next_scheduled( $hook );
			while ( $ts ) {
				wp_unschedule_event( $ts, $hook );
				$ts = wp_next_scheduled( $hook );
			}
		}
	}

	/**
	 * Called by `QueueWorker::onSavePost()` whenever published content queues dirty languages.
	 */
	public static function onContentQueued( int $post_id, string $reason = 'modified' ): void {
		if ( $post_id <= 0 || 'scheduled_prefetch' === $reason ) {
			return;
		}
		$mode = (string) Options::get( 'notify_mode', 'daily' );
		if ( 'off' === $mode ) {
			return;
		}

		// Reset last_sent_hash so a genuinely new edit will be eligible to notify once the window elapses.
		$state = self::getState();
		if ( ! empty( $state['last_sent_hash'] ) ) {
			$state['last_sent_hash'] = '';
			update_option( self::STATE_OPT, $state, false );
		}

		if ( 'debounce_30m' === $mode ) {
			self::clearHook( self::DEBOUNCE_HOOK );
			if ( function_exists( 'wp_schedule_single_event' ) ) {
				wp_schedule_single_event( time() + 1800, self::DEBOUNCE_HOOK );
			}
		} elseif ( 'daily' === $mode ) {
			self::syncSchedule();
		}
	}

	/**
	 * Called after `POST /push` clears the queue so future edits start with a clean alert state.
	 */
	public static function onQueueDrained(): void {
		self::clearHook( self::DEBOUNCE_HOOK );
		$state = self::getState();
		if ( ! empty( $state['last_sent_hash'] ) ) {
			$state['last_sent_hash'] = '';
			update_option( self::STATE_OPT, $state, false );
		}
	}

	/**
	 * WP-Cron handler for 30-minute trailing debounce digest.
	 */
	public static function runDebounceDigest(): void {
		if ( 'debounce_30m' !== (string) Options::get( 'notify_mode', 'daily' ) ) {
			return;
		}
		self::dispatchPendingDigest( 'debounce_30m', false );
	}

	/**
	 * WP-Cron handler for daily summary digest.
	 */
	public static function runDailyDigest(): void {
		if ( 'daily' !== (string) Options::get( 'notify_mode', 'daily' ) ) {
			return;
		}
		self::dispatchPendingDigest( 'daily', false );
	}

	/**
	 * Read persisted notification telemetry state.
	 *
	 * @return array<string,mixed>
	 */
	public static function getState(): array {
		$raw = get_option( self::STATE_OPT, array() );
		return array_merge(
			array(
				'last_sent_at'   => 0,
				'last_sent_hash' => '',
				'last_count'     => 0,
				'last_error'     => '',
			),
			is_array( $raw ) ? $raw : array()
		);
	}

	/**
	 * Check pending queue and send a consolidated digest email only when truly needed.
	 *
	 * @param string                   $trigger      `daily` | `debounce_30m` | `manual`.
	 * @param bool                     $force        Bypass deduplication window when true.
	 * @param array<string,mixed>|null $mockSummary  Optional pre-built summary (for unit tests).
	 * @return array<string,mixed>
	 */
	public static function dispatchPendingDigest( string $trigger = 'daily', bool $force = false, ?array $mockSummary = null ): array {
		$mode = (string) Options::get( 'notify_mode', 'daily' );
		if ( ! $force && 'off' === $mode ) {
			return array( 'ok' => true, 'sent' => false, 'reason' => 'notify_disabled' );
		}

		$summary = is_array( $mockSummary )
			? self::filterScheduledFromSummary( $mockSummary )
			: QueueWorker::getPendingSummary( 100, false );
		$pendingPosts = (int) ( $summary['pending_posts'] ?? 0 );
		if ( $pendingPosts <= 0 ) {
			self::onQueueDrained();
			return array( 'ok' => true, 'sent' => false, 'reason' => 'queue_empty' );
		}

		$recipients = Options::notifyRecipients();
		if ( empty( $recipients ) ) {
			return array( 'ok' => false, 'sent' => false, 'reason' => 'no_recipients' );
		}

		$state      = self::getState();
		$digestHash = (string) ( $summary['digest_hash'] ?? '' );
		$elapsed    = time() - (int) ( $state['last_sent_at'] ?? 0 );

		if ( ! $force ) {
			if ( 'debounce_30m' === $trigger && '' !== $digestHash && $digestHash === (string) $state['last_sent_hash'] && $elapsed < 86400 ) {
				return array( 'ok' => true, 'sent' => false, 'reason' => 'duplicate_digest' );
			}
			if ( 'daily' === $trigger && $elapsed < 72000 ) {
				return array( 'ok' => true, 'sent' => false, 'reason' => 'daily_cooldown' );
			}
		}

		$email = self::buildDigestEmail( $summary );
		$sent  = self::deliverMail( $recipients, $email['subject'], $email['html'] );

		$state['last_count'] = $pendingPosts;
		if ( $sent ) {
			$state['last_sent_at']   = time();
			$state['last_sent_hash'] = $digestHash;
			$state['last_error']     = '';
		} else {
			$state['last_error'] = 'wp_mail() returned false at ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC';
		}
		update_option( self::STATE_OPT, $state, false );

		return array(
			'ok'            => $sent,
			'sent'          => $sent,
			'pending_posts' => $pendingPosts,
			'recipients'    => $recipients,
			'reason'        => $sent ? 'sent' : 'wp_mail_failed',
		);
	}

	/**
	 * Send an immediate test email so site owners can verify `wp_mail()` / SMTP connectivity.
	 *
	 * @return array<string,mixed>
	 */
	public static function sendTestEmail( string $overrideEmail = '' ): array {
		$recipients = Options::notifyRecipients( $overrideEmail );
		if ( empty( $recipients ) ) {
			return array(
				'ok'      => false,
				'message' => '未检测到有效收件邮箱，请填写合法邮箱地址或检查 WordPress 常规设置中的管理员邮箱。',
			);
		}

		$siteName = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : 'WordPress Site';
		$siteName = function_exists( 'wp_specialchars_decode' )
			? wp_specialchars_decode( $siteName, ENT_QUOTES )
			: html_entity_decode( $siteName, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( '' === trim( $siteName ) ) {
			$siteName = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		}
		$mode       = (string) Options::get( 'notify_mode', 'daily' );
		$modeLabels = array(
			'daily'        => '每日汇总（有未翻内容才发，已翻完自动静默）',
			'debounce_30m' => '变更后 30 分钟合并提醒（连续保存自动聚合）',
			'off'          => '已关闭自动邮件提醒',
		);
		$modeText   = $modeLabels[ $mode ] ?? $mode;
		$summary    = QueueWorker::getPendingSummary( 10, false );
		$pendingCnt = (int) ( $summary['pending_posts'] ?? 0 );
		$adminUrl   = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=evolution-translate&tab=takeover' ) : home_url( '/wp-admin/' );

		$subject = sprintf( '[%s] EvolutionTranslate 邮件提醒测试成功', $siteName );
		$html    = '<!doctype html><html><body style="margin:0;padding:24px;background:#F4F4F5;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;color:#09090B;">'
			. '<div style="max-width:600px;margin:0 auto;background:#FFFFFF;border:1px solid #E4E4E7;border-radius:12px;padding:24px;">'
			. '<div style="font-size:12px;letter-spacing:0.06em;text-transform:uppercase;color:#71717A;margin-bottom:6px;">EVOLUTIONTRANSLATE · SMTP CHECK</div>'
			. '<h2 style="margin:0 0 12px;font-size:18px;color:#09090B;">未翻译变更提醒通道已连通</h2>'
			. '<p style="margin:0 0 14px;font-size:14px;line-height:1.65;color:#27272A;">当你发布新文章或修改老页面且忘记通知 AI 补翻时，插件将通过此邮箱向你发送汇总提醒（若本机 AI 定时任务已提前翻完，则自动静默不打扰）。</p>'
			. '<table style="width:100%;border-collapse:collapse;font-size:13px;margin:14px 0;border:1px solid #E4E4E7;">'
			. '<tr><td style="padding:9px 12px;border-bottom:1px solid #E4E4E7;color:#71717A;width:130px;">站点</td><td style="padding:9px 12px;border-bottom:1px solid #E4E4E7;font-weight:600;">' . esc_html( $siteName ) . '</td></tr>'
			. '<tr><td style="padding:9px 12px;border-bottom:1px solid #E4E4E7;color:#71717A;">当前提醒节奏</td><td style="padding:9px 12px;border-bottom:1px solid #E4E4E7;">' . esc_html( $modeText ) . '</td></tr>'
			. '<tr><td style="padding:9px 12px;color:#71717A;">当前待补翻篇数</td><td style="padding:9px 12px;font-weight:600;">' . (int) $pendingCnt . ' 篇</td></tr>'
			. '</table>'
			. '<p style="margin:18px 0 0;"><a href="' . esc_url( $adminUrl ) . '" style="display:inline-block;padding:10px 16px;background:#09090B;color:#FFFFFF;text-decoration:none;border-radius:8px;font-size:13px;font-weight:600;">打开 EvolutionTranslate 控制台</a></p>'
			. '</div></body></html>';

		$ok = self::deliverMail( $recipients, $subject, $html );
		return array(
			'ok'         => $ok,
			'recipients' => $recipients,
			'message'    => $ok
				? '测试邮件已发送至：' . implode( ', ', $recipients )
				: 'wp_mail() 发送失败，请检查站点 SMTP 发信插件或服务器发信配置。',
		);
	}

	/**
	 * Build a clean V5 Leica-Silver HTML digest email + copy-ready incremental AI prompt (zero secrets leaked).
	 *
	 * @param array<string,mixed> $summary Output of `QueueWorker::getPendingSummary()`.
	 * @return array{subject:string,html:string,prompt:string}
	 */
	public static function buildDigestEmail( array $summary ): array {
		$siteName = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : 'WordPress Site';
		$siteName = function_exists( 'wp_specialchars_decode' )
			? wp_specialchars_decode( $siteName, ENT_QUOTES )
			: html_entity_decode( $siteName, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( '' === trim( $siteName ) ) {
			$siteName = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		}
		$items        = isset( $summary['items'] ) && is_array( $summary['items'] ) ? $summary['items'] : array();
		$pendingPosts = (int) ( $summary['pending_posts'] ?? count( $items ) );
		$pendingJobs  = (int) ( $summary['pending_jobs'] ?? 0 );
		$restBase     = function_exists( 'rest_url' ) ? rtrim( (string) rest_url( Rest::NS ), '/' ) : rtrim( home_url( '/wp-json/' . Rest::NS ), '/' );
		$adminUrl     = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=evolution-translate&tab=takeover' ) : home_url( '/wp-admin/' );

		$postIds = array();
		$rowsHtml = '';
		$shown    = 0;
		foreach ( $items as $it ) {
			$pid = (int) ( $it['post_id'] ?? 0 );
			if ( $pid > 0 ) {
				$postIds[] = $pid;
			}
			if ( $shown >= 30 ) {
				continue;
			}
			++$shown;
			$itReason = (string) ( $it['reason'] ?? '' );
			if ( 'publish' === $itReason ) {
				$reasonLabel = '新发布';
			} elseif ( 'backfill' === $itReason ) {
				$reasonLabel = '存量补齐';
			} elseif ( 'retranslate' === $itReason || 'retranslate_all' === $itReason ) {
				$reasonLabel = '语调重翻';
			} elseif ( 'theme_changed' === $itReason ) {
				$reasonLabel = '模板变更';
			} else {
				$reasonLabel = '已修改';
			}
			$langsUpper  = array_map( 'strtoupper', (array) ( $it['langs'] ?? array() ) );
			$rawTitle    = trim( (string) ( $it['title'] ?? '' ) );
			$itemTitle   = '' !== $rawTitle ? $rawTitle : ( 'Untitled #' . $pid );
			$rowsHtml   .= '<tr>'
				. '<td style="padding:9px 10px;border-bottom:1px solid #E4E4E7;font-size:13px;"><a href="' . esc_url( (string) ( $it['url'] ?? '' ) ) . '" style="color:#09090B;text-decoration:none;font-weight:600;">' . esc_html( $itemTitle ) . '</a><div style="font-size:11px;color:#71717A;margin-top:2px;">ID #' . $pid . ' · ' . esc_html( (string) ( $it['post_type'] ?? 'post' ) ) . '</div></td>'
				. '<td style="padding:9px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;color:#52525B;white-space:nowrap;">' . esc_html( $reasonLabel ) . '</td>'
				. '<td style="padding:9px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;font-family:monospace;color:#09090B;">' . esc_html( implode( ', ', $langsUpper ) ) . '</td>'
				. '</tr>';
		}

		$moreNote = '';
		if ( $pendingPosts > $shown ) {
			$moreNote = '<p style="margin:8px 0 0;font-size:12px;color:#71717A;">其余 ' . ( $pendingPosts - $shown ) . ' 篇已省略，AI 调取 <code>/queue/pending</code> 时会自动拉取全量列表。</p>';
		}

		// Security: NEVER include X-EvolutionTranslate-Key in plaintext emails.
		$idListText = ! empty( $postIds ) ? implode( ', ', array_slice( $postIds, 0, 20 ) ) : '待翻列表';
		$prompt     = sprintf(
			'请使用已保存的本站 X-EvolutionTranslate-Key（或从 WP 后台 EvoTranslate -> AI 接管页获取），先调用 GET %s/queue/pending 确认当前 %d 篇新增/修改内容（post_id: %s），再循环调用 GET %s/work?lang=all&max_items=300&lease=1 领取去重精简待译包，按母语买手语义精翻后 POST %s/work/submit 永久锁定（status=2）并自动刷新对应 URL 缓存（若旧站不支持 /work 则回退 GET %s/batches 与 POST %s/push）。',
			$restBase,
			$pendingPosts,
			$idListText,
			$restBase,
			$restBase,
			$restBase,
			$restBase
		);

		$subject = sprintf( '[%s] EvolutionTranslate 待补翻提醒：%d 篇内容等待 AI 语义翻译', $siteName, $pendingPosts );
		$html    = '<!doctype html><html><body style="margin:0;padding:24px;background:#F4F4F5;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;color:#09090B;">'
			. '<div style="max-width:640px;margin:0 auto;background:#FFFFFF;border:1px solid #E4E4E7;border-radius:12px;padding:26px;">'
			. '<div style="font-size:12px;letter-spacing:0.06em;text-transform:uppercase;color:#71717A;margin-bottom:6px;">EVOLUTIONTRANSLATE · PENDING DIGEST</div>'
			. '<h2 style="margin:0 0 10px;font-size:19px;color:#09090B;">检测到 ' . $pendingPosts . ' 篇内容待补翻（共 ' . $pendingJobs . ' 项语种任务）</h2>'
			. '<p style="margin:0 0 16px;font-size:13.5px;line-height:1.65;color:#27272A;">95% 收录门禁已自动保护未完稿页面（英文原版照常收录，未满 95% 的外语版自动 <code>noindex</code>，绝不向 Google 暴露半成品）。复制下方指令发给你的 AI 工具即可增量补翻：</p>'
			. '<table style="width:100%;border-collapse:collapse;border:1px solid #E4E4E7;margin-bottom:14px;">'
			. '<thead><tr style="background:#FAFAFA;"><th style="text-align:left;padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;color:#52525B;">页面 / 文章</th><th style="text-align:left;padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;color:#52525B;">变更类型</th><th style="text-align:left;padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;color:#52525B;">待补翻语种</th></tr></thead>'
			. '<tbody>' . $rowsHtml . '</tbody></table>'
			. $moreNote
			. '<div style="margin-top:18px;padding:14px;background:#FAFAFA;border:1px solid #E4E4E7;border-radius:8px;">'
			. '<div style="font-size:12px;font-weight:700;color:#09090B;margin-bottom:6px;">一键复制给 AI 工具（Antigravity / Claude Code / Codex / Cursor）</div>'
			. '<div style="font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:12px;line-height:1.6;color:#18181B;word-break:break-all;">' . esc_html( $prompt ) . '</div>'
			. '</div>'
			. '<p style="margin:18px 0 0;"><a href="' . esc_url( $adminUrl ) . '" style="display:inline-block;padding:10px 16px;background:#09090B;color:#FFFFFF;text-decoration:none;border-radius:8px;font-size:13px;font-weight:600;">进入 WP 后台查看与复制接管密钥</a></p>'
			. '<p style="margin:14px 0 0;font-size:11.5px;color:#71717A;">安全提示：邮件正文永不包含明文 API Key。如需调整提醒频率或关闭，请在 WP 后台 EvoTranslate → AI 接管 & 自动队列 修改。</p>'
			. '</div></body></html>';

		return array(
			'subject' => $subject,
			'html'    => $html,
			'prompt'  => $prompt,
		);
	}

	/**
	 * Send an immediate consolidated post-upgrade audit email when Class-A or Class-B issues are found (v1.4.0).
	 * Zero plaintext API key leakage; caller (`UpgradeAuditor`) enforces per-version deduplication.
	 *
	 * @param array<string,mixed> $auditState Completed `UpgradeAuditor::getState()` array.
	 * @return array<string,mixed>
	 */
	public static function sendUpgradeAuditEmail( array $auditState ): array {
		$classAPages = (int) ( $auditState['class_a_pages'] ?? 0 );
		$classADirty = (int) ( $auditState['class_a_dirty_segments'] ?? 0 );
		$classBCount = (int) ( $auditState['class_b_count'] ?? 0 );
		if ( $classAPages <= 0 && $classBCount <= 0 ) {
			return array( 'ok' => true, 'sent' => false, 'reason' => 'no_issues' );
		}

		$recipients = Options::notifyRecipients();
		if ( empty( $recipients ) ) {
			return array( 'ok' => false, 'sent' => false, 'reason' => 'no_recipients' );
		}

		$siteName = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : 'WordPress Site';
		if ( function_exists( 'wp_specialchars_decode' ) ) {
			$siteName = wp_specialchars_decode( $siteName, ENT_QUOTES );
		}
		if ( '' === trim( $siteName ) ) {
			$siteName = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		}

		$fromVer  = (string) ( $auditState['from_version'] ?? '' );
		$toVer    = (string) ( $auditState['to_version'] ?? EVOT_VERSION );
		$scanned  = (int) ( $auditState['scanned'] ?? 0 );
		$restBase = function_exists( 'rest_url' ) ? rtrim( (string) rest_url( Rest::NS ), '/' ) : rtrim( home_url( '/wp-json/' . Rest::NS ), '/' );
		$adminUrl = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=evolution-translate&tab=takeover' ) : home_url( '/wp-admin/' );

		$rowsA = '';
		foreach ( array_slice( (array) ( $auditState['findings_a'] ?? array() ), 0, 20 ) as $fa ) {
			$langsUpper = array_map( 'strtoupper', (array) ( $fa['langs'] ?? array() ) );
			$rowsA     .= '<tr>'
				. '<td style="padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:13px;"><a href="' . esc_url( (string) ( $fa['url'] ?? '' ) ) . '" style="color:#09090B;text-decoration:none;font-weight:600;">' . esc_html( (string) ( $fa['title'] ?? '#' ) ) . '</a></td>'
				. '<td style="padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;font-family:monospace;">' . esc_html( implode( ', ', $langsUpper ) ) . '</td>'
				. '<td style="padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;color:#52525B;">' . (int) ( $fa['dirty_count'] ?? 0 ) . ' 段（最低 ' . round( (float) ( $fa['min_coverage'] ?? 0 ), 1 ) . '%）</td>'
				. '</tr>';
		}

		$rowsB = '';
		foreach ( array_slice( (array) ( $auditState['findings_b'] ?? array() ), 0, 15 ) as $fb ) {
			$rowsB .= '<tr>'
				. '<td style="padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;">' . esc_html( (string) ( $fb['title'] ?? '#' ) ) . '</td>'
				. '<td style="padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;font-family:monospace;color:#09090B;">' . esc_html( (string) ( $fb['attr'] ?? '' ) ) . '</td>'
				. '<td style="padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;color:#52525B;">' . esc_html( (string) ( $fb['sample'] ?? '' ) ) . '</td>'
				. '</tr>';
		}

		$aiPrompt = sprintf(
			'请使用已保存的本站 X-EvolutionTranslate-Key（绝不在邮件中暴露明文密钥），先调用 GET %s/queue/pending 确认 EvolutionTranslate v%s 升级体检发现的 %d 篇待补翻页面，再循环调用 GET %s/work?lang=all&max_items=300&lease=1 领取精简待译包，按母语买手语义精翻后 POST %s/work/submit（加 "urls":1 获取 purged_urls）永久锁定（status=2）并刷新缓存（若旧站不支持 /work 则回退 GET %s/batches 与 POST %s/push）。',
			$restBase,
			$toVer,
			max( 1, $classAPages ),
			$restBase,
			$restBase,
			$restBase,
			$restBase
		);

		$verLabel = '' !== $fromVer && $fromVer !== $toVer ? "v{$fromVer} → v{$toVer}" : "v{$toVer}";
		$subject  = sprintf( '[%s] EvolutionTranslate %s 全站漏翻体检报告：%d 页待补翻 / %d 条属性提示', $siteName, $verLabel, $classAPages, $classBCount );

		$html = '<!doctype html><html><body style="margin:0;padding:24px;background:#F4F4F5;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;color:#09090B;">'
			. '<div style="max-width:660px;margin:0 auto;background:#FFFFFF;border:1px solid #E4E4E7;border-radius:12px;padding:26px;">'
			. '<div style="font-size:12px;letter-spacing:0.06em;text-transform:uppercase;color:#71717A;margin-bottom:6px;">EVOLUTIONTRANSLATE · POST-UPGRADE AUDIT (' . esc_html( $verLabel ) . ')</div>'
			. '<h2 style="margin:0 0 10px;font-size:19px;color:#09090B;">全站扫描完成（共 ' . $scanned . ' 页）：' . $classAPages . ' 页待补翻（' . $classADirty . ' 段）· ' . $classBCount . ' 条疑似 data-* 属性提示</h2>'
			. '<p style="margin:0 0 16px;font-size:13.5px;line-height:1.65;color:#27272A;">A 类可直接补翻项已自动送入待译队列（已开启 Mode B API 引擎将自动补齐，模式 A 定时 AI 巡检下次心跳将直接接手）；B 类为未列入白名单但含英文长句的 <code>data-*</code> 属性，仅供主题代码核查，插件未擅自改写。</p>';

		if ( '' !== $rowsA ) {
			$html .= '<h3 style="margin:14px 0 8px;font-size:14px;color:#09090B;">A 类 · 可直接补翻页面（已自动入队）</h3>'
				. '<table style="width:100%;border-collapse:collapse;border:1px solid #E4E4E7;margin-bottom:14px;">'
				. '<thead><tr style="background:#FAFAFA;"><th style="text-align:left;padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;color:#52525B;">页面</th><th style="text-align:left;padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;color:#52525B;">缺失语种</th><th style="text-align:left;padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;color:#52525B;">待译段数</th></tr></thead>'
				. '<tbody>' . $rowsA . '</tbody></table>';
		}

		if ( '' !== $rowsB ) {
			$html .= '<h3 style="margin:14px 0 8px;font-size:14px;color:#09090B;">B 类 · 疑似未标注 data-* 文案提示（只读提示）</h3>'
				. '<table style="width:100%;border-collapse:collapse;border:1px solid #E4E4E7;margin-bottom:14px;">'
				. '<thead><tr style="background:#FAFAFA;"><th style="text-align:left;padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;color:#52525B;">页面</th><th style="text-align:left;padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;color:#52525B;">属性名</th><th style="text-align:left;padding:8px 10px;border-bottom:1px solid #E4E4E7;font-size:12px;color:#52525B;">内容摘录</th></tr></thead>'
				. '<tbody>' . $rowsB . '</tbody></table>';
		}

		$html .= '<div style="margin-top:16px;padding:14px;background:#FAFAFA;border:1px solid #E4E4E7;border-radius:8px;">'
			. '<div style="font-size:12px;font-weight:700;color:#09090B;margin-bottom:6px;">一键复制给 AI 工具接管补翻</div>'
			. '<div style="font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:12px;line-height:1.6;color:#18181B;word-break:break-all;">' . esc_html( $aiPrompt ) . '</div>'
			. '</div>'
			. '<p style="margin:18px 0 0;"><a href="' . esc_url( $adminUrl ) . '" style="display:inline-block;padding:10px 16px;background:#09090B;color:#FFFFFF;text-decoration:none;border-radius:8px;font-size:13px;font-weight:600;">打开 EvolutionTranslate 查看明细</a></p>'
			. '<p style="margin:14px 0 0;font-size:11.5px;color:#71717A;">安全提示：邮件正文永不包含明文 API Key；同一版本升级体检最多发送 1 封邮件。</p>'
			. '</div></body></html>';

		$sent = self::deliverMail( $recipients, $subject, $html );
		return array(
			'ok'         => $sent,
			'sent'       => $sent,
			'recipients' => $recipients,
			'subject'    => $subject,
			'html'       => $html,
		);
	}

	/**
	 * Exclude unpublished `future` / `scheduled_prefetch` items from a pending summary before emailing admins.
	 *
	 * @param array<string,mixed> $summary Summary payload.
	 * @return array<string,mixed>
	 */
	private static function filterScheduledFromSummary( array $summary ): array {
		$items = isset( $summary['items'] ) && is_array( $summary['items'] ) ? $summary['items'] : array();
		if ( empty( $items ) ) {
			return $summary;
		}
		$kept         = array();
		$droppedPosts = 0;
		$droppedJobs  = 0;
		foreach ( $items as $it ) {
			$reason = (string) ( $it['reason'] ?? '' );
			$status = (string) ( $it['post_status'] ?? '' );
			if ( 'scheduled_prefetch' === $reason || 'future' === $status ) {
				++$droppedPosts;
				$droppedJobs += is_array( $it['langs'] ?? null ) ? count( $it['langs'] ) : 0;
				continue;
			}
			$kept[] = $it;
		}
		if ( 0 === $droppedPosts ) {
			return $summary;
		}
		$summary['items']         = $kept;
		$summary['pending_posts'] = max( 0, (int) ( $summary['pending_posts'] ?? count( $items ) ) - $droppedPosts );
		$summary['pending_jobs']  = max( 0, (int) ( $summary['pending_jobs'] ?? 0 ) - $droppedJobs );
		if ( empty( $kept ) && 0 === $summary['pending_posts'] ) {
			$summary['digest_hash'] = sha1( 'empty' );
		}
		return $summary;
	}

	/**
	 * Low-level mail delivery wrapper (testable via `wp_mail`).
	 *
	 * @param array<int,string> $recipients Recipient email addresses.
	 */
	private static function deliverMail( array $recipients, string $subject, string $html ): bool {
		if ( ! function_exists( 'wp_mail' ) ) {
			return false;
		}
		$safeSubject = trim( (string) preg_replace( '/[\r\n\x00-\x1F]+/', ' ', $subject ) );
		$headers     = array( 'Content-Type: text/html; charset=UTF-8' );
		return (bool) wp_mail( $recipients, $safeSubject, $html, $headers );
	}
}
