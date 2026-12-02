<?php
/**
 * The settings block, which replaces the Two Factor plugin's UI.
 *
 * @package WordPressdotorg\Two_Factor
 */

namespace WordPressdotorg\Two_Factor;

use Two_Factor_Core;

defined( 'WPINC' ) || die();

require __DIR__ . '/rest-api.php';

const SETTINGS_PAGE_PATH   = '/profile/edit/group/3';
const ONBOARDING_PAGE_PATH = '/profile/security';

/**
 * Registers the block
 *
 * @codeCoverageIgnore
 */
function register_block() {
	register_block_type( __DIR__ . '/build' );
}
add_action( 'init', __NAMESPACE__ . '\register_block' );

/**
 * Replace the Two Factor UI with our custom version.
 *
 * @codeCoverageIgnore
 */
function replace_core_ui_with_custom(): void {
	remove_action( 'show_user_profile', array( 'Two_Factor_Core', 'user_two_factor_options' ) );
	remove_action( 'edit_user_profile', array( 'Two_Factor_Core', 'user_two_factor_options' ) );
	remove_action( 'personal_options_update', array( 'Two_Factor_Core', 'user_two_factor_options_update' ) );
	remove_action( 'edit_user_profile_update', array( 'Two_Factor_Core', 'user_two_factor_options_update' ) );

	add_action( 'bbp_user_edit_account', __NAMESPACE__ . '\render_custom_ui' );

	// Hide account details on profile.php + user-edit.php.
	add_action( 'load-profile.php', __NAMESPACE__ . '\remove_admin_profile_php' );
	add_action( 'load-user-edit.php', __NAMESPACE__ . '\remove_admin_profile_php' );

	// Add some customizations to the revalidate_2fa page for when it's displayed in an iframe.
	add_action( 'login_footer', __NAMESPACE__ . '\login_footer_revalidate_customizations' );
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\replace_core_ui_with_custom' ); // Must run after Two Factor plugin loaded.

/**
 * Display a warning about where to manage ones profile details.
 */
function remove_admin_profile_php() {
	$user = 'load-profile.php' === current_action() ? wp_get_current_user() : get_userdata( absint( $_REQUEST['user_id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Core verifies the nonce on save.

	if ( ! $user ) {
		return;
	}

	add_action(
		'admin_notices',
		static function () use ( $user ) {
			echo '<div class="notice notice-info"><p>';
			echo wp_kses_post(
				sprintf(
					/* translators: %s: URL of the screen for editing the user's WordPress.org profile. */
					__( 'Your profile details can be managed through your <a href="%s">WordPress.org profile</a>.', 'wporg' ),
					esc_url( 'https://profiles.wordpress.org/' . $user->user_nicename . '/profile/edit/' )
				)
			);
			echo '</p></div>';
		}
	);

	// Hide the fields through Javascript due to lack of core hooks.
	// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.NoExplicitVersion -- Only carries the inline script, there is no file to version.
	wp_register_script( 'hide-settings', '', array( 'jquery' ), '', true );
	wp_enqueue_script( 'hide-settings' );
	wp_add_inline_script(
		'hide-settings',
		"
		jQuery( '#email, #description, #password').parents('table').hide().prev('h2').hide();
		jQuery( '#user_login').parents('table').find('tr:not(.user-role-wrap)').hide().parents('table').prev('h2').hide();
	"
	);

	// Prevent updates by overwriting with existing user data.
	foreach ( array( 'first_name', 'last_name', 'nickname', 'display_name', 'email', 'url', 'aim', 'yim', 'jabber', 'description' ) as $field ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only overwritten here, Core verifies the nonce on save.
		if ( isset( $_POST[ $field ] ) ) {
			$_POST[ $field ] = wp_slash( $user->$field ?? $user->{"user_$field"} );
		}
	}

	// Prevent password changes by unsetting the fields.
	unset( $_POST['pass1'], $_POST['pass2'] );
}

/**
 * Return true if the current page is the onboarding page.
 *
 * @return bool
 */
function is_onboarding_page() {
	global $wp;

	return 1 === preg_match( '#' . ONBOARDING_PAGE_PATH . '#', $wp->request );
}

/**
 * Return true if we load the 2fa component on this path.
 *
 * @return bool
 */
function page_has_2fa_component() {
	global $wp;

	return is_onboarding_page() || 1 === preg_match( '#' . SETTINGS_PAGE_PATH . '#', $wp->request );
}

/**
 * Render our custom 2FA interface.
 *
 * @codeCoverageIgnore
 */
function render_custom_ui(): void {
	$user_id = function_exists( 'bbp_get_displayed_user_id' ) ? bbp_get_displayed_user_id() : bp_displayed_user_id();

	if ( ! is_user_logged_in() || ! $user_id || ! current_user_can( 'edit_user', $user_id ) ) {
		echo 'You cannot edit this user.';
		return;
	}

	$block_attributes = array( 'userId' => $user_id );

	if ( is_onboarding_page() ) {
		$block_attributes['isOnboarding'] = true;
	}

	$json_attrs = wp_json_encode( $block_attributes );

	$preload_paths = array(
		'/wp/v2/users/' . $user_id . '?context=edit',
	);

	$enabled_providers = Two_Factor_Core::get_enabled_providers_for_user( $user_id );

	if ( ! in_array( 'Two_Factor_Totp', $enabled_providers, true ) ) {
		$preload_paths[] = "/wporg-two-factor/1.0/totp-setup?user_id=$user_id"; // todo not working, still see xhr request.
	}

	preload_api_requests( $preload_paths );

	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The block escapes its own output.
	echo do_blocks( "<!-- wp:wporg-two-factor/settings $json_attrs /-->" );
}

/**
 * Print JS and CSS for customizing the interim revalidation iframe.
 *
 * @codeCoverageIgnore
 */
function login_footer_revalidate_customizations() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only identifies the screen, nothing is processed.

	// When the revalidate_2fa page is displayed in an interim login on not-login, add some style and JS handlers.
	if (
		( isset( $_SERVER['HTTP_HOST'] ) && 'login.wordpress.org' === $_SERVER['HTTP_HOST'] ) ||
		empty( $_REQUEST['interim-login'] ) ||
		! isset( $_REQUEST['action'] ) ||
		'revalidate_2fa' !== $_REQUEST['action']
	) {
		return;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	?>

	<style>
		.login-action-revalidate_2fa {
			background: white;
			padding: 0 32px;
		}

		.login-action-revalidate_2fa #login {
			padding: unset;
			width: auto;
		}

		.login-action-revalidate_2fa #login h1,
		.login-action-revalidate_2fa #backtoblog,
		.login-action-revalidate_2fa .two-factor-prompt + br {
			display: none;
		}

		.login-action-revalidate_2fa #login_error {
			box-shadow: none;
			background-color: #f4a2a2;
			padding: 16px;
			margin-bottom: 16px;
		}

		.login-action-revalidate_2fa #loginform {
			border: none;
			padding: 0;
			box-shadow: none;
			margin-top: 0;
			overflow: visible;
		}

		.login-action-revalidate_2fa #loginform .button-primary {
			width: 100%;
			float: unset;
		}

		.login-action-revalidate_2fa #login p {
			font-size: 14px;
		}

		.login-action-revalidate_2fa .backup-methods-wrap {
			padding: 0;
		}
	</style>

	<?php
	wp_print_inline_script_tag(
		<<<'JS'
		(function() {
			const loginFormExists  = !! document.querySelector( '#loginform' );
			const loginFormMessage = document.querySelector( '#login .message' )?.textContent || '';

			// If the login no longer exists, let the parent know.
			if ( ! loginFormExists ) {
				window.parent.postMessage( { type: 'reValidationComplete', message: loginFormMessage }, '*' );
			}
		})();
		JS
	);
}

/**
 * Only load CSS when the block is actually used.
 *
 * Without this, the CSS will be loaded on every page, but it's only needed on the Account page.
 *
 * @todo this may not be necessary once https://github.com/WordPress/gutenberg/issues/54491 is resolved.
 */
function maybe_dequeue_stylesheet() {

	// Match the URL since page/blog IDs etc aren't consistent across environments.
	if ( page_has_2fa_component() ) {
		return;
	}

	wp_dequeue_style( 'wporg-two-factor-settings-style' );
}
add_action( 'enqueue_block_assets', __NAMESPACE__ . '\maybe_dequeue_stylesheet', 40 );

/**
 * Add custom CSS for print styles.
 */
function maybe_add_custom_print_css() {
	if ( ! page_has_2fa_component() ) {
		return;
	}
	?>
	<style>
	@media print {
		#item-header,
		#headline,
		footer,
		.button-nav {
			display: none !important;
		}
	}
	</style>
	<?php
}
add_action( 'wp_head', __NAMESPACE__ . '\maybe_add_custom_print_css' );

/**
 * Load the custom onboarding template for the security page.
 */
function onboarding_template_page() {
	if ( is_onboarding_page() ) {
		$user = wp_get_current_user();

		if ( Two_Factor_Core::is_user_using_two_factor( $user->ID ) ) {
			wp_safe_redirect( get_edit_account_url() );
			exit;
		}

		status_header( 200 );
		// Template lives in the theme.
		locate_template( array( 'members/single/security.php' ), true );
		exit;
	}
}
add_action( 'template_redirect', __NAMESPACE__ . '\onboarding_template_page' );
