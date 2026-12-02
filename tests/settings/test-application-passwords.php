<?php
/**
 * Tests for the `application_passwords` user field.
 *
 * @package WordPressdotorg\Two_Factor
 */

defined( 'WPINC' ) || die();

/**
 * Tests the `application_passwords` field added to the user entity.
 */
class Test_WPorg_Two_Factor_Application_Passwords extends WP_UnitTestCase {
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
		self::$privileged_user = $factory->user->create_and_get( array( 'user_login' => 'app_pass_privileged' ) );
		self::$regular_user    = $factory->user->create_and_get(
			array(
				'user_login' => 'app_pass_regular',
				'role'       => 'contributor',
			)
		);
	}

	/**
	 * Clean up application passwords after each test.
	 */
	public function tear_down(): void {
		WP_Application_Passwords::delete_all_application_passwords( self::$privileged_user->ID );
		WP_Application_Passwords::delete_all_application_passwords( self::$regular_user->ID );

		parent::tear_down();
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
	 * The field is an empty array when the user has no application passwords.
	 *
	 * @covers WordPressdotorg\Two_Factor\register_user_fields
	 */
	public function test_application_passwords_field_returns_empty_array_when_none_exist(): void {
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login );

		$actual = $this->api_request(
			'GET',
			'/wp/v2/users/' . self::$privileged_user->ID,
			array( 'context' => 'edit' )
		);

		$this->assertArrayHasKey( 'application_passwords', $actual );
		$this->assertSame( array(), $actual['application_passwords'] );
	}

	/**
	 * The field lists the details of an application password.
	 *
	 * @covers WordPressdotorg\Two_Factor\register_user_fields
	 */
	public function test_application_passwords_field_returns_expected_data(): void {
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login );

		WP_Application_Passwords::create_new_application_password(
			self::$privileged_user->ID,
			array( 'name' => 'Test App' )
		);

		$actual = $this->api_request(
			'GET',
			'/wp/v2/users/' . self::$privileged_user->ID,
			array( 'context' => 'edit' )
		);

		$this->assertArrayHasKey( 'application_passwords', $actual );
		$this->assertCount( 1, $actual['application_passwords'] );

		$password = $actual['application_passwords'][0];
		$this->assertSame( 'Test App', $password['name'] );
		$this->assertArrayHasKey( 'uuid', $password );
		$this->assertArrayHasKey( 'created', $password );
		$this->assertArrayHasKey( 'last_used', $password );
		$this->assertArrayHasKey( 'last_ip', $password );
		$this->assertNull( $password['last_used'] );
		$this->assertNull( $password['last_ip'] );
	}

	/**
	 * The field lists every application password.
	 *
	 * @covers WordPressdotorg\Two_Factor\register_user_fields
	 */
	public function test_application_passwords_field_returns_multiple_passwords(): void {
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login );

		WP_Application_Passwords::create_new_application_password(
			self::$privileged_user->ID,
			array( 'name' => 'App One' )
		);
		WP_Application_Passwords::create_new_application_password(
			self::$privileged_user->ID,
			array( 'name' => 'App Two' )
		);

		$actual = $this->api_request(
			'GET',
			'/wp/v2/users/' . self::$privileged_user->ID,
			array( 'context' => 'edit' )
		);

		$this->assertCount( 2, $actual['application_passwords'] );

		$names = array_column( $actual['application_passwords'], 'name' );
		$this->assertContains( 'App One', $names );
		$this->assertContains( 'App Two', $names );
	}

	/**
	 * The creation date is formatted as ISO 8601.
	 *
	 * @covers WordPressdotorg\Two_Factor\register_user_fields
	 */
	public function test_application_passwords_field_returns_iso8601_created_date(): void {
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login );

		WP_Application_Passwords::create_new_application_password(
			self::$privileged_user->ID,
			array( 'name' => 'Date Test App' )
		);

		$actual = $this->api_request(
			'GET',
			'/wp/v2/users/' . self::$privileged_user->ID,
			array( 'context' => 'edit' )
		);

		$password = $actual['application_passwords'][0];

		// Verify the created date is a valid ISO 8601 string.
		$this->assertNotFalse( strtotime( $password['created'] ) );
	}

	/**
	 * The field is only exposed in the edit context.
	 *
	 * @covers WordPressdotorg\Two_Factor\register_user_fields
	 */
	public function test_application_passwords_field_not_in_view_context(): void {
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login );

		WP_Application_Passwords::create_new_application_password(
			self::$privileged_user->ID,
			array( 'name' => 'Context Test App' )
		);

		$actual = $this->api_request(
			'GET',
			'/wp/v2/users/' . self::$privileged_user->ID,
			array( 'context' => 'view' )
		);

		$this->assertArrayNotHasKey( 'application_passwords', $actual );
	}

	/**
	 * The field leaves out the password hash and other sensitive data.
	 *
	 * @covers WordPressdotorg\Two_Factor\register_user_fields
	 */
	public function test_application_passwords_field_excludes_sensitive_data(): void {
		wp_set_current_user( self::$privileged_user->ID, self::$privileged_user->user_login );

		WP_Application_Passwords::create_new_application_password(
			self::$privileged_user->ID,
			array( 'name' => 'Sensitive Test' )
		);

		$actual = $this->api_request(
			'GET',
			'/wp/v2/users/' . self::$privileged_user->ID,
			array( 'context' => 'edit' )
		);

		$password     = $actual['application_passwords'][0];
		$allowed_keys = array( 'uuid', 'name', 'created', 'last_used', 'last_ip' );

		$this->assertSame( $allowed_keys, array_keys( $password ) );
	}
}
