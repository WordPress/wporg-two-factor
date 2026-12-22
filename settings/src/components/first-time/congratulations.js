/**
 * WordPress dependencies
 */
import { Button } from '@wordpress/components';
import { useContext } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { GlobalContext } from '../../script';
import { getWordPressOrgUrl } from '../../utilities/common';
import { isPasskeyLoginEnabled } from '../../utilities/passkey-login';

export default function Congratulations() {
	const {
		user: { webAuthnEnabled, hasLoginPasskey, totpEnabled, userRecord },
	} = useContext( GlobalContext );
	const {
		record: { username },
	} = userRecord;

	const profileURL = `https://profiles.wordpress.org/${ username }/profile/edit/group/3/`;

	const getLoginHint = () => {
		if ( ! isPasskeyLoginEnabled() ) {
			return null;
		}

		return (
			hasLoginPasskey && (
				<p>
					<strong>You’re all set. Next time you log in, just use your passkey.</strong>
				</p>
			)
		);
	};

	const getAuthSuggestion = () => {
		if ( webAuthnEnabled && totpEnabled ) {
			return null;
		}

		return (
			<ul>
				{ totpEnabled && (
					<li>
						<a href={ `${ profileURL }?screen=webauthn` }>Set up a passkey</a>
					</li>
				) }

				{ webAuthnEnabled && (
					<li>
						<a href={ `${ profileURL }?screen=totp` }>Set up an authenticator app</a>
					</li>
				) }
			</ul>
		);
	};

	return (
		<>
			{ getLoginHint() }
			<p>
				To ensure the highest level of security for your account, please remember to keep
				your authentication methods up-to-date, and consult{ ' ' }
				<a href="//make.wordpress.org/meta/handbook/tutorials-guides/configuring-two-factor-authentication/">
					our documentation
				</a>{ ' ' }
				if you need help or have any questions.
			</p>
			<p>
				We recommend configuring multiple authentication methods and generating backup codes
				to guarantee you always have access to your account.
			</p>

			{ getAuthSuggestion() }

			<div className="wporg-2fa__submit-actions">
				<Button
					onClick={ () => {
						const redirectTo = new URLSearchParams( window.location.search ).get(
							'redirect_to'
						);

						// Only follow a `redirect_to` that is an https wordpress.org URL.
						window.location.href = getWordPressOrgUrl( redirectTo ) || profileURL;
					} }
					isPrimary
				>
					Continue
				</Button>
			</div>
		</>
	);
}
