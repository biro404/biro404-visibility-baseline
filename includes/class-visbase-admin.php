<?php
/**
 * Admin screen under Tools, form handlers and the admin notice.
 *
 * Every action requires manage_options and a nonce, and goes through admin-post.php.
 *
 * @package VisibilityBaseline
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Visbase_Admin {

	const SLUG = 'biro404-visibility-baseline';
	const CAP  = 'manage_options';

	const ACTIONS = array( 'check', 'approve', 'settings', 'export_html', 'export_json', 'dismiss' );

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_visbase_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( VISBASE_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		add_management_page(
			__( 'BIRO 404 Visibility Baseline', 'biro404-visibility-baseline' ),
			__( 'BIRO 404 Visibility Baseline', 'biro404-visibility-baseline' ),
			self::CAP,
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Open', 'biro404-visibility-baseline' ) . '</a>' );
		return $links;
	}

	private static function page_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'tools.php' ) );
	}

	public static function styles( $hook ) {
		if ( 'tools_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'visbase-admin', plugins_url( 'assets/css/admin.css', VISBASE_FILE ), array(), VISBASE_VERSION );
	}

	/* ----- Handlers ----- */

	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'biro404-visibility-baseline' ), 403 );
		}
		check_admin_referer( 'visbase_' . $action );
	}

	private static function back( $msg ) {
		wp_safe_redirect( self::page_url( array( 'visbase_msg' => $msg ) ) );
		exit;
	}

	public static function handle_check() {
		self::guard( 'check' );
		Visbase_Cron::execute();
		self::back( 'checked' );
	}

	public static function handle_approve() {
		self::guard( 'approve' );
		$run = Visbase_Store::last_run();
		if ( ! $run ) {
			self::back( 'no_run' );
		}
		foreach ( $run['pages'] as $p ) {
			if ( 'not_checked' === $p['verdict'] ) {
				// A baseline with unchecked pages would never watch them.
				self::back( 'incomplete' );
			}
		}
		unset( $run['diff'], $run['alert_hash'], $run['confirmed_unreachable'] );
		Visbase_Store::save_baseline( $run, get_current_user_id() );
		// Compare the stored run with the new baseline (no new requests), so the screen and notice agree.
		$run['diff']       = Visbase_Compare::diff( Visbase_Store::baseline(), $run );
		$run['alert_hash'] = '';
		Visbase_Store::save_last_run( $run );
		$state                   = Visbase_Store::alert_state();
		$state['emailed_hash']   = '';
		$state['dismissed_hash'] = '';
		Visbase_Store::save_alert_state( $state );
		self::back( 'approved' );
	}

	public static function handle_settings() {
		self::guard( 'settings' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each id is passed through absint() in save_settings().
		$ids = isset( $_POST['visbase_pages'] ) ? (array) wp_unslash( $_POST['visbase_pages'] ) : array();
		Visbase_Store::save_settings(
			array_map( 'absint', $ids ),
			! empty( $_POST['visbase_daily'] ),
			! empty( $_POST['visbase_email'] ),
			! empty( $_POST['visbase_bot'] )
		);
		self::back( count( $ids ) > Visbase_Store::MAX_PAGES ? 'saved_trimmed' : 'saved' );
	}

	public static function handle_export_html() {
		self::guard( 'export_html' );
		$run = Visbase_Store::last_run();
		if ( ! $run ) {
			self::back( 'no_run' );
		}
		Visbase_Report::send_html( $run );
	}

	public static function handle_export_json() {
		self::guard( 'export_json' );
		$run = Visbase_Store::last_run();
		if ( ! $run ) {
			self::back( 'no_run' );
		}
		Visbase_Report::send_json( $run );
	}

	public static function handle_dismiss() {
		self::guard( 'dismiss' );
		$run   = Visbase_Store::last_run();
		$state = Visbase_Store::alert_state();
		if ( $run && ! empty( $run['alert_hash'] ) ) {
			$state['dismissed_hash'] = $run['alert_hash'];
			Visbase_Store::save_alert_state( $state );
		}
		$to = wp_get_referer();
		wp_safe_redirect( $to ? $to : admin_url() );
		exit;
	}

	/* ----- Notice ----- */

	public static function notice() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins', 'tools_page_' . self::SLUG ), true ) ) {
			return;
		}
		$run = Visbase_Store::last_run();
		if ( ! $run || empty( $run['alert_hash'] ) ) {
			return;
		}
		$state = Visbase_Store::alert_state();
		if ( $state['dismissed_hash'] === $run['alert_hash'] && 'tools_page_' . self::SLUG !== $screen->id ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=visbase_dismiss' ), 'visbase_dismiss' );
		?>
		<div class="notice notice-error">
			<p><strong><?php esc_html_e( 'A key page changed its search visibility since you approved the baseline.', 'biro404-visibility-baseline' ); ?></strong></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'See what changed', 'biro404-visibility-baseline' ); ?></a>
				<?php if ( 'tools_page_' . self::SLUG !== $screen->id ) : ?>
					<a class="button-link" href="<?php echo esc_url( $dismiss ); ?>"><?php esc_html_e( 'Hide until something else changes', 'biro404-visibility-baseline' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/* ----- Screen ----- */

	private static function button_form( $action, $label, $class = 'button' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( 'visbase_' . $action ); ?>">
			<?php wp_nonce_field( 'visbase_' . $action ); ?>
			<button type="submit" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	private static function message() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only, value is whitelisted.
		$msg  = isset( $_GET['visbase_msg'] ) ? sanitize_key( wp_unslash( $_GET['visbase_msg'] ) ) : '';
		$list = array(
			'checked'       => array( 'success', __( 'Check finished.', 'biro404-visibility-baseline' ) ),
			'approved'      => array( 'success', __( 'Baseline approved. From now on you will only hear about changes.', 'biro404-visibility-baseline' ) ),
			'saved'         => array( 'success', __( 'Settings saved. Run a check to see the selected pages.', 'biro404-visibility-baseline' ) ),
			/* translators: %d: maximum number of pages */
			'saved_trimmed' => array( 'warning', sprintf( __( 'Settings saved. Only the first %d selected pages are watched.', 'biro404-visibility-baseline' ), Visbase_Store::MAX_PAGES ) ),
			'no_run'        => array( 'warning', __( 'Run a check first.', 'biro404-visibility-baseline' ) ),
			'incomplete'    => array( 'warning', __( 'Some pages were skipped because the check ran out of time. Run the check again; a baseline must include every page.', 'biro404-visibility-baseline' ) ),
		);
		if ( isset( $list[ $msg ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $list[ $msg ][0] ), esc_html( $list[ $msg ][1] ) );
		}
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$run      = Visbase_Store::last_run();
		$baseline = Visbase_Store::baseline();
		$settings = Visbase_Store::settings();
		$date_fmt = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'BIRO 404 Visibility Baseline', 'biro404-visibility-baseline' ); ?></h1>
			<p class="description visbase-intro">
				<?php esc_html_e( 'Checks what your site sends to search engines for the pages that bring you business: HTTP status, redirects, the X-Robots-Tag header, the robots meta tag, canonical, robots.txt and the sitemap. Approve the result as your baseline on launch or handover day, and you will only be told when something changes. Nothing on your site is ever changed.', 'biro404-visibility-baseline' ); ?>
			</p>
			<?php self::message(); ?>

			<?php if ( $run ) : ?>
				<?php
				$hidden     = count( array_filter( $run['pages'], function ( $p ) { return 'hidden' === $p['verdict']; } ) );
				$unsure     = count( array_filter( $run['pages'], function ( $p ) { return in_array( $p['verdict'], array( 'unreachable', 'not_checked' ), true ); } ) );
				$has_change = ! empty( $run['alert_hash'] );
				// Pages hidden as approved are not a problem once a baseline exists.
				$as_approved = ! empty( $run['diff']['pages'] ) && ! $has_change;
				$box         = ( $hidden && ! $as_approved ) ? 'notice-error' : ( $unsure ? 'notice-warning' : 'notice-success' );
				if ( $has_change ) {
					$box = 'notice-error';
				}
				?>
				<div class="notice inline visbase-status <?php echo esc_attr( $box ); ?>">
					<p class="visbase-headline"><strong><?php echo esc_html( Visbase_Report::headline( $run ) ); ?></strong></p>
					<p>
						<?php
						/* translators: 1: date and time, 2: seconds */
						echo esc_html( sprintf( __( 'Last check: %1$s (%2$s s).', 'biro404-visibility-baseline' ), wp_date( $date_fmt, $run['checked_at'] ), $run['duration'] ) );
						echo ' ';
						if ( $baseline ) {
							$approver = get_userdata( (int) $baseline['approved_by'] );
							echo esc_html(
								sprintf(
									/* translators: 1: date, 2: user name */
									__( 'Baseline approved %1$s by %2$s.', 'biro404-visibility-baseline' ),
									wp_date( $date_fmt, $baseline['approved_at'] ),
									$approver ? $approver->display_name : '-'
								)
							);
						} else {
							esc_html_e( 'No baseline yet: review the results below, then approve them.', 'biro404-visibility-baseline' );
						}
						?>
					</p>
				</div>
			<?php endif; ?>

			<div class="visbase-actions">
				<?php self::button_form( 'check', __( 'Check now', 'biro404-visibility-baseline' ), 'button button-primary' ); ?>
				<?php if ( $run ) : ?>
					<?php self::button_form( 'approve', $baseline ? __( 'Approve current state as new baseline', 'biro404-visibility-baseline' ) : __( 'Approve as baseline', 'biro404-visibility-baseline' ) ); ?>
					<?php self::button_form( 'export_html', __( 'Download report (HTML)', 'biro404-visibility-baseline' ) ); ?>
					<?php self::button_form( 'export_json', __( 'Download evidence (JSON)', 'biro404-visibility-baseline' ) ); ?>
				<?php endif; ?>
			</div>
			<?php if ( $run ) : ?>
				<p class="description"><?php esc_html_e( 'Approving says "this is how it should be". A page that is hidden on purpose (for example a thank-you page) stays quiet after approval.', 'biro404-visibility-baseline' ); ?></p>
			<?php endif; ?>

			<?php if ( $run ) : ?>
				<?php self::render_results( $run ); ?>
			<?php else : ?>
				<p><?php esc_html_e( 'No check has run yet. Choose your key pages below, save, then press "Check now".', 'biro404-visibility-baseline' ); ?></p>
			<?php endif; ?>

			<?php self::render_settings( $settings ); ?>

			<h2><?php esc_html_e( 'Privacy and limits', 'biro404-visibility-baseline' ); ?></h2>
			<ul class="visbase-list">
				<li><?php esc_html_e( 'Requests go only to this site\'s own address. No data is sent to any other server, and there is no account or tracking.', 'biro404-visibility-baseline' ); ?></li>
				<li><?php esc_html_e( 'The plugin only reads. It never changes settings, files, robots.txt or meta tags.', 'biro404-visibility-baseline' ); ?></li>
				<li><?php esc_html_e( 'Requests come from your own server, not from Google\'s network. Use Google Search Console (URL Inspection) to confirm what Google itself sees.', 'biro404-visibility-baseline' ); ?></li>
				<li><?php esc_html_e( 'A page that cannot be reached once is not reported; two failed checks at least an hour apart are.', 'biro404-visibility-baseline' ); ?></li>
			</ul>
			<p class="description">
				<?php
				printf(
					/* translators: %s: link to the publisher's site */
					esc_html__( 'Made by %s, a web studio that builds and maintains sites.', 'biro404-visibility-baseline' ),
					'<a href="https://biro404.rs/" target="_blank" rel="noopener noreferrer">BIRO 404</a>'
				);
				?>
			</p>
		</div>
		<?php
	}

	private static function render_results( array $run ) {
		$diff = isset( $run['diff'] ) ? $run['diff'] : null;

		$site_texts = Visbase_Report::site_texts( $run );
		if ( $diff && $diff['site_changes'] ) {
			foreach ( $diff['site_changes'] as $c ) {
				array_unshift(
					$site_texts,
					array(
						'level' => 'block',
						'what'  => Visbase_Report::site_change_text( $c ),
						'next'  => '',
					)
				);
			}
		}
		if ( $site_texts ) {
			echo '<h2>' . esc_html__( 'Whole site', 'biro404-visibility-baseline' ) . '</h2>';
			foreach ( $site_texts as $t ) {
				printf(
					'<div class="visbase-f %1$s"><p><strong>%2$s</strong></p><p>%3$s</p></div>',
					esc_attr( $t['level'] ),
					esc_html( $t['what'] ),
					esc_html( $t['next'] )
				);
			}
		}
		?>
		<h2><?php esc_html_e( 'Key pages', 'biro404-visibility-baseline' ); ?></h2>
		<table class="widefat striped visbase-table">
			<thead>
				<tr>
					<th scope="col" class="visbase-col-page"><?php esc_html_e( 'Page', 'biro404-visibility-baseline' ); ?></th>
					<th scope="col" class="visbase-col-narrow"><?php esc_html_e( 'Search engines', 'biro404-visibility-baseline' ); ?></th>
					<th scope="col" class="visbase-col-narrow"><?php esc_html_e( 'Since baseline', 'biro404-visibility-baseline' ); ?></th>
					<th scope="col"><?php esc_html_e( 'What we found and what to do', 'biro404-visibility-baseline' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $run['pages'] as $p ) : ?>
				<?php $d = $diff && isset( $diff['pages'][ $p['key'] ] ) ? $diff['pages'][ $p['key'] ] : null; ?>
				<tr>
					<td><strong><?php echo esc_html( $p['label'] ); ?></strong><br><a href="<?php echo esc_url( $p['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $p['url'] ); ?></a></td>
					<td><span class="visbase-pill visbase-<?php echo esc_attr( $p['verdict'] ); ?>"><?php echo esc_html( Visbase_Report::verdict_label( $p['verdict'] ) ); ?></span></td>
					<td>
						<?php if ( $d ) : ?>
							<span class="visbase-pill visbase-<?php echo esc_attr( $d['severity'] ); ?>"><?php echo esc_html( Visbase_Report::severity_label( $d['severity'] ) ); ?></span>
							<?php if ( $d['changes'] ) : ?>
								<ul class="visbase-change-list">
								<?php foreach ( $d['changes'] as $c ) : ?>
									<li><?php echo esc_html( Visbase_Report::field_label( $c['field'] ) . ': ' . Visbase_Report::value_text( $c['before'] ) . ' → ' . Visbase_Report::value_text( $c['after'] ) ); ?></li>
								<?php endforeach; ?>
								</ul>
							<?php endif; ?>
						<?php else : ?>
							<span class="description">&ndash;</span>
						<?php endif; ?>
					</td>
					<td>
						<?php
						$texts = Visbase_Report::reason_texts( $p );
						if ( ! $texts && 'visible' === $p['verdict'] ) {
							echo '<p>' . esc_html__( 'Nothing blocks this page.', 'biro404-visibility-baseline' ) . '</p>';
						}
						foreach ( $texts as $t ) {
							printf(
								'<div class="visbase-f %1$s"><p><strong>%2$s</strong></p><p>%3$s</p>%4$s</div>',
								esc_attr( $t['level'] ),
								esc_html( $t['what'] ),
								esc_html( $t['why'] ),
								'' !== $t['next'] ? '<p>' . esc_html( $t['next'] ) . '</p>' : ''
							);
						}
						$rows = Visbase_Report::evidence_rows( $p );
						if ( $rows ) :
							?>
							<details class="visbase-ev"><summary><?php esc_html_e( 'Evidence', 'biro404-visibility-baseline' ); ?></summary>
								<table><?php foreach ( $rows as $k => $v ) : ?><tr><td><?php echo esc_html( $k ); ?></td><td><?php echo esc_html( $v ); ?></td></tr><?php endforeach; ?></table>
							</details>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			<?php if ( $diff ) : ?>
				<?php foreach ( $diff['pages'] as $key => $d ) : ?>
					<?php if ( isset( $d['label'] ) ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $d['label'] ); ?></strong><br><?php echo esc_html( $d['url'] ); ?></td>
						<td>&ndash;</td>
						<td><span class="visbase-pill visbase-<?php echo esc_attr( $d['severity'] ); ?>"><?php echo esc_html( Visbase_Report::severity_label( $d['severity'] ) ); ?></span></td>
						<td><?php echo 'loss' === $d['severity'] ? esc_html__( 'This page was in the baseline and is no longer published.', 'biro404-visibility-baseline' ) : esc_html__( 'This page was in the baseline but is no longer on the watch list.', 'biro404-visibility-baseline' ); ?></td>
					</tr>
					<?php endif; ?>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_settings( array $settings ) {
		$pages = get_pages(
			array(
				'post_status' => 'publish',
				'sort_column' => 'menu_order,post_title',
				'number'      => 200,
			)
		);
		// Selected pages always appear, even when they fall outside the first 200.
		$listed  = wp_list_pluck( $pages, 'ID' );
		$missing = array_diff( $settings['page_ids'], array_map( 'intval', $listed ) );
		if ( $missing ) {
			$pages = array_merge( $pages, get_posts( array( 'post__in' => array_values( $missing ), 'post_type' => 'any', 'post_status' => 'publish', 'numberposts' => count( $missing ) ) ) );
		}
		$front = (int) get_option( 'page_on_front' );
		?>
		<h2><?php esc_html_e( 'Settings', 'biro404-visibility-baseline' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="visbase_settings">
			<?php wp_nonce_field( 'visbase_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Key pages', 'biro404-visibility-baseline' ); ?></th>
					<td>
						<p class="description">
							<?php
							/* translators: %d: maximum number of pages */
							echo esc_html( sprintf( __( 'The home page is always checked. Choose up to %d more: the pages people find you through, such as services, prices and contact.', 'biro404-visibility-baseline' ), Visbase_Store::MAX_PAGES ) );
							?>
						</p>
						<div class="visbase-pages">
						<?php foreach ( $pages as $page ) : ?>
							<?php
							if ( $page->ID === $front ) {
								continue;
							}
							?>
							<label><input type="checkbox" name="visbase_pages[]" value="<?php echo esc_attr( $page->ID ); ?>" <?php checked( in_array( $page->ID, $settings['page_ids'], true ) ); ?>> <?php echo esc_html( $page->post_title ? $page->post_title : '#' . $page->ID ); ?></label>
						<?php endforeach; ?>
						<?php if ( ! $pages ) : ?>
							<em><?php esc_html_e( 'No published pages yet.', 'biro404-visibility-baseline' ); ?></em>
						<?php endif; ?>
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Daily check', 'biro404-visibility-baseline' ); ?></th>
					<td><label><input type="checkbox" name="visbase_daily" value="1" <?php checked( $settings['daily_check'] ); ?>> <?php esc_html_e( 'Check once a day after a baseline is approved (WP-Cron, only requests to this site).', 'biro404-visibility-baseline' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'E-mail alert', 'biro404-visibility-baseline' ); ?></th>
					<td>
						<label><input type="checkbox" name="visbase_email" value="1" <?php checked( $settings['email_alert'] ); ?>>
						<?php
						/* translators: %s: admin e-mail address */
						echo esc_html( sprintf( __( 'E-mail the site administrator (%s) once per new problem.', 'biro404-visibility-baseline' ), get_option( 'admin_email' ) ) );
						?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Googlebot comparison', 'biro404-visibility-baseline' ); ?></th>
					<td>
						<label><input type="checkbox" name="visbase_bot" value="1" <?php checked( $settings['bot_check'] ); ?>> <?php esc_html_e( 'Also request each page with a Googlebot user agent, to find servers that answer bots differently.', 'biro404-visibility-baseline' ); ?></label>
						<p class="description"><?php esc_html_e( 'Off by default. Some firewalls (for example the "block fake Google crawlers" option) may block your own server\'s address when it sends this user agent. Turn it on only if you know your firewall settings.', 'biro404-visibility-baseline' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save settings', 'biro404-visibility-baseline' ) ); ?>
		</form>
		<?php
	}
}
