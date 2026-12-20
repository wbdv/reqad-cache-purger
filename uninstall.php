<?php
/**
 * Runs on plugin deletion. Removes the settings option, the cron bookkeeping
 * options, and the warm-queue table.
 *
 * @package Nginx_Cache_Purger
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

delete_option( 'ngxcp_options' );
delete_option( 'ngxcp_cron_last_run' );
delete_option( 'ngxcp_warm_db_version' );
delete_option( 'ngxcp_fonts_pending' );
delete_option( 'ngxcp_fonts_failed' );
delete_option( 'ngxcp_warm_lock' );
wp_clear_scheduled_hook( 'ngxcp_fonts_fetch' );
wp_clear_scheduled_hook( 'ngxcp_warm_fill' );
wp_clear_scheduled_hook( 'ngxcp_min_gc' );

// Local Google Fonts, minified copies and parsed stylesheets (includes/optimize.php, minify.php, unused-css.php).
require_once ABSPATH . 'wp-admin/includes/file.php';
if ( WP_Filesystem() ) {
    global $wp_filesystem;
    $wp_filesystem->delete( WP_CONTENT_DIR . '/cache/ngxcp', true );
}

global $wpdb;
$ngxcp_table = $wpdb->prefix . 'ngxcp_warm_queue';
// Table name from $wpdb->prefix, not user input; DDL cannot be cached/parameterised.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
$wpdb->query( "DROP TABLE IF EXISTS {$ngxcp_table}" );
