<?php
/**
 * Compares a check with the approved baseline.
 *
 * Only meaningful signals are compared (noindex yes/no, HTTP status, final URL,
 * canonical, robots.txt decision, sitemap presence, bot difference). Raw strings
 * such as "max-image-preview:large" may change freely without raising anything,
 * and a page that was hidden on purpose when the baseline was approved stays quiet.
 *
 * Severity per page: loss | unreachable | change | gain | same | new | removed.
 *
 * @package VisibilityBaseline
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Visbase_Compare {

	public static function signals( array $p ) {
		if ( 'not_checked' === $p['verdict'] ) {
			return null;
		}
		$reasons = isset( $p['reasons'] ) ? $p['reasons'] : array();
		return array(
			'verdict'        => $p['verdict'],
			'status'         => isset( $p['status'] ) ? (int) $p['status'] : 0,
			'final_url'      => isset( $p['final_url'] ) ? Visbase_Checker::norm( $p['final_url'] ) : '',
			'header_noindex' => in_array( 'header_noindex', $reasons, true ),
			'meta_noindex'   => in_array( 'meta_noindex', $reasons, true ),
			'robots_blocked' => in_array( 'robots_blocked', $reasons, true ),
			'canonical'      => ! empty( $p['canonical'] ) ? Visbase_Checker::norm( $p['canonical'] ) : '',
			'in_sitemap'     => isset( $p['in_sitemap'] ) ? $p['in_sitemap'] : null,
			'bot_differs'    => in_array( 'googlebot_differs', $reasons, true ),
		);
	}

	public static function diff( array $baseline, array $current ) {
		$base_pages = array();
		foreach ( $baseline['pages'] as $p ) {
			$base_pages[ $p['key'] ] = $p;
		}
		$result  = array();
		$summary = array_fill_keys( array( 'loss', 'unreachable', 'change', 'gain', 'same', 'new', 'removed' ), 0 );

		foreach ( $current['pages'] as $p ) {
			$key = $p['key'];
			if ( ! isset( $base_pages[ $key ] ) ) {
				$result[ $key ] = array(
					'severity' => 'new',
					'changes'  => array(),
				);
				$summary['new']++;
				continue;
			}
			$before = self::signals( $base_pages[ $key ] );
			$after  = self::signals( $p );
			unset( $base_pages[ $key ] );

			if ( null === $after || null === $before ) {
				// Skipped now but checked at baseline time: treat like "not reachable" (two in a row alert).
				$severity       = ( null === $after && null !== $before ) ? 'unreachable' : 'same';
				$result[ $key ] = array(
					'severity' => $severity,
					'changes'  => array(),
				);
				$summary[ $severity ]++;
				continue;
			}

			$changes = array();
			foreach ( $before as $field => $value ) {
				if ( 'in_sitemap' === $field && ( null === $value || null === $after[ $field ] ) ) {
					continue; // Unknown is not a change.
				}
				if ( 'verdict' !== $field && $after[ $field ] !== $value ) {
					$changes[] = array(
						'field'  => $field,
						'before' => $value,
						'after'  => $after[ $field ],
					);
				}
			}

			if ( 'unreachable' === $after['verdict'] && 'unreachable' !== $before['verdict'] ) {
				$severity = 'unreachable';
			} elseif ( 'hidden' === $after['verdict'] && 'hidden' !== $before['verdict'] ) {
				$severity = 'loss';
			} elseif ( true === $before['in_sitemap'] && false === $after['in_sitemap'] ) {
				$severity = 'loss';
			} elseif ( 'visible' === $after['verdict'] && 'hidden' === $before['verdict'] ) {
				$severity = 'gain';
			} elseif ( 'unreachable' === $after['verdict'] ) {
				// Still unreachable, as it was at baseline time: nothing new.
				$severity = 'same';
				$changes  = array();
			} elseif ( $changes ) {
				$severity = 'change';
			} else {
				$severity = 'same';
			}
			$result[ $key ] = array(
				'severity' => $severity,
				'changes'  => $changes,
			);
			$summary[ $severity ]++;
		}

		// Pages present at baseline time but no longer checked.
		foreach ( $base_pages as $key => $p ) {
			$severity = 'removed';
			if ( 0 === strpos( $key, 'post-' ) ) {
				$id = (int) substr( $key, 5 );
				if ( in_array( $id, Visbase_Store::settings()['page_ids'], true ) && 'publish' !== get_post_status( $id ) ) {
					// Still on the watch list, but no longer published: that is a loss.
					$severity = 'loss';
				}
			}
			$result[ $key ] = array(
				'severity' => $severity,
				'changes'  => array(),
				'label'    => $p['label'],
				'url'      => $p['url'],
			);
			$summary[ $severity ]++;
		}

		$site_changes = array();
		$bs           = $baseline['site'];
		$cs           = $current['site'];
		if ( $bs['blog_public'] !== $cs['blog_public'] ) {
			$site_changes[] = array(
				'field'  => 'blog_public',
				'before' => $bs['blog_public'],
				'after'  => $cs['blog_public'],
			);
		}
		// Only a definite "no sitemap" counts (null = could not be read this time).
		if ( true === $bs['sitemap']['found'] && false === $cs['sitemap']['found'] ) {
			$site_changes[] = array(
				'field'  => 'sitemap_found',
				'before' => true,
				'after'  => false,
			);
		}
		if ( (int) $bs['robots_status'] < 500 && (int) $cs['robots_status'] >= 500 ) {
			$site_changes[] = array(
				'field'  => 'robots_error',
				'before' => (int) $bs['robots_status'],
				'after'  => (int) $cs['robots_status'],
			);
		}
		if ( 0 === (int) $bs['sitemap']['foreign_count'] && (int) $cs['sitemap']['foreign_count'] > 0 ) {
			$site_changes[] = array(
				'field'  => 'sitemap_foreign',
				'before' => 0,
				'after'  => (int) $cs['sitemap']['foreign_count'],
			);
		}

		return array(
			'pages'        => $result,
			'site_changes' => $site_changes,
			'summary'      => $summary,
		);
	}

	/**
	 * Fingerprint of what is currently worth alerting about. Same problem = same hash,
	 * so one problem produces one e-mail and one dismissable notice. Secondary fields
	 * flapping on an already lost page do not create a new fingerprint.
	 *
	 * @param string[] $confirmed_unreachable Page keys that failed repeatedly (see Visbase_Cron).
	 */
	public static function alert_hash( array $diff, array $confirmed_unreachable ) {
		$items = array();
		foreach ( $diff['pages'] as $key => $d ) {
			if ( 'loss' === $d['severity'] ) {
				$items[] = $key . ':loss';
			} elseif ( 'unreachable' === $d['severity'] && in_array( $key, $confirmed_unreachable, true ) ) {
				$items[] = $key . ':unreachable';
			}
		}
		foreach ( $diff['site_changes'] as $c ) {
			if ( 'blog_public' === $c['field'] && 1 === (int) $c['after'] ) {
				continue; // Becoming visible is good news, not an alert.
			}
			if ( 'robots_error' === $c['field'] && ! in_array( '__robots', $confirmed_unreachable, true ) ) {
				continue; // A single 5xx (maintenance, hiccup) waits for confirmation, like pages do.
			}
			$items[] = 'site:' . $c['field'];
		}
		return $items ? md5( implode( '|', $items ) ) : '';
	}
}
