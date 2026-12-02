<?php
/**
 * Tests for the main plugin file.
 *
 * @package WordPressdotorg\Two_Factor
 */

use function WordPressdotorg\Two_Factor\{ user_requires_2fa, has_ordinary_provider, after_provider_deactivated, get_backup_codes_notice, replace_backup_codes_admin_notice, add_backup_codes_header_notice };
use function WordPressdotorg\MU_Plugins\Encryption\{ generate_encryption_key };

defined( 'WPINC' ) || die();

/**
 * Tests the enforcement of two-factor authentication and the customized providers.
 */
class Test_WPorg_Two_Factor extends WP_UnitTestCase {
	/**
	 * A user who is given elevated privileges by individual tests.
	 *
	 * @var WP_User
	 */
	protected static WP_User $privileged_user;

	/**
	 * A user without elevated privileges.
	 *
	 * @var WP_User
	 */
	protected static WP_User $regular_user;

	/**
	 * Initialize things when class loads.
	 *
	 * @param WP_UnitTest_Factory $factory The factory that creates the fixtures.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ): void {
		// Roles, etc will be assigned dynamically by individual tests.
		self::$privileged_user = $factory->user->create_and_get( array( 'user_login' => 'privileged_user' ) );

		self::$regular_user = $factory->user->create_and_get(
			array(
				'user_login' => 'regular_user',
				'role'       => 'contributor',
			)
		);

		// Generate an encryption key for testing with.
		if ( ! function_exists( 'wporg_encryption_keys' ) ) {
			/**
			 * Mimics the w.org encryption keys.
			 *
			 * @return array
			 */
			function wporg_encryption_keys() {
				static $keys = null;

				if ( null === $keys ) {
					$keys = array(
						'two-factor' => generate_encryption_key(),
					);
				}

				return $keys;
			}
		}
	}

	/**
	 * Reset things that aren't automatically reset by Core. Runs after each test.
	 */
	public function tear_down(): void {
		parent::tear_down();

		$GLOBALS['super_admins']         = array();
		$GLOBALS['mock_is_special_user'] = array();
	}

	/**
	 * Only the providers that WordPress.org supports are available.
	 *
	 * @covers WordPressdotorg\Two_Factor\two_factor_providers
	 */
	public function test_two_factor_providers(): void {
		$actual = Two_Factor_Core::get_providers();
		$this->assertArrayHasKey( 'Two_Factor_Totp', $actual );
		$this->assertArrayHasKey( 'Two_Factor_Backup_Codes', $actual );
		$this->assertArrayHasKey( 'TwoFactor_Provider_WebAuthn', $actual );

		$this->assertArrayNotHasKey( 'Two_Factor_Email', $actual );
		$this->assertArrayNotHasKey( 'Two_Factor_Dummy', $actual );
	}

	/**
	 * Enable a 2FA provider on the given user.
	 *
	 * @param int $user_id The user ID.
	 */
	protected function enable_2fa_for_user( int $user_id ): void {
		// This should start counting at one instead of zero, to match `Two_Factor_Core`.
		update_user_meta( $user_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 1 => 'Two_Factor_Totp' ) );
		update_user_meta( $user_id, Two_Factor_Core::PROVIDER_USER_META_KEY, 'Two_Factor_Totp' );

		$totp_provider = Two_Factor_Core::get_providers()['Two_Factor_Totp'];
		$totp_provider->set_user_totp_key( $user_id, $totp_provider->generate_key() );

		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $user_id ) );
	}

	/**
	 * Test that Backup Codes can't be used as the only provider.
	 *
	 * @covers WordPressdotorg\Two_Factor\require_ordinary_provider
	 */
	public function test_require_ordinary_provider() {
		// Enable TOTP.
		$totp_provider = Two_Factor_Core::get_providers()['Two_Factor_Totp'];
		$totp_provider->set_user_totp_key( self::$regular_user->ID, $totp_provider->generate_key() );
		$enabled = Two_Factor_Core::enable_provider_for_user( self::$regular_user->ID, 'Two_Factor_Totp' );
		$this->assertTrue( $enabled );

		// Enable backup codes.
		$backup_codes_provider = Two_Factor_Backup_Codes::get_instance();
		$backup_codes_provider->generate_codes( self::$regular_user );
		$enabled = Two_Factor_Core::enable_provider_for_user( self::$regular_user->ID, 'Two_Factor_Backup_Codes' );
		$this->assertTrue( $enabled );

		$expected = array( 'Two_Factor_Totp', 'Two_Factor_Backup_Codes' );
		$actual   = Two_Factor_Core::get_enabled_providers_for_user( self::$regular_user );
		$this->assertSame( $expected, $actual );

		// Backup Codes should be disabled if TOTP is.
		update_user_meta( self::$regular_user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 0 => 'Two_Factor_Backup_Codes' ) );
		$actual = Two_Factor_Core::get_enabled_providers_for_user( self::$regular_user );
		$this->assertEmpty( $actual );
	}

	/**
	 * WebAuthn and TOTP are ordinary providers, Backup Codes are not.
	 *
	 * @covers WordPressdotorg\Two_Factor\has_ordinary_provider
	 */
	public function test_has_ordinary_provider() {
		$this->assertTrue( has_ordinary_provider( array( 'TwoFactor_Provider_WebAuthn' ) ) );
		$this->assertTrue( has_ordinary_provider( array( 'Two_Factor_Totp', 'Two_Factor_Backup_Codes' ) ) );
		$this->assertFalse( has_ordinary_provider( array( 'Two_Factor_Backup_Codes' ) ) );
	}

	/**
	 * Super admins lose that status until they enable 2FA.
	 *
	 * @covers WordPressdotorg\Two_Factor\remove_super_admins_until_2fa_enabled
	 */
	public function test_super_admin_removed_when_2fa_not_enabled(): void {
		global $mock_is_special_user, $super_admins;
		$mock_is_special_user = array( self::$privileged_user->ID );
		$super_admins[]       = self::$privileged_user->user_login;

		$this->assertTrue( is_super_admin( self::$privileged_user->ID ) );
		$this->assertTrue( user_requires_2fa( self::$privileged_user ) );
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login ); // Triggers remove_super_admins_until_2fa_enabled().
		$this->assertFalse( is_super_admin( self::$privileged_user->ID ) );
	}

	/**
	 * Super admins keep that status once 2FA is enabled.
	 *
	 * @covers WordPressdotorg\Two_Factor\remove_super_admins_until_2fa_enabled
	 */
	public function test_super_admin_maintained_when_2fa_enabled(): void {
		global $mock_is_special_user, $super_admins;
		$mock_is_special_user = array( self::$privileged_user->ID );
		$super_admins[]       = self::$privileged_user->user_login;

		$this->assertTrue( is_super_admin( self::$privileged_user->ID ) );
		$this->assertTrue( user_requires_2fa( self::$privileged_user ) );
		self::enable_2fa_for_user( self::$privileged_user->ID );
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login ); // Triggers remove_super_admins_until_2fa_enabled().
		$this->assertTrue( is_super_admin( self::$privileged_user->ID ) );
	}

	/**
	 * Privileged users lose their capabilities until they enable 2FA.
	 *
	 * @covers WordPressdotorg\Two_Factor\remove_capabilities_until_2fa_enabled
	 */
	public function test_caps_removed_when_2fa_not_enabled(): void {
		global $mock_is_special_user, $super_admins;
		$mock_is_special_user = array( self::$privileged_user->ID );
		$super_admins[]       = self::$privileged_user->user_login;

		$this->assertTrue( is_super_admin( self::$privileged_user->ID ) );
		$this->assertTrue( user_requires_2fa( self::$privileged_user ) );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( self::$privileged_user->ID ) );

		wp_set_current_user( self::$privileged_user->ID ); // Triggers `remove_super_admins_until_2fa_enabled()`.
		$this->assertFalse( is_super_admin( self::$privileged_user->ID ) );
		$this->assertFalse( user_can( self::$privileged_user, 'manage_network' ) ); // Triggers `remove_capabilities_until_2fa_enabled()`.
	}

	/**
	 * Privileged users keep their capabilities once 2FA is enabled.
	 *
	 * @covers WordPressdotorg\Two_Factor\remove_capabilities_until_2fa_enabled
	 */
	public function test_caps_maintained_when_2fa_enabled(): void {
		global $mock_is_special_user, $super_admins;
		$mock_is_special_user = array( self::$privileged_user->ID );
		$super_admins[]       = self::$privileged_user->user_login;

		self::enable_2fa_for_user( self::$privileged_user->ID );
		$this->assertTrue( is_super_admin( self::$privileged_user->ID ) );
		$this->assertTrue( user_requires_2fa( self::$privileged_user ) );

		wp_set_current_user( self::$privileged_user->ID ); // Triggers `remove_super_admins_until_2fa_enabled()`.
		$this->assertTrue( user_can( self::$privileged_user, 'manage_network' ) ); // Triggers `remove_capabilities_until_2fa_enabled()`.
	}

	/**
	 * Users with elevated privileges require 2FA.
	 *
	 * @covers WordPressdotorg\Two_Factor\user_requires_2fa
	 */
	public function test_user_requires_2fa(): void {
		$cases = $this->data_user_requires_2fa();

		foreach ( $cases as $case ) {
			$GLOBALS[ $case['global_name'] ] = $case['global_value'];

			$this->assertTrue( user_requires_2fa( self::$privileged_user ) );
			$this->assertFalse( user_requires_2fa( self::$regular_user ) );

			$GLOBALS[ $case['global_name'] ] = array();
		}
	}

	/**
	 * This isn't a formal `@dataProvider` because those are executed before `wpSetUpBeforeClass()`,
	 * but this needs to access variables created during that method.
	 *
	 * @link https://stackoverflow.com/a/42161440/450127
	 */
	public function data_user_requires_2fa(): array {
		return array(
			'is special user'           => array(
				'global_name'  => 'mock_is_special_user',
				'global_value' => array( self::$privileged_user->ID ),
			),

			'wordcamp trusted deputies' => array(
				'global_name'  => 'trusted_deputies',
				'global_value' => array( self::$privileged_user->ID ),
			),

			'wordcamp subroles'         => array(
				'global_name'  => 'wcorg_subroles',
				'global_value' => array(
					self::$privileged_user->ID => array( 'wordcamp_wrangler' ),
				),
			),
		);
	}

	/**
	 * Anything that isn't a user doesn't require 2FA.
	 *
	 * @covers WordPressdotorg\Two_Factor\user_requires_2fa
	 */
	public function test_invalid_user_doesnt_require_2fa(): void {
		$this->assertFalse( user_requires_2fa( false ) );
	}

	/**
	 * Users who need to enable 2FA are sent to the onboarding screen when they log in.
	 *
	 * @covers WordPressdotorg\Two_Factor\redirect_to_2fa_settings
	 */
	public function test_redirected_when_2fa_needed() {
		global $mock_is_special_user, $super_admins;
		$mock_is_special_user = array( self::$privileged_user->ID );
		$super_admins[]       = self::$privileged_user->user_login;

		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login );
		$expected = 'https://profiles.wordpress.org/' . self::$privileged_user->user_nicename . '/profile/security';
		$actual   = apply_filters( 'login_redirect', admin_url(), admin_url(), self::$privileged_user );

		$this->assertTrue( user_requires_2fa( self::$privileged_user ) );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( self::$privileged_user->ID ) );
		$this->assertSame( $expected, $actual );
	}

	/**
	 * The login redirect is left alone for users who don't need to enable 2FA.
	 *
	 * @covers WordPressdotorg\Two_Factor\redirect_to_2fa_settings
	 */
	public function test_not_redirected_when_2fa_not_needed() {
		global $mock_is_special_user, $super_admins;

		$expected = admin_url();

		$actual = apply_filters( 'login_redirect', $expected, $expected, new WP_Error() );
		$this->assertSame( $expected, $actual );

		$actual = apply_filters( 'login_redirect', $expected, $expected, self::$regular_user );
		$this->assertSame( $expected, $actual );

		// User requires 2fa and has it enabled.
		$mock_is_special_user = array( self::$privileged_user->ID );
		$super_admins[]       = self::$privileged_user->user_login;
		$this->enable_2fa_for_user( self::$privileged_user->ID );
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login );
		$actual = apply_filters( 'login_redirect', $expected, $expected, self::$privileged_user );
		$this->assertSame( $expected, $actual );
	}

	/**
	 * Backup Codes never become the primary provider.
	 *
	 * @covers WordPressdotorg\Two_Factor\set_primary_provider_for_user
	 * @covers WordPressdotorg\Two_Factor\require_ordinary_provider
	 */
	public function test_set_primary_provider_for_user_without_ordinary_provider() {
		/*
		 * When backup codes are the only 2FA method, the user effectively has no 2FA,
		 * so the primary provider should be null rather than triggering a fatal error.
		 */
		$backup_codes_provider = Two_Factor_Backup_Codes::get_instance();
		$backup_codes_provider->generate_codes( self::$regular_user );
		$enabled = Two_Factor_Core::enable_provider_for_user( self::$regular_user->ID, 'Two_Factor_Backup_Codes' );
		$this->assertTrue( $enabled );

		$this->assertNull( Two_Factor_Core::get_primary_provider_for_user( self::$regular_user->ID ) );
	}

	/**
	 * Verify that require_ordinary_provider() cleans up the raw user meta when
	 * no ordinary provider is enabled, preventing get_available_providers_for_user()
	 * from returning a WP_Error.
	 *
	 * @covers WordPressdotorg\Two_Factor\require_ordinary_provider
	 */
	public function test_require_ordinary_provider_cleans_meta_without_ordinary_provider() {
		$backup_codes_provider = Two_Factor_Backup_Codes::get_instance();
		$backup_codes_provider->generate_codes( self::$regular_user );
		Two_Factor_Core::enable_provider_for_user( self::$regular_user->ID, 'Two_Factor_Backup_Codes' );

		// After require_ordinary_provider runs via the filter, available providers should be an empty array, not a WP_Error.
		$available = Two_Factor_Core::get_available_providers_for_user( self::$regular_user );
		$this->assertIsArray( $available );
		$this->assertEmpty( $available );
	}

	/**
	 * The primary provider is an ordinary one, with Backup Codes as the secondary.
	 *
	 * @covers WordPressdotorg\Two_Factor\set_primary_provider_for_user
	 */
	public function test_set_primary_provider_for_user() {
		// Enable backup codes.
		$backup_codes_provider = Two_Factor_Backup_Codes::get_instance();
		$backup_codes_provider->generate_codes( self::$regular_user );
		Two_Factor_Core::enable_provider_for_user( self::$regular_user->ID, 'Two_Factor_Backup_Codes' );

		// Enable TOTP.
		$totp_provider = Two_Factor_Core::get_providers()['Two_Factor_Totp'];
		$totp_provider->set_user_totp_key( self::$regular_user->ID, $totp_provider->generate_key() );
		$enabled = Two_Factor_Core::enable_provider_for_user( self::$regular_user->ID, 'Two_Factor_Totp' );
		$this->assertTrue( $enabled );

		// Validate that the TOTP key was stored in an encrypted form.
		$totp_key       = $totp_provider->get_user_totp_key( self::$regular_user->ID );
		$totp_user_meta = get_user_meta( self::$regular_user->ID, $totp_provider::SECRET_META_KEY, true );
		$this->assertNotSame( $totp_key, $totp_user_meta );

		// Validate that TOTP is now the primary provider.
		$provider       = Two_Factor_Core::get_primary_provider_for_user( self::$regular_user->ID );
		$expected_class = 'WordPressdotorg\Two_Factor\Encrypted_Totp_Provider';
		$actual_class   = get_class( $provider );
		$this->assertSame( $expected_class, $actual_class );

		$expected_key = 'Two_Factor_Totp';
		$actual_key   = $provider->get_key();
		$this->assertSame( $expected_key, $actual_key );

		// Validate that Backup Codes are now available as secondary.
		$expected = array( 'Two_Factor_Totp', 'Two_Factor_Backup_Codes' );
		$actual   = Two_Factor_Core::get_enabled_providers_for_user( self::$regular_user );

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Verify that after_provider_deactivated() doesn't fatal when
	 * get_available_providers_for_user() returns a WP_Error.
	 *
	 * @covers WordPressdotorg\Two_Factor\after_provider_deactivated
	 */
	public function test_after_provider_deactivated_handles_wp_error() {
		$user_id = self::$regular_user->ID;
		wp_set_current_user( $user_id );

		// Create a session so update_current_user_session() can write to it.
		$expiration                  = time() + DAY_IN_SECONDS;
		$manager                     = WP_Session_Tokens::get_instance( $user_id );
		$token                       = $manager->create( $expiration );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token );

		// Set up a 2FA session for the current user.
		Two_Factor_Core::update_current_user_session(
			array(
				'two-factor-provider' => 'Two_Factor_Totp',
				'two-factor-login'    => time(),
			)
		);
		$this->assertNotFalse( Two_Factor_Core::is_current_user_session_two_factor() );

		// Temporarily remove require_ordinary_provider() so get_available_providers_for_user() returns a WP_Error.
		$require_ordinary = 'WordPressdotorg\Two_Factor\require_ordinary_provider';
		remove_filter( 'two_factor_enabled_providers_for_user', $require_ordinary, 99 );
		update_user_meta( $user_id, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Non_Existent_Provider' ) );

		try {
			$this->assertInstanceOf( WP_Error::class, Two_Factor_Core::get_available_providers_for_user( $user_id ) );

			after_provider_deactivated( $user_id );

			// The session meta should be cleared.
			$this->assertFalse( Two_Factor_Core::is_current_user_session_two_factor() );
		} finally {
			add_filter( 'two_factor_enabled_providers_for_user', $require_ordinary, 99, 2 );
			unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
			$manager->destroy_all();
		}
	}

	/**
	 * Verify that the TOTP key is encrypted if a non-encrypted key is encounted.
	 *
	 * @covers WordPressdotorg\Two_Factor\Encrypted_Totp_Provider::get_user_totp_key
	 * @covers WordPressdotorg\Two_Factor\Encrypted_Totp_Provider::set_user_totp_key
	 */
	public function test_totp_key_upgraded_to_encrypted() {
		$totp_provider = Two_Factor_Core::get_providers()['Two_Factor_Totp'];
		$totp_key      = $totp_provider->generate_key();

		// Set the user meta with the unencrypted key.
		update_user_meta( self::$regular_user->ID, Two_Factor_Totp::SECRET_META_KEY, $totp_key );
		$meta_value = get_user_meta( self::$regular_user->ID, Two_Factor_Totp::SECRET_META_KEY, true );
		$this->assertSame( $totp_key, $meta_value );

		// Fetch the key, triggering the encryption upgrade.
		$returned_key = $totp_provider->get_user_totp_key( self::$regular_user->ID );
		$this->assertSame( $totp_key, $returned_key );

		// Check the user meta has been encrypted.
		$meta_value = get_user_meta( self::$regular_user->ID, Two_Factor_Totp::SECRET_META_KEY, true );
		$this->assertNotSame( $totp_key, $meta_value );
		$this->assertTrue( wporg_is_encrypted( $meta_value ) );
	}

	/**
	 * Give the user a primary provider and the given number of backup codes.
	 *
	 * @param WP_User $user   The user.
	 * @param int     $number How many backup codes to give them.
	 */
	protected function set_backup_codes_for_user( WP_User $user, int $number ): void {
		self::enable_2fa_for_user( $user->ID );
		Two_Factor_Backup_Codes::get_instance()->generate_codes( $user, array( 'number' => $number ) );
		Two_Factor_Core::enable_provider_for_user( $user->ID, 'Two_Factor_Backup_Codes' );
	}

	/**
	 * Test that the backup codes notice links to the custom settings UI.
	 *
	 * @covers WordPressdotorg\Two_Factor\get_backup_codes_notice
	 */
	public function test_backup_codes_notice_links_to_custom_ui(): void {
		$this->set_backup_codes_for_user( self::$regular_user, 0 );
		$notice = get_backup_codes_notice( self::$regular_user );
		$this->assertStringContainsString( 'out of backup codes', $notice );
		$this->assertStringContainsString( 'href="https://profiles.wordpress.org/regular_user/profile/edit/group/3/?screen=backup-codes"', $notice );
		$this->assertStringNotContainsString( 'profile.php', $notice );

		$this->set_backup_codes_for_user( self::$regular_user, 2 );
		$notice = get_backup_codes_notice( self::$regular_user );
		$this->assertStringContainsString( 'only have 2 backup codes left', $notice );
		$this->assertStringContainsString( '?screen=backup-codes', $notice );
	}

	/**
	 * Test that there is no backup codes notice for users with enough codes, or none enabled.
	 *
	 * @covers WordPressdotorg\Two_Factor\get_backup_codes_notice
	 */
	public function test_no_backup_codes_notice_when_not_needed(): void {
		$this->assertSame( '', get_backup_codes_notice( self::$regular_user ) );
		$this->assertSame( '', get_backup_codes_notice( new WP_User( 0 ) ) );

		$this->set_backup_codes_for_user( self::$regular_user, 3 );
		$this->assertSame( '', get_backup_codes_notice( self::$regular_user ) );
	}

	/**
	 * Test that the Two Factor plugin's backup codes notice is replaced with ours.
	 *
	 * @covers WordPressdotorg\Two_Factor\replace_backup_codes_admin_notice
	 */
	public function test_backup_codes_admin_notice_replaced(): void {
		$upstream_callback = array( Two_Factor_Backup_Codes::get_instance(), 'admin_notices' );
		$this->assertNotFalse( has_action( 'admin_notices', $upstream_callback ) );

		$this->set_backup_codes_for_user( self::$regular_user, 0 );
		wp_set_current_user( self::$regular_user->ID );

		ob_start();
		do_action( 'admin_notices' );
		$output = ob_get_clean();

		$this->assertFalse( has_action( 'admin_notices', $upstream_callback ) );
		$this->assertStringContainsString( '?screen=backup-codes', $output );
		$this->assertStringNotContainsString( 'profile.php', $output );
	}

	/**
	 * Test that the backup codes notice is prepended to the global header alerts.
	 *
	 * @covers WordPressdotorg\Two_Factor\add_backup_codes_header_notice
	 */
	public function test_backup_codes_header_notice_prepended(): void {
		wp_set_current_user( self::$regular_user->ID );
		$this->assertSame( 'existing', add_backup_codes_header_notice( 'existing' ) );

		$this->set_backup_codes_for_user( self::$regular_user, 0 );
		$markup = add_backup_codes_header_notice( 'existing' );
		$this->assertStringStartsWith( 'You are out of backup codes.', $markup );
		$this->assertStringEndsWith( 'existing', $markup );
	}
}
