<?php
/**
 * Runs checks (manual or daily through WP-Cron) and decides what is worth an alert.
 *
 * A page that cannot be reached once is not reported: the network or the host can
 * hiccup. Only two unreachable checks in a row count. Losses (visible -> hidden)
 * are reported on the first check.
 *
 * @package VisibilityBaseline
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Visbase_Cron {

	const HOOK = 'visbase_daily_check';

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'scheduled' ) );
		// Self-heal: if the event got lost (cron table cleared, migration), schedule it again.
		add_action( 'admin_init', array( __CLASS__, 'activate' ) );
	}

	public static function activate() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	public static function scheduled() {
		$settings = Visbase_Store::settings();
		if ( ! $settings['daily_check'] || ! Visbase_Store::baseline() ) {
			return;
		}
		self::execute();
	}

	/**
	 * @return array The stored run, with diff and alert hash when a baseline exists.
	 */
	public static function execute() {
		$run      = Visbase_Checker::run();
		$baseline = Visbase_Store::baseline();
		$state    = Visbase_Store::alert_state();

		// Failure streak per page: first failure time + count. Confirmed = failed again at least an hour later.
		$streaks   = array();
		$confirmed = array();
		$failing   = $run['pages'];
		// robots.txt server errors use the same confirmation rule, under the key "__robots".
		$failing[] = array(
			'key'     => '__robots',
			'verdict' => (int) $run['site']['robots_status'] >= 500 ? 'unreachable' : 'visible',
		);
		foreach ( $failing as $p ) {
			if ( in_array( $p['verdict'], array( 'unreachable', 'not_checked' ), true ) ) {
				$prev = isset( $state['unreachable_streak'][ $p['key'] ] ) && is_array( $state['unreachable_streak'][ $p['key'] ] )
					? $state['unreachable_streak'][ $p['key'] ]
					: array(
						'count' => 0,
						'first' => $run['checked_at'],
					);
				$streaks[ $p['key'] ] = array(
					'count' => (int) $prev['count'] + 1,
					'first' => (int) $prev['first'],
				);
				if ( $streaks[ $p['key'] ]['count'] >= 2 && $run['checked_at'] - $streaks[ $p['key'] ]['first'] >= HOUR_IN_SECONDS ) {
					$confirmed[] = $p['key'];
				}
			}
		}
		$state['unreachable_streak'] = $streaks;
		$run['confirmed_unreachable'] = $confirmed;

		if ( $baseline ) {
			$run['diff']       = Visbase_Compare::diff( $baseline, $run );
			$run['alert_hash'] = Visbase_Compare::alert_hash( $run['diff'], $confirmed );

			$settings = Visbase_Store::settings();
			if ( '' !== $run['alert_hash'] && $settings['email_alert'] && $run['alert_hash'] !== $state['emailed_hash'] ) {
				if ( self::send_email( $run ) ) {
					$state['emailed_hash'] = $run['alert_hash'];
				}
			}
			if ( '' === $run['alert_hash'] ) {
				$state['emailed_hash']   = '';
				$state['dismissed_hash'] = '';
			}
		}

		Visbase_Store::save_last_run( $run );
		Visbase_Store::save_alert_state( $state );
		return $run;
	}

	private static function send_email( array $run ) {
		$lines = array();
		foreach ( $run['pages'] as $p ) {
			$d = isset( $run['diff']['pages'][ $p['key'] ] ) ? $run['diff']['pages'][ $p['key'] ] : null;
			if ( $d && in_array( $d['severity'], array( 'loss', 'unreachable' ), true ) ) {
				$lines[] = '- ' . wp_specialchars_decode( $p['label'], ENT_QUOTES ) . ' (' . $p['url'] . '): ' . Visbase_Report::verdict_label( $p['verdict'] );
				foreach ( Visbase_Report::reason_texts( $p ) as $r ) {
					$lines[] = '    ' . $r['what'];
				}
			}
		}
		foreach ( $run['diff']['pages'] as $key => $d ) {
			if ( 'loss' === $d['severity'] && isset( $d['label'] ) ) {
				$lines[] = '- ' . wp_specialchars_decode( $d['label'], ENT_QUOTES ) . ': ' . __( 'is no longer published.', 'biro404-visibility-baseline' );
			}
		}
		foreach ( $run['diff']['site_changes'] as $c ) {
			$lines[] = '- ' . Visbase_Report::site_change_text( $c );
		}

		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = sprintf(
			/* translators: %s: site name */
			__( '[%s] A key page changed its search visibility', 'biro404-visibility-baseline' ),
			$site
		);
		$body = __( 'BIRO 404 Visibility Baseline compared today\'s check with the state you approved and found this:', 'biro404-visibility-baseline' )
			. "\n\n" . implode( "\n", $lines ) . "\n\n"
			. __( 'Details and next steps:', 'biro404-visibility-baseline' ) . ' ' . admin_url( 'tools.php?page=biro404-visibility-baseline' ) . "\n\n"
			. __( 'You get this e-mail because alerts are switched on in Tools > BIRO 404 Visibility Baseline. You will not get it again for the same problem.', 'biro404-visibility-baseline' );

		return wp_mail( get_option( 'admin_email' ), $subject, $body );
	}
}
