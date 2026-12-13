<?php
/**
 * Fetches one of this site's own public URLs, exactly like an anonymous visitor
 * would get it, and extracts the signals search engines act on.
 *
 * Only URLs on this site's own host and port are ever requested. Redirects are
 * followed manually and never to another host. All requests of one check share
 * one deadline, so a slow host cannot push the check past PHP's time limit.
 *
 * @package VisibilityBaseline
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Visbase_Probe {

	const UA_DEFAULT   = 'Mozilla/5.0 (compatible; VisibilityBaseline/0.1; self-check)';
	const UA_GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
	const MAX_HOPS     = 3;
	const MAX_BYTES    = 524288;
	const MAX_TIMEOUT  = 6;

	/** @var float Unix time after which no request is started. */
	public static $deadline = 0.0;

	private static function timeout() {
		if ( self::$deadline <= 0 ) {
			return self::MAX_TIMEOUT;
		}
		$left = self::$deadline - microtime( true );
		return $left < 1 ? 0 : (int) min( self::MAX_TIMEOUT, floor( $left ) );
	}

	private static function port_of( array $parts ) {
		if ( isset( $parts['port'] ) ) {
			return (int) $parts['port'];
		}
		return ( isset( $parts['scheme'] ) && 'https' === strtolower( $parts['scheme'] ) ) ? 443 : 80;
	}

	/** Same host and same port as the site; http and https both allowed (redirects between them are normal). */
	public static function is_own_url( $url ) {
		$u = wp_parse_url( $url );
		$h = wp_parse_url( home_url( '/' ) );
		if ( empty( $u['host'] ) || empty( $h['host'] ) || empty( $u['scheme'] ) ) {
			return false;
		}
		if ( ! in_array( strtolower( $u['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		if ( strtolower( $u['host'] ) !== strtolower( $h['host'] ) ) {
			return false;
		}
		// With an explicit port on the site, require exactly that port. Without one, only the default web ports.
		if ( isset( $h['port'] ) ) {
			return self::port_of( $u ) === (int) $h['port'];
		}
		return in_array( self::port_of( $u ), array( 80, 443 ), true );
	}

	/**
	 * A timeout that only happened because our own budget left less than the normal wait
	 * means "not checked", never "unreachable".
	 */
	private static function error_of( WP_Error $res, $timeout ) {
		$msg = $res->get_error_message();
		if ( $timeout < self::MAX_TIMEOUT && false !== stripos( $msg, 'timed out' ) ) {
			return 'time_budget';
		}
		return $msg;
	}

	/**
	 * GET of an own URL, following same-host redirects. Used for robots.txt and sitemaps.
	 *
	 * @return array status, body, error, truncated.
	 */
	public static function get_raw( $url ) {
		$out = array(
			'status'    => 0,
			'body'      => '',
			'error'     => '',
			'truncated' => false,
		);
		for ( $hop = 0; $hop <= self::MAX_HOPS; $hop++ ) {
			if ( ! self::is_own_url( $url ) ) {
				$out['error'] = 'not_own_host';
				return $out;
			}
			$timeout = self::timeout();
			if ( ! $timeout ) {
				$out['error'] = 'time_budget';
				return $out;
			}
			$res = wp_remote_get( $url, self::args( self::UA_DEFAULT, $timeout ) );
			if ( is_wp_error( $res ) ) {
				$out['error'] = self::error_of( $res, $timeout );
				return $out;
			}
			$status = (int) wp_remote_retrieve_response_code( $res );
			if ( $status >= 300 && $status < 400 ) {
				$url = self::absolute( (string) wp_remote_retrieve_header( $res, 'location' ), $url );
				continue;
			}
			$body             = (string) wp_remote_retrieve_body( $res );
			$limit            = self::MAX_BYTES * 4;
			$out['status']    = $status;
			$out['truncated'] = strlen( $body ) > $limit;
			$out['body']      = substr( $body, 0, $limit );
			return $out;
		}
		$out['error'] = 'too_many_redirects';
		return $out;
	}

	/**
	 * @return array Evidence for one page. error "time_budget" means the page was not checked.
	 */
	public static function page( $url, $user_agent = self::UA_DEFAULT ) {
		$out = array(
			'url'               => $url,
			'status'            => 0,
			'final_url'         => $url,
			'redirects'         => array(),
			'cross_host_target' => '',
			'x_robots'          => '',
			'meta_robots'       => '',
			'canonical'         => '',
			'error'             => '',
		);
		if ( ! self::is_own_url( $url ) ) {
			$out['error'] = 'not_own_host';
			return $out;
		}

		$current = $url;
		for ( $hop = 0; $hop <= self::MAX_HOPS; $hop++ ) {
			$timeout = self::timeout();
			if ( ! $timeout ) {
				$out['error'] = 'time_budget';
				return $out;
			}
			$res = wp_remote_get( $current, self::args( $user_agent, $timeout ) );
			if ( is_wp_error( $res ) ) {
				$out['error'] = self::error_of( $res, $timeout );
				return $out;
			}
			$status = (int) wp_remote_retrieve_response_code( $res );
			if ( $status >= 300 && $status < 400 ) {
				$next               = self::absolute( (string) wp_remote_retrieve_header( $res, 'location' ), $current );
				$out['redirects'][] = array(
					'status' => $status,
					'to'     => $next,
				);
				if ( ! self::is_own_url( $next ) ) {
					$out['status']            = $status;
					$out['cross_host_target'] = $next;
					$out['final_url']         = $next;
					return $out;
				}
				$current = $next;
				continue;
			}
			$out['status']      = $status;
			$out['final_url']   = $current;
			$out['x_robots']    = self::header_string( $res, 'x-robots-tag' );
			$head               = self::head_section( (string) wp_remote_retrieve_body( $res ) );
			$out['meta_robots'] = self::meta_robots( $head );
			$out['canonical']   = self::canonical( $head, $current );
			return $out;
		}
		$out['error'] = 'too_many_redirects';
		return $out;
	}

	private static function args( $user_agent, $timeout ) {
		return array(
			'timeout'     => $timeout,
			'redirection' => 0,
			'user-agent'  => $user_agent,
			'headers'     => array( 'Cache-Control' => 'no-cache' ),
			// Requests go only to this site itself. This is the same filter (and default)
			// WordPress core uses for its own loopback requests, e.g. in Site Health.
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
			'cookies'     => array(),
			// Never download more than is read.
			'limit_response_size' => self::MAX_BYTES * 4 + 1,
		);
	}

	/** Several X-Robots-Tag headers are kept as separate segments ("|"), so a bot prefix in one does not leak into the next. */
	private static function header_string( $res, $name ) {
		$value = wp_remote_retrieve_header( $res, $name );
		if ( is_array( $value ) ) {
			$value = implode( ' | ', $value );
		}
		return trim( (string) $value );
	}

	private static function head_section( $html ) {
		$html = substr( $html, 0, self::MAX_BYTES );
		// Commented-out tags, <noscript> fallbacks and script text are not what crawlers act on,
		// and may contain a "</head>" string themselves, so remove them before looking for the end of the head.
		$html = preg_replace( '#<!--.*?-->#s', '', $html );
		$html = preg_replace( '#<(noscript|script)\b.*?</\1>#is', '', $html );
		$end  = stripos( $html, '</head>' );
		return false === $end ? $html : substr( $html, 0, $end );
	}

	private static function tags( $html, $tag ) {
		$found = array();
		// Attribute values may contain ">", so match quoted values as whole units.
		if ( preg_match_all( '#<' . $tag . '\b((?:"[^"]*"|\'[^\']*\'|[^\'">])*)>#i', $html, $m ) ) {
			foreach ( $m[1] as $attr_string ) {
				$attrs = array();
				if ( preg_match_all( '#([a-zA-Z_:-]+)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))#', $attr_string, $am, PREG_SET_ORDER ) ) {
					foreach ( $am as $a ) {
						$val                          = isset( $a[5] ) && '' !== $a[5] ? $a[5] : ( isset( $a[4] ) && '' !== $a[4] ? $a[4] : $a[3] );
						$attrs[ strtolower( $a[1] ) ] = html_entity_decode( $val, ENT_QUOTES );
					}
				}
				$found[] = $attrs;
			}
		}
		return $found;
	}

	/** Combined robots + googlebot meta directives, one segment per tag. */
	private static function meta_robots( $head ) {
		$values = array();
		foreach ( self::tags( $head, 'meta' ) as $attrs ) {
			$name = isset( $attrs['name'] ) ? strtolower( trim( $attrs['name'] ) ) : '';
			if ( in_array( $name, array( 'robots', 'googlebot' ), true ) && isset( $attrs['content'] ) ) {
				$values[] = ( 'googlebot' === $name ? 'googlebot: ' : '' ) . trim( $attrs['content'] );
			}
		}
		return implode( ' | ', $values );
	}

	private static function canonical( $head, $base ) {
		foreach ( self::tags( $head, 'link' ) as $attrs ) {
			$rel = isset( $attrs['rel'] ) ? strtolower( $attrs['rel'] ) : '';
			if ( in_array( 'canonical', preg_split( '/\s+/', $rel ), true ) && ! empty( $attrs['href'] ) ) {
				return self::absolute( trim( $attrs['href'] ), $base );
			}
		}
		return '';
	}

	public static function absolute( $location, $base ) {
		if ( '' === $location ) {
			return $base;
		}
		if ( preg_match( '#^https?://#i', $location ) ) {
			return $location;
		}
		$p      = wp_parse_url( $base );
		$scheme = isset( $p['scheme'] ) ? $p['scheme'] : 'http';
		$auth   = $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		$path   = isset( $p['path'] ) ? $p['path'] : '/';
		if ( 0 === strpos( $location, '//' ) ) {
			return $scheme . ':' . $location;
		}
		if ( 0 === strpos( $location, '?' ) ) {
			return $scheme . '://' . $auth . $path . $location;
		}
		if ( 0 !== strpos( $location, '/' ) ) {
			$location = preg_replace( '#/[^/]*$#', '/', $path ) . $location;
		}
		// Resolve "." and ".." segments.
		$query = '';
		$qpos  = strpos( $location, '?' );
		if ( false !== $qpos ) {
			$query    = substr( $location, $qpos );
			$location = substr( $location, 0, $qpos );
		}
		$segments = array();
		foreach ( explode( '/', $location ) as $seg ) {
			if ( '..' === $seg ) {
				array_pop( $segments );
			} elseif ( '.' !== $seg ) {
				$segments[] = $seg;
			}
		}
		$resolved = implode( '/', $segments );
		if ( 0 !== strpos( $resolved, '/' ) ) {
			$resolved = '/' . $resolved;
		}
		return $scheme . '://' . $auth . $resolved . $query;
	}

	/**
	 * True when the directives tell Google not to index. Directives scoped to another
	 * crawler ("otherbot: noindex") are ignored. Segments separated by "|" are
	 * independent (one meta tag or one header line each).
	 */
	public static function has_noindex( $directives ) {
		$colon_directives = array( 'max-snippet', 'max-image-preview', 'max-video-preview', 'unavailable_after' );
		foreach ( explode( '|', (string) $directives ) as $segment ) {
			$agent = '*';
			foreach ( explode( ',', $segment ) as $token ) {
				$token = trim( $token );
				if ( preg_match( '/^([a-z0-9_.-]+)\s*:\s*(.*)$/i', $token, $m ) && ! in_array( strtolower( $m[1] ), $colon_directives, true ) ) {
					$agent = strtolower( $m[1] );
					$token = trim( $m[2] );
				}
				if ( in_array( $agent, array( '*', 'googlebot' ), true ) && in_array( strtolower( $token ), array( 'noindex', 'none' ), true ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
