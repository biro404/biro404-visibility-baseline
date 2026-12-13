<?php
/**
 * Removes everything the plugin stored.
 *
 * @package VisibilityBaseline
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

foreach ( array( 'visbase_settings', 'visbase_baseline', 'visbase_last_run', 'visbase_alert_state' ) as $visbase_option ) {
	delete_option( $visbase_option );
}
wp_clear_scheduled_hook( 'visbase_daily_check' );
