<?php
/**
 * Logging in with a passkey, without typing a username.
 *
 * The login form posts the passkey's response to `wp-login.php`, and core's `wp_signon()` finishes the login.
 * See the README.md next to this file.
 *
 * @package WordPressdotorg\Two_Factor
 */

namespace WordPressdotorg\Two_Factor\Passkey_Login;

use WildWolf\WordPress\TwoFactorWebAuthn\{ Utils, WebAuthn_Credential_Store, WebAuthn_Provider, WebAuthn_User };
use WildWolf\WordPress\TwoFactorWebAuthn\Vendor\MadWizard\WebAuthn\{
	Credential\CredentialId,
	Format\ByteBuffer,
	Json\JsonConverter,
	Server\Authentication\AuthenticationContext,
	Server\Authentication\AuthenticationOptions,
	Web\Origin,
};

defined( 'WPINC' ) || die();

/**
 * The provider whose keys log people in.
 *
 * @var string
 */
const PROVIDER_KEY = 'TwoFactor_Provider_WebAuthn';

/**
 * The form field that carries the passkey's response.
 *
 * @var string
 */
const RESPONSE_FIELD = 'wporg_passkey_response';

/**
 * The form field that carries the signed challenge the response answers.
 *
 * @var string
 */
const CHALLENGE_FIELD = 'wporg_passkey_challenge';

/**
 * The form field that stands for a presented key while its owner types the password.
 *
 * @var string
 */
const PASSWORD_TOKEN_FIELD = 'wporg_passkey_password_token';

/**
 * The name of the cookie that says this browser has logged in with a passkey, or registered one.
 *
 * This is not a security cookie. It holds no user data, and all it decides is whether the login page opens
 * the browser's passkey prompt by itself.
 *
 * @var string
 */
const HINT_COOKIE = 'wporg_passkey';

/**
 * The name of the cookie that keeps the passkey prompt closed right after logging out.
 *
 * @var string
 */
const SKIP_COOKIE = 'wporg_passkey_skip';

/**
 * The name of the cookie that offers passkey login to a browser while it's being tested.
 *
 * @var string
 */
const TESTER_COOKIE = 'wporg_passkey_tester';

/**
 * How long a challenge, and the password step after a key, can be answered for. In seconds.
 *
 * @var int
 */
const LIFETIME = 10 * MINUTE_IN_SECONDS;

/**
 * How many wrong passwords end the password step.
 *
 * @var int
 */
const PASSWORD_ATTEMPTS = 3;

/**
 * The object cache group for the challenges that were answered.
 *
 * @var string
 */
const CACHE_GROUP = 'wporg-passkey-login';

wp_cache_add_global_groups( CACHE_GROUP );

/**
 * Get how far passkey login is rolled out.
 *
 * @return string `off`, `testers`, `conditional` or `auto`.
 */
function get_mode() {
	// Without the WebAuthn plugin there are no keys.
	if ( ! class_exists( Utils::class ) ) {
		return 'off'; // @codeCoverageIgnore
	}

	/**
	 * Filters how far passkey login is rolled out.
	 *
	 * - `off`: Nothing is printed, and passkey responses are ignored.
	 * - `testers`: Like `conditional`, for browsers that opted in and the users the
	 *   `wporg_two_factor_passkey_login_testers` filter lists.
	 * - `conditional`: Passkeys are offered in the username field's autofill and behind a button.
	 * - `auto`: The browser's passkey prompt also opens by itself, for browsers that have used a passkey here.
	 *
	 * @param string $mode The mode. Default `off`.
	 */
	$mode = apply_filters( 'wporg_two_factor_passkey_login_mode', 'off' );

	return in_array( $mode, array( 'testers', 'conditional', 'auto' ), true ) ? $mode : 'off';
}

/**
 * Whether the login form of this request offers passkey login.
 *
 * @return bool
 */
function is_offered() {
	$mode = get_mode();

	if ( 'testers' === $mode ) {
		return ! empty( $_COOKIE[ TESTER_COOKIE ] );
	}

	return 'off' !== $mode;
}

/**
 * Whether a user can log in with a passkey.
 *
 * @param \WP_User $user The user the presented key belongs to.
 * @return bool
 */
function is_allowed_for_user( $user ) {
	$mode = get_mode();

	if ( 'testers' === $mode ) {
		/**
		 * Filters who can log in with a passkey while the mode is `testers`.
		 *
		 * @param string[] $user_logins The logins of the testers.
		 */
		return in_array( $user->user_login, (array) apply_filters( 'wporg_two_factor_passkey_login_testers', array() ), true );
	}

	return 'off' !== $mode;
}

/**
 * Whether the user can use their security keys as a two-factor method.
 *
 * Turning "Security Keys" off in the settings leaves the keys registered, and those must not log anyone in.
 *
 * @param \WP_User $user The user.
 * @return bool
 */
function has_enabled_keys( $user ) {
	$providers = \Two_Factor_Core::get_available_providers_for_user( $user );

	return is_array( $providers ) && isset( $providers[ PROVIDER_KEY ] );
}

/**
 * Read or change what this request knows about the passkey it was sent.
 *
 * @param array|null $changes The values to change. An empty array forgets everything.
 * @return array {
 *     @type int           $user_id            The user the presented key belongs to.
 *     @type string        $factors            What stands next to the key as proof: `verification`, when the key
 *                                             verified its user, or `password`, once the password was checked. Empty
 *                                             while the key alone was presented.
 *     @type string        $pending_token      The password-step token this request submitted a password for.
 *     @type string        $password_token     The password-step token the login form has to carry.
 *     @type \WP_Error|null $error              The reason nobody is logged in.
 *     @type string        $unknown_credential The ID of a presented key that isn't registered.
 * }
 */
function state( $changes = null ) {
	static $state = array();

	if ( is_array( $changes ) ) {
		$state = $changes ? array_merge( $state, $changes ) : array();
	}

	return $state + array(
		'user_id'            => 0,
		'factors'            => '',
		'pending_token'      => '',
		'attempt'            => 0,
		'password_token'     => '',
		'error'              => null,
		'unknown_credential' => '',
	);
}

/**
 * Sign a challenge, so that it doesn't have to be stored until it's answered.
 *
 * @param string $challenge The challenge, base64url-encoded.
 * @param int    $expires   The timestamp when the challenge expires.
 * @return string
 */
function sign_challenge( $challenge, $expires ) {
	return hash_hmac( 'sha256', "passkey-login|v1|$challenge|$expires", wp_salt( 'auth' ) );
}

/**
 * Get what the browser needs to ask for a passkey: a new challenge, and the proof that it's ours.
 *
 * The options name no user and no keys, so that they are the same for every visitor.
 *
 * @return array {
 *     @type string $challenge The signed challenge: the challenge, its expiry and the signature.
 *     @type string $rpId      The relying party ID.
 *     @type int    $lifetime  The number of seconds the challenge can be answered for.
 * }
 */
function get_request_options() {
	// The context has the ID the response is verified against, also when the site doesn't set one.
	$context   = Utils::create_webauthn_server()->startAuthentication( AuthenticationOptions::createForAnyUser() )->getContext();
	$challenge = $context->getChallenge()->getBase64Url();
	$expires   = time() + LIFETIME;

	return array(
		'challenge' => $challenge . '.' . $expires . '.' . sign_challenge( $challenge, $expires ),
		'rpId'      => $context->getRpId(),
		'lifetime'  => LIFETIME,
	);
}

/**
 * Claim something that only one request can have.
 *
 * @param string $key What is claimed.
 * @param int    $ttl How many seconds the claim lasts.
 * @return bool False if it was claimed before.
 */
function claim( $key, $ttl ) {
	if ( wp_using_ext_object_cache() ) {
		return wp_cache_add( $key, 1, CACHE_GROUP, $ttl );
	}

	// Without a persistent object cache the claim isn't atomic. Production has one.
	if ( get_site_transient( 'wporg_passkey_' . $key ) ) {
		return false;
	}

	return set_site_transient( 'wporg_passkey_' . $key, 1, $ttl );
}

/**
 * Mark a challenge as answered. A challenge can be answered once.
 *
 * @param string $challenge The challenge, base64url-encoded.
 * @param int    $expires   The timestamp when the challenge expires.
 * @return bool False if the challenge was answered before.
 */
function claim_challenge( $challenge, $expires ) {
	return claim( 'challenge_' . hash( 'sha256', $challenge ), max( 1, $expires - time() ) + MINUTE_IN_SECONDS );
}

/**
 * Take one of the attempts at the password that a password-step token is good for.
 *
 * An attempt is taken before the password is looked at, so that passwords sent at the same time each need
 * their own.
 *
 * @param string $token   The token.
 * @param int    $expires The timestamp when the token expires.
 * @return int Which attempt this is, or 0 when none is left.
 */
function claim_password_attempt( $token, $expires ) {
	$key = hash( 'sha256', $token );
	$ttl = max( 1, $expires - time() ) + MINUTE_IN_SECONDS;

	for ( $attempt = 1; $attempt <= PASSWORD_ATTEMPTS; $attempt++ ) {
		if ( claim( 'attempt_' . $attempt . '_' . $key, $ttl ) ) {
			return $attempt;
		}
	}

	return 0;
}

/**
 * Verify the response of a passkey and find the user it belongs to.
 *
 * @param string $response         The response, as JSON.
 * @param string $signed_challenge The signed challenge the response answers.
 * @return array|\WP_Error {
 *     @type \WP_User $user          The user the key belongs to.
 *     @type bool    $user_verified Whether the key verified its user, with a PIN or biometrics.
 * }
 */
function verify_response( $response, $signed_challenge ) {
	$parts = explode( '.', $signed_challenge );
	if ( 3 !== count( $parts ) || ! ctype_digit( $parts[1] ) ) {
		return new \WP_Error( 'bad_request' );
	}

	list( $challenge, $expires, $signature ) = $parts;
	$expires                                 = (int) $expires;

	if ( ! hash_equals( sign_challenge( $challenge, $expires ), $signature ) ) {
		return new \WP_Error( 'bad_request' );
	}

	if ( $expires < time() ) {
		return new \WP_Error( 'expired' );
	}

	try {
		$server = Utils::create_webauthn_server();

		// The origin and the relying party ID, as the two-factor prompt computes them.
		$reference = $server->startAuthentication( AuthenticationOptions::createForAnyUser() )->getContext();

		/*
		 * The login form has to be submitted from the login page itself. This stops other sites, including
		 * other WordPress.org sites, from logging a visitor in to an account of their choosing.
		 */
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared.
		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? wp_unslash( $_SERVER['HTTP_ORIGIN'] ) : '';
		if ( ! is_string( $origin ) || ! is_same_origin( $origin, $reference->getOrigin() ) ) {
			return new \WP_Error( 'wrong_origin' );
		}

		// Claimed before it is verified, so that a failed attempt uses the challenge up too.
		if ( ! claim_challenge( $challenge, $expires ) ) {
			return new \WP_Error( 'replayed' );
		}

		$credential = json_decode( $response, true, 16, JSON_THROW_ON_ERROR );
		if ( ! is_array( $credential ) ) {
			return new \WP_Error( 'bad_request' );
		}

		$assertion = JsonConverter::decodeCredential( $credential, 'assertion' );
		$store     = new WebAuthn_Credential_Store();

		if ( ! $store->findCredential( CredentialId::fromBuffer( $assertion->getRawId() ) ) ) {
			return new \WP_Error( 'unknown_credential', '', $assertion->getRawId()->getBase64Url() );
		}

		// No user handle, as the key decides who logs in. The key has to notice its user, not to verify them.
		$context = new AuthenticationContext( ByteBuffer::fromBase64Url( $challenge ), $reference->getOrigin(), $reference->getRpId(), null );
		$result  = $server->finishAuthentication( $assertion, $context );
	} catch ( \Throwable $exception ) {
		return new \WP_Error( 'invalid_response', $exception->getMessage() );
	}

	$user = WebAuthn_User::get_user_by_handle( $result->getUserHandle() );
	if ( ! $user || ! $user->exists() ) {
		return new \WP_Error( 'unknown_user' );
	}

	if ( ! has_enabled_keys( $user ) ) {
		return new \WP_Error( 'keys_disabled' );
	}

	if ( ! is_allowed_for_user( $user ) ) {
		return new \WP_Error( 'not_allowed' );
	}

	$store->update_last_used_date( $result->getUserCredential()->getCredentialId(), time() );

	return array(
		'user'          => $user,
		// Fails closed: if the library stops saying, the user is asked for the password.
		'user_verified' => method_exists( $result, 'isUserVerified' ) && $result->isUserVerified(),
	);
}

/**
 * Whether a request's `Origin` header names the origin that passkeys are verified for.
 *
 * @param string $header   The header.
 * @param Origin $expected The origin of the login page.
 * @return bool
 */
function is_same_origin( $header, Origin $expected ) {
	try {
		return Origin::parse( $header )->equals( $expected );
	} catch ( \Throwable $exception ) {
		// Not an origin: no header, `null`, or something that isn't a URL.
		return false;
	}
}

/**
 * Get the name a password-step token is stored under.
 *
 * @param string $token The token.
 * @return string
 */
function get_password_token_key( $token ) {
	return 'wporg_passkey_pw_' . hash( 'sha256', $token );
}

/**
 * Create the token that stands for a presented key while its owner types the password.
 *
 * @param \WP_User $user The user the key belongs to.
 * @return string
 */
function create_password_token( $user ) {
	$token = wp_generate_password( 40, false );

	set_site_transient(
		get_password_token_key( $token ),
		array(
			'user_id' => $user->ID,
			'expires' => time() + LIFETIME,
		),
		LIFETIME
	);

	return $token;
}

/**
 * Get what a password-step token stands for.
 *
 * @param string $token The token.
 * @return array|false {
 *     @type int $user_id The user the presented key belongs to.
 *     @type int $expires The timestamp when the token expires.
 * }
 */
function get_password_token( $token ) {
	if ( ! is_string( $token ) || '' === $token ) {
		return false;
	}

	$data = get_site_transient( get_password_token_key( $token ) );
	if ( ! is_array( $data ) || ! isset( $data['user_id'], $data['expires'] ) || $data['expires'] < time() ) {
		return false;
	}

	return $data;
}

/**
 * Get a text field of the submitted login form.
 *
 * @param string $field The name of the field.
 * @return string The value as it was sent, as sanitizing a passkey response would break it.
 */
function get_posted_field( $field ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The login form has no nonce, and the values are verified, not stored or printed.
	$value = isset( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : '';

	return is_string( $value ) ? $value : '';
}

/**
 * Get the message that asks for the password after a key that didn't verify its user.
 *
 * It uses core's code for a form without a password, which is what this is: core doesn't count that as a
 * failed login, and the login form shows it as a message, not as an error.
 *
 * @return \WP_Error
 */
function get_password_required_error() {
	return new \WP_Error( 'empty_password', __( 'Enter your password to finish logging in.', 'wporg' ), 'message' );
}

/**
 * Get the error for a passkey that can't log anyone in.
 *
 * It's the same for every reason, so that the login form doesn't say whether a key or an account exists.
 *
 * @return \WP_Error
 */
function get_failure_error() {
	return new \WP_Error(
		'wporg_passkey_failed',
		__( '<strong>Error:</strong> That passkey could not log you in. Please log in with your username and password.', 'wporg' )
	);
}

/**
 * Verify the passkey of a login request, and fill in whose login it is.
 *
 * Runs before core authenticates the request, so that everything that looks at the username treats the
 * login the same as one with a typed username. That includes the checks for blocked accounts.
 *
 * @param string $user_login    The username, by reference.
 * @param string $user_password The password, by reference.
 */
function authenticate_passkey( &$user_login, &$user_password ) {
	state( array() );

	$response       = get_posted_field( RESPONSE_FIELD );
	$password_token = get_posted_field( PASSWORD_TOKEN_FIELD );

	if ( '' === $response && '' === $password_token ) {
		return;
	}

	// Only the login form logs in with a passkey.
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared.
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! did_action( 'login_init' ) || 'off' === get_mode() ) {
		return;
	}

	// A presented key: whatever else the form holds is not what logs in.
	if ( '' !== $response ) {
		$user_login    = '';
		$user_password = '';
		$result        = verify_response( $response, get_posted_field( CHALLENGE_FIELD ) );

		if ( is_wp_error( $result ) ) {
			state(
				array(
					'error'              => get_failure_error(),
					'unknown_credential' => 'unknown_credential' === $result->get_error_code() ? $result->get_error_data() : '',
				)
			);

			/**
			 * Fires when a passkey could not log anyone in.
			 *
			 * @param \WP_Error $result The reason, which isn't shown to the visitor.
			 */
			do_action( 'wporg_two_factor_passkey_login_failed', $result );
			return;
		}

		if ( $result['user_verified'] ) {
			$user_login = $result['user']->user_login;

			state(
				array(
					'user_id' => $result['user']->ID,
					'factors' => 'verification',
				)
			);
			return;
		}

		// Holding a key is not enough to log in: the key stood in for the username, and the password is next.
		state(
			array(
				'password_token' => create_password_token( $result['user'] ),
				'error'          => get_password_required_error(),
			)
		);
		return;
	}

	// The password, for a key that was presented before.
	$token   = get_password_token( $password_token );
	$user    = $token ? get_userdata( $token['user_id'] ) : false;
	$valid   = $user && has_enabled_keys( $user ) && is_allowed_for_user( $user );
	$attempt = 0;

	// A form without a password is asked again, and doesn't count.
	if ( $valid && '' !== $user_password ) {
		$attempt = claim_password_attempt( $password_token, $token['expires'] );
		$valid   = $attempt > 0;
	}

	if ( ! $valid ) {
		delete_site_transient( get_password_token_key( $password_token ) );

		$user_login    = '';
		$user_password = '';

		state(
			array(
				'error' => new \WP_Error( 'wporg_passkey_expired', __( '<strong>Error:</strong> That took too long. Please log in again.', 'wporg' ) ),
			)
		);
		return;
	}

	$user_login = $user->user_login;

	state(
		array(
			'user_id'       => $user->ID,
			'pending_token' => $password_token,
			'attempt'       => $attempt,
		)
	);
}
add_action( 'wp_authenticate', __NAMESPACE__ . '\authenticate_passkey', 10, 2 );

/**
 * Authenticate the user whose key verified them, or report why the passkey logs nobody in.
 *
 * Runs after the WordPress.org checks for blocked accounts, and before core checks passwords. A login that one
 * of the earlier checks turned down stays turned down.
 *
 * @param null|\WP_User|\WP_Error $user     The authenticated user, if any.
 * @param string                  $username The username of the login.
 * @return null|\WP_User|\WP_Error
 */
function authenticate_verified_user( $user, $username ) {
	$state = state();

	if ( $state['error'] ) {
		return $state['error'];
	}

	if ( 'verification' !== $state['factors'] ) {
		return $user;
	}

	// An earlier check turned the login down. Core's password check would carry on regardless; a passkey doesn't.
	if ( is_wp_error( $user ) ) {
		state( array( 'factors' => '' ) );

		return $user;
	}

	$passkey_user = get_userdata( $state['user_id'] );
	if ( ! $passkey_user || $passkey_user->user_login !== $username ) {
		return $user;
	}

	/** This filter is documented in wp-includes/user.php */
	return apply_filters( 'wp_authenticate_user', $passkey_user, '' );
}
add_filter( 'authenticate', __NAMESPACE__ . '\authenticate_verified_user', 19, 2 );

/**
 * Finish the password step, once core has checked the password.
 *
 * @param null|\WP_User|\WP_Error $user The authenticated user, if any.
 * @return null|\WP_User|\WP_Error
 */
function authenticate_password_step( $user ) {
	$state = state();
	$token = $state['pending_token'];

	if ( ! $token ) {
		return $user;
	}

	if ( $user instanceof \WP_User ) {
		// A token is good for one login.
		delete_site_transient( get_password_token_key( $token ) );

		state(
			array(
				'pending_token' => '',
				'factors'       => $user->ID === $state['user_id'] ? 'password' : '',
			)
		);

		return $user;
	}

	if ( ! get_password_token( $token ) ) {
		return $user;
	}

	// The form asks for the password again, without saying whose it is.
	state( array( 'password_token' => $token ) );

	if ( ! is_wp_error( $user ) || 'incorrect_password' !== $user->get_error_code() ) {
		return $user;
	}

	if ( $state['attempt'] >= PASSWORD_ATTEMPTS ) {
		delete_site_transient( get_password_token_key( $token ) );
		state( array( 'password_token' => '' ) );

		return new \WP_Error( 'incorrect_password', __( '<strong>Error:</strong> That password is incorrect. Please log in again.', 'wporg' ) );
	}

	// Core's message names the account, which a presented key must not reveal.
	return new \WP_Error( 'incorrect_password', __( '<strong>Error:</strong> That password is incorrect.', 'wporg' ) );
}
add_filter( 'authenticate', __NAMESPACE__ . '\authenticate_password_step', 21 );

/**
 * Tell Two Factor that the login already presented the user's key, so that it doesn't ask for it again.
 *
 * @param string|null $provider_key The provider that authenticated the user in this request, if any.
 * @param \WP_User    $user         The user who is logging in.
 * @return string|null
 */
function get_pre_authenticated_provider( $provider_key, $user ) {
	$state = state();

	if ( $state['factors'] && $user instanceof \WP_User && $user->ID === $state['user_id'] ) {
		return PROVIDER_KEY;
	}

	return $provider_key;
}
add_filter( 'two_factor_pre_authenticated_provider', __NAMESPACE__ . '\get_pre_authenticated_provider', 10, 2 );

/**
 * Remember that this browser has a passkey, once a login shows that it does.
 *
 * @param \WP_User                  $user     The user who logged in or revalidated.
 * @param \Two_Factor_Provider|null $provider The provider they authenticated with.
 */
function after_two_factor_authentication( $user, $provider ) {
	$state = state();

	if ( $state['factors'] && $user->ID === $state['user_id'] ) {
		set_cookie( HINT_COOKIE, '1', YEAR_IN_SECONDS );

		/**
		 * Fires after a user logged in with a passkey.
		 *
		 * @param \WP_User $user    The user.
		 * @param string   $factors What stood next to the key: `verification` by the key, or the `password`.
		 */
		do_action( 'wporg_two_factor_passkey_login', $user, $state['factors'] );

		state( array() );
		return;
	}

	// The provider's own key is its class name, which isn't the key it is registered under.
	if ( ! $provider instanceof WebAuthn_Provider ) {
		return;
	}

	// A key only names its user when it can be found without a username, which makes it a passkey.
	$response = json_decode( get_posted_field( 'webauthn_response' ), true );
	if ( ! empty( $response['response']['userHandle'] ) ) {
		set_cookie( HINT_COOKIE, '1', YEAR_IN_SECONDS );
	}
}
add_action( 'two_factor_user_authenticated', __NAMESPACE__ . '\after_two_factor_authentication', 10, 2 );
add_action( 'two_factor_user_revalidated', __NAMESPACE__ . '\after_two_factor_authentication', 10, 2 );

/**
 * Keep the passkey prompt closed on the login page that follows a logout.
 *
 * Otherwise the next person at a shared computer would be one touch away from logging back in.
 */
function after_logout() {
	set_cookie( SKIP_COOKIE, '1', MINUTE_IN_SECONDS );
}
add_action( 'wp_logout', __NAMESPACE__ . '\after_logout' );

/**
 * Remember whether the key that was just registered is a passkey.
 *
 * The browser says so in the `credProps` extension. Nothing about it is stored on the server.
 *
 * @param int                  $user_id  The user a provider was set up for.
 * @param \Two_Factor_Provider $provider The provider.
 */
function after_key_registered( $user_id, $provider ) {
	if ( ! $provider instanceof WebAuthn_Provider || get_current_user_id() !== $user_id ) {
		return;
	}

	$credential = json_decode( get_posted_field( 'credential' ), true );

	if ( true === ( $credential['clientExtensionResults']['credProps']['rk'] ?? null ) ) {
		set_cookie( HINT_COOKIE, '1', YEAR_IN_SECONDS );
	}
}
add_action( 'wporg_two_factor_provider_setup', __NAMESPACE__ . '\after_key_registered', 10, 2 );

/**
 * Forget this browser's passkey when its user has no keys left.
 *
 * @param int                       $user_id  The user a provider was deactivated for.
 * @param \Two_Factor_Provider|null $provider The provider.
 */
function after_key_deleted( $user_id, $provider ) {
	$user = $provider instanceof WebAuthn_Provider ? get_userdata( $user_id ) : false;

	if ( $user && get_current_user_id() === $user->ID && ! WebAuthn_Credential_Store::get_user_keys( $user ) ) {
		set_cookie( HINT_COOKIE, '', -YEAR_IN_SECONDS );
	}
}
add_action( 'wporg_two_factor_provider_deactivated', __NAMESPACE__ . '\after_key_deleted', 10, 2 );

/**
 * Set or remove one of this module's cookies, across the sites that share the login.
 *
 * @param string $name     The name of the cookie.
 * @param string $value    The value. Empty to remove the cookie.
 * @param int    $lifetime The number of seconds the cookie lasts.
 */
function set_cookie( $name, $value, $lifetime ) {
	// The rest of the request sees the cookie as the next one will.
	if ( '' === $value ) {
		unset( $_COOKIE[ $name ] );
	} else {
		$_COOKIE[ $name ] = $value;
	}

	if ( headers_sent() || ! apply_filters( 'send_auth_cookies', true, 0, 0, 0, '', '' ) ) {
		return;
	}

	// @codeCoverageIgnoreStart
	setcookie(
		$name,
		$value,
		array(
			'expires'  => time() + $lifetime,
			'path'     => '/',
			'domain'   => (string) COOKIE_DOMAIN,
			'secure'   => is_ssl(),
			'httponly' => false, // The login script reads and removes the hint.
			'samesite' => 'Lax',
		)
	);
	// @codeCoverageIgnoreEnd
}

/**
 * Let a browser opt in to, or out of, passkey login while it's being tested: `?passkey-tester=1` or `=0`.
 */
function set_tester_cookie() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Changes what the visitor's own browser is offered.
	if ( ! isset( $_GET['passkey-tester'] ) || 'testers' !== get_mode() ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- See above.
	if ( '1' === $_GET['passkey-tester'] ) {
		set_cookie( TESTER_COOKIE, '1', YEAR_IN_SECONDS );
	} else {
		set_cookie( TESTER_COOKIE, '', -YEAR_IN_SECONDS );
	}
}
add_action( 'init', __NAMESPACE__ . '\set_tester_cookie' );

/**
 * Whether the login page opens the browser's passkey prompt by itself.
 *
 * Only for a browser that has used a passkey here, and only on a fresh visit: not after a failed login,
 * not right after logging out, and not inside the "your session expired" dialog.
 *
 * @return bool
 */
function should_prompt_on_load() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only decides whether a prompt opens.
	return 'auto' === get_mode()
		&& ! empty( $_COOKIE[ HINT_COOKIE ] )
		&& empty( $_COOKIE[ SKIP_COOKIE ] )
		&& 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? '' )
		&& ! isset( $_GET['loggedout'] )
		&& ! isset( $_REQUEST['interim-login'] );
	// phpcs:enable
}

/**
 * Print the passkey fields into the login form, and load the script that fills them.
 *
 * Both the login theme and core's `wp-login.php` fire this inside the form.
 */
function render_login_form_fields() {
	if ( ! is_offered() ) {
		return;
	}

	$state = state();

	// The login form has to work when passkeys can't.
	try {
		$options = get_request_options();
	} catch ( \Throwable $exception ) {
		return;
	}

	printf(
		'<input type="hidden" name="%s" value="" /><input type="hidden" name="%s" value="" />',
		esc_attr( RESPONSE_FIELD ),
		esc_attr( CHALLENGE_FIELD )
	);

	if ( $state['password_token'] ) {
		printf(
			'<input type="hidden" name="%s" value="%s" />',
			esc_attr( PASSWORD_TOKEN_FIELD ),
			esc_attr( $state['password_token'] )
		);
	}

	// Core's login page has no place below its form, so the button starts here and the script moves it.
	if ( did_action( 'login_init' ) ) {
		render_login_button();
	}

	$settings = array(
		'options'           => $options,
		'optionsUrl'        => rest_url( 'wporg-two-factor/1.0/passkey-login-options' ),
		'promptOnLoad'      => should_prompt_on_load(),
		'passwordStep'      => (bool) $state['password_token'],
		'unknownCredential' => $state['unknown_credential'],
		'responseField'     => RESPONSE_FIELD,
		'challengeField'    => CHALLENGE_FIELD,
		'hintCookie'        => HINT_COOKIE,
		'cookieDomain'      => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
		'l10n'              => array(
			'failed' => __( 'That passkey could not be used. Please try again, or log in with your username and password.', 'wporg' ),
		),
	);

	wp_enqueue_style( 'wporg-passkey-login', plugins_url( 'style.css', __FILE__ ), array(), filemtime( __DIR__ . '/style.css' ) );
	wp_enqueue_script( 'wporg-passkey-login', plugins_url( 'script.js', __FILE__ ), array(), filemtime( __DIR__ . '/script.js' ), true );

	// Not `wp_localize_script()`, which turns the booleans into strings.
	wp_add_inline_script(
		'wporg-passkey-login',
		'window.wporgPasskeyLogin = ' . wp_json_encode( $settings, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . ';',
		'before'
	);
}
add_action( 'login_form', __NAMESPACE__ . '\render_login_form_fields' );

/**
 * Print the button that opens the browser's passkey prompt.
 *
 * It's how a passkey on a phone or a security key is reached, which autofill doesn't offer by itself.
 * It stays hidden until the script knows that the browser supports passkeys.
 */
function render_login_button() {
	if ( ! is_offered() || state()['password_token'] ) {
		return;
	}

	// Core's login page got its button with the fields.
	if ( doing_action( 'wporg_login_after_form' ) && did_action( 'login_init' ) ) {
		return;
	}

	printf(
		'<p class="wporg-passkey-login" hidden><button type="button" class="button button-secondary wporg-passkey-login__button">%s</button><span class="wporg-passkey-login__message" role="alert"></span></p>',
		esc_html__( 'Log in with a passkey', 'wporg' )
	);
}
add_action( 'wporg_login_after_form', __NAMESPACE__ . '\render_login_button' );

/**
 * Keep the login form from shaking when it asks for the password after a key.
 *
 * @param string[] $codes The error codes that shake the form.
 * @return string[]
 */
function filter_shake_error_codes( $codes ) {
	if ( state()['password_token'] ) {
		$codes = array_diff( $codes, array( 'empty_password' ) );
	}

	return $codes;
}
add_filter( 'shake_error_codes', __NAMESPACE__ . '\filter_shake_error_codes' );

/**
 * Register the route that issues a new challenge, for login pages that were left open.
 */
function register_rest_routes() {
	register_rest_route(
		'wporg-two-factor/1.0',
		'/passkey-login-options',
		array(
			'methods'             => 'POST',
			'permission_callback' => __NAMESPACE__ . '\is_offered',
			'callback'            => static function () {
				$response = new \WP_REST_Response( get_request_options() );
				$response->header( 'Cache-Control', 'no-store' );

				return $response;
			},
		)
	);
}
add_action( 'rest_api_init', __NAMESPACE__ . '\register_rest_routes' );
