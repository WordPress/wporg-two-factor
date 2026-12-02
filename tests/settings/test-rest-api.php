<?php
/**
 * Tests for the REST API endpoints and user fields.
 *
 * @package WordPressdotorg\Two_Factor
 */

defined( 'WPINC' ) || die();

/**
 * Tests the `wporg-two-factor/1.0` routes and the fields added to the user entity.
 */
class Test_WPorg_Two_Factor_Settings_REST_API extends WP_UnitTestCase {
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
	 * A `get_user_metadata` filter used to keep a TOTP secret readable during a test, or null.
	 *
	 * @var callable|null
	 */
	protected $totp_key_filter = null;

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
	}

	/**
	 * Reset things that aren't automatically reset by Core. Runs after each test.
	 */
	public function tear_down(): void {
		if ( $this->totp_key_filter ) {
			remove_filter( 'get_user_metadata', $this->totp_key_filter );
			$this->totp_key_filter = null;
		}

		parent::tear_down();

		$GLOBALS['super_admins']                      = array();
		$GLOBALS['mock_is_special_user']              = array();
		$GLOBALS['mock_bp_displayed_user_id']         = 0;
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		unset( $_GET['newuseremail'] );
	}

	/**
	 * Perform an internal API request.
	 *
	 * @param string $method   The HTTP method.
	 * @param string $endpoint The route to request.
	 * @param array  $params   Optional. The query parameters. Default empty array.
	 * @return array
	 */
	protected function api_request( string $method, string $endpoint, array $params = array() ): array {
		$request = new WP_REST_Request( $method, $endpoint );
		$request->set_query_params( $params );

		$response = rest_do_request( $request );
		return rest_get_server()->response_to_data( $response, false );
	}

	/**
	 * Mark a user as actively using TOTP two-factor.
	 *
	 * `Two_Factor_Core::get_available_providers_for_user()` clears the stored TOTP secret as a
	 * side effect in this plugin combination, so a filter keeps the secret readable for the
	 * duration of the test. That's enough for `is_user_using_two_factor()` to report the user as
	 * protected, which is the precondition the revalidation check depends on.
	 *
	 * @param int $user_id The user ID.
	 */
	protected function enable_totp_for_user( int $user_id ): void {
		$totp_key = Two_Factor_Totp::generate_key();

		$this->totp_key_filter = static function ( $value, $object_id, $meta_key ) use ( $totp_key ) {
			if ( Two_Factor_Totp::SECRET_META_KEY === $meta_key ) {
				return array( $totp_key );
			}

			return $value;
		};

		add_filter( 'get_user_metadata', $this->totp_key_filter, 10, 3 );
		Two_Factor_Core::enable_provider_for_user( $user_id, 'Two_Factor_Totp' );
	}

	/**
	 * The TOTP setup endpoint returns a secret key and the URL for its QR code.
	 *
	 * @covers WordPressdotorg\Two_Factor\rest_get_totp_setup
	 * @covers WordPressdotorg\Two_Factor\register_rest_routes
	 */
	public function test_totp_setup_returns_expected_data(): void {
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login );

		$actual = $this->api_request(
			'GET',
			'/wporg-two-factor/1.0/totp-setup',
			array( 'user_id' => self::$privileged_user->ID )
		);

		$this->assertIsString( $actual['secret_key'] );
		$this->assertGreaterThanOrEqual( 32, strlen( $actual['secret_key'] ) );

		$this->assertIsString( $actual['qr_code_url'] );
		$this->assertStringStartsWith( 'otpauth://totp/', $actual['qr_code_url'] );
	}

	/**
	 * A regular user shouldn't be able to edit another user.
	 *
	 * @covers WordPressdotorg\Two_Factor\rest_get_totp_setup
	 * @covers WordPressdotorg\Two_Factor\register_rest_routes
	 */
	public function test_totp_setup_requires_authorization(): void {
		wp_set_current_user( self::$regular_user->ID, self::$regular_user->user_login );

		$request = new WP_REST_Request( 'GET', '/wporg-two-factor/1.0/totp-setup' );
		$request->set_query_params( array( 'user_id' => self::$privileged_user->ID ) );
		$response = rest_do_request( $request );
		$actual   = rest_get_server()->response_to_data( $response, false );

		$this->assertSame( 'rest_forbidden', $actual['code'] );
		$this->assertSame( 403, $actual['data']['status'] );
	}

	/**
	 * A user who already has two-factor enabled must re-validate their second factor
	 * before they can change provider status. A session that never passed 2FA (e.g. an
	 * Application Password request) has no revalidation timestamp and must be rejected,
	 * otherwise a leaked Application Password could disable 2FA without the second factor.
	 *
	 * @covers WordPressdotorg\Two_Factor\rest_update_provider_status
	 * @covers WordPressdotorg\Two_Factor\register_rest_routes
	 */
	public function test_provider_status_requires_two_factor_revalidation(): void {
		$this->enable_totp_for_user( self::$privileged_user->ID );

		// The session created by wp_set_current_user() never passed 2FA, mirroring an Application Password request.
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login );
		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( self::$privileged_user->ID ) );

		$request = new WP_REST_Request( 'POST', '/wporg-two-factor/1.0/provider-status' );
		$request->set_query_params(
			array(
				'user_id'  => self::$privileged_user->ID,
				'provider' => 'Two_Factor_Totp',
				'status'   => 'disable',
			)
		);
		$response = rest_do_request( $request );

		$this->assertTrue( $response->is_error() );
		$this->assertSame( 'revalidation_required', $response->as_error()->get_error_code() );
		$this->assertTrue(
			Two_Factor_Core::is_user_using_two_factor( self::$privileged_user->ID ),
			'Two-factor should remain enabled when revalidation is missing.'
		);
	}

	/**
	 * A user who is not yet using two-factor can still enable their first provider,
	 * since revalidation only applies once two-factor is active.
	 *
	 * @covers WordPressdotorg\Two_Factor\rest_update_provider_status
	 * @covers WordPressdotorg\Two_Factor\register_rest_routes
	 */
	public function test_provider_status_allows_initial_enrollment(): void {
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( self::$privileged_user->ID ) );

		$request = new WP_REST_Request( 'POST', '/wporg-two-factor/1.0/provider-status' );
		$request->set_query_params(
			array(
				'user_id'  => self::$privileged_user->ID,
				'provider' => 'Two_Factor_Totp',
				'status'   => 'enable',
			)
		);
		$response = rest_do_request( $request );

		// Revalidation only kicks in once a user is already protected, so enrolling the first provider must be allowed rather than rejected with a 403.
		$this->assertFalse( $response->is_error() );
		$this->assertTrue( rest_get_server()->response_to_data( $response, false ) );
		$this->assertContains(
			'Two_Factor_Totp',
			Two_Factor_Core::get_enabled_providers_for_user( self::$privileged_user->ID )
		);
	}

	/**
	 * The provider must be a string naming a known provider.
	 *
	 * @covers WordPressdotorg\Two_Factor\register_rest_routes
	 */
	public function test_provider_status_rejects_non_string_provider(): void {
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login );

		$request = new WP_REST_Request( 'POST', '/wporg-two-factor/1.0/provider-status' );
		$request->set_query_params(
			array(
				'user_id'  => self::$privileged_user->ID,
				'provider' => array( 'Two_Factor_Totp' ),
				'status'   => 'enable',
			)
		);
		$response = rest_do_request( $request );

		$this->assertTrue( $response->is_error() );
		$this->assertSame( 'rest_invalid_param', $response->as_error()->get_error_code() );
	}

	/**
	 * An Application Password bypasses the two-factor login prompt, so it must not be able to
	 * change two-factor settings even for a user who has not enabled two-factor yet (where the
	 * revalidation check would otherwise allow it).
	 *
	 * @covers WordPressdotorg\Two_Factor\deny_application_password_two_factor_changes
	 * @covers WordPressdotorg\Two_Factor\rest_update_provider_status
	 */
	public function test_provider_status_blocks_application_passwords(): void {
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login );
		$this->assertFalse( Two_Factor_Core::is_user_using_two_factor( self::$privileged_user->ID ) );

		// Simulate a request authenticated via an Application Password.
		$GLOBALS['wp_rest_application_password_uuid'] = 'test-application-password-uuid';

		$request = new WP_REST_Request( 'POST', '/wporg-two-factor/1.0/provider-status' );
		$request->set_query_params(
			array(
				'user_id'  => self::$privileged_user->ID,
				'provider' => 'Two_Factor_Totp',
				'status'   => 'enable',
			)
		);
		$response = rest_do_request( $request );

		$this->assertTrue( $response->is_error() );
		$this->assertSame( 'application_password_forbidden', $response->as_error()->get_error_code() );
		$this->assertNotContains(
			'Two_Factor_Totp',
			Two_Factor_Core::get_enabled_providers_for_user( self::$privileged_user->ID ),
			'An Application Password must not be able to enroll a two-factor provider.'
		);
	}

	/**
	 * The Application Password guard also covers /generate-svn-password, which sits behind the same
	 * two-factor revalidation gate. Generating an SVN password is part of the committer supply-chain
	 * attack surface, so a leaked Application Password must not be able to trigger it.
	 *
	 * @covers WordPressdotorg\Two_Factor\deny_application_password_two_factor_changes
	 * @covers WordPressdotorg\Two_Factor\register_rest_routes
	 */
	public function test_generate_svn_password_blocks_application_passwords(): void {
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login );

		// Simulate a request authenticated via an Application Password.
		$GLOBALS['wp_rest_application_password_uuid'] = 'test-application-password-uuid';

		$request = new WP_REST_Request( 'POST', '/wporg-two-factor/1.0/generate-svn-password' );
		$request->set_query_params( array( 'user_id' => self::$privileged_user->ID ) );
		$response = rest_do_request( $request );

		$this->assertTrue( $response->is_error() );
		$this->assertSame( 'application_password_forbidden', $response->as_error()->get_error_code() );
	}

	/**
	 * Verify that the 2fa_available_providers REST field returns an empty array
	 * when backup codes are the only 2FA method.
	 *
	 * @covers WordPressdotorg\Two_Factor\Settings\register_rest_fields
	 */
	public function test_available_providers_field_without_ordinary_provider() {
		wp_set_current_user( self::$regular_user->ID, self::$regular_user->user_login );

		$backup_codes_provider = Two_Factor_Backup_Codes::get_instance();
		$backup_codes_provider->generate_codes( self::$regular_user );
		Two_Factor_Core::enable_provider_for_user( self::$regular_user->ID, 'Two_Factor_Backup_Codes' );

		$request = new WP_REST_Request( 'GET', '/wp/v2/users/' . self::$regular_user->ID );
		$request->set_query_params( array( 'context' => 'edit' ) );
		$response = rest_do_request( $request );
		$data     = rest_get_server()->response_to_data( $response, false );

		$this->assertIsArray( $data['2fa_available_providers'] );
		$this->assertEmpty( $data['2fa_available_providers'] );
	}

	/**
	 * Clicking the confirmation link changes the email only when the hash matches.
	 *
	 * @covers WordPressdotorg\Two_Factor\process_email_change_confirmation
	 * @dataProvider data_email_change_confirmation
	 *
	 * @param string|array $newuseremail   The `newuseremail` query value from the link.
	 * @param string       $expected_email The address the user should have afterwards.
	 */
	public function test_email_change_confirmation( $newuseremail, string $expected_email ): void {
		$user_id = self::factory()->user->create( array( 'user_email' => 'old@example.org' ) );
		update_user_meta(
			$user_id,
			'_new_email',
			array(
				'hash'     => 'a1b2c3',
				'newemail' => 'new@example.org',
			)
		);

		$GLOBALS['mock_bp_displayed_user_id'] = $user_id;
		$_GET['newuseremail']                 = $newuseremail;

		WordPressdotorg\Two_Factor\process_email_change_confirmation();

		$this->assertSame( $expected_email, get_userdata( $user_id )->user_email );
	}

	/**
	 * Data provider for test_email_change_confirmation().
	 *
	 * @return array
	 */
	public function data_email_change_confirmation(): array {
		return array(
			'matching hash'          => array( 'a1b2c3', 'new@example.org' ),
			// Used to reach hash_equals() as an array and fatal.
			'array-valued parameter' => array( array( 'a1b2c3' ), 'old@example.org' ),
		);
	}
}
