<?php
/**
 * REST API endpoints and user fields for the settings block.
 *
 * @package WordPressdotorg\Two_Factor
 */

namespace WordPressdotorg\Two_Factor;

use Two_Factor_Core, Two_Factor_Totp, Two_Factor_Backup_Codes;
use WildWolf\WordPress\TwoFactorWebAuthn\{ WebAuthn_Credential_Store };
use WP_REST_Server, WP_REST_Request, WP_Error, WP_User;
use function WordPressdotorg\Security\SVNPasswords\{ set_svn_password, get_svn_password_creation_date };

defined( 'WPINC' ) || die();

/**
 * Register/Output some REST-API calls to be pre-loaded.
 *
 * This prevents the browser having to make the HTTP call before the React UI can be ready.
 * This duplicates block_editor_rest_api_preload() as there is no generic function for performing this preloading.
 * WARNING: This will output Javascript immediately if called during the page load if the wp-api-fetch script has already been output.
 *
 * @codeCoverageIgnore
 *
 * @param array $preload_paths The REST API paths to be pre-loaded, must include prefixed slash.
 * @return void
 */
function preload_api_requests( array $preload_paths ): void {
	global $post, $wp_scripts, $wp_styles;

	/*
	 * Ensure the global $post, $wp_scripts, and $wp_styles remain the same after
	 * API data is preloaded.
	 * Because API preloading can call the_content and other filters, plugins
	 * can unexpectedly modify the global $post or enqueue assets which are not
	 * intended for the block editor.
	 */
	$backup_global_post = ! empty( $post ) ? clone $post : $post;
	$backup_wp_scripts  = ! empty( $wp_scripts ) ? clone $wp_scripts : $wp_scripts;
	$backup_wp_styles   = ! empty( $wp_styles ) ? clone $wp_styles : $wp_styles;

	$preload_data = array_reduce(
		$preload_paths,
		'rest_preload_api_request',
		array()
	);

	// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the globals as they were before API preloading.
	$post       = $backup_global_post;
	$wp_scripts = $backup_wp_scripts;
	$wp_styles  = $backup_wp_styles;
	// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited

	$preload_js = sprintf(
		'wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( %s ) );',
		wp_json_encode( $preload_data )
	);

	// The script may have already been printed. In that case, add the pre-loading inline now.
	if ( wp_script_is( 'wp-api-fetch', 'done' ) ) {
		wp_print_inline_script_tag( $preload_js );
	} else {
		wp_enqueue_script( 'wp-api-fetch' );
		wp_add_inline_script(
			'wp-api-fetch',
			$preload_js,
			'after'
		);
	}
}

/**
 * Register the rest-api endpoints required for this provider.
 */
function register_rest_routes(): void {
	register_rest_route(
		'wporg-two-factor/1.0',
		'/totp-setup',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\rest_get_totp_setup',
			'permission_callback' => static function ( $request ) {
				return current_user_can( 'edit_user', (int) $request['user_id'] );
			},
			'args'                => array(
				'user_id' => array(
					'required' => true,
					'type'     => 'number',
				),
			),
		),
	);

	register_rest_route(
		'wporg-two-factor/1.0',
		'/provider-status',
		array(
			'methods'             => WP_REST_Server::EDITABLE,
			'callback'            => __NAMESPACE__ . '\rest_update_provider_status',
			'permission_callback' => static function ( $request ) {
				return Two_Factor_Core::rest_api_can_edit_user_and_update_two_factor_options( $request['user_id'] );
			},
			'args'                => array(
				'user_id'  => array(
					'required'          => true,
					'type'              => 'number',
					'sanitize_callback' => 'absint',
					'validate_callback' => static function ( $user_id ) {
						return get_userdata( $user_id ) instanceof WP_User;
					},
				),

				'provider' => array(
					'required'          => true,
					'type'              => 'string',
					'validate_callback' => static function ( $provider ) {
						$valid_providers = Two_Factor_Core::get_providers();
						return is_string( $provider ) && array_key_exists( $provider, $valid_providers );
					},
				),

				'status'   => array(
					'required'          => true,
					'type'              => 'string',
					'validate_callback' => static function ( $status ) {
						return 'enable' === $status || 'disable' === $status;
					},
				),
			),
		),
	);

	register_rest_route(
		'wporg-two-factor/1.0',
		'/generate-svn-password',
		array(
			'methods'             => WP_REST_Server::EDITABLE,
			'callback'            => static function ( $request ) {
				$user = get_userdata( $request['user_id'] );

				// Local environment doesn't have the SVN password system, just mock it.
				if ( ! function_exists( 'WordPressdotorg\Security\SVNPasswords\set_svn_password' ) ) {
					return 'Local Development: SVN Password system unavailable.';
				}

				return array(
					'svn_password' => set_svn_password( $user->ID ),
				);
			},
			'permission_callback' => static function ( $request ) {
				return Two_Factor_Core::rest_api_can_edit_user_and_update_two_factor_options( $request['user_id'] );
			},
			'args'                => array(
				'user_id' => array(
					'required'          => true,
					'type'              => 'number',
					'sanitize_callback' => 'absint',
					'validate_callback' => static function ( $user_id ) {
						return get_userdata( $user_id ) instanceof WP_User;
					},
				),
			),
		),
	);
}
add_action( 'rest_api_init', __NAMESPACE__ . '\register_rest_routes' );

/**
 * Rest API endpoint for supplying data needed to set up TOTP.
 *
 * @param WP_REST_Request $request The request, which names the user in `user_id`.
 * @return array
 */
function rest_get_totp_setup( WP_REST_Request $request ): array {
	$user_id = absint( $request['user_id'] );
	$user    = get_user_by( 'id', $user_id );
	$key     = Two_Factor_Totp::generate_key();

	return array(
		'secret_key'  => $key,
		'qr_code_url' => Two_Factor_Totp::generate_qr_code_url( $user, $key ),
	);
}

/**
 * Update a 2FA provider status.
 *
 * @param WP_REST_Request $request The request, with the `user_id`, `provider` and `status` parameters.
 * @return bool|WP_Error
 */
function rest_update_provider_status( WP_REST_Request $request ) {
	$user_id  = $request->get_param( 'user_id' );
	$provider = $request->get_param( 'provider' );
	$status   = $request->get_param( 'status' );

	switch ( $status ) {
		case 'enable':
			$result = Two_Factor_Core::enable_provider_for_user( $user_id, $provider );
			break;

		case 'disable':
			$result = Two_Factor_Core::disable_provider_for_user( $user_id, $provider );
			break;
	}

	return $result;
}

/**
 * Register any user meta that needs to be exposed.
 *
 * @codeCoverageIgnore
 */
function register_user_fields(): void {
	// Expose the `_new_email` user meta as a custom user field, for "The user has a pending email change".
	register_rest_field(
		'user',
		'pending_email',
		array(
			'get_callback'    => static function ( $user ) {
				return get_user_meta( $user['id'], '_new_email', true )['newemail'] ?? false;
			},
			'update_callback' => static function ( $value, $user ) {
				if ( '' === $value ) {
					delete_user_meta( $user->ID, '_new_email' );
					return true;
				}
			},
			'schema'          => array(
				'type'    => 'string',
				'context' => array( 'edit' ),
			),
		)
	);

	register_rest_field(
		'user',
		'2fa_required',
		array(
			'get_callback' => static function ( $user ) {
				return user_requires_2fa( get_userdata( $user['id'] ) );
			},
			'schema'       => array(
				'type'    => 'boolean',
				'context' => array( 'edit' ),
			),
		)
	);

	// Available providers are enabled _and_ configured.
	register_rest_field(
		'user',
		'2fa_available_providers',
		array(
			'get_callback' => static function ( $user ) {
				$providers = Two_Factor_Core::get_available_providers_for_user( get_userdata( $user['id'] ) );

				return is_wp_error( $providers ) ? array() : array_keys( $providers );
			},
			'schema'       => array(
				'type'    => 'array',
				'context' => array( 'edit' ),
			),
		)
	);

	register_rest_field(
		'user',
		'2fa_primary_provider',
		array(
			'get_callback' => static function ( $user ) {
				$provider = Two_Factor_Core::get_primary_provider_for_user( get_userdata( $user['id'] ) );

				return is_a( $provider, 'Two_Factor_Provider' ) ? $provider->get_key() : null;
			},
			'schema'       => array(
				'type'    => 'array',
				'context' => array( 'edit' ),
			),
		)
	);

	register_rest_field(
		'user',
		'2fa_backup_codes_remaining',
		array(
			'get_callback' => static function ( $user ) {
				return Two_Factor_Backup_Codes::codes_remaining_for_user( get_userdata( $user['id'] ) );
			},
			'schema'       => array(
				'type'    => 'int',
				'context' => array( 'edit' ),
			),
		)
	);

	register_rest_field(
		'user',
		'2fa_revalidation',
		array(
			'get_callback' => static function () {
				/*
				 * Note: This field is always about the authenticated user, NOT the user being requested.
				 *       This should likely be it's own endpoint, but it's here for now, to ensure that
				 *       when an admin is editing other users, they get prompted to update their 2FA as well.
				 */

				$status = Revalidation\get_status();
				if ( ! $status || ! $status['last_validated'] ) {
					return false;
				}

				return array(
					'revalidate_url' => Two_Factor_Core::get_user_two_factor_revalidate_url( true ),
					'expires_at'     => $status['expires_at'],
				);
			},
			'schema'       => array(
				'type'    => 'array',
				'context' => array( 'edit' ),
			),
		)
	);

	register_rest_field(
		'user',
		'2fa_webauthn_keys',
		array(
			'get_callback' => static function ( $user ) {
				$keys = WebAuthn_Credential_Store::get_user_keys( get_userdata( $user['id'] ) );

				array_walk(
					$keys,
					static function ( &$key ) use ( $user ) {
						$key->delete_nonce = wp_create_nonce( 'delete-key_' . $key->credential_id );
						$key->rename_nonce = wp_create_nonce( 'rename-key_' . $key->credential_id );
						$key->can_log_in   = Passkey_Login\is_trusted( $user['id'], $key->credential_id );

						// Remove unnecessary data.
						$key = array_intersect_key(
							(array) $key,
							array_flip( array( 'id', 'credential_id', 'name', 'added', 'last_used', 'delete_nonce', 'rename_nonce', 'can_log_in' ) )
						);
					}
				);

				return $keys;
			},
			'schema'       => array(
				'type'    => 'array',
				'context' => array( 'edit' ),
			),
		)
	);

	register_rest_field(
		'user',
		'2fa_webauthn_register_nonce',
		array(
			'get_callback' => static function ( $user ) {
				return wp_create_nonce( "webauthn-register_key_{$user[ 'id' ]}" );
			},
			'schema'       => array(
				'type'    => 'array',
				'context' => array( 'edit' ),
			),
		)
	);

	register_rest_field(
		'user',
		'svn_password_required',
		array(
			'get_callback' => static function ( $user ) {
				global $wpdb;

				$user = get_userdata( $user['id'] );
				if ( ! $user ) {
					return false;
				}

				// Committers, supes, etc. It's likely these users will need a SVN password.
				if ( function_exists( 'is_special_user' ) && is_special_user( $user->ID ) ) {
					return true;
				}

				// If it's a proxied request, show the UI although the user may not need a password.
				if ( defined( 'WPORG_PROXIED_REQUEST' ) && WPORG_PROXIED_REQUEST ) {
					return true;
				}

				// Plugin committers & Theme authors have this user meta set.
				if ( $user->has_plugins || $user->has_themes ) {
					return true;
				}

				return false;
			},
			'schema'       => array(
				'type'    => 'boolean',
				'context' => array( 'edit' ),
			),
		)
	);

	register_rest_field(
		'user',
		'svn_password_created',
		array(
			'get_callback' => static function ( $user ) {
				// Local environment doesn't have the SVN password system, just return false for that.
				if ( ! function_exists( 'WordPressdotorg\Security\SVNPasswords\get_svn_password_creation_date' ) ) {
					return false;
				}

				$svn_password_created_date = get_svn_password_creation_date( $user['id'] );
				if ( ! $svn_password_created_date ) {
					return false;
				}

				return $svn_password_created_date;
			},
			'schema'       => array(
				'type'    => array( 'boolean', 'string' ),
				'context' => array( 'edit' ),
			),
		)
	);

	register_rest_field(
		'user',
		'application_passwords',
		array(
			'get_callback' => static function ( $user ) {
				$passwords = \WP_Application_Passwords::get_user_application_passwords( $user['id'] );

				return array_values(
					array_map(
						static function ( $password ) {
							return array(
								'uuid'      => $password['uuid'],
								'name'      => $password['name'],
								'created'   => gmdate( 'c', $password['created'] ),
								'last_used' => $password['last_used'] ? gmdate( 'c', $password['last_used'] ) : null,
								'last_ip'   => $password['last_ip'] ? $password['last_ip'] : null,
							);
						},
						$passwords
					)
				);
			},
			'schema'       => array(
				'type'    => 'array',
				'context' => array( 'edit' ),
				'items'   => array(
					'type'       => 'object',
					'properties' => array(
						'uuid'      => array(
							'type'        => 'string',
							'description' => 'The unique identifier for the application password.',
							'format'      => 'uuid',
						),
						'name'      => array(
							'type'        => 'string',
							'description' => 'The name of the application password.',
						),
						'created'   => array(
							'type'        => 'string',
							'description' => 'The date the application password was created, as ISO 8601.',
							'format'      => 'date-time',
						),
						'last_used' => array(
							'type'        => array( 'string', 'null' ),
							'description' => 'The date the application password was last used, as ISO 8601, or null if never used.',
							'format'      => 'date-time',
						),
						'last_ip'   => array(
							'type'        => array( 'string', 'null' ),
							'description' => 'The IP address the application password was last used from, or null if not available.',
						),
					),
				),
			),
		)
	);
}
add_action( 'rest_api_init', __NAMESPACE__ . '\register_user_fields' );

/**
 * Implement the "Require email confirmation" functionality for the REST API.
 *
 * TODO: This is a core bug. This should be handled by core.
 * TODO: This could be moved to a WordPress.org mu-plugin.
 *
 * @codeCoverageIgnore
 *
 * @param object $insert_data The user data being updated.
 * @return object
 */
function require_email_confirmation( $insert_data ) {
	global $errors;

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- The REST API authenticated the request, $_POST only feeds send_confirmation_on_profile_email().
	if ( isset( $insert_data->user_email ) ) {
		$post_backup = $_POST;

		// Switch out the core wp-admin confirmation url with bbPress's.
		if ( function_exists( 'bbp_get_user_profile_edit_url' ) ) {
			add_filter(
				'new_user_email_content',
				static function ( $email_text ) {
					$user_id     = absint( $_POST['user_id'] ?? 0 );
					$user_hash   = get_user_meta( $user_id, '_new_email', true );
					$confirm_url = add_query_arg(
						array(
							'action'       => 'bbp-update-user-email',
							'newuseremail' => $user_hash['hash'],
						),
						bbp_get_user_profile_edit_url( $user_id )
					);

					$email_text = str_replace(
						'###ADMIN_URL###',
						esc_url_raw( $confirm_url ),
						$email_text
					);

					return $email_text;
				}
			);
		} elseif ( function_exists( 'bp_members_get_user_url' ) ) {
			// profiles.wordpress.org.
			add_filter(
				'new_user_email_content',
				static function ( $email_text ) {
					$user_id     = absint( $_POST['user_id'] ?? 0 );
					$user_hash   = get_user_meta( $user_id, '_new_email', true );
					$confirm_url = add_query_arg(
						array(
							'screen'       => 'email',
							'newuseremail' => $user_hash['hash'],
						),
						bp_members_get_user_url(
							$user_id,
							bp_members_get_path_chunks(
								array(
									bp_get_profile_slug(),
									'edit',
									array( 'group', 3 /* account & security */ ),
								)
							)
						)
					);

					$email_text = str_replace(
						'###ADMIN_URL###',
						esc_url_raw( $confirm_url ),
						$email_text
					);

					return $email_text;
				}
			);
		}

		// The POST fields needed by send_confirmation_on_profile_email().
		$_POST['user_id'] = $insert_data->ID;
		$_POST['email']   = $insert_data->user_email;

		send_confirmation_on_profile_email();

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Set above, or reverted by Core to the address in the database.
		$email = $_POST['email'];
		if ( $email !== $insert_data->user_email || $errors->has_errors() ) {
			$insert_data->user_email = $email;
		}

		$_POST = $post_backup;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	return $insert_data;
}
add_filter( 'rest_pre_insert_user', __NAMESPACE__ . '\require_email_confirmation' );

/**
 * Process the email change confirmation click.
 */
function process_email_change_confirmation() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The hash is the secret that authorizes the change, as in wp-admin/profile.php.
	$hash    = isset( $_GET['newuseremail'] ) ? sanitize_text_field( wp_unslash( $_GET['newuseremail'] ) ) : '';
	$user_id = bp_displayed_user_id();
	if ( ! $user_id || ! $hash ) {
		return;
	}

	// Logic lifted from wp-admin/profile.php.
	$new_email = get_user_meta( $user_id, '_new_email', true );
	if ( $new_email && hash_equals( $new_email['hash'], $hash ) ) {
		$user             = new \stdClass();
		$user->ID         = $user_id;
		$user->user_email = esc_html( trim( $new_email['newemail'] ) );

		wp_update_user( $user );
		delete_user_meta( $user_id, '_new_email' );
	}
}
add_filter( 'bp_before_profile_edit_content', __NAMESPACE__ . '\process_email_change_confirmation' );

/**
 * Redirect accessing wp-admin/profile.php to their profile.
 */
function redirect_wpadmin_profile() {
	global $pagenow;

	if ( 'profile.php' !== $pagenow || ! is_user_logged_in() ) {
		return;
	}

	wp_safe_redirect( 'https://profiles.wordpress.org/' . wp_get_current_user()->user_nicename . '/' );
	die();
}
add_filter( 'admin_page_access_denied', __NAMESPACE__ . '\redirect_wpadmin_profile' );
