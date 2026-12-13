<?php
/**
 * Minimal robots.txt evaluator following Google's documented matching rules:
 * the most specific user-agent group wins, the longest matching rule wins,
 * and on a tie Allow wins. Supports the * and $ wildcards.
 *
 * @package VisibilityBaseline
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Visbase_Robots {

	/** @var array[] Each: agents => string[], rules => array[] (type, path). */
	private $groups = array();

	/** @var string[] */
	private $sitemaps = array();

	public function __construct( $body ) {
		$this->parse( (string) $body );
	}

	private function parse( $body ) {
		// A UTF-8 byte order mark would otherwise hide the first "User-agent" line.
		if ( 0 === strpos( $body, "\xEF\xBB\xBF" ) ) {
			$body = substr( $body, 3 );
		}
		$current        = null;
		$last_was_agent = false;
		foreach ( preg_split( '/\r\n|\r|\n/', $body ) as $line ) {
			$line = trim( preg_replace( '/#.*$/', '', $line ) );
			if ( '' === $line || false === strpos( $line, ':' ) ) {
				continue;
			}
			list( $field, $value ) = array_map( 'trim', explode( ':', $line, 2 ) );
			$field                 = strtolower( $field );

			if ( 'sitemap' === $field ) {
				if ( '' !== $value ) {
					$this->sitemaps[] = $value;
				}
				continue;
			}
			if ( 'user-agent' === $field ) {
				if ( ! $last_was_agent || null === $current ) {
					$this->groups[] = array(
						'agents' => array(),
						'rules'  => array(),
					);
					$current        = count( $this->groups ) - 1;
				}
				// Google matches the product token only: "Googlebot/2.1" is "googlebot".
				$this->groups[ $current ]['agents'][] = strtolower( trim( preg_replace( '#/.*$#', '', $value ) ) );
				$last_was_agent                       = true;
				continue;
			}
			$last_was_agent = false;
			if ( null === $current || ! in_array( $field, array( 'allow', 'disallow' ), true ) ) {
				continue;
			}
			// An empty Disallow means "allow everything" and is not a rule.
			if ( '' === $value ) {
				continue;
			}
			$this->groups[ $current ]['rules'][] = array(
				'type' => $field,
				'path' => $value,
			);
		}
	}

	public function sitemaps() {
		return $this->sitemaps;
	}

	/**
	 * @param string $path  URL path plus query, e.g. "/contact/?a=1".
	 * @param string $agent Crawler token, lowercase.
	 * @return array allowed (bool), rule (string|null) that decided it.
	 */
	public function check( $path, $agent = 'googlebot' ) {
		$rules = $this->rules_for( $agent );
		$best  = null;
		foreach ( $rules as $rule ) {
			if ( ! self::matches( $rule['path'], $path ) ) {
				continue;
			}
			$len = strlen( $rule['path'] );
			if ( null === $best || $len > $best['len'] || ( $len === $best['len'] && 'allow' === $rule['type'] ) ) {
				$best = array(
					'len'  => $len,
					'type' => $rule['type'],
					'raw'  => ucfirst( $rule['type'] ) . ': ' . $rule['path'],
				);
			}
		}
		if ( null === $best ) {
			return array(
				'allowed' => true,
				'rule'    => null,
			);
		}
		return array(
			'allowed' => 'allow' === $best['type'],
			'rule'    => $best['raw'],
		);
	}

	private function rules_for( $agent ) {
		$specific         = array();
		$wildcard         = array();
		$specific_matched = false;
		foreach ( $this->groups as $group ) {
			foreach ( $group['agents'] as $a ) {
				if ( '*' === $a ) {
					$wildcard = array_merge( $wildcard, $group['rules'] );
				} elseif ( $a === $agent ) {
					$specific_matched = true;
					$specific         = array_merge( $specific, $group['rules'] );
				}
			}
		}
		// A matching group wins even with no rules ("User-agent: Googlebot / Disallow:" = allow all for Googlebot).
		return $specific_matched ? $specific : $wildcard;
	}

	private static function matches( $pattern, $path ) {
		$anchored = '$' === substr( $pattern, -1 );
		if ( $anchored ) {
			$pattern = substr( $pattern, 0, -1 );
		}
		$regex = '#^' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . ( $anchored ? '$' : '' ) . '#';
		return 1 === preg_match( $regex, $path );
	}
}
