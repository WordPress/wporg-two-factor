<?php
/**
 * PHPUnit bootstrap file
 *
 * phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- This is a shell script.
 * phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- This is intentional and necessary.
 *
 * @package WordPressdotorg\Two_Factor
 */

if ( false !== stripos( gethostname(), 'wordpress.org' ) ) {
	die( 'These tests modify the database and should only be run in local environments, never in w.org sandboxes.' );
}

$_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $_tests_dir ) {
	$_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( $_tests_dir . '/includes/functions.php' ) ) {
	echo "Could not find $_tests_dir/includes/functions.php";
	exit( 1 );
}

require_once dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';

// Give access to tests_add_filter() function.
require_once $_tests_dir . '/includes/functions.php';

/**
 * Mocks the w.org check for users with elevated privileges.
 *
 * @param int|false $user_id The user ID.
 * @return bool
 */
function is_special_user( $user_id = false ) {
	return in_array( $user_id, $GLOBALS['mock_is_special_user'], true );
}

/**
 * Mocks BuddyPress's displayed profile user on profiles.wordpress.org.
 *
 * @return int The user ID, or 0 when no profile is displayed.
 */
function bp_displayed_user_id() {
	return $GLOBALS['mock_bp_displayed_user_id'];
}

/**
 * Manually load the plugin being tested.
 */
function _manually_load_plugin() {
	$GLOBALS['mock_is_special_user']      = array();
	$GLOBALS['mock_bp_displayed_user_id'] = 0;

	// Mimic w.org capes.php.
	$GLOBALS['super_admins'] = array();

	require_once dirname( __DIR__, 3 ) . '/mu-plugins/pub/mu-plugins/loader.php';
	require dirname( __DIR__, 2 ) . '/two-factor/two-factor.php';
	$webauthn_files = glob( dirname( __DIR__, 2 ) . '/two-factor-provider-webauthn*/index.php' );
	if ( ! $webauthn_files ) {
		echo "Could not find two-factor-provider-webauthn plugin.\n";
		exit( 1 );
	}
	require $webauthn_files[0];
	require dirname( __DIR__ ) . '/wporg-two-factor.php';
}
tests_add_filter( 'muplugins_loaded', '_manually_load_plugin' );

// Start up the WP testing environment.
require $_tests_dir . '/includes/bootstrap.php';
