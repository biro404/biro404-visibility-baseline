<?php
/**
 * Option storage. Everything the plugin keeps lives in four non-autoloaded options.
 *
 * @package VisibilityBaseline
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Visbase_Store {

	const OPT_SETTINGS = 'visbase_settings';
	const OPT_BASELINE = 'visbase_baseline';
	const OPT_LAST     = 'visbase_last_run';
	const OPT_ALERT    = 'visbase_alert_state';

	/** Home page is always checked; this is the limit for additional pages. */
	const MAX_PAGES = 9;

	public static function settings() {
		$defaults = array(
			'page_ids'    => array(),
			'daily_check' => true,
			'email_alert' => false,
			// Off by default: some firewalls ban an IP that sends a Googlebot user agent from outside Google.
			'bot_check'   => false,
		);
		$stored = get_option( self::OPT_SETTINGS, array() );
		return wp_parse_args( is_array( $stored ) ? $stored : array(), $defaults );
	}

	public static function save_settings( array $page_ids, $daily_check, $email_alert, $bot_check = false ) {
		$clean = array();
		foreach ( $page_ids as $id ) {
			$id = absint( $id );
			if ( $id && 'publish' === get_post_status( $id ) && is_post_publicly_viewable( $id ) ) {
				$clean[] = $id;
			}
		}
		$clean = array_slice( array_values( array_unique( $clean ) ), 0, self::MAX_PAGES );
		update_option(
			self::OPT_SETTINGS,
			array(
				'page_ids'    => $clean,
				'daily_check' => (bool) $daily_check,
				'email_alert' => (bool) $email_alert,
				'bot_check'   => (bool) $bot_check,
			),
			false
		);
	}

	/**
	 * Targets to check: home first, then the selected pages that are still published.
	 *
	 * @return array[] Each: key, label, url.
	 */
	public static function targets() {
		$targets = array(
			array(
				'key'   => 'home',
				'label' => __( 'Home page', 'biro404-visibility-baseline' ),
				'url'   => home_url( '/' ),
			),
		);
		foreach ( self::settings()['page_ids'] as $id ) {
			if ( 'publish' !== get_post_status( $id ) ) {
				continue;
			}
			$url = get_permalink( $id );
			if ( ! $url || untrailingslashit( $url ) === untrailingslashit( home_url( '/' ) ) ) {
				continue;
			}
			$targets[] = array(
				'key'   => 'post-' . $id,
				'label' => get_the_title( $id ),
				'url'   => $url,
			);
		}
		return $targets;
	}

	public static function baseline() {
		$b = get_option( self::OPT_BASELINE, null );
		return is_array( $b ) ? $b : null;
	}

	public static function save_baseline( array $run, $user_id ) {
		$run['approved_at'] = time();
		$run['approved_by'] = (int) $user_id;
		update_option( self::OPT_BASELINE, $run, false );
	}

	public static function last_run() {
		$r = get_option( self::OPT_LAST, null );
		return is_array( $r ) ? $r : null;
	}

	public static function save_last_run( array $run ) {
		update_option( self::OPT_LAST, $run, false );
	}

	public static function alert_state() {
		$s = get_option( self::OPT_ALERT, array() );
		return wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'unreachable_streak' => array(),
				'emailed_hash'       => '',
				'dismissed_hash'     => '',
			)
		);
	}

	public static function save_alert_state( array $state ) {
		update_option( self::OPT_ALERT, $state, false );
	}
}
