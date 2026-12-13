<?php
/**
 * Runs one full check: site-level signals (setting, robots.txt, sitemap) plus
 * per-page evidence, and a verdict for each page.
 *
 * Verdicts:
 *   visible     - nothing found that keeps Google from indexing the page.
 *   hidden      - at least one blocking signal (noindex, robots block, 4xx, auth, cross-host redirect or canonical).
 *   unreachable - the request failed, or the server answered 5xx / 429 / 408. Not proof of a block.
 *   not_checked - skipped because the time budget ran out.
 *
 * @package VisibilityBaseline
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Visbase_Checker {

	/** Seconds for the whole check, all requests included. Stays under PHP's common 30 s limit. */
	const TIME_BUDGET    = 22;
	/** Used when the host lets us raise the PHP time limit. 45 s plus the last request stays under common 60 s proxy timeouts. */
	const LONG_BUDGET    = 45;
	const SITEMAP_BUDGET = 6;
	const SITEMAP_BUDGET_LONG = 15;
	const MAX_SITEMAPS = 12;
	const MAX_LOCS     = 50000;

	/** Reason codes that make a page hidden. */
	const BLOCKING = array( 'header_noindex', 'meta_noindex', 'robots_blocked', 'client_error', 'auth_required', 'redirect_other_host', 'canonical_other_host' );

	public static function run() {
		$started                 = microtime( true );
		$budget                  = self::budget();
		Visbase_Probe::$deadline = $started + $budget;
		$home                   = home_url( '/' );
		$host                    = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$settings                = Visbase_Store::settings();

		// robots.txt always lives at the root of the host, also for sites installed in a subdirectory.
		$robots_res = Visbase_Probe::get_raw( self::root_url() . '/robots.txt' );
		$robots     = new Visbase_Robots( 200 === $robots_res['status'] ? $robots_res['body'] : '' );

		// Sitemaps get their own short cap, so large sitemaps can never use up the time the key pages need.
		// If they are cut off, sitemap presence becomes "unknown", not "missing".
		Visbase_Probe::$deadline = min( $started + $budget, microtime( true ) + ( self::LONG_BUDGET === $budget ? self::SITEMAP_BUDGET_LONG : self::SITEMAP_BUDGET ) );
		$sitemap                 = self::sitemap_urls( $robots, $host );
		Visbase_Probe::$deadline = $started + $budget;

		$site = array(
			'blog_public'   => (int) get_option( 'blog_public' ),
			'staging_hint'  => self::staging_hint( $host ),
			'seo_plugin'    => self::seo_plugin(),
			'robots_status' => $robots_res['status'],
			'bot_check'     => (bool) $settings['bot_check'],
			'sitemap'       => array(
				'found'         => $sitemap['found'],
				'complete'      => $sitemap['complete'],
				'sources'       => $sitemap['sources'],
				'url_count'     => count( $sitemap['urls'] ),
				'foreign_count' => $sitemap['foreign_count'],
				'foreign_hosts' => array_slice( $sitemap['foreign_hosts'], 0, 5 ),
			),
		);

		$pages = array();
		foreach ( Visbase_Store::targets() as $target ) {
			$pages[] = self::check_page( $target, $robots, $sitemap, $site, $host );
		}

		Visbase_Probe::$deadline = 0.0;
		return array(
			'checked_at' => time(),
			'home'       => $home,
			'host'       => $host,
			'site'       => $site,
			'pages'      => $pages,
			'duration'   => round( microtime( true ) - $started, 1 ),
			'version'    => VISBASE_VERSION,
		);
	}

	/** The long budget only when the host really allows it; otherwise the safe 22 s. */
	private static function budget() {
		if ( function_exists( 'set_time_limit' ) && false !== @set_time_limit( self::LONG_BUDGET + 15 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return self::LONG_BUDGET;
		}
		$max = (int) ini_get( 'max_execution_time' );
		return ( 0 === $max || $max >= self::LONG_BUDGET + 15 ) ? self::LONG_BUDGET : self::TIME_BUDGET;
	}

	private static function root_url() {
		$p = wp_parse_url( home_url( '/' ) );
		return $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
	}

	private static function path_of( $url ) {
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		return ( '' === $path ? '/' : $path ) . ( '' !== $query ? '?' . $query : '' );
	}

	private static function check_page( array $target, Visbase_Robots $robots, array $sitemap, array $site, $host ) {
		$ev = Visbase_Probe::page( $target['url'] );
		if ( 'time_budget' === $ev['error'] ) {
			return array_merge(
				$target,
				array(
					'verdict' => 'not_checked',
					'reasons' => array(),
				)
			);
		}
		$reasons = array();
		$status  = (int) $ev['status'];

		if ( '' !== $ev['error'] ) {
			$reasons[] = 'request_failed';
		} elseif ( '' !== $ev['cross_host_target'] ) {
			$reasons[] = 'redirect_other_host';
		} elseif ( in_array( $status, array( 401, 403 ), true ) ) {
			$reasons[] = 'auth_required';
		} elseif ( $status >= 500 || in_array( $status, array( 408, 429 ), true ) ) {
			// Google treats rate limiting and timeouts like server errors: retry, not removal.
			$reasons[] = 'server_error';
		} elseif ( $status >= 400 ) {
			$reasons[] = 'client_error';
		}

		// Blocked if robots.txt blocks the address as requested or where it ends up.
		$robots_check = $robots->check( self::path_of( $target['url'] ) );
		if ( $robots_check['allowed'] && '' === $ev['cross_host_target'] ) {
			$robots_check = $robots->check( self::path_of( $ev['final_url'] ) );
		}
		if ( ! $robots_check['allowed'] ) {
			$reasons[] = 'robots_blocked';
		}

		$meta_noindex   = Visbase_Probe::has_noindex( $ev['meta_robots'] );
		$header_noindex = Visbase_Probe::has_noindex( $ev['x_robots'] );
		if ( $header_noindex ) {
			$reasons[] = 'header_noindex';
		}
		if ( $meta_noindex ) {
			$reasons[] = 'meta_noindex';
		}

		$canonical_host = $ev['canonical'] ? strtolower( (string) wp_parse_url( $ev['canonical'], PHP_URL_HOST ) ) : '';
		if ( $canonical_host && $canonical_host !== $host ) {
			$reasons[] = 'canonical_other_host';
		} elseif ( $ev['canonical'] && self::norm( $ev['canonical'] ) !== self::norm( $ev['final_url'] ) ) {
			$reasons[] = 'canonical_other_url';
		}

		// true / false only when the sitemap was read completely; otherwise unknown (null), never a false "missing".
		$in_sitemap = null;
		if ( $sitemap['found'] ) {
			if ( isset( $sitemap['urls'][ self::norm( $ev['final_url'] ) ] ) ) {
				$in_sitemap = true;
			} elseif ( $sitemap['complete'] ) {
				$in_sitemap = false;
			}
			if ( false === $in_sitemap && 200 === $status && ! $meta_noindex && ! $header_noindex ) {
				$reasons[] = 'not_in_sitemap';
			}
		}

		if ( $ev['redirects'] && '' === $ev['cross_host_target'] ) {
			$reasons[] = 'redirected';
		}

		// Optional: same page as Googlebot user agent, to catch servers that answer bots differently.
		$bot_diff = array();
		if ( $site['bot_check'] && '' === $ev['error'] && '' === $ev['cross_host_target'] ) {
			$bot = Visbase_Probe::page( $target['url'], Visbase_Probe::UA_GOOGLEBOT );
			if ( '' === $bot['error'] ) {
				if ( $bot['status'] !== $ev['status'] ) {
					$bot_diff[] = sprintf( 'HTTP %d vs %d', $bot['status'], $ev['status'] );
				}
				if ( Visbase_Probe::has_noindex( $bot['x_robots'] ) !== $header_noindex ) {
					$bot_diff[] = 'X-Robots-Tag: ' . ( '' === $bot['x_robots'] ? '-' : $bot['x_robots'] );
				}
				if ( Visbase_Probe::has_noindex( $bot['meta_robots'] ) !== $meta_noindex ) {
					$bot_diff[] = 'meta robots: ' . ( '' === $bot['meta_robots'] ? '-' : $bot['meta_robots'] );
				}
				if ( $bot_diff ) {
					$reasons[] = 'googlebot_differs';
				}
			}
		}

		if ( array_intersect( $reasons, self::BLOCKING ) ) {
			$verdict = 'hidden';
		} elseif ( array_intersect( $reasons, array( 'request_failed', 'server_error' ) ) ) {
			$verdict = 'unreachable';
		} else {
			$verdict = 'visible';
		}

		return array_merge(
			$target,
			array(
				'status'         => $status,
				'final_url'      => $ev['final_url'],
				'redirects'      => $ev['redirects'],
				'x_robots'       => $ev['x_robots'],
				'meta_robots'    => $ev['meta_robots'],
				'noindex_source' => $meta_noindex ? self::noindex_source( $site ) : '',
				'seo_plugin'     => $site['seo_plugin'],
				'canonical'      => $ev['canonical'],
				'robots_rule'    => $robots_check['rule'],
				'in_sitemap'     => $in_sitemap,
				'googlebot_diff' => $bot_diff,
				'error'          => $ev['error'],
				'verdict'        => $verdict,
				'reasons'        => $reasons,
			)
		);
	}

	/** Best explanation of who printed a meta noindex. Shown as a likely source, not a fact. */
	private static function noindex_source( array $site ) {
		if ( 0 === $site['blog_public'] ) {
			return 'setting';
		}
		return '' !== $site['seo_plugin'] ? 'seo_plugin' : 'theme_or_plugin';
	}

	/** Comparable form of a URL: no scheme, no fragment, no trailing slash, lowercase host, path case kept. */
	public static function norm( $url ) {
		$url = (string) preg_replace( '/#.*$/', '', (string) $url );
		$url = (string) preg_replace( '#^https?://#i', '', $url );
		$cut = strpos( $url, '/' );
		$url = false === $cut ? strtolower( $url ) : strtolower( substr( $url, 0, $cut ) ) . substr( $url, $cut );
		return untrailingslashit( $url );
	}

	private static function staging_hint( $host ) {
		$patterns = array(
			'/^(staging|stage|dev|develop|test|testing|demo|preview)[.-]/',
			'/\.(local|test|localhost|invalid|example)$/',
			'/^localhost$|^127\.|^\[?::1\]?$/',
			'/(wpengine\.com|wpenginepowered\.com|kinsta\.cloud|instawp\.(xyz|co|link)|pantheonsite\.io|flywheelsites\.com|wpcomstaging\.com|cloudwaysapps\.com|pages\.dev|netlify\.app|vercel\.app)$/',
		);
		foreach ( $patterns as $p ) {
			if ( preg_match( $p, $host ) ) {
				return true;
			}
		}
		return false;
	}

	private static function seo_plugin() {
		$known = array(
			'WPSEO_VERSION'             => 'Yoast SEO',
			'RANK_MATH_VERSION'         => 'Rank Math',
			'AIOSEO_VERSION'            => 'All in One SEO',
			'SEOPRESS_VERSION'          => 'SEOPress',
			'THE_SEO_FRAMEWORK_VERSION' => 'The SEO Framework',
			'SURERANK_VERSION'          => 'SureRank',
		);
		foreach ( $known as $const => $name ) {
			if ( defined( $const ) ) {
				return $name;
			}
		}
		return '';
	}

	/**
	 * Collects page URLs from robots.txt sitemaps, or from the usual locations.
	 *
	 * found:    true (read at least one), false (definitely none: every candidate answered 404/410), null (could not tell).
	 * complete: every sitemap file that was referenced was read in full.
	 */
	private static function sitemap_urls( Visbase_Robots $robots, $host ) {
		$queue = array();
		foreach ( $robots->sitemaps() as $s ) {
			if ( Visbase_Probe::is_own_url( $s ) ) {
				$queue[] = $s;
			}
		}
		$fallback = array();
		if ( ! $queue ) {
			$fallback = array( home_url( '/wp-sitemap.xml' ), home_url( '/sitemap_index.xml' ), home_url( '/sitemap.xml' ) );
			$queue    = $fallback;
		}

		$urls          = array();
		$foreign_hosts = array();
		$foreign_count = 0;
		$sources       = array();
		$fetched       = 0;
		$seen          = array();
		$complete      = true;
		$uncertain     = false;

		while ( $queue ) {
			if ( $fetched >= self::MAX_SITEMAPS ) {
				$complete = false;
				break;
			}
			$s = array_shift( $queue );
			if ( isset( $seen[ $s ] ) ) {
				continue;
			}
			$seen[ $s ] = true;
			$fetched++;
			$res        = Visbase_Probe::get_raw( $s );
			$is_fallback = in_array( $s, $fallback, true );
			if ( 200 !== $res['status'] || false === stripos( $res['body'], '<loc' ) ) {
				$definitive_miss = in_array( $res['status'], array( 404, 410 ), true );
				// WordPress answers an unknown guessed address such as /sitemap_index.xml/ with an ordinary HTML page (200).
				// For a guessed address that is a clear "no sitemap here"; a sitemap named in robots.txt stays uncertain.
				if ( $is_fallback && 200 === $res['status'] && false !== stripos( $res['body'], '<html' ) ) {
					$definitive_miss = true;
				}
				if ( ! $definitive_miss ) {
					$uncertain = true;
				}
				// A fallback candidate that simply does not exist is not an incomplete sitemap.
				if ( ! $is_fallback ) {
					$complete = false;
				}
				continue;
			}
			if ( $res['truncated'] ) {
				$complete = false;
			}
			if ( $is_fallback ) {
				// The fallback list holds alternatives: the first one that works wins.
				$queue = array_values( array_diff( $queue, $fallback ) );
			}
			$sources[] = $s;
			preg_match_all( '#<loc>\s*(?:<!\[CDATA\[)?\s*([^<\]\s]+)#i', $res['body'], $m );
			$is_index = false !== stripos( $res['body'], '<sitemapindex' );
			foreach ( $m[1] as $loc ) {
				$loc      = html_entity_decode( $loc, ENT_QUOTES | ENT_XML1 );
				$loc_host = strtolower( (string) wp_parse_url( $loc, PHP_URL_HOST ) );
				if ( $loc_host !== $host ) {
					$foreign_count++;
					$foreign_hosts[ $loc_host ] = true;
					continue;
				}
				if ( $is_index ) {
					if ( Visbase_Probe::is_own_url( $loc ) ) {
						$queue[] = $loc;
					}
					continue;
				}
				if ( count( $urls ) < self::MAX_LOCS ) {
					$urls[ self::norm( $loc ) ] = true;
				} else {
					$complete = false;
				}
			}
		}

		if ( $sources ) {
			$found = true;
		} else {
			$found    = $uncertain ? null : false;
			$complete = false;
		}

		return array(
			'found'         => $found,
			'complete'      => $complete,
			'sources'       => array_slice( $sources, 0, 5 ),
			'urls'          => $urls,
			'foreign_count' => $foreign_count,
			'foreign_hosts' => array_keys( $foreign_hosts ),
		);
	}
}
