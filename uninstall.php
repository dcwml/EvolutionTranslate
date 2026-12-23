<?php
/**
 * Safe uninstaller for EvolutionTranslate.
 *
 * Only wipes database tables and compiled snapshot files if the administrator
 * explicitly enabled `wipe_on_uninstall` in plugin settings.
 *
 * @package EvolutionTranslate
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$evot_opts = get_option( 'evolution_translate_settings', array() );
$evot_wipe = is_array( $evot_opts ) && ! empty( $evot_opts['wipe_on_uninstall'] );

wp_clear_scheduled_hook( 'evot_queue_cron_tick' );
wp_clear_scheduled_hook( 'evot_theme_fingerprint_check' );
wp_clear_scheduled_hook( 'evot_upgrade_audit_tick' );
wp_clear_scheduled_hook( 'evot_notify_debounce' );
wp_clear_scheduled_hook( 'evot_notify_daily' );
wp_clear_scheduled_hook( 'evot_archive_rescan' );
wp_clear_scheduled_hook( 'evot_archive_auto_tick' );
delete_site_transient( 'evolutiontranslate_github_release' );
delete_transient( 'evot_upgrade_audit_lock' );
delete_transient( 'evot_theme_fp_throttle' );
delete_transient( 'evot_queue_lock' );
delete_transient( 'evot_loopback_down' );

if ( $evot_wipe ) {
	global $wpdb;
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}evot_segments" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}evot_queue" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}evot_media_map" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}evot_tm" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	delete_option( 'evolution_translate_settings' );
	delete_option( 'evolution_translate_snapshot' );
	delete_option( 'evot_db_version' );
	delete_option( 'evot_notify_state' );
	delete_option( 'evot_theme_fingerprint' );
	delete_option( 'evot_upgrade_audit_state' );
	delete_option( 'evot_archive_auto' );
	delete_option( 'evot_tm_backfill_cursor' );
	delete_option( 'evot_work_leases' );
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'evot\_work\_lease\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_evot\_arc\_work\_%' OR option_name LIKE '\_transient\_timeout\_evot\_arc\_work\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '_evot_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	$evot_cache = WP_CONTENT_DIR . '/cache/evolution-translate';
	if ( is_dir( $evot_cache ) ) {
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $evot_cache, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $file ) {
			if ( $file->isDir() ) {
				@rmdir( $file->getRealPath() );
			} else {
				@unlink( $file->getRealPath() );
			}
		}
		@rmdir( $evot_cache );
	}
}
