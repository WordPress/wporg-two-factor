/* eslint-disable jsx-a11y/label-has-associated-control */
/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';
import { Button, Flex } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { isPasskeyLoginEnabled } from '../../utilities/passkey-login';

export default function Home( { onSelect } ) {
	const [ selectedOption, setSelectedOption ] = useState( 'webauthn' );

	const getPasskeyDescription = () => {
		if ( ! isPasskeyLoginEnabled() ) {
			return 'Confirm it’s you with your fingerprint, face, screen lock, or a security key.';
		}

		return 'Log in with your fingerprint, face, screen lock, or a security key. No password or codes.';
	};

	const handleOptionChange = ( event ) => {
		setSelectedOption( event.target.value );
	};

	const handleButtonClick = () => {
		if ( selectedOption === '' ) {
			return;
		}

		onSelect( selectedOption );
	};

	return (
		<>
			<p>Select a method to configure two-factor authentication for your account.</p>
			<form className="wporg-2fa__first-time-default">
				<label className="wporg-2fa__first-time-default-item">
					<input
						type="radio"
						id="webauthn"
						name="toggle"
						value="webauthn"
						checked={ selectedOption === 'webauthn' }
						onChange={ handleOptionChange }
					/>
					<div>
						<span>Passkey (recommended)</span>
						<p>{ getPasskeyDescription() }</p>
					</div>
				</label>
				<label className="wporg-2fa__first-time-default-item">
					<input
						type="radio"
						id="totp"
						name="toggle"
						value="totp"
						checked={ selectedOption === 'totp' }
						onChange={ handleOptionChange }
					/>
					<div>
						<span>Authenticator app</span>
						<p>Enter a code from an app after your password.</p>
					</div>
				</label>
			</form>
			<Flex className="wporg-2fa__submit-actions" justify="flex-start">
				<Button isPrimary onClick={ handleButtonClick }>
					Configure
				</Button>
			</Flex>
		</>
	);
}
