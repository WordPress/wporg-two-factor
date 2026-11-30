/**
 * WordPress dependencies
 */
import { Flex } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { Icon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { check } from '../utilities/icons';

/**
 * Render the "Success" component.
 *
 * Shows a message and animation, then calls the `afterTimeout` callback
 *
 * @param props
 * @param props.afterTimeout
 * @param props.message
 */
export default function Success( { message, afterTimeout } ) {
	const [ hasTimer, setHasTimer ] = useState( false );

	if ( ! hasTimer ) {
		// Time matches the length of the CSS animation property on .wporg-2fa__success
		setTimeout( afterTimeout, 3000 );
		setHasTimer( true );
	}

	return (
		<Flex className="wporg-2fa__success" direction="column">
			<div className="wporg-2fa__process-status" aria-hidden>
				<div className="wporg-2fa__success-animation">
					<Icon icon={ check } />
				</div>
				<div>{ message }</div>
			</div>
		</Flex>
	);
}
