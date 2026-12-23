<?php
/**
 * Plugin Name:       EvolutionTranslate
 * Plugin URI:        https://github.com/evolution301/EvolutionTranslate
 * Description:       AI 原生整页语义多语言引擎（O(1) 编译态快照零慢查询 + <b1>/<a1> 块级语序重排 + 95% 完稿收录门禁 + SHA-1 静态页永久锁 + 日更文章异步队列 + 开放 AI 接管 REST API + EvolutionCache 联动）。
 * Version:           1.5.3
 * Update URI:        https://github.com/evolution301/EvolutionTranslate
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Evolution301
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       evolution-translate
 */

namespace EvolutionTranslate {

defined( 'ABSPATH' ) || exit;

define( 'EVOT_VERSION', '1.5.3' );
define( 'EVOT_FILE', __FILE__ );
define( 'EVOT_DIR', __DIR__ . '/' );
define( 'EVOT_CACHE_DIR', WP_CONTENT_DIR . '/cache/evolution-translate/' );

require_once EVOT_DIR . 'includes/Languages.php';
require_once EVOT_DIR . 'includes/Options.php';
require_once EVOT_DIR . 'includes/BundleStore.php';
require_once EVOT_DIR . 'includes/Glossary.php';
require_once EVOT_DIR . 'includes/TranslationMemory.php';
require_once EVOT_DIR . 'includes/BrandProfiler.php';
require_once EVOT_DIR . 'includes/CacheBridge.php';
require_once EVOT_DIR . 'includes/Router.php';
require_once EVOT_DIR . 'includes/DomExtractor.php';
require_once EVOT_DIR . 'includes/ArchiveTranslator.php';
require_once EVOT_DIR . 'includes/SeoHead.php';
require_once EVOT_DIR . 'includes/FormBridge.php';
require_once EVOT_DIR . 'includes/FrontendSwitcher.php';
require_once EVOT_DIR . 'includes/LlmClient.php';
require_once EVOT_DIR . 'includes/Notifier.php';
require_once EVOT_DIR . 'includes/QueueWorker.php';
require_once EVOT_DIR . 'includes/Pipeline.php';
require_once EVOT_DIR . 'includes/UpgradeAuditor.php';
require_once EVOT_DIR . 'includes/MigratorTrp.php';
require_once EVOT_DIR . 'includes/WorkPackages.php';
require_once EVOT_DIR . 'includes/Rest.php';
require_once EVOT_DIR . 'includes/Updater.php';
require_once EVOT_DIR . 'includes/Admin.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once EVOT_DIR . 'includes/Cli.php';
}

final class Plugin {

	/**
	 * Boot runtime hooks.
	 */
	public static function boot(): void {
		$prevDbVer    = (string) get_option( 'evot_db_version', '' );
		$needsUpgrade = ( $prevDbVer !== EVOT_VERSION );
		if ( $needsUpgrade ) {
			BundleStore::install();
			BundleStore::ensureCacheDir();
			Options::ensureDefaults();
		}

		CacheBridge::boot();
		Router::boot();
		SeoHead::boot();
		FormBridge::boot();
		FrontendSwitcher::boot();
		Notifier::boot();
		QueueWorker::boot();
		ArchiveTranslator::boot();
		UpgradeAuditor::boot();
		Rest::boot();
		Updater::boot();
		Admin::bootToolbar();

		if ( $needsUpgrade ) {
			QueueWorker::scheduleCron();
			Notifier::syncSchedule();
			if ( '' !== $prevDbVer ) {
				UpgradeAuditor::maybeScheduleOnUpgrade( $prevDbVer, EVOT_VERSION );
			}
			update_option( 'evot_db_version', EVOT_VERSION, true );
		}

		if ( is_admin() ) {
			Admin::boot();
		}
	}

	/**
	 * Activation hook: create lightweight tables, cache dir, and high-entropy API key.
	 */
	public static function activate(): void {
		BundleStore::install();
		Options::ensureDefaults();
		BrandProfiler::maybeAutoSeedDefaults();
		BundleStore::ensureCacheDir();
		CacheBridge::syncLangPrefixes();
		QueueWorker::scheduleCron();
		Notifier::syncSchedule();
		update_option( 'evot_db_version', EVOT_VERSION, true );
		flush_rewrite_rules( false );
	}

	/**
	 * Deactivation hook: unschedule cron cleanly without deleting translations.
	 */
	public static function deactivate(): void {
		QueueWorker::unscheduleCron();
		Notifier::unscheduleAll();
		UpgradeAuditor::unschedule();
		ArchiveTranslator::unschedule();
		flush_rewrite_rules( false );
	}
}

register_activation_hook( EVOT_FILE, array( Plugin::class, 'activate' ) );
register_deactivation_hook( EVOT_FILE, array( Plugin::class, 'deactivate' ) );

// Boot early on plugins_loaded so Router rewrites REQUEST_URI before WP::parse_request().
add_action( 'plugins_loaded', array( Plugin::class, 'boot' ), -9999 );

/**
 * Namespaced switcher helper.
 *
 * @param array<string,mixed> $args Optional switcher overrides.
 */
function render_switcher( array $args = array() ): void {
	echo FrontendSwitcher::render( $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}

}

namespace {
	if ( ! function_exists( 'evolution_translate_switcher' ) ) {
		/**
		 * Public theme template tag for rendering the language switcher.
		 *
		 * @param array<string,mixed> $args Optional overrides.
		 */
		function evolution_translate_switcher( array $args = array() ): void {
			echo \EvolutionTranslate\FrontendSwitcher::render( $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	if ( ! function_exists( 'evot_register_js_strings' ) ) {
		/**
		 * Register dynamic JS UI strings for 0-SQL `window.EVOT_DICT` / `window.EVOT_T()` localization (v1.4.0).
		 *
		 * @param string            $group   Logical UI group key (e.g. `'inquiry-drawer'`, `'modal'`).
		 * @param array<int,string> $strings Source-language UI strings.
		 */
		function evot_register_js_strings( string $group, array $strings ): void {
			\EvolutionTranslate\FormBridge::registerJsStrings( $group, $strings );
		}
	}

	if ( ! function_exists( 'evot_t' ) ) {
		/**
		 * O(1) compiled-snapshot string translation helper for PHP templates & `wp_localize_script()` (v1.4.0).
		 */
		function evot_t( string $text, string $lang = '' ): string {
			return \EvolutionTranslate\FormBridge::translateText( $text, $lang );
		}
	}
}
