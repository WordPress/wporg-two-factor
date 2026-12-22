<?php
/**
 * Server-side rendering of the `wporg-two-factor/settings` block.
 *
 * @package WordPressdotorg\Two_Factor
 */

namespace WordPressdotorg\Two_Factor;

?>
<div
	<?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the function. ?>
	data-user-id="<?php echo esc_attr( $block->attributes['userId'] ); ?>"
	data-is-onboarding="<?php echo esc_attr( $block->attributes['isOnboarding'] ? 'true' : 'false' ); ?>"
	data-passkey-rp-id="<?php echo esc_attr( Passkey_Login\get_authentication_context()->getRpId() ); ?>"
	<?php if ( ! Passkey_Login\is_enabled() ) : ?>
		data-passkey-login="off"
	<?php endif; ?>
	>
	<div class="initial-load">
		Loading ...
	</div>
</div>
