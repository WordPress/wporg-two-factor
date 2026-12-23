<?php
/**
 * Tests for logging in with a passkey.
 *
 * @package WordPressdotorg\Two_Factor
 */

declare( strict_types = 1 );

use WildWolf\WordPress\TwoFactorWebAuthn\{ Context_Store, Utils, WebAuthn_Credential_Store, WebAuthn_User };
use WildWolf\WordPress\TwoFactorWebAuthn\Vendor\MadWizard\WebAuthn\Crypto\Ec2Key;
use WildWolf\WordPress\TwoFactorWebAuthn\Vendor\MadWizard\WebAuthn\Format\{ ByteBuffer, CborEncoder, CborMap };
use WildWolf\WordPress\TwoFactorWebAuthn\Vendor\MadWizard\WebAuthn\Server\Authentication\AuthenticationOptions;
use function WordPressdotorg\Two_Factor\Passkey_Login\{ get_authentication_context, get_request_options, is_trusted, sign_challenge, trust };
use const WordPressdotorg\Two_Factor\Passkey_Login\TRUSTED_META_KEY;

defined( 'WPINC' ) || die();

/**
 * Logs in through wp_signon() with answers that are signed like an authenticator does it.
 */
class Test_Passkey_Login extends WP_UnitTestCase {
	/**
	 * Authenticator data flag: the user touched the key.
	 *
	 * @var int
	 */
	private const TOUCHED = 0x01;

	/**
	 * Authenticator data flag: the key checked a fingerprint, a face or a PIN.
	 *
	 * @var int
	 */
	private const VERIFIED = 0x04;

	/**
	 * Authenticator data flag: the data of a new key is attached.
	 *
	 * @var int
	 */
	private const NEW_KEY = 0x40;

	/**
	 * The user who logs in.
	 *
	 * @var WP_User
	 */
	private WP_User $user;

	/**
	 * The user's passkey.
	 *
	 * @var array{ id: string, private: OpenSSLAsymmetricKey, public: Ec2Key }
	 */
	private array $passkey;

	/**
	 * What was added to the login form after the last login.
	 *
	 * @var string
	 */
	private string $form = '';

	/**
	 * Give a user a passkey that may log in on its own.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->user    = self::factory()->user->create_and_get( array( 'user_pass' => 'password' ) );
		$this->passkey = $this->add_passkey( $this->user );
		trust( $this->user->ID, self::encode( $this->passkey['id'] ) );
	}

	/**
	 * Reset the request.
	 */
	public function tear_down(): void {
		unset( $_POST['wporg_passkey'], $_POST['wporg_verified_passkey'], $_POST['log'], $_POST['webauthn_response'], $_POST['credential'], $_REQUEST['user_id'], $_REQUEST['handle'], $_SERVER['HTTP_ORIGIN'] );
		wp_dequeue_script( 'wporg-passkey-login' );

		parent::tear_down();
	}

	/**
	 * Encode binary data like browsers do.
	 *
	 * @param string $data Binary data.
	 * @return string
	 */
	private static function encode( string $data ): string {
		return ( new ByteBuffer( $data ) )->getBase64Url();
	}

	/**
	 * Create a passkey.
	 *
	 * @return array{ id: string, private: OpenSSLAsymmetricKey, public: Ec2Key }
	 */
	private function create_passkey(): array {
		$private = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_EC,
				'curve_name'       => 'prime256v1',
			)
		);
		$point   = openssl_pkey_get_details( $private )['ec'];

		return array(
			'id'      => random_bytes( 32 ),
			'private' => $private,
			'public'  => new Ec2Key(
				new ByteBuffer( str_pad( $point['x'], 32, "\0", STR_PAD_LEFT ) ),
				new ByteBuffer( str_pad( $point['y'], 32, "\0", STR_PAD_LEFT ) ),
				Ec2Key::CURVE_P256,
				-7
			),
		);
	}

	/**
	 * Add a passkey to a user's account, and turn the provider on.
	 *
	 * @param WP_User $user The user.
	 * @return array{ id: string, private: OpenSSLAsymmetricKey, public: Ec2Key }
	 */
	private function add_passkey( WP_User $user ): array {
		global $wpdb;

		$passkey = $this->create_passkey();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The WebAuthn plugin only saves keys that it registered.
		$wpdb->insert(
			$wpdb->webauthn_credentials,
			array(
				'user_handle'   => WebAuthn_User::get_for( $user )->getUserHandle()->toString(),
				'credential_id' => self::encode( $passkey['id'] ),
				'public_key'    => $passkey['public']->toString(),
				'counter'       => 0,
				'name'          => 'Test',
				'added'         => 1,
				'last_used'     => 1,
				'u2f'           => 0,
			)
		);

		Two_Factor_Core::enable_provider_for_user( $user->ID, 'TwoFactor_Provider_WebAuthn' );

		return $passkey;
	}

	/**
	 * Answer a challenge like a browser and an authenticator do it.
	 *
	 * @param array  $overrides What to do differently: `passkey`, `flags`, `origin`, `rp_id`, `user_handle` or `client_data`.
	 * @param string $challenge The encoded challenge. Defaults to a new one from the login form.
	 * @return string JSON.
	 */
	private function answer( array $overrides = array(), string $challenge = '' ): string {
		$context = get_authentication_context();
		$answer  = array_merge(
			array(
				'passkey'     => $this->passkey,
				'flags'       => self::TOUCHED | self::VERIFIED,
				'origin'      => $context->getOrigin()->toString(),
				'rp_id'       => $context->getRpId(),
				'user_handle' => WebAuthn_User::get_for( $this->user )->getUserHandle()->toString(),
				'client_data' => array(),
			),
			$overrides
		);

		$client_data = wp_json_encode(
			array_merge(
				array(
					'type'        => 'webauthn.get',
					'challenge'   => $challenge ? $challenge : get_request_options()['challenge'],
					'origin'      => $answer['origin'],
					'crossOrigin' => false,
				),
				$answer['client_data']
			),
			JSON_UNESCAPED_SLASHES
		);
		$auth_data   = hash( 'sha256', $answer['rp_id'], true ) . chr( $answer['flags'] ) . pack( 'N', 0 );

		openssl_sign( $auth_data . hash( 'sha256', $client_data, true ), $signature, $answer['passkey']['private'], OPENSSL_ALGO_SHA256 );

		return wp_json_encode(
			array(
				'type'                   => 'public-key',
				'id'                     => self::encode( $answer['passkey']['id'] ),
				'response'               => array_filter(
					array(
						'clientDataJSON'    => self::encode( $client_data ),
						'authenticatorData' => self::encode( $auth_data ),
						'signature'         => self::encode( $signature ),
						'userHandle'        => $answer['user_handle'],
					)
				),
				'clientExtensionResults' => array(),
			)
		);
	}

	/**
	 * Submit the login form.
	 *
	 * @param array $credentials The username and password, if they were entered.
	 * @return WP_User|WP_Error|null Null if the Two Factor plugin would show its prompt.
	 */
	private function submit_login_form( array $credentials = array() ) {
		$hooks = array_map( static fn( WP_Hook $hook ): WP_Hook => clone $hook, $GLOBALS['wp_filter'] );

		add_action(
			'wp_login',
			static function (): void {
				// The Two Factor plugin holds back the login cookies until its prompt was answered.
				if ( isset( $GLOBALS['wp_filter']['send_auth_cookies']->callbacks[ PHP_INT_MAX ] ) ) {
					throw new Exception( 'The prompt would end the request.' );
				}
			}
		);

		try {
			do_action( 'login_form_login' );
			$result = wp_signon( $credentials, true );
		} catch ( Exception $e ) {
			$result = null;
		}

		$this->form = get_echo( 'do_action', array( 'login_form' ) );

		// Every login is a request of its own, so what one hooks must not affect the next.
		$GLOBALS['wp_filter'] = $hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- See above.

		return $result;
	}

	/**
	 * Post an answer to wp-login.php.
	 *
	 * @param mixed       $answer The answer.
	 * @param string|null $origin The page the browser says the form was posted from. Defaults to the login page.
	 * @return WP_User|WP_Error|null
	 */
	private function log_in( $answer, ?string $origin = null ) {
		$_SERVER['HTTP_ORIGIN'] = $origin ?? get_authentication_context()->getOrigin()->toString();
		$_POST['wporg_passkey'] = wp_slash( $answer );

		$result = $this->submit_login_form();

		if ( null === $result ) {
			$this->skip_without_filter();
		}

		return $result;
	}

	/**
	 * Skip the test if the Two Factor plugin can't be told that a passkey was already used, and would show its prompt.
	 */
	private function skip_without_filter(): void {
		if ( ! method_exists( 'Two_Factor_Core', 'filter_pre_authenticated_session_information' ) ) {
			$this->markTestSkipped( 'Needs the two_factor_pre_authenticated_provider filter of the Two Factor plugin.' );
		}
	}

	/**
	 * Use a passkey that needs the password once, and get the token that the login form sends along with the password.
	 *
	 * @return string
	 */
	private function get_token(): string {
		delete_user_meta( $this->user->ID, TRUSTED_META_KEY );
		$this->assert_refused( 'empty_password', $this->log_in( $this->answer() ) );
		$this->assertSame( 1, preg_match( '/name="wporg_verified_passkey" value="(\w{32})"/', $this->form, $matches ) );

		return $matches[1];
	}

	/**
	 * Log in with a password, in place of someone who used a passkey before.
	 *
	 * @param WP_User $user     The user.
	 * @param string  $password The password.
	 * @param string  $token    The token from the login form.
	 * @return WP_User|WP_Error|null Null if the Two Factor plugin would show its prompt.
	 */
	private function log_in_with_password( WP_User $user, string $password, string $token ) {
		unset( $_POST['wporg_passkey'] );
		$_POST['wporg_verified_passkey'] = $token;

		return $this->submit_login_form(
			array(
				'user_login'    => $user->user_login,
				'user_password' => $password,
			)
		);
	}

	/**
	 * Check that nobody was logged in.
	 *
	 * @param string           $code   The expected error code.
	 * @param WP_User|WP_Error $result The result of the login.
	 */
	private function assert_refused( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( array( $code ), $result->get_error_codes() );
		$this->assertSame( array(), WP_Session_Tokens::get_instance( $this->user->ID )->get_all() );
	}

	/**
	 * A passkey replaces the username, the password and the second factor.
	 */
	public function test_logs_in_without_a_prompt(): void {
		$authenticated = did_action( 'two_factor_user_authenticated' );
		$logged_in     = did_action( 'wp_login' );

		$result = $this->log_in( $this->answer() );

		$this->assertInstanceOf( WP_User::class, $result );
		$this->assertSame( $this->user->ID, $result->ID );

		// Only one session, and it can change security settings without another prompt.
		$sessions = WP_Session_Tokens::get_instance( $this->user->ID )->get_all();
		$this->assertCount( 1, $sessions );
		$this->assertEqualsWithDelta( time(), $sessions[0]['two-factor-login'], 5 );
		$this->assertSame( 'TwoFactor_Provider_WebAuthn', $sessions[0]['two-factor-provider'] );

		$this->assertSame( $logged_in + 1, did_action( 'wp_login' ) );
		$this->assertSame( $authenticated + 1, did_action( 'two_factor_user_authenticated' ) );
		$this->assertTrue( Two_Factor_Core::is_user_using_two_factor( $this->user->ID ) );

		$last_used = WebAuthn_Credential_Store::get_user_keys( $this->user )[0]->last_used;
		$this->assertEqualsWithDelta( time(), (int) $last_used, 5 );
	}

	/**
	 * Get answers that must not log anyone in.
	 *
	 * @return array<string, array{ string, array, 2?: string }>
	 */
	public static function data_bad_answers(): array {
		return array(
			'user was not verified'       => array( 'passkey_invalid', array( 'flags' => self::TOUCHED ) ),
			'user was not present'        => array( 'passkey_invalid', array( 'flags' => self::VERIFIED ) ),
			'signed on a sibling site'    => array( 'passkey_invalid', array( 'origin' => 'https://make.example.org' ) ),
			'signed on another site'      => array( 'passkey_invalid', array( 'origin' => 'https://evil.example' ) ),
			'signed for another site'     => array( 'passkey_invalid', array( 'rp_id' => 'evil.example' ) ),
			'signed in a foreign frame'   => array( 'passkey_wrong_origin', array( 'client_data' => array( 'crossOrigin' => true ) ) ),
			'signed for registering'      => array( 'passkey_invalid', array( 'client_data' => array( 'type' => 'webauthn.create' ) ) ),
			'no user handle'              => array( 'passkey_no_user_handle', array( 'user_handle' => '' ) ),
			'user handle of someone else' => array( 'passkey_invalid', array( 'user_handle' => self::encode( 'someone else' ) ) ),
			'challenge from elsewhere'    => array( 'passkey_wrong_challenge', array( 'client_data' => array( 'challenge' => self::encode( str_repeat( 'a', 56 ) ) ) ) ),
			'empty challenge'             => array( 'passkey_wrong_challenge', array( 'client_data' => array( 'challenge' => '' ) ) ),
			'posted from nowhere'         => array( 'passkey_wrong_origin', array(), '' ),
			'posted from another site'    => array( 'passkey_wrong_origin', array(), 'https://evil.example' ),
			'posted from a sandbox'       => array( 'passkey_wrong_origin', array(), 'null' ),
		);
	}

	/**
	 * An answer has to come from this login form, be meant for it, and prove who used the passkey.
	 *
	 * @dataProvider data_bad_answers
	 *
	 * @param string      $code      The expected error code.
	 * @param array       $overrides What is wrong with the answer.
	 * @param string|null $origin    The page the browser says the form was posted from.
	 */
	public function test_refuses_bad_answers( string $code, array $overrides, ?string $origin = null ): void {
		$this->assert_refused( $code, $this->log_in( $this->answer( $overrides ), $origin ) );

		// Anyone can send a bad answer, so it must not slow down the owner's next login.
		$this->assertSame( '', get_user_meta( $this->user->ID, Two_Factor_Core::USER_FAILED_LOGIN_ATTEMPTS_KEY, true ) );
		$this->assertSame( '', get_user_meta( $this->user->ID, Two_Factor_Core::USER_RATE_LIMIT_KEY, true ) );
	}

	/**
	 * The reason is for the stats. Whoever sent the answer reads the same message every time.
	 */
	public function test_does_not_tell_why_an_answer_is_bad(): void {
		$messages = array(
			$this->log_in( '' )->get_error_message(),
			$this->log_in( $this->answer(), 'https://evil.example' )->get_error_message(),
			$this->log_in( $this->answer( array( 'user_handle' => '' ) ) )->get_error_message(),
		);

		$this->assertCount( 1, array_unique( $messages ) );
	}

	/**
	 * Knowing the ID of a passkey isn't enough.
	 */
	public function test_refuses_forged_signatures(): void {
		$forged = array_merge( $this->create_passkey(), array( 'id' => $this->passkey['id'] ) );

		$this->assert_refused( 'passkey_invalid', $this->log_in( $this->answer( array( 'passkey' => $forged ) ) ) );
	}

	/**
	 * Get requests that no browser sends.
	 *
	 * @return array<string, array{ string }>
	 */
	public static function data_malformed_answers(): array {
		return array(
			'empty'          => array( '' ),
			'not JSON'       => array( 'passkey' ),
			'not an object'  => array( '[]' ),
			'empty object'   => array( '{}' ),
			'wrong types'    => array( '{"type":"public-key","id":[],"response":1}' ),
			'missing values' => array( '{"type":"public-key","id":"AA","response":{}}' ),
		);
	}

	/**
	 * Nonsense is refused like any other bad answer.
	 *
	 * @dataProvider data_malformed_answers
	 *
	 * @param string $answer The answer.
	 */
	public function test_refuses_malformed_answers( string $answer ): void {
		$this->assert_refused( 'passkey_invalid', $this->log_in( $answer ) );
	}

	/**
	 * An answer that someone recorded can't be used again, with an object cache (as on WordPress.org) and without.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $has_object_cache Whether there is a persistent object cache.
	 */
	public function test_refuses_an_answer_the_second_time( bool $has_object_cache ): void {
		$had_object_cache = wp_using_ext_object_cache( $has_object_cache );
		$answer           = $this->answer();
		$first            = $this->log_in( $answer );
		WP_Session_Tokens::get_instance( $this->user->ID )->destroy_all();
		$second = $this->log_in( $answer );
		wp_using_ext_object_cache( $had_object_cache );

		$this->assertInstanceOf( WP_User::class, $first );
		$this->assert_refused( 'passkey_replayed', $second );
	}

	/**
	 * A challenge can't be collected now and answered much later, and its expiry time can't be changed.
	 */
	public function test_refuses_expired_challenges(): void {
		$expired   = str_repeat( 'a', 16 ) . pack( 'J', time() - 1 );
		$signature = sign_challenge( $expired );

		$this->assert_refused( 'passkey_expired', $this->log_in( $this->answer( array(), self::encode( $expired . $signature ) ) ) );

		$extended = str_repeat( 'a', 16 ) . pack( 'J', time() + HOUR_IN_SECONDS );
		$this->assert_refused( 'passkey_wrong_challenge', $this->log_in( $this->answer( array(), self::encode( $extended . $signature ) ) ) );
	}

	/**
	 * An old login cookie doesn't hide what went wrong with the passkey.
	 */
	public function test_old_cookie_does_not_replace_the_error(): void {
		$_COOKIE[ SECURE_AUTH_COOKIE ] = 'expired';
		$result                        = $this->log_in( '' );
		unset( $_COOKIE[ SECURE_AUTH_COOKIE ] );

		$this->assert_refused( 'passkey_invalid', $result );
	}

	/**
	 * On WordPress.org, blocked accounts are recognized by the username that is passed along.
	 */
	public function test_refuses_blocked_usernames(): void {
		$block = fn( $user, string $user_login ) => $this->user->user_login === $user_login ? new WP_Error( 'blocked_account' ) : $user;
		add_filter( 'authenticate', $block, 5, 2 );

		$this->assert_refused( 'blocked_account', $this->log_in( $this->answer() ) );
	}

	/**
	 * Core cleans up usernames, so the checks for blocked accounts may have looked at someone else.
	 */
	public function test_refuses_usernames_that_core_changes(): void {
		self::factory()->user->create( array( 'user_login' => 'two spaces' ) );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->users, array( 'user_login' => 'two  spaces' ), array( 'ID' => $this->user->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core doesn't create such usernames anymore.
		clean_user_cache( $this->user );

		$this->assert_refused( 'passkey_wrong_username', $this->log_in( $this->answer() ) );
	}

	/**
	 * Plugins that look at the user before the password is checked can refuse passkeys too.
	 */
	public function test_refuses_users_that_plugins_refuse(): void {
		$refuse = static fn(): WP_Error => new WP_Error( 'refused' );
		add_filter( 'wp_authenticate_user', $refuse );

		$this->assert_refused( 'refused', $this->log_in( $this->answer() ) );
	}

	/**
	 * The browser is told which passkey is gone, so that it can stop offering it.
	 */
	public function test_names_unknown_passkeys(): void {
		$unknown = $this->create_passkey();
		$result  = $this->log_in( $this->answer( array( 'passkey' => $unknown ) ) );

		$this->assert_refused( 'passkey_unknown', $result );
		$this->assertStringContainsString( 'data-unknown-passkey="' . self::encode( $unknown['id'] ) . '"', $result->get_error_message() );
	}

	/**
	 * Turning passkeys off also turns off logging in with them.
	 */
	public function test_refuses_users_who_turned_passkeys_off(): void {
		Two_Factor_Core::disable_provider_for_user( $this->user->ID, 'TwoFactor_Provider_WebAuthn' );

		$this->assert_refused( 'passkey_disabled', $this->log_in( $this->answer() ) );
	}

	/**
	 * Enter the second factor after the password, with the passkey.
	 *
	 * @param int   $flags     What the authenticator did.
	 * @param array $overrides What else to do differently. See answer().
	 * @return bool
	 */
	private function validate_second_factor( int $flags, array $overrides = array() ): bool {
		$options = AuthenticationOptions::createForUser( WebAuthn_User::get_for( $this->user )->getUserHandle() );
		$context = Utils::create_webauthn_server()->startAuthentication( $options )->getContext();
		Context_Store::save( $this->user->ID, $context );

		$_POST['webauthn_response'] = wp_slash( $this->answer( array( 'flags' => $flags ) + $overrides, $context->getChallenge()->getBase64Url() ) );

		return Two_Factor_Core::get_providers()['TwoFactor_Provider_WebAuthn']->validate_authentication( $this->user );
	}

	/**
	 * Security keys that were only ever touched need the password, until they verified their owner next to it once.
	 */
	public function test_needs_the_password_until_the_owner_was_verified(): void {
		delete_user_meta( $this->user->ID, TRUSTED_META_KEY );
		$this->assert_refused( 'empty_password', $this->log_in( $this->answer() ) );

		$this->assertTrue( $this->validate_second_factor( self::TOUCHED ) );
		$this->assert_refused( 'empty_password', $this->log_in( $this->answer() ) );

		$this->assertTrue( $this->validate_second_factor( self::TOUCHED | self::VERIFIED ) );
		$this->assertInstanceOf( WP_User::class, $this->log_in( $this->answer() ) );
	}

	/**
	 * A key that doesn't name its user can't log in alone, so using it as the second factor doesn't change that.
	 */
	public function test_second_factor_without_a_user_handle_does_not_trust_the_key(): void {
		delete_user_meta( $this->user->ID, TRUSTED_META_KEY );

		$this->assertTrue( $this->validate_second_factor( self::TOUCHED | self::VERIFIED, array( 'user_handle' => '' ) ) );
		$this->assertFalse( is_trusted( $this->user->ID, self::encode( $this->passkey['id'] ) ) );
	}

	/**
	 * After the passkey, the password is all that's missing: the username is known, and there is no other prompt.
	 */
	public function test_password_after_the_passkey_skips_the_prompt(): void {
		$this->skip_without_filter();

		$token = $this->get_token();
		$this->assertSame( $this->user->user_login, $_POST['log'] ); // phpcs:ignore WordPress.Security -- Core fills in the username from it. Set by the code under test.

		// A typo doesn't start it all over.
		$this->assertWPError( $this->log_in_with_password( $this->user, 'typo', $token ) );
		$this->assertStringContainsString( 'name="wporg_verified_passkey" value="' . $token . '"', $this->form );

		$this->assertInstanceOf( WP_User::class, $this->log_in_with_password( $this->user, 'password', $token ) );
		$sessions = WP_Session_Tokens::get_instance( $this->user->ID )->get_all();
		$this->assertCount( 1, $sessions );
		$this->assertArrayHasKey( 'two-factor-login', $sessions[0] );

		// From now on the passkey is enough, and the token is used up.
		$this->assertInstanceOf( WP_User::class, $this->log_in( $this->answer() ) );
		$this->assertNull( $this->log_in_with_password( $this->user, 'password', $token ) );
	}

	/**
	 * A verified passkey only replaces the second factor of the user it belongs to.
	 */
	public function test_token_is_worthless_for_other_users(): void {
		$victim = self::factory()->user->create_and_get( array( 'user_pass' => 'password' ) );
		$this->add_passkey( $victim );

		$this->assertNull( $this->log_in_with_password( $victim, 'password', $this->get_token() ) );
		$this->assertNull( $this->log_in_with_password( $victim, 'password', 'made-up' ) );
		$this->assertSame( array(), get_user_meta( $victim->ID, TRUSTED_META_KEY, false ) );
	}

	/**
	 * Turning passkeys off before entering the password makes it a login with just the password.
	 */
	public function test_token_is_worthless_after_turning_passkeys_off(): void {
		$token = $this->get_token();
		Two_Factor_Core::disable_provider_for_user( $this->user->ID, 'TwoFactor_Provider_WebAuthn' );

		$this->assertInstanceOf( WP_User::class, $this->log_in_with_password( $this->user, 'password', $token ) );
		$this->assertArrayNotHasKey( 'two-factor-login', WP_Session_Tokens::get_instance( $this->user->ID )->get_all()[0] );
		$this->assertSame( array(), get_user_meta( $this->user->ID, TRUSTED_META_KEY, false ) );
	}

	/**
	 * An answer for the login form is not a second factor, and a failed second factor doesn't make a passkey trusted.
	 */
	public function test_failed_second_factor_does_not_trust_the_passkey(): void {
		delete_user_meta( $this->user->ID, TRUSTED_META_KEY );
		$_POST['webauthn_response'] = wp_slash( $this->answer() );

		$this->assertFalse( Two_Factor_Core::get_providers()['TwoFactor_Provider_WebAuthn']->validate_authentication( $this->user ) );
		$this->assertFalse( is_trusted( $this->user->ID, self::encode( $this->passkey['id'] ) ) );
	}

	/**
	 * Resetting or changing the password locks out a passkey that an intruder added, also when support does it.
	 */
	public function test_new_password_is_needed_once(): void {
		wp_set_password( 'new password', $this->user->ID );
		$this->assert_refused( 'empty_password', $this->log_in( $this->answer() ) );

		trust( $this->user->ID, self::encode( $this->passkey['id'] ) );
		wp_update_user(
			array(
				'ID'        => $this->user->ID,
				'user_pass' => 'newer password',
			)
		);
		$this->assert_refused( 'empty_password', $this->log_in( $this->answer() ) );
	}

	/**
	 * Someone who got to the prompt with the old password can't answer it anymore.
	 */
	public function test_new_password_ends_open_prompts(): void {
		$nonce = Two_Factor_Core::create_login_nonce( $this->user->ID );
		$this->assertTrue( Two_Factor_Core::verify_login_nonce( $this->user->ID, $nonce['key'] ) );

		wp_set_password( 'new password', $this->user->ID );
		$this->assertFalse( Two_Factor_Core::verify_login_nonce( $this->user->ID, $nonce['key'] ) );
	}

	/**
	 * Other changes to the profile, and Core renewing the hash of the same password, make no difference.
	 */
	public function test_same_password_is_not_needed_again(): void {
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->users, array( 'user_pass' => md5( 'password' ) ), array( 'ID' => $this->user->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core doesn't create outdated hashes anymore.
		clean_user_cache( $this->user );
		wp_set_password( 'password', $this->user->ID );
		wp_update_user(
			array(
				'ID'           => $this->user->ID,
				'display_name' => 'New Name',
			)
		);

		$this->assertInstanceOf( WP_User::class, $this->log_in( $this->answer() ) );
	}

	/**
	 * A deleted passkey isn't trusted anymore, in case it is ever added again.
	 */
	public function test_deleting_a_passkey_removes_the_trust(): void {
		$_REQUEST['user_id'] = $this->user->ID;
		$_REQUEST['handle']  = self::encode( $this->passkey['id'] );

		ob_start();
		Two_Factor_Core::get_providers()['TwoFactor_Provider_WebAuthn']->delete_key();
		echo wp_json_encode( array( 'success' => true ) );
		ob_end_flush();
		ob_end_clean();

		$this->assertFalse( is_trusted( $this->user->ID, self::encode( $this->passkey['id'] ) ) );
	}

	/**
	 * Get who adds a passkey how, and whether it may log in on its own.
	 *
	 * @return array<string, array{ bool, int, array, bool }>
	 */
	public static function data_new_passkeys(): array {
		return array(
			'by its owner, verified'        => array( true, self::TOUCHED | self::VERIFIED, array( 'credProps' => array( 'rk' => true ) ), true ),
			'in a browser that says little' => array( true, self::TOUCHED | self::VERIFIED, array(), true ),
			'without knowing its user'      => array( true, self::TOUCHED | self::VERIFIED, array( 'credProps' => array( 'rk' => false ) ), false ),
			'by its owner, only touched'    => array( true, self::TOUCHED, array( 'credProps' => array( 'rk' => true ) ), false ),
			'by someone else, verified'     => array( false, self::TOUCHED | self::VERIFIED, array( 'credProps' => array( 'rk' => true ) ), false ),
		);
	}

	/**
	 * A new passkey turns the provider on without the browser's help, and its owner hears about it.
	 *
	 * @dataProvider data_new_passkeys
	 *
	 * @param bool  $is_owner   Whether the user adds it to their own account.
	 * @param int   $flags      What the authenticator did.
	 * @param array $extensions What the browser says about the passkey.
	 * @param bool  $expected   Whether the passkey may log in on its own.
	 */
	public function test_adding_a_passkey( bool $is_owner, int $flags, array $extensions, bool $expected ): void {
		$context   = get_authentication_context();
		$passkey   = $this->create_passkey();
		$auth_data = hash( 'sha256', $context->getRpId(), true ) . chr( $flags | self::NEW_KEY ) . pack( 'N', 0 ) .
			str_repeat( "\0", 16 ) . pack( 'n', strlen( $passkey['id'] ) ) . $passkey['id'] . $passkey['public']->getCbor()->getBinaryString();

		$attestation = new CborMap();
		$attestation->set( 'fmt', 'none' );
		$attestation->set( 'attStmt', new CborMap() );
		$attestation->set( 'authData', new ByteBuffer( $auth_data ) );

		$_POST['credential'] = wp_slash(
			wp_json_encode(
				array(
					'type'                   => 'public-key',
					'id'                     => self::encode( $passkey['id'] ),
					'response'               => array(
						'clientDataJSON'    => self::encode(
							wp_json_encode(
								array(
									'type'      => 'webauthn.create',
									'challenge' => self::encode( 'challenge' ),
									'origin'    => $context->getOrigin()->toString(),
								)
							)
						),
						'attestationObject' => self::encode( CborEncoder::encodeMap( $attestation ) ),
					),
					'clientExtensionResults' => $extensions,
				)
			)
		);

		Two_Factor_Core::disable_provider_for_user( $this->user->ID, 'TwoFactor_Provider_WebAuthn' );
		wp_set_current_user( $is_owner ? $this->user->ID : self::factory()->user->create() );
		reset_phpmailer_instance();
		add_filter( 'wp_mail_from', static fn(): string => 'wordpress@example.org' ); // Mail from wp-env's `localhost` is refused.

		/** This filter is documented in the WebAuthn plugin's class-ajax.php */
		apply_filters(
			'webauthn_register_key_suppress_output',
			false,
			$this->user,
			array(
				'credential_id' => self::encode( $passkey['id'] ),
				'name'          => 'Chrome on macOS',
			)
		);

		$this->assertSame( $expected, is_trusted( $this->user->ID, self::encode( $passkey['id'] ) ) );
		$this->assertArrayHasKey( 'TwoFactor_Provider_WebAuthn', Two_Factor_Core::get_available_providers_for_user( $this->user ) );

		$email = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertSame( $this->user->user_email, $email->to[0][0] );
		$this->assertStringContainsString( 'Chrome on macOS', $email->body );
		$this->assertStringContainsString( 'forum-password-resets@wordpress.org', $email->body );
	}

	/**
	 * The account settings tell people which of their keys need the password.
	 */
	public function test_settings_know_which_passkeys_log_in(): void {
		$this->add_passkey( $this->user );
		wp_set_current_user( $this->user->ID );

		$request = new WP_REST_Request( 'GET', '/wp/v2/users/' . $this->user->ID );
		$request->set_param( 'context', 'edit' );
		$keys = rest_do_request( $request )->get_data()['2fa_webauthn_keys'];

		$this->assertSame( array( true, false ), array_column( $keys, 'can_log_in' ) );
		$this->assertArrayNotHasKey( 'public_key', $keys[0] );
	}

	/**
	 * Offering passkeys doesn't weaken the password login.
	 */
	public function test_password_login_still_needs_a_second_factor(): void {
		$this->assertNull( $this->log_in_with_password( $this->user, 'password', '' ) );
	}

	/**
	 * The stats tell apart how logins with a passkey end.
	 */
	public function test_reports_how_the_login_ended(): void {
		$outcomes = array();
		add_action(
			'wporg_two_factor_passkey_login',
			static function ( string $outcome ) use ( &$outcomes ): void {
				$outcomes[] = $outcome;
			}
		);

		$this->log_in( '' );
		$this->log_in( $this->answer(), 'https://evil.example' );
		$this->log_in_with_password( $this->user, 'password', $this->get_token() );
		$this->log_in( $this->answer() );

		$this->assertSame( array( 'passkey_invalid', 'passkey_wrong_origin', 'empty_password', 'logged_in_with_password', 'logged_in' ), $outcomes );
	}

	/**
	 * XML-RPC, the REST API and other logins don't look at passkeys.
	 */
	public function test_only_works_on_the_login_form(): void {
		$_SERVER['HTTP_ORIGIN'] = get_authentication_context()->getOrigin()->toString();
		$_POST['wporg_passkey'] = wp_slash( $this->answer() );

		$this->assertWPError( wp_authenticate( $this->user->user_login, '' ) );
		$this->assertSame( array(), WP_Session_Tokens::get_instance( $this->user->ID )->get_all() );
	}

	/**
	 * The login form gets a new challenge every time.
	 */
	public function test_login_form_gets_a_challenge(): void {
		do_action( 'login_form' );

		$this->assertTrue( wp_script_is( 'wporg-passkey-login' ) );
		$this->assertStringContainsString( '"challenge":', wp_scripts()->get_data( 'wporg-passkey-login', 'data' ) );
		$this->assertNotSame( get_request_options()['challenge'], get_request_options()['challenge'] );
	}
}
