<?php
/**
 * The WebAuthn provider, customized for WordPress.org.
 *
 * @package WordPressdotorg\Two_Factor
 */

namespace WordPressdotorg\Two_Factor;

use Two_Factor_Core;
use WildWolf\WordPress\TwoFactorWebAuthn\WebAuthn_Provider as TwoFactor_Provider_WebAuthn; // \TwoFactor_Provider_WebAuthn is marked final.
use function WordPressdotorg\Two_Factor\{ after_provider_setup, after_provider_deactivated };

/**
 * Extends the TwoFactor_Provider_WebAuthn class for WordPress.org needs.
 */
class WPORG_TwoFactor_Provider_WebAuthn extends TwoFactor_Provider_WebAuthn {
	/**
	 * Whether to answer `is_available_for_user()` from the object cache.
	 *
	 * @var bool
	 */
	public static $use_caching = true;

	/**
	 * Use the parent class as the "key" in the Two Factor UI.
	 */
	public function get_key() {
		return parent::class;
	}

	/**
	 * Override the parent constructor to allow for adding filters early.
	 *
	 * This would be ideal as a `__construct()` method, but the parent is final and $instance is private.
	 */
	public static function get_instance() {
		static $instance = false;
		if ( ! $instance ) {
			$instance = new static();
		}

		// Add the custom filters needed for this class.
		static $filters_added = false;
		if ( ! $filters_added ) {
			$filters_added = true;

			$instance->add_filters();
		}

		return $instance;
	}

	/**
	 * Check if the provider is available for the given user.
	 *
	 * This method includes caching for WordPress.org, as it's called on most pageloads.
	 *
	 * @param \WP_User $user The user to check.
	 * @return bool
	 */
	public function is_available_for_user( $user ) {
		$is_available = wp_cache_get( 'webauthn:' . $user->ID, 'users', false, $found );
		if ( $found && self::$use_caching ) {
			return $is_available;
		}

		$is_available = parent::is_available_for_user( $user );

		wp_cache_set( 'webauthn:' . $user->ID, $is_available, 'users', HOUR_IN_SECONDS );

		return $is_available;
	}

	/**
	 * See https://github.com/sjinks/wp-two-factor-provider-webauthn/pull/468
	 *
	 * @return string
	 */
	public function get_alternative_provider_label() {
		return __( 'Use your security key', 'wporg' );
	}

	/**
	 * Add some filters to watch for WebAuthn events.
	 */
	public function add_filters() {
		// Clear the cache when a user is updated.
		add_action( 'wp_ajax_webauthn_preregister', array( $this, 'webauthn_ajax_request' ), 1 );
		add_action( 'wp_ajax_webauthn_register', array( $this, 'webauthn_ajax_request' ), 1 );
		add_action( 'wp_ajax_webauthn_delete_key', array( $this, 'webauthn_ajax_request' ), 1 );
		add_action( 'wp_ajax_webauthn_rename_key', array( $this, 'webauthn_ajax_request' ), 1 );

		// Disable the admin UI if it needs revalidation.
		add_action( 'show_user_security_settings', array( $this, 'show_user_security_settings' ), -1 );

		// Disable EdDSA support for keys, to enable Android NFC to work with modern keys.
		add_action( 'wp_ajax_webauthn_preregister', array( $this, 'remove_eddsa_alg' ), 1 );

		// Extend the session revalidation after registering a new key.
		add_action( 'wp_ajax_webauthn_register', array( $this, 'extend_revalidation' ), 1 );

		// Deactivate the session 2fa status after deleting keys if they don't have TOTP setup.
		add_action( 'wp_ajax_webauthn_delete_key', array( $this, 'delete_key' ), 1 );
	}

	/**
	 * Force the user to revalidate their 2FA if they're updating their WebAuthn keys.
	 *
	 * This is pending an upstream PR for the revalidation.
	 */
	public function webauthn_ajax_request() {
		// Disable caching while we're making WebAuthn requests.
		self::$use_caching = false;

		// Check the users session is still active and 2FA revalidation isn't required.
		if ( ! Two_Factor_Core::current_user_can_update_two_factor_options() ) {
			wp_send_json_error( 'Your session has expired. Please refresh the page and try again.' );
		}

		// Clear the caches for this class after the request is finished.
		add_action( 'shutdown', array( $this, 'clear_cache' ) );
	}

	/**
	 * Wrap the additional providers in a disabled fieldset if the user needs to revalidate.
	 *
	 * This is pending an upstream PR.
	 */
	public function show_user_security_settings() {
		$show_2fa_options = Two_Factor_Core::current_user_can_update_two_factor_options();
		if ( ! $show_2fa_options ) {
			// TODO: Perhaps the Core UI should extend it's `<fieldset>` to wrap the additional providers?
			echo '<fieldset disabled="disabled">';
			add_action(
				'show_user_security_settings',
				static function () {
					echo '</fieldset>';
				},
				1001
			);
		}
	}

	/**
	 * Extend the session revalidation after registering a new key.
	 */
	public function extend_revalidation() {
		ob_start(
			function ( $output ) {
				$json = json_decode( $output, true );
				if ( ! empty( $json['success'] ) ) {
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The WebAuthn plugin verified the nonce before reporting success.
					$user_id = absint( $_REQUEST['user_id'] ?? 0 );

					after_provider_setup( $user_id, $this );
					Passkey_Login\after_key_registered( $user_id );
				}

				return $output;
			}
		);
	}

	/**
	 * Fire the deactivation callback once a key is deleted.
	 */
	public function delete_key() {
		ob_start(
			static function ( $output ) {
				$json = json_decode( $output, true );
				if ( ! empty( $json['success'] ) ) {
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The WebAuthn plugin verified the nonce before reporting success.
					$user_id = absint( $_REQUEST['user_id'] ?? 0 );

					after_provider_deactivated( $user_id );
					Passkey_Login\after_key_deleted( $user_id );
				}

				return $output;
			}
		);
	}

	/**
	 * Resolve Android NFC Security Key issues when a newer key is registered through a desktop client.
	 *
	 * This disables EdDSA (aka. ES25519) support, which Android NFC appears to lack.
	 *
	 * @see https://github.com/sjinks/wp-two-factor-provider-webauthn/issues/221#issuecomment-1539543124
	 */
	public function remove_eddsa_alg() {
		ob_start(
			static function ( $output ) {
				$json = json_decode( $output );

				if ( $json && ! empty( $json->data->options->pubKeyCredParams ) ) {
					$json->data->options->pubKeyCredParams = array_values(
						wp_list_filter(
							$json->data->options->pubKeyCredParams,
							array( 'alg' => -8 ),
							'NOT'
						)
					);

					$output = wp_json_encode( $json );
				}

				return $output;
			}
		);
	}

	/**
	 * Forget whether the provider is available for the current user.
	 */
	public function clear_cache() {
		wp_cache_delete( 'webauthn:' . get_current_user_id(), 'users' );
	}
}
