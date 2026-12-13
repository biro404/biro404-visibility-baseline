<?php
/**
 * Plain-language texts for findings, plus the exportable client report (HTML) and evidence (JSON).
 *
 * @package VisibilityBaseline
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Visbase_Report {

	public static function verdict_label( $verdict ) {
		$labels = array(
			'visible'     => __( 'Google can index it', 'biro404-visibility-baseline' ),
			'hidden'      => __( 'Hidden from Google', 'biro404-visibility-baseline' ),
			'unreachable' => __( 'Could not be checked', 'biro404-visibility-baseline' ),
			'not_checked' => __( 'Skipped (time limit)', 'biro404-visibility-baseline' ),
		);
		return isset( $labels[ $verdict ] ) ? $labels[ $verdict ] : $verdict;
	}

	public static function severity_label( $severity ) {
		$labels = array(
			'loss'        => __( 'Got worse', 'biro404-visibility-baseline' ),
			'unreachable' => __( 'Not reachable now', 'biro404-visibility-baseline' ),
			'change'      => __( 'Changed', 'biro404-visibility-baseline' ),
			'gain'        => __( 'Got better', 'biro404-visibility-baseline' ),
			'same'        => __( 'Same as approved', 'biro404-visibility-baseline' ),
			'new'         => __( 'Not in baseline yet', 'biro404-visibility-baseline' ),
			'removed'     => __( 'No longer watched', 'biro404-visibility-baseline' ),
		);
		return isset( $labels[ $severity ] ) ? $labels[ $severity ] : $severity;
	}

	/**
	 * @return array[] Each: level (block|warn|info), what, why, next.
	 */
	public static function reason_texts( array $p ) {
		$out    = array();
		$status = isset( $p['status'] ) ? (int) $p['status'] : 0;
		foreach ( isset( $p['reasons'] ) ? $p['reasons'] : array() as $code ) {
			switch ( $code ) {
				case 'request_failed':
					$out[] = array(
						'level' => 'warn',
						'what'  => __( 'The site could not load this page when it checked itself.', 'biro404-visibility-baseline' ),
						'why'   => __( 'This can be a short network hiccup, or a host that blocks requests a site makes to itself. It is not proof that Google is blocked.', 'biro404-visibility-baseline' ),
						'next'  => __( 'Check again later. If it repeats, open the page in a private browser window and ask your host whether loopback requests are allowed.', 'biro404-visibility-baseline' ),
					);
					break;
				case 'server_error':
					$out[] = array(
						'level' => 'warn',
						/* translators: %d: HTTP status code */
						'what'  => sprintf( __( 'The page answered with a server error (HTTP %d).', 'biro404-visibility-baseline' ), $status ),
						'why'   => __( 'Google retries failing pages, but repeated errors drop them from results. HTTP 503 usually means maintenance mode is on.', 'biro404-visibility-baseline' ),
						'next'  => __( 'Switch off maintenance mode if it is on; otherwise check the server error log or ask your host.', 'biro404-visibility-baseline' ),
					);
					break;
				case 'client_error':
					$out[] = array(
						'level' => 'block',
						/* translators: %d: HTTP status code */
						'what'  => sprintf( __( 'The page answers HTTP %d instead of showing its content.', 'biro404-visibility-baseline' ), $status ),
						'why'   => __( 'Pages that answer 404 or 410 are removed from Google.', 'biro404-visibility-baseline' ),
						'next'  => __( 'Restore the page, or redirect its address to the page that replaced it.', 'biro404-visibility-baseline' ),
					);
					break;
				case 'auth_required':
					$out[] = array(
						'level' => 'block',
						/* translators: %d: HTTP status code */
						'what'  => sprintf( __( 'The page asks for a password or refuses access (HTTP %d).', 'biro404-visibility-baseline' ), $status ),
						'why'   => __( 'Google cannot log in, so it cannot index the page. Staging sites are often protected this way, and the protection sometimes survives the move.', 'biro404-visibility-baseline' ),
						'next'  => __( 'If the site is live, remove the password protection in the hosting panel or the security plugin.', 'biro404-visibility-baseline' ),
					);
					break;
				case 'redirect_other_host':
					$out[] = array(
						'level' => 'block',
						/* translators: %s: destination URL */
						'what'  => sprintf( __( 'The page redirects to another domain: %s', 'biro404-visibility-baseline' ), $p['final_url'] ),
						'why'   => __( 'Google indexes the destination, not this page. Redirects to a staging or old domain are a common leftover after a move.', 'biro404-visibility-baseline' ),
						'next'  => __( 'Check the redirect in your redirect plugin, .htaccess file or hosting panel.', 'biro404-visibility-baseline' ),
					);
					break;
				case 'canonical_other_host':
					$out[] = array(
						'level' => 'block',
						/* translators: %s: canonical URL */
						'what'  => sprintf( __( 'The page tells search engines that its original lives on another domain: %s', 'biro404-visibility-baseline' ), $p['canonical'] ),
						'why'   => __( 'Google will usually show the other domain instead of this page. This is a typical staging leftover.', 'biro404-visibility-baseline' ),
						'next'  => __( 'Correct the canonical address in your SEO plugin, or search the database for the old domain.', 'biro404-visibility-baseline' ),
					);
					break;
				case 'canonical_other_url':
					$out[] = array(
						'level' => 'info',
						/* translators: %s: canonical URL */
						'what'  => sprintf( __( 'The page names a different address as its main version: %s', 'biro404-visibility-baseline' ), $p['canonical'] ),
						'why'   => __( 'That is correct for duplicate pages. For a key page it is usually a mistake.', 'biro404-visibility-baseline' ),
						'next'  => __( 'Make sure this is intended.', 'biro404-visibility-baseline' ),
					);
					break;
				case 'header_noindex':
					$out[] = array(
						'level' => 'block',
						/* translators: %s: header value */
						'what'  => sprintf( __( 'The server sends the header "X-Robots-Tag: %s".', 'biro404-visibility-baseline' ), $p['x_robots'] ),
						'why'   => __( 'This header tells Google not to index the page and wins over anything inside the page. It comes from the server, host, CDN or a plugin, not from the page editor, so it is easy to miss.', 'biro404-visibility-baseline' ),
						'next'  => __( 'Look for X-Robots-Tag in .htaccess, the Nginx configuration, or the host and CDN settings. Rules written for staging often survive a move.', 'biro404-visibility-baseline' ),
					);
					break;
				case 'meta_noindex':
					$out[] = self::meta_noindex_text( $p );
					break;
				case 'robots_blocked':
					$out[] = array(
						'level' => 'block',
						/* translators: %s: robots.txt rule */
						'what'  => sprintf( __( 'robots.txt blocks this address (%s).', 'biro404-visibility-baseline' ), $p['robots_rule'] ),
						'why'   => __( 'Google will not read the page. It may still list the bare address, without any content.', 'biro404-visibility-baseline' ),
						'next'  => __( 'Edit robots.txt: a file in the site root, or the robots.txt editor of your SEO plugin.', 'biro404-visibility-baseline' ),
					);
					break;
				case 'not_in_sitemap':
					$out[] = array(
						'level' => 'warn',
						'what'  => __( 'The page is not listed in the sitemap.', 'biro404-visibility-baseline' ),
						'why'   => __( 'Not fatal, but the sitemap is how Google discovers pages quickly.', 'biro404-visibility-baseline' ),
						'next'  => __( 'Check that the page is not excluded in the sitemap settings of your SEO plugin.', 'biro404-visibility-baseline' ),
					);
					break;
				case 'redirected':
					$out[] = array(
						'level' => 'info',
						/* translators: %s: destination URL */
						'what'  => sprintf( __( 'The address redirects to %s on the same site.', 'biro404-visibility-baseline' ), $p['final_url'] ),
						'why'   => __( 'Fine if intended; the destination is what gets indexed.', 'biro404-visibility-baseline' ),
						'next'  => '',
					);
					break;
				case 'googlebot_differs':
					$out[] = array(
						'level' => 'warn',
						/* translators: %s: list of differences */
						'what'  => sprintf( __( 'The server answers differently when the request looks like Googlebot: %s', 'biro404-visibility-baseline' ), implode( '; ', $p['googlebot_diff'] ) ),
						'why'   => __( 'Firewalls, security plugins and CDNs sometimes treat bots differently. This request came from your own server, not from Google, so confirm before acting.', 'biro404-visibility-baseline' ),
						'next'  => __( 'Confirm with Google Search Console: URL Inspection, then "Test live URL".', 'biro404-visibility-baseline' ),
					);
					break;
			}
		}
		return $out;
	}

	private static function meta_noindex_text( array $p ) {
		$base = array(
			'level' => 'block',
			/* translators: %s: robots meta content */
			'what'  => sprintf( __( 'The page contains a robots meta tag: %s', 'biro404-visibility-baseline' ), $p['meta_robots'] ),
			'why'   => __( 'This tells Google not to show the page in results.', 'biro404-visibility-baseline' ),
		);
		$seo = isset( $p['seo_plugin'] ) ? $p['seo_plugin'] : '';
		switch ( $p['noindex_source'] ) {
			case 'setting':
				$base['why'] .= ' ' . __( 'It comes from Settings > Reading > "Discourage search engines from indexing this site".', 'biro404-visibility-baseline' );
				$base['next'] = __( 'If the site is live, untick that setting. This plugin will not change it for you.', 'biro404-visibility-baseline' );
				break;
			case 'seo_plugin':
				/* translators: %s: SEO plugin name */
				$base['why'] .= ' ' . sprintf( __( 'Most likely printed by %s, from a setting on this page or a global rule.', 'biro404-visibility-baseline' ), $seo );
				/* translators: %s: SEO plugin name */
				$base['next'] = sprintf( __( 'Open the page in the editor and check the %s settings for "noindex". Also check its global rules for this content type.', 'biro404-visibility-baseline' ), $seo );
				break;
			default:
				$base['why'] .= ' ' . __( 'No known SEO plugin is active, so the theme or another plugin prints it.', 'biro404-visibility-baseline' );
				$base['next'] = __( 'Check recently installed or updated plugins and the theme header.', 'biro404-visibility-baseline' );
		}
		return $base;
	}

	/** Site-wide findings for the current run. */
	public static function site_texts( array $run ) {
		$s   = $run['site'];
		$out = array();
		if ( 0 === $s['blog_public'] ) {
			$out[] = array(
				'level' => 'block',
				'what'  => __( '"Discourage search engines from indexing this site" is switched on.', 'biro404-visibility-baseline' ),
				'next'  => __( 'Settings > Reading. Untick it when the site goes live.', 'biro404-visibility-baseline' ),
			);
		}
		if ( $s['staging_hint'] ) {
			$out[] = array(
				'level' => 'info',
				/* translators: %s: host name */
				'what'  => sprintf( __( 'The site address (%s) looks like a staging or development address.', 'biro404-visibility-baseline' ), $run['host'] ),
				'next'  => __( 'Approve the baseline on the live domain, not on staging.', 'biro404-visibility-baseline' ),
			);
		}
		if ( $s['robots_status'] >= 500 ) {
			$out[] = array(
				'level' => 'block',
				/* translators: %d: HTTP status code */
				'what'  => sprintf( __( 'robots.txt answers with a server error (HTTP %d). Google may stop crawling the whole site while this lasts.', 'biro404-visibility-baseline' ), $s['robots_status'] ),
				'next'  => __( 'Ask your host to fix the error for /robots.txt.', 'biro404-visibility-baseline' ),
			);
		}
		if ( null === $s['sitemap']['found'] ) {
			$out[] = array(
				'level' => 'warn',
				'what'  => __( 'The sitemap could not be read this time (the request failed or the server answered with an error).', 'biro404-visibility-baseline' ),
				'next'  => __( 'Check again later. Sitemap presence is shown as "unknown" until it can be read.', 'biro404-visibility-baseline' ),
			);
		} elseif ( false === $s['sitemap']['found'] ) {
			$out[] = array(
				'level' => 'warn',
				'what'  => __( 'No sitemap was found (robots.txt, /wp-sitemap.xml, /sitemap_index.xml, /sitemap.xml).', 'biro404-visibility-baseline' ),
				'next'  => __( 'Enable the sitemap in WordPress or your SEO plugin.', 'biro404-visibility-baseline' ),
			);
		}
		if ( $s['sitemap']['foreign_count'] > 0 ) {
			$out[] = array(
				'level' => 'warn',
				/* translators: 1: number of addresses, 2: host names */
				'what'  => sprintf( __( 'The sitemap lists %1$d addresses on another domain (%2$s).', 'biro404-visibility-baseline' ), $s['sitemap']['foreign_count'], implode( ', ', $s['sitemap']['foreign_hosts'] ) ),
				'next'  => __( 'Usually a leftover from staging or an old domain. Search and replace the old address in the database, then clear the SEO plugin cache.', 'biro404-visibility-baseline' ),
			);
		}
		return $out;
	}

	public static function site_change_text( array $c ) {
		switch ( $c['field'] ) {
			case 'blog_public':
				return 1 === (int) $c['after']
					? __( '"Discourage search engines" was switched off since the baseline.', 'biro404-visibility-baseline' )
					: __( '"Discourage search engines" was switched on since the baseline. The whole site is now asking Google not to index it.', 'biro404-visibility-baseline' );
			case 'sitemap_found':
				return __( 'The sitemap can no longer be found.', 'biro404-visibility-baseline' );
			case 'robots_error':
				/* translators: %d: HTTP status code */
				return sprintf( __( 'robots.txt now answers with a server error (HTTP %d). Google may pause crawling the whole site.', 'biro404-visibility-baseline' ), (int) $c['after'] );
			case 'sitemap_foreign':
				/* translators: %d: number of addresses */
				return sprintf( __( 'The sitemap now lists %d addresses on another domain.', 'biro404-visibility-baseline' ), (int) $c['after'] );
		}
		return $c['field'];
	}

	public static function field_label( $field ) {
		$labels = array(
			'status'         => __( 'HTTP status', 'biro404-visibility-baseline' ),
			'final_url'      => __( 'Final address', 'biro404-visibility-baseline' ),
			'header_noindex' => __( 'noindex in HTTP header', 'biro404-visibility-baseline' ),
			'meta_noindex'   => __( 'noindex in the page', 'biro404-visibility-baseline' ),
			'robots_blocked' => __( 'Blocked by robots.txt', 'biro404-visibility-baseline' ),
			'canonical'      => __( 'Canonical address', 'biro404-visibility-baseline' ),
			'in_sitemap'     => __( 'Listed in sitemap', 'biro404-visibility-baseline' ),
			'bot_differs'    => __( 'Different answer for Googlebot', 'biro404-visibility-baseline' ),
		);
		return isset( $labels[ $field ] ) ? $labels[ $field ] : $field;
	}

	public static function value_text( $v ) {
		if ( true === $v ) {
			return __( 'yes', 'biro404-visibility-baseline' );
		}
		if ( false === $v ) {
			return __( 'no', 'biro404-visibility-baseline' );
		}
		if ( null === $v ) {
			return __( 'unknown', 'biro404-visibility-baseline' );
		}
		if ( '' === $v ) {
			return __( 'none', 'biro404-visibility-baseline' );
		}
		return (string) $v;
	}

	public static function headline( array $run ) {
		$total   = count( $run['pages'] );
		$counts  = array_count_values( wp_list_pluck( $run['pages'], 'verdict' ) );
		$hidden  = isset( $counts['hidden'] ) ? $counts['hidden'] : 0;
		$unknown = ( isset( $counts['unreachable'] ) ? $counts['unreachable'] : 0 ) + ( isset( $counts['not_checked'] ) ? $counts['not_checked'] : 0 );
		// With an approved baseline the headline speaks about what got worse, so a page hidden on purpose stays quiet.
		if ( ! empty( $run['diff']['pages'] ) ) {
			$loss = 0;
			foreach ( $run['diff']['pages'] as $d ) {
				if ( 'loss' === $d['severity'] ) {
					$loss++;
				}
			}
			if ( $loss ) {
				/* translators: 1: pages that got worse, 2: total pages */
				return sprintf( __( '%1$d of %2$d key pages got worse since the approved baseline.', 'biro404-visibility-baseline' ), $loss, $total );
			}
			if ( ! empty( $run['alert_hash'] ) ) {
				return __( 'A site-wide setting changed since the approved baseline.', 'biro404-visibility-baseline' );
			}
			if ( $hidden && ! $unknown ) {
				/* translators: %d: pages hidden at baseline time and still hidden */
				return sprintf( _n( 'Same as the approved baseline. %d key page is hidden, as approved.', 'Same as the approved baseline. %d key pages are hidden, as approved.', $hidden, 'biro404-visibility-baseline' ), $hidden );
			}
		}
		if ( 0 === $hidden && $unknown ) {
			/* translators: 1: pages that could not be checked, 2: total pages */
			return sprintf( __( 'Nothing hidden was found, but %1$d of %2$d key pages could not be checked.', 'biro404-visibility-baseline' ), $unknown, $total );
		}
		if ( 0 === $hidden ) {
			/* translators: %d: number of pages */
			return sprintf( _n( 'The %d key page checked can be indexed by Google.', 'All %d key pages checked can be indexed by Google.', $total, 'biro404-visibility-baseline' ), $total );
		}
		/* translators: 1: hidden pages, 2: total pages */
		return sprintf( __( '%1$d of %2$d key pages are hidden from Google.', 'biro404-visibility-baseline' ), $hidden, $total );
	}

	/** Evidence rows shown for each page. */
	public static function evidence_rows( array $p ) {
		if ( 'not_checked' === $p['verdict'] ) {
			return array();
		}
		return array(
			__( 'HTTP status', 'biro404-visibility-baseline' )     => $p['status'] ? (string) $p['status'] : ( '' !== $p['error'] ? $p['error'] : '-' ),
			__( 'Final address', 'biro404-visibility-baseline' )   => $p['final_url'],
			'X-Robots-Tag'                                   => '' !== $p['x_robots'] ? $p['x_robots'] : '-',
			__( 'Robots meta tag', 'biro404-visibility-baseline' ) => '' !== $p['meta_robots'] ? $p['meta_robots'] : '-',
			__( 'Canonical', 'biro404-visibility-baseline' )       => '' !== $p['canonical'] ? $p['canonical'] : '-',
			__( 'robots.txt', 'biro404-visibility-baseline' )      => $p['robots_rule'] ? $p['robots_rule'] : __( 'no rule matches', 'biro404-visibility-baseline' ),
			__( 'In sitemap', 'biro404-visibility-baseline' )      => self::value_text( $p['in_sitemap'] ),
		);
	}

	public static function send_json( array $run ) {
		$baseline = Visbase_Store::baseline();
		$payload  = array(
			'generator' => 'BIRO 404 Visibility Baseline ' . VISBASE_VERSION,
			'site'      => home_url( '/' ),
			'current'   => $run,
			'baseline'  => $baseline,
		);
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="visibility-evidence-' . gmdate( 'Y-m-d' ) . '.json"' );
		echo wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		exit;
	}

	public static function send_html( array $run ) {
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="visibility-report-' . gmdate( 'Y-m-d' ) . '.html"' );
		echo self::html( $run ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped inside html().
		exit;
	}

	/**
	 * Styles of the standalone report, printed through the WordPress style API so the downloaded file stays self-contained.
	 */
	private static function print_styles() {
		wp_register_style( 'visbase-report', false, array(), VISBASE_VERSION );
		wp_add_inline_style(
			'visbase-report',
			'body{font:15px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;color:#1d2327;max-width:820px;margin:32px auto;padding:0 20px}'
			. 'h1{font-size:24px;margin:0 0 4px}h2{font-size:17px;margin:28px 0 8px}.muted{color:#646970;font-size:13px}'
			. '.lead{font-size:18px;font-weight:600;margin:20px 0 6px}.card{border:1px solid #dcdcde;border-radius:6px;padding:14px 16px;margin:12px 0;break-inside:avoid}'
			. '.pill{display:inline-block;font-size:12px;font-weight:600;padding:2px 8px;border-radius:10px;margin-left:6px;vertical-align:middle}'
			. '.visible,.s-gain{background:#e7f6ea;color:#1a6b2b}.hidden,.s-loss{background:#fbe9e9;color:#a01b1b}.unreachable,.not_checked,.s-unreachable,.s-change{background:#fcf3e1;color:#7a4e00}.s-new,.s-removed{background:#f0f0f1;color:#50575e}'
			. '.f{margin:8px 0;padding-left:10px;border-left:3px solid #dcdcde}.f.block{border-color:#d63638}.f.warn{border-color:#dba617}'
			. '.f p{margin:2px 0}table{border-collapse:collapse;width:100%;font-size:13px;margin-top:8px}td{border-top:1px solid #f0f0f1;padding:4px 6px;vertical-align:top;word-break:break-all}td:first-child{width:150px;color:#646970;word-break:normal}'
		);
		wp_print_styles( array( 'visbase-report' ) );
	}

	/** Standalone, printable client report. Every dynamic value is escaped here. */
	public static function html( array $run ) {
		$baseline = Visbase_Store::baseline();
		$site     = get_bloginfo( 'name' );
		$date_fmt = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		ob_start();
		?>
<!doctype html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo esc_html( sprintf( /* translators: %s: site name */ __( 'Search visibility report: %s', 'biro404-visibility-baseline' ), $site ) ); ?></title>
<?php self::print_styles(); ?>
</head>
<body>
<h1><?php echo esc_html( sprintf( /* translators: %s: site name */ __( 'Search visibility report: %s', 'biro404-visibility-baseline' ), $site ) ); ?></h1>
<div class="muted"><?php echo esc_html( home_url( '/' ) ); ?> &middot; <?php echo esc_html( wp_date( $date_fmt, $run['checked_at'] ) ); ?></div>
<p class="lead"><?php echo esc_html( self::headline( $run ) ); ?></p>
		<?php if ( $baseline ) : ?>
<p><?php
			$sum     = isset( $run['diff'] ) ? $run['diff']['summary'] : array();
			$changed = $sum ? $sum['loss'] + $sum['change'] + $sum['gain'] + $sum['unreachable'] : 0;
			echo esc_html(
				sprintf(
					/* translators: 1: date, 2: number of changes */
					__( 'Compared with the state approved on %1$s: %2$d page(s) changed.', 'biro404-visibility-baseline' ),
					wp_date( $date_fmt, $baseline['approved_at'] ),
					$changed
				)
			);
			?></p>
		<?php else : ?>
<p><?php esc_html_e( 'No baseline has been approved yet, so this report shows the current state only.', 'biro404-visibility-baseline' ); ?></p>
		<?php endif; ?>

		<?php $site_texts = self::site_texts( $run ); ?>
		<?php if ( $site_texts ) : ?>
<h2><?php esc_html_e( 'Whole site', 'biro404-visibility-baseline' ); ?></h2>
			<?php foreach ( $site_texts as $t ) : ?>
<div class="f <?php echo esc_attr( $t['level'] ); ?>"><p><strong><?php echo esc_html( $t['what'] ); ?></strong></p><p><?php echo esc_html( $t['next'] ); ?></p></div>
			<?php endforeach; ?>
		<?php endif; ?>

<h2><?php esc_html_e( 'Key pages', 'biro404-visibility-baseline' ); ?></h2>
		<?php foreach ( $run['pages'] as $p ) : ?>
<div class="card">
<strong><?php echo esc_html( $p['label'] ); ?></strong><span class="pill <?php echo esc_attr( $p['verdict'] ); ?>"><?php echo esc_html( self::verdict_label( $p['verdict'] ) ); ?></span>
			<?php if ( isset( $run['diff']['pages'][ $p['key'] ] ) && 'same' !== $run['diff']['pages'][ $p['key'] ]['severity'] ) : ?>
<span class="pill s-<?php echo esc_attr( $run['diff']['pages'][ $p['key'] ]['severity'] ); ?>"><?php echo esc_html( self::severity_label( $run['diff']['pages'][ $p['key'] ]['severity'] ) ); ?></span>
			<?php endif; ?>
<div class="muted"><?php echo esc_html( $p['url'] ); ?></div>
			<?php foreach ( self::reason_texts( $p ) as $t ) : ?>
<div class="f <?php echo esc_attr( $t['level'] ); ?>"><p><strong><?php echo esc_html( $t['what'] ); ?></strong></p><p><?php echo esc_html( $t['why'] ); ?></p><?php if ( '' !== $t['next'] ) : ?><p><?php echo esc_html( $t['next'] ); ?></p><?php endif; ?></div>
			<?php endforeach; ?>
			<?php $rows = self::evidence_rows( $p ); ?>
			<?php if ( $rows ) : ?>
<table><?php foreach ( $rows as $k => $v ) : ?><tr><td><?php echo esc_html( $k ); ?></td><td><?php echo esc_html( $v ); ?></td></tr><?php endforeach; ?></table>
			<?php endif; ?>
</div>
		<?php endforeach; ?>

<h2><?php esc_html_e( 'How this was checked', 'biro404-visibility-baseline' ); ?></h2>
<p class="muted"><?php echo esc_html( ! empty( $run['site']['bot_check'] ) ? __( 'Each page was also requested with a Googlebot user agent.', 'biro404-visibility-baseline' ) : '' ); ?> <?php esc_html_e( 'The site requested its own public pages the way an anonymous visitor would. It read the HTTP status, redirects, the X-Robots-Tag header, the robots meta tag, the canonical address, robots.txt and the sitemap. Nothing was changed and nothing was sent anywhere. The requests did not come from Google\'s network, so Google Search Console (URL Inspection) remains the final word.', 'biro404-visibility-baseline' ); ?></p>
<p class="muted"><?php echo esc_html( 'BIRO 404 Visibility Baseline ' . VISBASE_VERSION ); ?></p>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}
}
