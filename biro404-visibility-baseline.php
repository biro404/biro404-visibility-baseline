<?php
/**
 * Plugin Name:       BIRO 404 Visibility Baseline
 * Plugin URI:        https://biro404.rs/alati/wordpress-visibility-baseline/
 * Description:       Records what your site sends to search engines for the pages that matter on handover day, and tells you only when that changes. Read-only: it never changes your settings.
 * Version:           0.1.4
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            BIRO 404
 * Author URI:        https://biro404.rs/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       biro404-visibility-baseline
 *
 * @package VisibilityBaseline
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'VISBASE_VERSION', '0.1.4' );
define( 'VISBASE_FILE', __FILE__ );
define( 'VISBASE_DIR', plugin_dir_path( __FILE__ ) );

require_once VISBASE_DIR . 'includes/class-visbase-store.php';
require_once VISBASE_DIR . 'includes/class-visbase-robots.php';
require_once VISBASE_DIR . 'includes/class-visbase-probe.php';
require_once VISBASE_DIR . 'includes/class-visbase-checker.php';
require_once VISBASE_DIR . 'includes/class-visbase-compare.php';
require_once VISBASE_DIR . 'includes/class-visbase-report.php';
require_once VISBASE_DIR . 'includes/class-visbase-cron.php';

if ( is_admin() ) {
	require_once VISBASE_DIR . 'includes/class-visbase-admin.php';
	Visbase_Admin::init();
}

Visbase_Cron::init();

register_activation_hook( __FILE__, array( 'Visbase_Cron', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Visbase_Cron', 'deactivate' ) );
