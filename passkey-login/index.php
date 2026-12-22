<?php
/**
 * Passkey login: a passkey replaces the username, the password and the two-factor prompt.
 *
 * The login form posts the signed answer to wp-login.php like any other login, so redirects, "Remember me" and
 * single sign-on keep working.
 *
 * @package WordPressdotorg\Two_Factor
 */

declare( strict_types = 1 );

namespace WordPressdotorg\Two_Factor\Passkey_Login;

use WildWolf\WordPress\TwoFactorWebAuthn\{ Utils, WebAuthn_Credential_Store, WebAuthn_User };
use WildWolf\WordPress\TwoFactorWebAuthn\Vendor\MadWizard\WebAuthn\Credential\{ CredentialId, UserHandle };
use WildWolf\WordPress\TwoFactorWebAuthn\Vendor\MadWizard\WebAuthn\Format\ByteBuffer;
use WildWolf\WordPress\TwoFactorWebAuthn\Vendor\MadWizard\WebAuthn\Json\JsonConverter;
use WildWolf\WordPress\TwoFactorWebAuthn\Vendor\MadWizard\WebAuthn\Server\Authentication\{ AuthenticationContext, AuthenticationOptions };
use function WordPressdotorg\Two_Factor\get_edit_account_url;

defined( 'WPINC' ) || die();

/**
 * User meta with the IDs of the passkeys that may log in without the password, one row each.
 *
 * A passkey gets in when its owner was verified (fingerprint, face or PIN) while adding it, or while using it next to
 * the password. Otherwise whoever finds a security key without a PIN could set one, and log in with the key alone.
 *
 * @see https://www.w3.org/TR/webauthn-3/#abstract-opdef-credential-record-uvinitialized
 *
 * @var string
 */
const TRUSTED_META_KEY = '_wporg_2fa_passkey_login';

/**
 * How long a challenge can be answered, in seconds.
 *
 * @var int
 */
const CHALLENGE_LIFETIME = HOUR_IN_SECONDS;

/**
 * Prefix of the site transients that remember a verified passkey until its owner has entered the password. The hash of
 * a random token follows.
 *
 * @var string
 */
const VERIFIED_TRANSIENT = 'wporg_passkey_verified_';

/**
 * Name of the cookie that keeps the passkey dialog from opening by itself right after logging out.
 *
 * @var string
 */
const LOGGED_OUT_COOKIE = 'wporg_passkey_logged_out';

// Challenges that were used on one site must not work on another.
wp_cache_add_global_groups( 'wporg_passkey' );

/**
 * Whether people can log in with just a passkey.
 *
 * Passkeys are marked as trusted either way, so that existing ones work for everyone once the proxy check is removed.
 *
 * @return bool
 */
function is_enabled(): bool {
	return class_exists( Utils::class ) && defined( 'WPORG_PROXIED_REQUEST' ) && WPORG_PROXIED_REQUEST;
}

/**
 * Get the site's origin and relying party ID, as the WebAuthn plugin uses them for registering keys.
 *
 * @return AuthenticationContext
 */
function get_authentication_context(): AuthenticationContext {
	return Utils::create_webauthn_server()->startAuthentication( AuthenticationOptions::createForAnyUser() )->getContext();
}

/**
 * Create a challenge that can be recognized later without having been stored.
 *
 * @return string 16 random bytes, the expiry time in 8 bytes, and their signature in 32 bytes.
 */
function create_challenge(): string {
	$payload = random_bytes( 16 ) . pack( 'J', time() + CHALLENGE_LIFETIME );

	return $payload . sign_challenge( $payload );
}

/**
 * Sign the payload of a challenge.
 *
 * @param string $payload The random bytes and the expiry time.
 * @return string
 */
function sign_challenge( string $payload ): string {
	return hash_hmac( 'sha256', 'wporg-passkey-login|' . $payload, wp_salt( 'auth' ), true );
}

/**
 * Check that a challenge was created here and hasn't expired.
 *
 * @param string $challenge The challenge.
 * @return bool
 */
function is_valid_challenge( string $challenge ): bool {
	$payload = substr( $challenge, 0, 24 );

	return hash_equals( sign_challenge( $payload ), substr( $challenge, 24 ) ) &&
		unpack( 'J', $payload, 16 )[1] > time();
}

/**
 * Claim a challenge, so that its answer can't be used again.
 *
 * @param string $challenge The challenge.
 * @return bool False if it has been claimed before.
 */
function claim_challenge( string $challenge ): bool {
	$key = 'wporg_passkey_' . hash( 'sha256', $challenge );

	if ( wp_using_ext_object_cache() ) {
		return wp_cache_add( $key, 1, 'wporg_passkey', CHALLENGE_LIFETIME );
	}

	return ! get_site_transient( $key ) && set_site_transient( $key, 1, CHALLENGE_LIFETIME );
}

/**
 * Get what the browser needs to ask for a passkey.
 *
 * It is the same for everyone, so that it doesn't reveal anything about accounts.
 *
 * @return array{ challenge: string, rpId: string, lifetime: int }
 */
function get_request_options(): array {
	return array(
		'challenge' => ( new ByteBuffer( create_challenge() ) )->getBase64Url(),
		'rpId'      => get_authentication_context()->getRpId(),
		'lifetime'  => CHALLENGE_LIFETIME,
	);
}

/**
 * Send a new challenge to a login form that has been open for a while.
 *
 * @codeCoverageIgnore
 */
function send_request_options(): void {
	if ( is_enabled() ) {
		nocache_headers();
		wp_send_json( get_request_options() );
	}
}
add_action( 'login_form_passkey_challenge', __NAMESPACE__ . '\send_request_options' );

/**
 * Add passkeys to the login form, on wp-login.php as well as in the login theme.
 */
function enqueue_assets(): void {
	if ( ! is_enabled() ) {
		return;
	}

	wp_enqueue_style( 'wporg-passkey-login', plugins_url( 'style.css', __FILE__ ), array(), (string) filemtime( __DIR__ . '/style.css' ) );
	wp_enqueue_script( 'wporg-passkey-login', plugins_url( 'script.js', __FILE__ ), array(), (string) filemtime( __DIR__ . '/script.js' ), true );
	wp_localize_script(
		'wporg-passkey-login',
		'wporgPasskeyLogin',
		array(
			'options' => get_request_options(),
			'l10n'    => array(
				'button' => __( 'Log in with a passkey', 'wporg' ),
				'busy'   => __( 'Logging in…', 'wporg' ),
				'failed' => __( 'That didn’t go through. Try again, or log in with your password. No passkey yet? Log in, then create one in your account settings.', 'wporg' ),
			),
		)
	);
}
add_action( 'login_form', __NAMESPACE__ . '\enqueue_assets' );

/**
 * Log in with the passkey that was posted with the login form.
 *
 * Only runs on wp-login.php, so that a passkey is never accepted through XML-RPC, the REST API and the like.
 */
function handle_login(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- The passkey signed a challenge from this site, and the origin is checked.
	if ( ! isset( $_POST['wporg_passkey'] ) || ! is_string( $_POST['wporg_passkey'] ) || ! is_enabled() ) {
		return;
	}

	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Signed, so it must not be altered. The WebAuthn library validates it.
	$user = verify_passkey( wp_unslash( $_POST['wporg_passkey'] ) );
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	// The checks for blocked accounts only look at the username they are given, so it has to be known before they run.
	add_action(
		'wp_authenticate',
		static function ( &$user_login ) use ( $user ): void {
			$user_login = is_wp_error( $user ) ? '' : $user->user_login;
		}
	);

	add_filter(
		'authenticate',
		static function ( $authenticated, $user_login ) use ( $user ) {
			// Another check already refused this account.
			if ( is_wp_error( $authenticated ) ) {
				return $authenticated;
			}

			if ( ! is_wp_error( $user ) ) {
				// Core sanitizes usernames. If that turned it into another one, the wrong account was checked above.
				$checked = get_user_by( 'login', $user_login );
				$user    = $checked && $checked->ID === $user->ID ? $user : get_generic_error();
			}

			if ( ! is_wp_error( $user ) ) {
				/** This filter is documented in wp-includes/user.php */
				$user = apply_filters( 'wp_authenticate_user', $user, '' );
			}

			if ( is_wp_error( $user ) ) {
				// Without a username, Core would look at the login cookie and replace this error.
				remove_filter( 'authenticate', 'wp_authenticate_cookie', 30 );
			} else {
				skip_two_factor_prompt( $user );
			}

			/**
			 * Fires when someone used a passkey on the login form, or the password that it needed once.
			 *
			 * @param string $outcome `logged_in`, `logged_in_with_password`, or the error code.
			 */
			do_action( 'wporg_two_factor_passkey_login', is_wp_error( $user ) ? $user->get_error_code() : 'logged_in' );

			return $user;
		},
		19, // After the checks for blocked accounts, before Core looks at the password.
		2
	);
}
add_action( 'login_form_login', __NAMESPACE__ . '\handle_login' );

/**
 * Find out who a signed answer belongs to.
 *
 * @param string $answer The JSON-encoded answer from the browser.
 * @return \WP_User|\WP_Error The user it logs in, or why it doesn't.
 */
function verify_passkey( string $answer ) {
	$context = get_authentication_context();

	// Browsers always name the page a form was posted from. This keeps other sites from logging someone into a foreign account.
	if ( $context->getOrigin()->toString() !== sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ?? '' ) ) ) {
		return get_generic_error();
	}

	try {
		$credential  = JsonConverter::decodeAssertionString( $answer );
		$response    = $credential->getResponse()->asAssertionResponse();
		$client_data = json_decode( $response->getClientDataJson(), true );
		$challenge   = ByteBuffer::fromBase64Url( $response->getParsedClientData()->getChallenge() );

		// The library doesn't look at `crossOrigin`, and accepts answers without a user handle.
		if (
			! is_valid_challenge( $challenge->getBinaryString() ) ||
			! empty( $client_data['crossOrigin'] ) ||
			! $response->getUserHandle()
		) {
			return get_generic_error();
		}

		$store         = new WebAuthn_Credential_Store();
		$credential_id = CredentialId::fromBuffer( $credential->getRawId() );

		// The script makes the browser forget this passkey, so don't mistake a database error for a deleted one.
		if ( ! $store->get_credential_by_id( $credential_id ) && ! $GLOBALS['wpdb']->last_error ) {
			return new \WP_Error(
				'passkey_unknown',
				sprintf(
					'<span data-unknown-passkey="%s">%s</span>',
					esc_attr( $credential_id->toString() ),
					__( 'We don’t recognize that passkey. It may have been removed from your account. Please log in with your password.', 'wporg' )
				)
			);
		}

		$context = new AuthenticationContext( $challenge, $context->getOrigin(), $context->getRpId(), null );
		$context->setUserVerificationRequired( true );
		Utils::create_webauthn_server()->finishAuthentication( $credential, $context );
	} catch ( \Throwable $e ) {
		return get_generic_error();
	}

	if ( ! claim_challenge( $challenge->getBinaryString() ) ) {
		return get_generic_error();
	}

	$user = WebAuthn_User::get_user_by_handle( UserHandle::fromBuffer( $response->getUserHandle() ) );
	if ( ! $user || ! $user->exists() ) {
		return get_generic_error();
	}

	if ( ! has_passkeys( $user ) ) {
		return new \WP_Error( 'passkey_disabled', __( 'Passkeys are turned off for your account. Log in with your password to turn them back on.', 'wporg' ) );
	}

	$store->update_last_used_date( $credential_id, time() );

	return is_trusted( $user->ID, $credential_id->toString() ) ? $user : ask_for_password( $user, $credential_id->toString() );
}

/**
 * Ask for the password that a passkey needs once, and remember that the passkey itself was just verified.
 *
 * @see handle_password_after_passkey()
 *
 * @param \WP_User $user          The user the passkey belongs to.
 * @param string   $credential_id The ID of the passkey.
 * @return \WP_Error
 */
function ask_for_password( \WP_User $user, string $credential_id ): \WP_Error {
	$token = wp_generate_password( 32, false );
	set_site_transient(
		VERIFIED_TRANSIENT . hash( 'sha256', $token ),
		array(
			'user_id'       => $user->ID,
			'credential_id' => $credential_id,
		),
		10 * MINUTE_IN_SECONDS
	);
	keep_token_in_form( $token );

	// With this and the error code, Core fills in the username and focuses the password.
	$_POST['log'] = wp_slash( $user->user_login );

	// Nothing went wrong, so it shouldn't look like it.
	add_filter( 'shake_error_codes', '__return_empty_array' );

	return new \WP_Error( 'empty_password', __( 'Your passkey works. Enter your password this one time, and from then on the passkey is all you need.', 'wporg' ), 'message' );
}

/**
 * Have the login form send the token along with the password.
 *
 * @param string $token The token.
 */
function keep_token_in_form( string $token ): void {
	add_action(
		'login_form',
		static function () use ( $token ): void {
			printf( '<input type="hidden" name="wporg_verified_passkey" value="%s">', esc_attr( $token ) );
		}
	);
}

/**
 * Don't ask for the passkey again when it was verified right before the password.
 */
function handle_password_after_passkey(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only makes a difference once the password was checked, and can't be guessed.
	$token = isset( $_POST['wporg_passkey'] ) ? '' : sanitize_text_field( wp_unslash( $_POST['wporg_verified_passkey'] ?? '' ) );
	if ( ! $token || ! is_enabled() ) {
		return;
	}

	// For another try, if the password is wrong.
	keep_token_in_form( $token );

	$transient = VERIFIED_TRANSIENT . hash( 'sha256', $token );

	add_filter(
		'authenticate',
		static function ( $user ) use ( $transient ) {
			$verified = get_site_transient( $transient );

			if (
				$user instanceof \WP_User &&
				$verified &&
				$verified['user_id'] === $user->ID &&
				has_passkeys( $user ) &&
				delete_site_transient( $transient )
			) {
				trust( $user->ID, $verified['credential_id'] );
				skip_two_factor_prompt( $user );

				/** This action is documented in passkey-login/index.php */
				do_action( 'wporg_two_factor_passkey_login', 'logged_in_with_password' );
			}

			return $user;
		},
		30 // After Core checked the password, before the Two Factor plugin prepares its prompt.
	);
}
add_action( 'login_form_login', __NAMESPACE__ . '\handle_password_after_passkey' );

/**
 * Whether a user has passkeys, and hasn't turned them off.
 *
 * @param \WP_User $user The user.
 * @return bool
 */
function has_passkeys( \WP_User $user ): bool {
	$providers = \Two_Factor_Core::get_available_providers_for_user( $user );

	return ! is_wp_error( $providers ) && isset( $providers['TwoFactor_Provider_WebAuthn'] );
}

/**
 * Get the error for everything that people can only solve by trying again.
 *
 * @return \WP_Error
 */
function get_generic_error(): \WP_Error {
	return new \WP_Error( 'passkey_failed', __( 'We couldn’t log you in with that passkey. Please try again, or use your password.', 'wporg' ) );
}

/**
 * Tell the Two Factor plugin that a user who is logging in has already used their passkey, so that it doesn't ask again.
 *
 * Versions of the plugin without this filter show their prompt.
 *
 * @param \WP_User $user The user whose passkey was verified.
 */
function skip_two_factor_prompt( \WP_User $user ): void {
	add_filter(
		'two_factor_pre_authenticated_provider',
		static fn( $provider_key, \WP_User $logging_in ) => $logging_in->ID === $user->ID ? 'TwoFactor_Provider_WebAuthn' : $provider_key,
		10,
		2
	);
}

/**
 * Keep the passkey dialog from opening by itself for a moment, so that logging out doesn't offer to log right back in.
 *
 * @codeCoverageIgnore
 */
function set_logged_out_cookie(): void {
	setcookie(
		LOGGED_OUT_COOKIE,
		'1',
		array(
			'expires'  => time() + 10,
			'path'     => '/',
			'domain'   => (string) COOKIE_DOMAIN,
			'secure'   => is_ssl(),
			'samesite' => 'Lax',
		)
	);
}
add_action( 'wp_logout', __NAMESPACE__ . '\set_logged_out_cookie' );

/**
 * Whether a passkey may log in without the password.
 *
 * @param int    $user_id       The user the passkey belongs to.
 * @param string $credential_id The ID of the passkey.
 * @return bool
 */
function is_trusted( int $user_id, string $credential_id ): bool {
	return in_array( $credential_id, get_user_meta( $user_id, TRUSTED_META_KEY, false ), true );
}

/**
 * Let a passkey log in without the password.
 *
 * @param int    $user_id       The user the passkey belongs to.
 * @param string $credential_id The ID of the passkey.
 */
function trust( int $user_id, string $credential_id ): void {
	if ( ! is_trusted( $user_id, $credential_id ) ) {
		add_user_meta( $user_id, TRUSTED_META_KEY, $credential_id );
	}
}

/**
 * Ask for the password again after it was reset or changed, so that an intruder's passkey can't get back in on its own.
 *
 * @param string   $password The new password.
 * @param int      $user_id  The user whose password was set.
 * @param \WP_User $old_user The user before that.
 */
function distrust_after_new_password( string $password, int $user_id, \WP_User $old_user ): void {
	// Core also sets the password during a login, to renew an outdated hash of the same password.
	if ( wp_password_needs_rehash( $old_user->user_pass, $user_id ) && wp_check_password( $password, $old_user->user_pass, $user_id ) ) {
		return;
	}

	delete_user_meta( $user_id, TRUSTED_META_KEY );

	// Whoever got to the two-factor prompt with the old password could still answer it, and have their passkey trusted again.
	\Two_Factor_Core::delete_login_nonce( $user_id );
}
add_action( 'wp_set_password', __NAMESPACE__ . '\distrust_after_new_password', 10, 3 );

/**
 * Tell a user that a passkey was added to their account, since it is a way in.
 *
 * @param \WP_User $user The user the passkey belongs to.
 * @param string   $name The name of the passkey.
 */
function send_added_email( \WP_User $user, string $name ): void {
	$switched_locale = switch_to_user_locale( $user->ID );

	wp_mail(
		$user->user_email,
		__( 'A passkey was added to your WordPress.org account', 'wporg' ),
		sprintf(
			/* translators: 1: Username, 2: Name of the passkey, 3: URL of the password reset screen, 4: URL of the account settings, 5: Support email address. */
			__(
				'Hi %1$s,

“%2$s” can now be used to log in to your WordPress.org account.

If you added this passkey, there is nothing else to do.

If this wasn’t you, reset your password right away:
%3$s

Then log in and delete the passkey in your account settings:
%4$s

If you can’t log in with your new password, because you are asked for a passkey you don’t have, please contact %5$s.',
				'wporg'
			),
			$user->user_login,
			$name,
			wp_lostpassword_url(),
			add_query_arg( 'screen', 'webauthn', get_edit_account_url( $user ) ),
			'forum-password-resets@wordpress.org'
		)
	);

	if ( $switched_locale ) {
		restore_previous_locale();
	}
}
