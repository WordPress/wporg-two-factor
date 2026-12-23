<?php
/**
 * Mimics w.org for developing and testing wporg-two-factor.
 *
 * @package WordPressdotorg\Two_Factor
 */

if ( ! function_exists( 'is_special_user' ) ) {
	global $supes, $super_admins;
	$supes = array(
		'admin',
	);

	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Mimics w.org, which defines its super admins this way.
	$super_admins = array_merge( $supes );

	/**
	 * Mimics the w.org check for users with elevated privileges.
	 *
	 * @param int $user_id The user ID.
	 * @return bool
	 */
	function is_special_user( $user_id ) {
		$user = get_userdata( $user_id );
		return in_array( $user->user_login, $GLOBALS['supes'], true );
	}
}

// Mimics being behind the w.org proxy, where features that aren't launched yet can be tested.
define( 'WPORG_PROXIED_REQUEST', true );

require_once __DIR__ . '/pub/mu-plugins/loader.php';

// Dev site only. wp-env defines WP_TESTS_DOMAIN there too, so look for the PHPUnit bootstrap instead.
if ( ! function_exists( 'tests_add_filter' ) ) {
	// Enable dummy provider for convenience when running locally.
	add_filter(
		'two_factor_providers',
		static function ( $providers ) {
			$providers['Two_Factor_Dummy'] = TWO_FACTOR_DIR . 'providers/class-two-factor-dummy.php';

			return $providers;
		},
		100
	); // Must run _after_ wporg-two-factor.

	// The WebAuthn plugin expects https, which wp-env doesn't serve.
	add_filter(
		'webauthn_app_id',
		static function () {
			return untrailingslashit( home_url() );
		}
	);

	// Its second-factor prompt refuses to work over http too, though browsers allow it on localhost. URLs stay on http.
	$keep_http = static function ( $url ) {
		return preg_replace( '#^https:#', 'http:', $url );
	};
	add_action(
		'login_header',
		static function () use ( $keep_http ) {
			if ( ! is_ssl() ) {
				$_SERVER['HTTPS'] = 'on';
				add_filter( 'set_url_scheme', $keep_http );
				add_action(
					'login_footer',
					static function () use ( $keep_http ) {
						unset( $_SERVER['HTTPS'] );
						remove_filter( 'set_url_scheme', $keep_http );

						// For keys from before WebAuthn. Browsers only accept it with https.
						wp_add_inline_script( 'webauthn-login', 'delete tfa_webauthn.options.extensions;', 'before' );
					},
					0
				);
			}
		}
	);

	if ( ! function_exists( 'wporg_encryption_keys' ) ) {
		/**
		 * Mimics the w.org encryption keys, without which the TOTP provider saves an empty secret.
		 *
		 * @return WordPressdotorg\MU_Plugins\Encryption\HiddenString[]
		 */
		function wporg_encryption_keys() {
			static $keys = array();

			if ( ! $keys ) {
				$key  = new WordPressdotorg\MU_Plugins\Encryption\HiddenString( hash( 'sha256', 'wp-env', true ) );
				$keys = array(
					'default'    => $key,
					'two-factor' => $key,
				);
			}

			return $keys;
		}
	}
}

// Mimics `mu-plugins/main-network/site-support.php`.
add_action(
	'init',
	static function () {
		if ( ! function_exists( 'bbp_get_user_slug' ) ) {
			return;
		}

		// e.g., https://wordpress.org/support/users/foo/edit/account/, the account screen.
		add_rewrite_rule(
			bbp_get_user_slug() . '/([^/]+)/' . bbp_get_edit_slug() . '/account/?$',
			'index.php?' . bbp_get_user_rewrite_id() . '=$matches[1]&edit_account=1',
			'top'
		);

		// e.g., https://profiles.wordpress.org/foo/profile/security/, the onboarding screen.
		add_rewrite_rule(
			bbp_get_user_slug() . '/([^/]+)/profile/security/?$',
			'index.php?' . bbp_get_user_rewrite_id() . '=$matches[1]&edit_account=1',
			'top'
		);
	}
);

// The onboarding template lives in the profiles theme, so let the account screen render in its place.
add_action(
	'template_redirect',
	static function () {
		if ( ! function_exists( 'WordPressdotorg\Two_Factor\is_onboarding_page' ) || ! WordPressdotorg\Two_Factor\is_onboarding_page() ) {
			return;
		}

		// Users who already have 2FA keep the redirect away from onboarding.
		if ( ! Two_Factor_Core::is_user_using_two_factor( get_current_user_id() ) ) {
			remove_action( 'template_redirect', 'WordPressdotorg\Two_Factor\onboarding_template_page' );
		}
	},
	9
);
