<?php
/**
 * Plugin Name:       Breakfast Review Club
 * Description:       Structured breakfast and venue reviews: scores answer "how good was it?", dated facts answer "will it work for me?".
 * Version:           0.10.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            K2Joom
 * Text Domain:       breakfast-review-club
 * Domain Path:       /languages
 *
 * Phase 1 through 0.10.0: scoring, venues, one-review-per-person
 * forms, practical facts, moderation, public shortcodes, map,
 * private historic import and hardening. Registration is closed.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BRC_VERSION', '0.10.0' );
define( 'BRC_DB_VERSION', '1.1.0' );
define( 'BRC_PLUGIN_FILE', __FILE__ );
define( 'BRC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

require_once BRC_PLUGIN_DIR . 'includes/class-brc-settings.php';
require_once BRC_PLUGIN_DIR . 'includes/class-brc-db.php';
require_once BRC_PLUGIN_DIR . 'includes/class-brc-privacy.php';
require_once BRC_PLUGIN_DIR . 'includes/class-brc-scoring.php';
require_once BRC_PLUGIN_DIR . 'includes/class-brc-data.php';
require_once BRC_PLUGIN_DIR . 'includes/class-brc-admin.php';
require_once BRC_PLUGIN_DIR . 'includes/class-brc-admin-tools.php';
require_once BRC_PLUGIN_DIR . 'includes/class-brc-import-export.php';
require_once BRC_PLUGIN_DIR . 'includes/class-brc-frontend.php';

/**
 * Activation: tables, method seed, capabilities and default settings.
 * Nothing here touches existing review data, so reactivation is safe.
 */
function brc_activate() {
	BRC_DB::install();
	BRC_DB::add_capabilities();
	if ( false === get_option( BRC_Settings::OPTION, false ) ) {
		add_option( BRC_Settings::OPTION, BRC_Settings::defaults() );
	}
	BRC_DB::audit( 'plugin_activated', 'plugin', 0, array( 'version' => BRC_VERSION ) );
}
register_activation_hook( __FILE__, 'brc_activate' );

/**
 * Deactivation deletes nothing. Tables, settings, roles and capabilities
 * stay in place so a deactivate/reactivate cycle loses no data.
 */
function brc_deactivate() {
	BRC_DB::audit( 'plugin_deactivated', 'plugin', 0, array( 'version' => BRC_VERSION ) );
}
register_deactivation_hook( __FILE__, 'brc_deactivate' );

/**
 * Run migrations when the stored database version is behind the code,
 * for example after a manual ZIP replace that skips activation.
 */
function brc_maybe_migrate() {
	if ( get_option( 'brc_db_version' ) !== BRC_DB_VERSION ) {
		BRC_DB::install();
		BRC_DB::add_capabilities();
	}
}
add_action( 'plugins_loaded', 'brc_maybe_migrate', 5 );

/**
 * Registration closed, enforced. Phase 1 is a closed founding team and
 * the plugin offers no registration route of its own; while the Members
 * setting says registration is closed, WordPress public registration is
 * also forced off so there is no public sign-up route on the site.
 * Administrators can still create users in wp-admin. Opening the setting
 * does not by itself switch WordPress registration on.
 *
 * @param mixed $value Stored users_can_register value.
 * @return mixed
 */
function brc_enforce_closed_registration( $value ) {
	$settings = BRC_Settings::get();
	if ( empty( $settings['members']['registration_open'] ) ) {
		return 0;
	}
	return $value;
}
add_filter( 'pre_option_users_can_register', 'brc_enforce_closed_registration' );

BRC_Privacy::init();
BRC_Frontend::init();
if ( is_admin() ) {
	BRC_Admin::init();
	BRC_Admin_Tools::init();
	BRC_Import_Export::init();
}
