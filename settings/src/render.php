<?php
/**
 * Server-side rendering of the `wporg-two-factor/settings` block.
 *
 * @package WordPressdotorg\Two_Factor
 */

?>
<div
	<?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the function. ?>
	data-user-id="<?php echo esc_attr( $block->attributes['userId'] ); ?>"
	data-is-onboarding="<?php echo esc_attr( $block->attributes['isOnboarding'] ? 'true' : 'false' ); ?>"
	>
	<div class="initial-load">
		Loading ...
	</div>
</div>
