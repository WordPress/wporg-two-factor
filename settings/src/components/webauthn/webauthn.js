/**
 * WordPress dependencies
 */
import { Button, Notice, Spinner, Modal } from '@wordpress/components';
import { useCallback, useContext, useState } from '@wordpress/element';
import { Icon, closeSmall } from '@wordpress/icons';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { GlobalContext } from '../../script';
import { getErrorMessage, refreshRecord } from '../../utilities/common';
import { getPasskeyName } from '../../utilities/passkey-name';
import {
	preparePublicKeyCreationOptions,
	preparePublicKeyCredential,
} from '../../utilities/webauthn';
import ListKeys from './list-keys';
import { isPasskeyLoginEnabled } from '../../utilities/passkey-login';

const CREATE_ERRORS = {
	NotAllowedError: 'No passkey was created. Try again when you’re ready.',
	InvalidStateError: 'This device already has a passkey for your account.',
};

/**
 * Render the passkeys setting.
 *
 * @param {Object}   props
 * @param {Function} props.onKeyAdd Called with a message once a passkey was created.
 */
export default function WebAuthn( { onKeyAdd } ) {
	const {
		user: { userRecord, webAuthnEnabled },
		setGlobalNotice,
	} = useContext( GlobalContext );
	const {
		record: {
			id: userId,
			'2fa_webauthn_keys': keys,
			'2fa_webauthn_register_nonce': registerNonce,
		},
	} = userRecord;
	const [ creating, setCreating ] = useState( false );
	const [ statusError, setStatusError ] = useState( '' );
	const [ statusWaiting, setStatusWaiting ] = useState( false );
	const [ confirmingDisable, setConfirmingDisable ] = useState( false );

	/**
	 * Create a passkey. The server turns the provider on when it saves it.
	 */
	const createPasskey = useCallback( async () => {
		setGlobalNotice( '' );
		setStatusError( '' );
		setCreating( true );

		try {
			const { options } = await wp.ajax.post( 'webauthn_preregister', {
				user_id: userId,
				_ajax_nonce: registerNonce,
			} );
			const credential = await navigator.credentials.create( {
				publicKey: {
					...preparePublicKeyCreationOptions( options ),
					extensions: { credProps: true }, // Tells the server whether the key can log in alone.
				},
			} );

			await wp.ajax.post( 'webauthn_register', {
				user_id: userId,
				_ajax_nonce: registerNonce,
				name: getPasskeyName( credential ),
				credential: JSON.stringify( preparePublicKeyCredential( credential ) ),
			} );

			let newKeys;
			try {
				( { '2fa_webauthn_keys': newKeys } = await refreshRecord( userRecord ) );
			} catch {
				// The passkey is saved, but the next screen would still ask for one.
				setGlobalNotice( 'Passkey created. Reload the page to continue.' );
				return;
			}

			const canLogIn = newKeys.find(
				( key ) => key.credential_id === credential.id
			)?.can_log_in;

			if ( ! isPasskeyLoginEnabled() ) {
				onKeyAdd( 'Passkey created.' );
				return;
			}

			if ( canLogIn ) {
				onKeyAdd( 'Passkey created. Next time, choose it on the login page.' );
			} else {
				onKeyAdd(
					'Added. This key can’t log you in on its own, so you’ll use it after your password.'
				);
			}
		} catch ( error ) {
			setStatusError( CREATE_ERRORS[ error?.name ] || getErrorMessage( error ) );
		} finally {
			setCreating( false );
		}
	}, [ userId, registerNonce, userRecord, onKeyAdd, setGlobalNotice ] );

	const getIntro = () => {
		if ( ! isPasskeyLoginEnabled() ) {
			return 'After your password, confirm it’s you with your fingerprint, face, screen lock, or a security key.';
		}

		return 'Log in with your fingerprint, face, screen lock, or a security key instead of your password. If you do use your password, we’ll ask for your passkey or a backup code too.';
	};

	/**
	 * Display the confirmation modal for disabling the WebAuthn provider.
	 */
	const showConfirmDisableModal = useCallback( () => {
		setConfirmingDisable( true );
	}, [] );

	/**
	 * Remove the confirmation modal for disabling the WebAuthn provider.
	 */
	const hideConfirmDisableModal = useCallback( () => {
		setConfirmingDisable( false );
	}, [] );

	/**
	 * Toggle enablement of the WebAuthn provider.
	 */
	const toggleProvider = useCallback( async () => {
		const newStatus = webAuthnEnabled ? 'disable' : 'enable';

		try {
			setGlobalNotice( '' );
			setStatusError( '' );
			setStatusWaiting( true );

			await apiFetch( {
				path: '/wporg-two-factor/1.0/provider-status',
				method: 'POST',
				data: {
					user_id: userId,
					provider: 'TwoFactor_Provider_WebAuthn',
					status: newStatus,
				},
			} );

			await refreshRecord( userRecord );
			setGlobalNotice( `Passkeys are turned ${ webAuthnEnabled ? 'off' : 'on' }.` );
		} catch ( error ) {
			setStatusError( getErrorMessage( error ) );
		} finally {
			hideConfirmDisableModal();
			setStatusWaiting( false );
		}
	}, [ webAuthnEnabled, userId, userRecord, setGlobalNotice, hideConfirmDisableModal ] );

	return (
		<>
			<p className="wporg-2fa__screen-intro">{ getIntro() }</p>

			{ keys.length > 0 && <ListKeys /> }

			<div className="wporg-2fa__submit-actions">
				<Button
					variant="primary"
					onClick={ createPasskey }
					disabled={ creating }
					isBusy={ creating }
				>
					{ creating ? 'Follow your browser’s instructions…' : 'Create a passkey' }
				</Button>

				{ keys.length > 0 && (
					<Button
						variant="secondary"
						onClick={ webAuthnEnabled ? showConfirmDisableModal : toggleProvider }
						disabled={ statusWaiting }
						isBusy={ statusWaiting && ! webAuthnEnabled }
					>
						{ webAuthnEnabled ? 'Turn off passkeys' : 'Turn on passkeys' }
					</Button>
				) }
			</div>

			{ statusError && (
				<Notice status="error" isDismissible={ false }>
					<Icon icon={ closeSmall } />
					{ statusError }
				</Notice>
			) }

			{ confirmingDisable && (
				<ConfirmDisableKeys
					disabling={ statusWaiting }
					onClose={ hideConfirmDisableModal }
					onConfirm={ toggleProvider }
				/>
			) }
		</>
	);
}

/**
 * Prompt the user to confirm they want to turn off passkeys.
 *
 * @param {Object}   props
 * @param {Function} props.onConfirm
 * @param {Function} props.onClose
 * @param {boolean}  props.disabling
 */
function ConfirmDisableKeys( { onConfirm, onClose, disabling } ) {
	return (
		<Modal
			title="Turn off passkeys"
			className="wporg-2fa__confirm-disable-keys"
			onRequestClose={ onClose }
		>
			<p className="wporg-2fa__screen-intro">
				Are you sure you want to turn off passkeys? You won&apos;t be able to log in with
				them until you turn them back on.
			</p>

			{ disabling ? (
				<div className="wporg-2fa__process-status">
					<Spinner />
				</div>
			) : (
				<div className="wporg-2fa__submit-actions">
					<Button variant="primary" isDestructive onClick={ onConfirm }>
						Turn off passkeys
					</Button>

					<Button variant="secondary" onClick={ onClose }>
						Cancel
					</Button>
				</div>
			) }
		</Modal>
	);
}
