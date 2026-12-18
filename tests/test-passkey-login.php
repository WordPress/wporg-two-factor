<?php
/**
 * Tests for logging in with a passkey.
 *
 * @package WordPressdotorg\Two_Factor
 */

use WordPressdotorg\Two_Factor\Passkey_Login;
use WordPressdotorg\Two_Factor\WPORG_TwoFactor_Provider_WebAuthn;
use function WordPressdotorg\Two_Factor\{ after_provider_setup, after_provider_deactivated };

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-virtual-authenticator.php';

/**
 * Tests the passkey login: the challenge, the login request and what the login page prints.
 *
 * @group passkey-login
 */
class Test_Passkey_Login extends WP_UnitTestCase {
	/**
	 * The password of the test user.
	 *
	 * @var string
	 */
	const PASSWORD = 'correct horse battery staple';

	/**
	 * A user with a registered key.
	 *
	 * @var WP_User
	 */
	protected $user;

	/**
	 * The user's key.
	 *
	 * @var Virtual_Authenticator
	 */
	protected $authenticator;

	/**
	 * The mode the tests run in.
	 *
	 * @var string
	 */
	protected $mode = 'auto';

	/**
	 * Creates a user with a key, on a login page that offers passkeys.
	 */
	public function set_up() {
		parent::set_up();

		WPORG_TwoFactor_Provider_WebAuthn::$use_caching = false;

		add_filter( 'wporg_two_factor_passkey_login_mode', array( $this, 'get_mode' ) );

		$this->user = self::factory()->user->create_and_get(
			array(
				'user_login' => 'passkey_user',
				'user_pass'  => self::PASSWORD,
			)
		);

		$this->authenticator = Virtual_Authenticator::register( $this->user );
		Two_Factor_Core::enable_provider_for_user( $this->user->ID, 'TwoFactor_Provider_WebAuthn' );

		// A login form that is submitted from the login page. Other plugins send headers on `login_init`, so it is
		// only counted as fired; the test case restores the counter.
		$_SERVER['REQUEST_METHOD']           = 'POST';
		$_SERVER['HTTP_ORIGIN']              = 'https://' . WP_TESTS_DOMAIN;
		$GLOBALS['wp_actions']['login_init'] = 1;

		Passkey_Login\state( array() );
	}

	/**
	 * Forgets the request.
	 */
	public function tear_down() {
		$_POST                     = array();
		$_GET                      = array();
		$_REQUEST                  = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';

		unset(
			$_SERVER['HTTP_ORIGIN'],
			$_COOKIE[ Passkey_Login\HINT_COOKIE ],
			$_COOKIE[ Passkey_Login\SKIP_COOKIE ],
			$_COOKIE[ Passkey_Login\TESTER_COOKIE ],
			$_COOKIE[ AUTH_COOKIE ],
			$_COOKIE[ LOGGED_IN_COOKIE ]
		);

		// Two Factor asks the browser not to send cookies until its prompt is answered.
		remove_filter( 'send_auth_cookies', '__return_false', PHP_INT_MAX );
		remove_filter( 'attach_session_information', array( 'Two_Factor_Core', 'filter_pre_authenticated_session_information' ) );

		Passkey_Login\state( array() );
		WPORG_TwoFactor_Provider_WebAuthn::$use_caching = true;

		parent::tear_down();
	}

	/**
	 * Gets a cookie as the rest of the request sees it.
	 *
	 * @param string $name The name of the cookie.
	 * @return string|null
	 */
	protected function get_cookie( $name ) {
		return $_COOKIE[ $name ] ?? null; // phpcs:ignore WordPress.Security -- Set by the code under test.
	}

	/**
	 * Filters the mode to the one the test asked for.
	 *
	 * @return string
	 */
	public function get_mode() {
		return $this->mode;
	}

	/**
	 * Whether the Two Factor plugin under test lets a login say that it already presented the second factor.
	 *
	 * Without it, a login that gets as far as Two Factor's prompt ends the PHP process.
	 */
	protected function needs_pre_authentication_support() {
		if ( ! method_exists( 'Two_Factor_Core', 'filter_pre_authenticated_session_information' ) ) {
			$this->markTestSkipped( 'Needs the two_factor_pre_authenticated_provider filter of Two Factor.' );
		}
	}

	/**
	 * Whether Two Factor keeps the auth cookies back until its prompt is answered.
	 *
	 * @return bool
	 */
	protected function has_two_factor_cookie_block() {
		global $wp_filter;

		return isset( $wp_filter['send_auth_cookies']->callbacks[ PHP_INT_MAX ]['__return_false'] );
	}

	/**
	 * Fills the login form with the key's answer to a new challenge.
	 *
	 * @param array                      $args          What the response says. See Virtual_Authenticator::get_assertion().
	 * @param Virtual_Authenticator|null $authenticator The key, if not the test user's.
	 */
	protected function post_passkey( array $args = array(), $authenticator = null ) {
		$options = Passkey_Login\get_request_options();

		$_POST[ Passkey_Login\CHALLENGE_FIELD ] = $options['challenge'];
		$_POST[ Passkey_Login\RESPONSE_FIELD ]  = wp_slash(
			( $authenticator ?? $this->authenticator )->get_assertion( explode( '.', $options['challenge'] )[0], $args )
		);
	}

	/**
	 * Authenticates the submitted login form as `wp_signon()` does, without logging anyone in.
	 *
	 * @return WP_User|WP_Error
	 */
	protected function authenticate() {
		$username = isset( $_POST['log'] ) ? wp_unslash( $_POST['log'] ) : ''; // phpcs:ignore WordPress.Security -- Test input.
		$password = $_POST['pwd'] ?? ''; // phpcs:ignore WordPress.Security -- Test input.

		do_action_ref_array( 'wp_authenticate', array( &$username, &$password ) );

		return wp_authenticate( $username, $password );
	}

	/**
	 * Gets the sessions of the test user.
	 *
	 * @return array
	 */
	protected function get_sessions() {
		return array_values( WP_Session_Tokens::get_instance( $this->user->ID )->get_all() );
	}

	/**
	 * The mode decides who is offered passkeys, and unknown modes turn them off.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\get_mode
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\is_offered
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\is_allowed_for_user
	 */
	public function test_modes() {
		foreach ( array( 'conditional', 'auto' ) as $mode ) {
			$this->mode = $mode;

			$this->assertSame( $mode, Passkey_Login\get_mode() );
			$this->assertTrue( Passkey_Login\is_offered() );
			$this->assertTrue( Passkey_Login\is_allowed_for_user( $this->user ) );
		}

		foreach ( array( 'off', 'everyone', true, null ) as $mode ) {
			$this->mode = $mode;

			$this->assertSame( 'off', Passkey_Login\get_mode() );
			$this->assertFalse( Passkey_Login\is_offered() );
			$this->assertFalse( Passkey_Login\is_allowed_for_user( $this->user ) );
		}
	}

	/**
	 * Passkey login is off until the filter turns it on.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\get_mode
	 */
	public function test_mode_is_off_by_default() {
		remove_filter( 'wporg_two_factor_passkey_login_mode', array( $this, 'get_mode' ) );

		$this->assertSame( 'off', Passkey_Login\get_mode() );
	}

	/**
	 * While it's tested, passkey login is for browsers that opted in and the listed users.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\is_offered
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\is_allowed_for_user
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\set_tester_cookie
	 */
	public function test_testers_mode() {
		$this->mode = 'testers';

		$this->assertFalse( Passkey_Login\is_offered() );
		$this->assertFalse( Passkey_Login\is_allowed_for_user( $this->user ) );

		Passkey_Login\set_tester_cookie();
		$this->assertFalse( Passkey_Login\is_offered(), 'The browser has to ask for it' );

		$_GET['passkey-tester'] = '1';
		Passkey_Login\set_tester_cookie();
		$this->assertTrue( Passkey_Login\is_offered() );

		$testers = static function () {
			return array( 'passkey_user' );
		};
		add_filter( 'wporg_two_factor_passkey_login_testers', $testers );
		$this->assertTrue( Passkey_Login\is_allowed_for_user( $this->user ) );
		remove_filter( 'wporg_two_factor_passkey_login_testers', $testers );

		$_GET['passkey-tester'] = '0';
		Passkey_Login\set_tester_cookie();
		$this->assertFalse( Passkey_Login\is_offered() );

		// The cookie is only for the test phase.
		$this->mode             = 'auto';
		$_GET['passkey-tester'] = '1';
		Passkey_Login\set_tester_cookie();
		$this->assertArrayNotHasKey( Passkey_Login\TESTER_COOKIE, $_COOKIE );
	}

	/**
	 * The options carry a new challenge each time, signed and with an expiry, and nothing about any user.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\get_request_options
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\sign_challenge
	 */
	public function test_request_options() {
		$options = Passkey_Login\get_request_options();

		$this->assertSame( array( 'challenge', 'rpId', 'lifetime' ), array_keys( $options ) );
		$this->assertSame( WP_TESTS_DOMAIN, $options['rpId'] );
		$this->assertSame( Passkey_Login\LIFETIME, $options['lifetime'] );

		list( $challenge, $expires, $signature ) = explode( '.', $options['challenge'] );

		$this->assertGreaterThanOrEqual( 32, strlen( $challenge ) );
		$this->assertEqualsWithDelta( time() + Passkey_Login\LIFETIME, (int) $expires, 5 );
		$this->assertSame( Passkey_Login\sign_challenge( $challenge, (int) $expires ), $signature );
		$this->assertNotSame( Passkey_Login\sign_challenge( $challenge, $expires + 1 ), $signature );

		$this->assertNotSame( $options['challenge'], Passkey_Login\get_request_options()['challenge'] );
	}

	/**
	 * A passkey that verified its user logs in by itself, as a two-factor login.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_passkey
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_verified_user
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\get_pre_authenticated_provider
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\after_two_factor_authentication
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\verify_response
	 */
	public function test_verified_passkey_logs_in() {
		$this->needs_pre_authentication_support();

		$logins = array();
		$record = static function ( $user, $factors ) use ( &$logins ) {
			$logins[] = array( $user->ID, $factors );
		};
		add_action( 'wporg_two_factor_passkey_login', $record, 10, 2 );

		$this->post_passkey();
		$user = wp_signon();

		remove_action( 'wporg_two_factor_passkey_login', $record );

		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( $this->user->ID, $user->ID );
		$this->assertFalse( $this->has_two_factor_cookie_block() );

		$sessions = $this->get_sessions();
		$this->assertCount( 1, $sessions );
		$this->assertSame( 'TwoFactor_Provider_WebAuthn', $sessions[0]['two-factor-provider'] );
		$this->assertEqualsWithDelta( time(), $sessions[0]['two-factor-login'], 5 );

		$this->assertSame( array( array( $this->user->ID, 'verification' ) ), $logins );
		$this->assertSame( '1', $this->get_cookie( Passkey_Login\HINT_COOKIE ), 'The browser is known to have a passkey' );
		$this->assertSame( 0, Passkey_Login\state()['user_id'], 'The request is done with the passkey' );
	}

	/**
	 * A passkey that verified its user authenticates that user, whatever the form's other fields say.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_passkey
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_verified_user
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\get_pre_authenticated_provider
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\verify_response
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\has_enabled_keys
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\get_posted_field
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\state
	 */
	public function test_verified_passkey_authenticates_its_user() {
		global $wpdb;

		$other_user   = self::factory()->user->create_and_get( array( 'user_pass' => 'another password' ) );
		$_POST['log'] = $other_user->user_login;
		$_POST['pwd'] = 'another password';

		$this->post_passkey();
		$user = $this->authenticate();

		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( $this->user->ID, $user->ID );

		$state = Passkey_Login\state();
		$this->assertSame( $this->user->ID, $state['user_id'] );
		$this->assertSame( 'verification', $state['factors'] );

		$this->assertSame( 'TwoFactor_Provider_WebAuthn', apply_filters( 'two_factor_pre_authenticated_provider', null, $user ) );
		$this->assertNull( apply_filters( 'two_factor_pre_authenticated_provider', null, $other_user ), 'Only for the user of the key' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The WebAuthn plugin's own table.
		$last_used = $wpdb->get_var( $wpdb->prepare( "SELECT last_used FROM {$wpdb->webauthn_credentials} WHERE credential_id = %s", $this->authenticator->credential_id ) );
		$this->assertEqualsWithDelta( time(), (int) $last_used, 5 );
	}

	/**
	 * The username is filled in before the `authenticate` filters run, so that the WordPress.org checks for
	 * blocked accounts see it.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_passkey
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_verified_user
	 */
	public function test_blocked_account_cannot_log_in() {
		$seen  = null;
		$block = static function ( $user, $username ) use ( &$seen ) {
			$seen = $username;

			return $user;
		};
		$deny  = static function ( $user, $username ) {
			return 'passkey_user' === $username ? new WP_Error( 'blocked', 'This account is blocked.' ) : $user;
		};
		add_filter( 'authenticate', $block, 5, 2 );
		add_filter( 'authenticate', $deny, 100, 2 );

		$this->post_passkey();
		$user = $this->authenticate();

		remove_filter( 'authenticate', $block, 5 );
		remove_filter( 'authenticate', $deny, 100 );

		$this->assertSame( 'passkey_user', $seen, 'Checks that run before the passkey is accepted know whose login it is' );
		$this->assertWPError( $user );
		$this->assertSame( 'blocked', $user->get_error_code() );
	}

	/**
	 * A login that an earlier check turned down is not rescued by the passkey, also when that check left the
	 * other callbacks in place.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_verified_user
	 */
	public function test_earlier_refusal_is_kept() {
		$deny = static function ( $user, $username ) {
			return 'passkey_user' === $username ? new WP_Error( 'blocked', 'This account is blocked.' ) : $user;
		};
		add_filter( 'authenticate', $deny, 5, 2 );

		$this->post_passkey();
		$user = $this->authenticate();

		remove_filter( 'authenticate', $deny, 5 );

		$this->assertWPError( $user );
		$this->assertSame( 'blocked', $user->get_error_code() );
		$this->assertNull( apply_filters( 'two_factor_pre_authenticated_provider', null, $this->user ) );
	}

	/**
	 * Plugins can refuse a login through core's `wp_authenticate_user` filter.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_verified_user
	 */
	public function test_wp_authenticate_user_filter_applies() {
		$refuse = static function ( $user ) {
			return new WP_Error( 'refused', 'Not today, ' . $user->user_login );
		};
		add_filter( 'wp_authenticate_user', $refuse );

		$this->post_passkey();
		$user = $this->authenticate();

		remove_filter( 'wp_authenticate_user', $refuse );

		$this->assertWPError( $user );
		$this->assertSame( 'refused', $user->get_error_code() );
	}

	/**
	 * A key that didn't verify its user doesn't log in. It leads to the password step.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_passkey
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_verified_user
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\create_password_token
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\get_password_token
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\get_password_token_key
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\get_password_required_error
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\filter_shake_error_codes
	 */
	public function test_unverified_key_asks_for_the_password() {
		$failed = new MockAction();
		add_action( 'wp_login_failed', array( $failed, 'action' ) );

		$this->assertContains( 'empty_password', apply_filters( 'shake_error_codes', array( 'empty_password', 'incorrect_password' ) ) );

		$this->post_passkey( array( 'user_verified' => false ) );
		$result = $this->authenticate();

		remove_action( 'wp_login_failed', array( $failed, 'action' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'empty_password', $result->get_error_code() );
		$this->assertSame( 'message', $result->get_error_data(), 'The login form shows it as a message, not an error' );
		$this->assertSame( 0, $failed->get_call_count(), 'It is not a failed login' );

		$state = Passkey_Login\state();
		$this->assertSame( '', $state['factors'] );
		$this->assertSame( 0, $state['user_id'] );
		$this->assertNotEmpty( $state['password_token'] );

		$token = Passkey_Login\get_password_token( $state['password_token'] );
		$this->assertSame( $this->user->ID, $token['user_id'] );
		$this->assertEqualsWithDelta( time() + Passkey_Login\LIFETIME, $token['expires'], 5 );

		$this->assertNull( apply_filters( 'two_factor_pre_authenticated_provider', null, $this->user ) );
		$this->assertSame( array( 'incorrect_password' ), array_values( apply_filters( 'shake_error_codes', array( 'empty_password', 'incorrect_password' ) ) ) );
		$this->assertCount( 0, $this->get_sessions() );
	}

	/**
	 * Presents the key without verification, and returns the token of the password step that follows.
	 *
	 * @return string
	 */
	protected function start_password_step() {
		$this->post_passkey( array( 'user_verified' => false ) );
		$this->authenticate();

		$token = Passkey_Login\state()['password_token'];
		$_POST = array( Passkey_Login\PASSWORD_TOKEN_FIELD => $token );

		return $token;
	}

	/**
	 * The password completes the login that a key without verification started.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_passkey
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_password_step
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\get_pre_authenticated_provider
	 */
	public function test_password_completes_the_login() {
		$token = $this->start_password_step();

		$_POST['pwd'] = self::PASSWORD;
		$user         = $this->authenticate();

		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( $this->user->ID, $user->ID );

		$state = Passkey_Login\state();
		$this->assertSame( 'password', $state['factors'] );
		$this->assertSame( '', $state['pending_token'] );
		$this->assertSame( 'TwoFactor_Provider_WebAuthn', apply_filters( 'two_factor_pre_authenticated_provider', null, $user ) );

		$this->assertFalse( Passkey_Login\get_password_token( $token ), 'The token is good for one login' );

		// Using the token again leads nowhere.
		$_POST  = array(
			Passkey_Login\PASSWORD_TOKEN_FIELD => $token,
			'pwd'                              => self::PASSWORD,
		);
		$result = $this->authenticate();

		$this->assertWPError( $result );
		$this->assertSame( 'wporg_passkey_expired', $result->get_error_code() );
		$this->assertNull( apply_filters( 'two_factor_pre_authenticated_provider', null, $this->user ) );
	}

	/**
	 * The password step ends in a two-factor login, too.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_password_step
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\after_two_factor_authentication
	 */
	public function test_password_step_logs_in() {
		$this->needs_pre_authentication_support();

		$logins = array();
		$record = static function ( $user, $factors ) use ( &$logins ) {
			$logins[] = array( $user->ID, $factors );
		};
		add_action( 'wporg_two_factor_passkey_login', $record, 10, 2 );

		$this->start_password_step();

		$_POST['pwd'] = wp_slash( self::PASSWORD );
		$user         = wp_signon();

		remove_action( 'wporg_two_factor_passkey_login', $record );

		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( $this->user->ID, $user->ID );

		$sessions = $this->get_sessions();
		$this->assertCount( 1, $sessions );
		$this->assertSame( 'TwoFactor_Provider_WebAuthn', $sessions[0]['two-factor-provider'] );
		$this->assertSame( array( array( $this->user->ID, 'password' ) ), $logins );
		$this->assertSame( '1', $this->get_cookie( Passkey_Login\HINT_COOKIE ) );
	}

	/**
	 * A wrong password asks again without naming the account, and a few of them end the password step.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_passkey
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_password_step
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\claim_password_attempt
	 */
	public function test_wrong_passwords_end_the_password_step() {
		$token = $this->start_password_step();

		for ( $attempt = 1; $attempt < Passkey_Login\PASSWORD_ATTEMPTS; $attempt++ ) {
			$_POST['pwd'] = 'wrong password';
			$result       = $this->authenticate();

			$this->assertWPError( $result );
			$this->assertSame( 'incorrect_password', $result->get_error_code() );
			$this->assertStringNotContainsString( 'passkey_user', $result->get_error_message(), 'The key must not reveal whose it is' );
			$this->assertSame( $token, Passkey_Login\state()['password_token'], 'The form asks for the password again' );
			$this->assertSame( $attempt, Passkey_Login\state()['attempt'] );
			$this->assertNull( apply_filters( 'two_factor_pre_authenticated_provider', null, $this->user ) );
		}

		// A form without a password asks again, and doesn't count.
		$_POST['pwd'] = '';
		$result       = $this->authenticate();

		$this->assertSame( 'empty_password', $result->get_error_code() );
		$this->assertSame( $token, Passkey_Login\state()['password_token'] );
		$this->assertSame( 0, Passkey_Login\state()['attempt'] );

		$_POST['pwd'] = 'wrong password';
		$result       = $this->authenticate();

		$this->assertSame( Passkey_Login\PASSWORD_ATTEMPTS, Passkey_Login\state()['attempt'], 'The form without a password did not count' );
		$this->assertSame( 'incorrect_password', $result->get_error_code() );
		$this->assertStringNotContainsString( 'passkey_user', $result->get_error_message() );
		$this->assertSame( '', Passkey_Login\state()['password_token'], 'The form is the normal login form again' );
		$this->assertFalse( Passkey_Login\get_password_token( $token ) );

		// The right password comes too late.
		$_POST['pwd'] = self::PASSWORD;
		$result       = $this->authenticate();

		$this->assertWPError( $result );
		$this->assertSame( 'wporg_passkey_expired', $result->get_error_code() );
	}

	/**
	 * Passwords that are sent at the same time each take an attempt before they are looked at, so that they
	 * can't all be the first one. With and without a persistent object cache.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_passkey
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\claim_password_attempt
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\claim
	 *
	 * @dataProvider data_object_caches
	 *
	 * @param bool $persistent Whether the site has a persistent object cache.
	 */
	public function test_password_attempts_are_taken_before_the_password_is_checked( $persistent ) {
		$using = wp_using_ext_object_cache( $persistent );
		$token = $this->start_password_step();

		// Other requests are busy checking their passwords: none of them has failed yet.
		for ( $attempt = 1; $attempt < Passkey_Login\PASSWORD_ATTEMPTS; $attempt++ ) {
			$this->assertSame( $attempt, Passkey_Login\claim_password_attempt( $token, time() + 60 ) );
		}

		// This one gets the last attempt, and ends the password step.
		$_POST['pwd'] = 'wrong password';
		$result       = $this->authenticate();

		$this->assertSame( Passkey_Login\PASSWORD_ATTEMPTS, Passkey_Login\state()['attempt'] );
		$this->assertSame( 'incorrect_password', $result->get_error_code() );
		$this->assertSame( '', Passkey_Login\state()['password_token'] );
		$this->assertFalse( Passkey_Login\get_password_token( $token ) );

		// With all attempts taken, the password isn't looked at, not even the right one.
		$token = $this->start_password_step();

		for ( $attempt = 1; $attempt <= Passkey_Login\PASSWORD_ATTEMPTS; $attempt++ ) {
			$this->assertSame( $attempt, Passkey_Login\claim_password_attempt( $token, time() + 60 ) );
		}
		$this->assertSame( 0, Passkey_Login\claim_password_attempt( $token, time() + 60 ) );

		$_POST['pwd'] = self::PASSWORD;
		$result       = $this->authenticate();

		wp_using_ext_object_cache( $using );

		$this->assertWPError( $result );
		$this->assertSame( 'wporg_passkey_expired', $result->get_error_code() );
		$this->assertFalse( Passkey_Login\get_password_token( $token ) );
		$this->assertNull( apply_filters( 'two_factor_pre_authenticated_provider', null, $this->user ) );
	}

	/**
	 * Sites with and without a persistent object cache.
	 *
	 * @return array[]
	 */
	public function data_object_caches() {
		return array(
			'persistent object cache'    => array( true ),
			'no persistent object cache' => array( false ),
		);
	}

	/**
	 * The password step only lasts while its token does, and while the user's keys are enabled.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_passkey
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_password_step
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\get_password_token
	 */
	public function test_password_step_needs_a_valid_token() {
		$_POST = array(
			Passkey_Login\PASSWORD_TOKEN_FIELD => 'made-up',
			'log'                              => 'passkey_user',
			'pwd'                              => self::PASSWORD,
		);

		$result = $this->authenticate();
		$this->assertSame( 'wporg_passkey_expired', $result->get_error_code(), 'A made-up token logs nobody in, whatever else the form holds' );
		$this->assertFalse( Passkey_Login\get_password_token( array( 'not a string' ) ) );

		// An expired token.
		$token = $this->start_password_step();
		$key   = Passkey_Login\get_password_token_key( $token );
		$data  = get_site_transient( $key );

		$data['expires'] = time() - 1;
		set_site_transient( $key, $data, MINUTE_IN_SECONDS );

		$_POST['pwd'] = self::PASSWORD;
		$this->assertSame( 'wporg_passkey_expired', $this->authenticate()->get_error_code() );

		// The keys were turned off after the key was presented.
		$token = $this->start_password_step();
		Two_Factor_Core::disable_provider_for_user( $this->user->ID, 'TwoFactor_Provider_WebAuthn' );

		$_POST['pwd'] = self::PASSWORD;
		$this->assertSame( 'wporg_passkey_expired', $this->authenticate()->get_error_code() );
		$this->assertFalse( Passkey_Login\get_password_token( $token ) );

		// A token that runs out while the password is checked.
		$error = new WP_Error( 'incorrect_password' );
		Passkey_Login\state( array( 'pending_token' => 'ran-out' ) );

		$this->assertSame( $error, Passkey_Login\authenticate_password_step( $error ) );
		$this->assertSame( '', Passkey_Login\state()['password_token'], 'The form does not ask again' );
	}

	/**
	 * The password step is for the user of the key: someone else's login doesn't complete it.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_password_step
	 */
	public function test_password_step_is_for_the_user_of_the_key() {
		$token      = $this->start_password_step();
		$other_user = self::factory()->user->create_and_get();
		$swap       = static function () use ( $other_user ) {
			return $other_user;
		};
		add_filter( 'authenticate', $swap, 20 );

		$_POST['pwd'] = self::PASSWORD;
		$user         = $this->authenticate();

		remove_filter( 'authenticate', $swap, 20 );

		$this->assertSame( $other_user->ID, $user->ID );
		$this->assertSame( '', Passkey_Login\state()['factors'] );
		$this->assertNull( apply_filters( 'two_factor_pre_authenticated_provider', null, $user ) );
		$this->assertNull( apply_filters( 'two_factor_pre_authenticated_provider', null, $this->user ) );
		$this->assertFalse( Passkey_Login\get_password_token( $token ) );
	}

	/**
	 * Responses that must not log anyone in.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\verify_response
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\is_same_origin
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_passkey
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_verified_user
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\get_failure_error
	 *
	 * @dataProvider data_rejected_responses
	 *
	 * @param string   $expected The reason, which the visitor isn't told.
	 * @param callable $prepare  Changes the request. Receives the test case.
	 */
	public function test_rejected_responses( $expected, $prepare ) {
		$reasons = array();
		$record  = static function ( $error ) use ( &$reasons ) {
			$reasons[] = $error->get_error_code();
		};
		add_action( 'wporg_two_factor_passkey_login_failed', $record );

		$this->post_passkey();
		$prepare( $this );
		$result = $this->authenticate();

		remove_action( 'wporg_two_factor_passkey_login_failed', $record );

		$this->assertWPError( $result );
		$this->assertSame( 'wporg_passkey_failed', $result->get_error_code(), 'Every reason looks the same' );
		$this->assertSame( array( $expected ), $reasons );
		$this->assertSame( '', Passkey_Login\state()['factors'] );
		$this->assertNull( apply_filters( 'two_factor_pre_authenticated_provider', null, $this->user ) );
		$this->assertArrayNotHasKey( Passkey_Login\HINT_COOKIE, $_COOKIE );
	}

	/**
	 * Requests with a passkey response that is no good.
	 *
	 * @return array[]
	 */
	public function data_rejected_responses() {
		$repost = static function ( $test, $args, $authenticator = null ) {
			$challenge = explode( '.', $_POST[ Passkey_Login\CHALLENGE_FIELD ] )[0]; // phpcs:ignore WordPress.Security -- Test input.

			$_POST[ Passkey_Login\RESPONSE_FIELD ] = wp_slash( ( $authenticator ?? $test->authenticator )->get_assertion( $challenge, $args ) );
		};

		return array(
			'no challenge'                 => array(
				'bad_request',
				static function () {
					unset( $_POST[ Passkey_Login\CHALLENGE_FIELD ] );
				},
			),
			'a challenge we did not sign'  => array(
				'bad_request',
				static function () {
					$_POST[ Passkey_Login\CHALLENGE_FIELD ] = substr( $_POST[ Passkey_Login\CHALLENGE_FIELD ], 0, -8 ) . 'deadbeef'; // phpcs:ignore WordPress.Security -- Test input.
				},
			),
			'a changed expiry'             => array(
				'bad_request',
				static function () {
					$parts = explode( '.', $_POST[ Passkey_Login\CHALLENGE_FIELD ] ); // phpcs:ignore WordPress.Security -- Test input.

					$parts[1]                               = (int) $parts[1] + HOUR_IN_SECONDS;
					$_POST[ Passkey_Login\CHALLENGE_FIELD ] = implode( '.', $parts );
				},
			),
			'an expired challenge'         => array(
				'expired',
				static function ( $test ) use ( $repost ) {
					$challenge = Virtual_Authenticator::base64url_encode( random_bytes( 32 ) );
					$expires   = time() - 1;

					$_POST[ Passkey_Login\CHALLENGE_FIELD ] = $challenge . '.' . $expires . '.' . Passkey_Login\sign_challenge( $challenge, $expires );
					$repost( $test, array() );
				},
			),
			'a challenge used before'      => array(
				'replayed',
				static function ( $test ) {
					$test->assertInstanceOf( WP_User::class, $test->authenticate() );
				},
			),
			'a form from another site'     => array(
				'wrong_origin',
				static function () {
					$_SERVER['HTTP_ORIGIN'] = 'https://profiles.' . WP_TESTS_DOMAIN;
				},
			),
			'no origin header'             => array(
				'wrong_origin',
				static function () {
					unset( $_SERVER['HTTP_ORIGIN'] );
				},
			),
			'a page that hides its origin' => array(
				'wrong_origin',
				static function () {
					$_SERVER['HTTP_ORIGIN'] = 'null';
				},
			),
			'a response that is not JSON'  => array(
				'invalid_response',
				static function () {
					$_POST[ Passkey_Login\RESPONSE_FIELD ] = '{"id":';
				},
			),
			'a response without a key'     => array(
				'bad_request',
				static function () {
					$_POST[ Passkey_Login\RESPONSE_FIELD ] = '"public-key"';
				},
			),
			'a passkey asked elsewhere'    => array(
				'invalid_response',
				static function ( $test ) use ( $repost ) {
					$repost( $test, array( 'origin' => 'https://example.com' ) );
				},
			),
			'another relying party'        => array(
				'invalid_response',
				static function ( $test ) use ( $repost ) {
					$repost( $test, array( 'rp_id' => 'example.com' ) );
				},
			),
			'a forged signature'           => array(
				'invalid_response',
				static function ( $test ) use ( $repost ) {
					$repost( $test, array( 'signed_data' => 'something else' ) );
				},
			),
			'a cloned key'                 => array(
				'invalid_response',
				static function ( $test ) use ( $repost ) {
					global $wpdb;

					// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The WebAuthn plugin's own table.
					$wpdb->update( $wpdb->webauthn_credentials, array( 'counter' => 10 ), array( 'credential_id' => $test->authenticator->credential_id ) );
					$repost( $test, array( 'counter' => 10 ) );
				},
			),
			'a key we do not know'         => array(
				'unknown_credential',
				static function ( $test ) use ( $repost ) {
					$repost( $test, array(), new Virtual_Authenticator() );
				},
			),
			'a key of a deleted user'      => array(
				'unknown_user',
				static function ( $test ) {
					wpmu_delete_user( $test->user->ID );
				},
			),
			'keys that were turned off'    => array(
				'keys_disabled',
				static function ( $test ) {
					Two_Factor_Core::disable_provider_for_user( $test->user->ID, 'TwoFactor_Provider_WebAuthn' );
				},
			),
			'someone who is not a tester'  => array(
				'not_allowed',
				static function ( $test ) {
					$test->mode = 'testers';
				},
			),
		);
	}

	/**
	 * A key that the server doesn't know is reported to the login page, so that the browser can forget it.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_passkey
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\verify_response
	 */
	public function test_unknown_key_is_reported_to_the_page() {
		$stranger = new Virtual_Authenticator();

		$this->post_passkey( array(), $stranger );
		$this->authenticate();

		$this->assertSame( $stranger->credential_id, Passkey_Login\state()['unknown_credential'] );
	}

	/**
	 * Passkey responses are only read from the login form, and only while passkey login is on.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_passkey
	 *
	 * @dataProvider data_ignored_requests
	 *
	 * @param callable $prepare Changes the request. Receives the test case.
	 */
	public function test_ignored_requests( $prepare ) {
		$this->post_passkey();
		$prepare( $this );
		$result = $this->authenticate();

		$this->assertWPError( $result );
		$this->assertSame( 'empty_username', $result->get_error_code(), 'The request is a login form without a username' );
		$this->assertSame( 0, Passkey_Login\state()['user_id'] );
	}

	/**
	 * Requests whose passkey response isn't looked at.
	 *
	 * @return array[]
	 */
	public function data_ignored_requests() {
		return array(
			'passkey login is off'   => array(
				static function ( $test ) {
					$test->mode = 'off';
				},
			),
			'not a submitted form'   => array(
				static function () {
					$_SERVER['REQUEST_METHOD'] = 'GET';
				},
			),
			'not the login endpoint' => array(
				static function () {
					unset( $GLOBALS['wp_actions']['login_init'] );
				},
			),
			'an array for a field'   => array(
				static function () {
					$_POST[ Passkey_Login\RESPONSE_FIELD ] = array( 'not', 'a', 'response' );
				},
			),
		);
	}

	/**
	 * A login with a username and a password is what it always was.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_passkey
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_verified_user
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_password_step
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\get_pre_authenticated_provider
	 */
	public function test_password_login_is_unchanged() {
		// What an earlier login attempt of the same request left behind is forgotten.
		Passkey_Login\state(
			array(
				'user_id' => $this->user->ID,
				'factors' => 'verification',
			)
		);

		$_POST['log'] = 'passkey_user';
		$_POST['pwd'] = self::PASSWORD;
		$user         = $this->authenticate();

		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( $this->user->ID, $user->ID );
		$this->assertSame( 0, Passkey_Login\state()['user_id'] );
		$this->assertNull( apply_filters( 'two_factor_pre_authenticated_provider', null, $user ) );
		$this->assertTrue( $this->has_two_factor_cookie_block(), 'Two Factor asks for the second factor' );

		$_POST['pwd'] = 'wrong password';
		$result       = $this->authenticate();

		$this->assertSame( 'incorrect_password', $result->get_error_code() );
		$this->assertStringContainsString( 'passkey_user', $result->get_error_message(), 'Core’s own message' );
	}

	/**
	 * A verified passkey doesn't authenticate anyone when something else changed whose login it is.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\authenticate_verified_user
	 */
	public function test_verified_passkey_needs_its_username() {
		Passkey_Login\state(
			array(
				'user_id' => $this->user->ID,
				'factors' => 'verification',
			)
		);

		$this->assertNull( Passkey_Login\authenticate_verified_user( null, 'someone_else' ) );
		$this->assertSame( $this->user->ID, Passkey_Login\authenticate_verified_user( null, 'passkey_user' )->ID );

		wpmu_delete_user( $this->user->ID );
		$this->assertNull( Passkey_Login\authenticate_verified_user( null, 'passkey_user' ) );
	}

	/**
	 * A challenge can be answered once, with and without a persistent object cache.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\claim_challenge
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\claim
	 */
	public function test_challenge_is_claimed_once() {
		$this->assertTrue( Passkey_Login\claim_challenge( 'challenge-one', time() + 60 ) );
		$this->assertFalse( Passkey_Login\claim_challenge( 'challenge-one', time() + 60 ) );
		$this->assertTrue( Passkey_Login\claim_challenge( 'challenge-two', time() + 60 ) );

		$using = wp_using_ext_object_cache( true );

		$this->assertTrue( Passkey_Login\claim_challenge( 'challenge-three', time() + 60 ) );
		$this->assertFalse( Passkey_Login\claim_challenge( 'challenge-three', time() + 60 ) );

		wp_using_ext_object_cache( $using );
	}

	/**
	 * A normal two-factor login tells whether the browser has a passkey: only passkeys name their user.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\after_two_factor_authentication
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\set_cookie
	 */
	public function test_two_factor_login_with_a_passkey_sets_the_hint() {
		$webauthn = Two_Factor_Core::get_providers()['TwoFactor_Provider_WebAuthn'];
		$totp     = Two_Factor_Core::get_providers()['Two_Factor_Totp'];

		$_POST['webauthn_response'] = wp_slash( $this->authenticator->get_assertion( 'challenge', array( 'user_handle' => false ) ) );
		do_action( 'two_factor_user_authenticated', $this->user, $webauthn );
		$this->assertArrayNotHasKey( Passkey_Login\HINT_COOKIE, $_COOKIE, 'A key that needs a username' );

		$_POST['webauthn_response'] = wp_slash( $this->authenticator->get_assertion( 'challenge' ) );
		do_action( 'two_factor_user_authenticated', $this->user, $totp );
		do_action( 'two_factor_user_authenticated', $this->user, null );
		$this->assertArrayNotHasKey( Passkey_Login\HINT_COOKIE, $_COOKIE, 'Another method' );

		do_action( 'two_factor_user_revalidated', $this->user, $webauthn );
		$this->assertSame( '1', $this->get_cookie( Passkey_Login\HINT_COOKIE ) );
	}

	/**
	 * Registering a passkey sets the hint, and deleting the last key removes it.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\after_key_registered
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\after_key_deleted
	 * @covers \WordPressdotorg\Two_Factor\after_provider_setup
	 * @covers \WordPressdotorg\Two_Factor\after_provider_deactivated
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\set_cookie
	 */
	public function test_registering_and_deleting_keys_changes_the_hint() {
		global $wpdb;

		$passkey  = wp_slash( wp_json_encode( array( 'clientExtensionResults' => array( 'credProps' => array( 'rk' => true ) ) ) ) );
		$webauthn = Two_Factor_Core::get_providers()['TwoFactor_Provider_WebAuthn'];
		$totp     = Two_Factor_Core::get_providers()['Two_Factor_Totp'];

		wp_set_current_user( $this->user->ID );

		$_POST['credential'] = wp_slash( wp_json_encode( array( 'clientExtensionResults' => array( 'credProps' => array( 'rk' => false ) ) ) ) );
		after_provider_setup( $this->user->ID, $webauthn );
		$this->assertArrayNotHasKey( Passkey_Login\HINT_COOKIE, $_COOKIE, 'A key that needs a username' );

		$_POST['credential'] = 'not JSON';
		after_provider_setup( $this->user->ID, $webauthn );
		$this->assertArrayNotHasKey( Passkey_Login\HINT_COOKIE, $_COOKIE );

		$_POST['credential'] = $passkey;
		after_provider_setup( self::factory()->user->create(), $webauthn );
		$this->assertArrayNotHasKey( Passkey_Login\HINT_COOKIE, $_COOKIE, 'A key for someone else' );

		after_provider_setup( $this->user->ID, $totp );
		$this->assertArrayNotHasKey( Passkey_Login\HINT_COOKIE, $_COOKIE, 'Another provider' );

		after_provider_setup( $this->user->ID, $webauthn );
		$this->assertSame( '1', $this->get_cookie( Passkey_Login\HINT_COOKIE ) );

		// Someone else's keys, or keys that are left, don't change what this browser has.
		after_provider_deactivated( self::factory()->user->create(), $webauthn );
		after_provider_deactivated( $this->user->ID, $webauthn );
		after_provider_deactivated( 0, $webauthn );
		$this->assertSame( '1', $this->get_cookie( Passkey_Login\HINT_COOKIE ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The WebAuthn plugin's own table.
		$wpdb->delete( $wpdb->webauthn_credentials, array( 'credential_id' => $this->authenticator->credential_id ) );

		// Neither does another provider that is turned off.
		after_provider_deactivated( $this->user->ID, $totp );
		after_provider_deactivated( $this->user->ID );
		$this->assertSame( '1', $this->get_cookie( Passkey_Login\HINT_COOKIE ) );

		after_provider_deactivated( $this->user->ID, $webauthn );
		$this->assertArrayNotHasKey( Passkey_Login\HINT_COOKIE, $_COOKIE );
	}

	/**
	 * The prompt stays closed on the login page that follows a logout.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\after_logout
	 */
	public function test_logout_sets_the_skip_cookie() {
		do_action( 'wp_logout', $this->user->ID );

		$this->assertSame( '1', $this->get_cookie( Passkey_Login\SKIP_COOKIE ) );
	}

	/**
	 * The prompt opens by itself for a browser with a passkey, on a fresh visit, in the last rollout stage.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\should_prompt_on_load
	 */
	public function test_should_prompt_on_load() {
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$this->assertFalse( Passkey_Login\should_prompt_on_load(), 'No sign of a passkey in this browser' );

		$_COOKIE[ Passkey_Login\HINT_COOKIE ] = '1';
		$this->assertTrue( Passkey_Login\should_prompt_on_load() );

		$this->mode = 'conditional';
		$this->assertFalse( Passkey_Login\should_prompt_on_load(), 'Not rolled out that far' );
		$this->mode = 'auto';

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertFalse( Passkey_Login\should_prompt_on_load(), 'After a failed login' );
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$_COOKIE[ Passkey_Login\SKIP_COOKIE ] = '1';
		$this->assertFalse( Passkey_Login\should_prompt_on_load(), 'Right after logging out' );
		unset( $_COOKIE[ Passkey_Login\SKIP_COOKIE ] );

		$_GET['loggedout'] = 'true';
		$this->assertFalse( Passkey_Login\should_prompt_on_load(), 'On the logged-out page' );
		unset( $_GET['loggedout'] );

		$_REQUEST['interim-login'] = '1';
		$this->assertFalse( Passkey_Login\should_prompt_on_load(), 'In the session-expired dialog' );
		unset( $_REQUEST['interim-login'] );

		$this->assertTrue( Passkey_Login\should_prompt_on_load() );
	}

	/**
	 * Renders the passkey parts of the login form.
	 *
	 * @return array {
	 *     @type string $html     What is printed into the form.
	 *     @type array  $settings What the script is given.
	 * }
	 */
	protected function render_login_form() {
		wp_dequeue_script( 'wporg-passkey-login' );
		wp_deregister_script( 'wporg-passkey-login' );

		$html = get_echo( 'do_action', array( 'login_form' ) );
		$data = wp_scripts()->get_inline_script_data( 'wporg-passkey-login', 'before' );

		return array(
			'html'     => $html,
			'settings' => preg_match( '/^window\.wporgPasskeyLogin = (\{.*\});$/m', $data, $matches ) ? json_decode( $matches[1], true ) : array(),
		);
	}

	/**
	 * The login form carries the fields for a passkey, and its script gets a challenge.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\render_login_form_fields
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\render_login_button
	 */
	public function test_login_form() {
		$_SERVER['REQUEST_METHOD']            = 'GET';
		$_COOKIE[ Passkey_Login\HINT_COOKIE ] = '1';

		$form = $this->render_login_form();

		$this->assertStringContainsString( 'name="wporg_passkey_response"', $form['html'] );
		$this->assertStringContainsString( 'name="wporg_passkey_challenge"', $form['html'] );
		$this->assertStringNotContainsString( 'wporg_passkey_password_token', $form['html'] );
		$this->assertStringContainsString( '<p class="wporg-passkey-login" hidden>', $form['html'], 'Core’s login page has no place below the form' );
		$this->assertTrue( wp_script_is( 'wporg-passkey-login', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'wporg-passkey-login', 'enqueued' ) );

		$settings = $form['settings'];
		$this->assertCount( 3, explode( '.', $settings['options']['challenge'] ) );
		$this->assertSame( WP_TESTS_DOMAIN, $settings['options']['rpId'] );
		$this->assertTrue( $settings['promptOnLoad'] );
		$this->assertFalse( $settings['passwordStep'] );
		$this->assertSame( '', $settings['unknownCredential'] );
		$this->assertSame( 'wporg_passkey_response', $settings['responseField'] );
		$this->assertSame( 'wporg_passkey_challenge', $settings['challengeField'] );
		$this->assertSame( 'wporg_passkey', $settings['hintCookie'] );
		$this->assertStringContainsString( '/wporg-two-factor/1.0/passkey-login-options', $settings['optionsUrl'] );

		// The button is printed once.
		$this->assertSame( '', get_echo( 'do_action', array( 'wporg_login_after_form' ) ) );
	}

	/**
	 * The login theme has a place for the button below its form.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\render_login_form_fields
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\render_login_button
	 */
	public function test_login_form_of_the_theme() {
		unset( $GLOBALS['wp_actions']['login_init'] );

		$form = $this->render_login_form();

		$this->assertStringContainsString( 'name="wporg_passkey_response"', $form['html'] );
		$this->assertStringNotContainsString( '<button', $form['html'] );

		$button = get_echo( 'do_action', array( 'wporg_login_after_form' ) );

		$this->assertStringContainsString( '<button type="button"', $button );
		$this->assertStringContainsString( 'Log in with a passkey', $button );
	}

	/**
	 * The login form stays as it is when the WebAuthn plugin can't make a challenge.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\render_login_form_fields
	 */
	public function test_login_form_when_passkeys_cannot_work() {
		$break = static function () {
			return 'not an origin';
		};

		add_filter( 'webauthn_app_id', $break );
		$form = $this->render_login_form();
		remove_filter( 'webauthn_app_id', $break );

		$this->assertSame( '', $form['html'] );
		$this->assertFalse( wp_script_is( 'wporg-passkey-login', 'enqueued' ) );
	}

	/**
	 * After a key that didn't verify its user, the form carries the token and no button.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\render_login_form_fields
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\render_login_button
	 */
	public function test_login_form_of_the_password_step() {
		$this->post_passkey( array( 'user_verified' => false ) );
		$this->authenticate();

		$token = Passkey_Login\state()['password_token'];
		$form  = $this->render_login_form();

		$this->assertStringContainsString( 'name="wporg_passkey_password_token" value="' . $token . '"', $form['html'] );
		$this->assertStringNotContainsString( '<button', $form['html'] );
		$this->assertStringNotContainsString( 'passkey_user', $form['html'] . wp_json_encode( $form['settings'] ), 'The form does not say whose key it was' );
		$this->assertTrue( $form['settings']['passwordStep'] );
		$this->assertFalse( $form['settings']['promptOnLoad'] );
		$this->assertSame( '', get_echo( 'do_action', array( 'wporg_login_after_form' ) ) );
	}

	/**
	 * The page learns about a key that the server doesn't know.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\render_login_form_fields
	 */
	public function test_login_form_after_an_unknown_key() {
		$stranger = new Virtual_Authenticator();

		$this->post_passkey( array(), $stranger );
		$this->authenticate();

		$form = $this->render_login_form();

		$this->assertSame( $stranger->credential_id, $form['settings']['unknownCredential'] );
		$this->assertFalse( $form['settings']['promptOnLoad'] );
	}

	/**
	 * Nothing is printed while passkey login is off.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\render_login_form_fields
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\render_login_button
	 */
	public function test_login_form_without_passkey_login() {
		$this->mode = 'off';

		$form = $this->render_login_form();

		$this->assertSame( '', $form['html'] );
		$this->assertSame( array(), $form['settings'] );
		$this->assertFalse( wp_script_is( 'wporg-passkey-login', 'enqueued' ) );
		$this->assertSame( '', get_echo( 'do_action', array( 'wporg_login_after_form' ) ) );
	}

	/**
	 * A login page that was left open gets a new challenge from the REST API.
	 *
	 * @covers \WordPressdotorg\Two_Factor\Passkey_Login\register_rest_routes
	 */
	public function test_rest_route_issues_a_challenge() {
		global $wp_rest_server;

		// A new server, so that the route is registered while this test runs.
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.

		$request  = new WP_REST_Request( 'POST', '/wporg-two-factor/1.0/passkey-login-options' );
		$response = rest_get_server()->dispatch( $request );
		$options  = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( array( 'challenge', 'rpId', 'lifetime' ), array_keys( $options ) );

		// The challenge is one the login accepts.
		$_POST[ Passkey_Login\CHALLENGE_FIELD ] = $options['challenge'];
		$_POST[ Passkey_Login\RESPONSE_FIELD ]  = wp_slash( $this->authenticator->get_assertion( explode( '.', $options['challenge'] )[0] ) );

		$this->assertInstanceOf( WP_User::class, $this->authenticate() );

		$this->mode = 'off';
		$this->assertSame( 401, rest_get_server()->dispatch( $request )->get_status() );

		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The next test builds its own.
	}
}
