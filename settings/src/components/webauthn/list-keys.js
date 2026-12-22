/**
 * WordPress dependencies
 */
import { Button, Modal, Notice, TextControl } from '@wordpress/components';
import { useCallback, useContext, useState } from '@wordpress/element';
import { Icon, closeSmall } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { GlobalContext } from '../../script';
import { refreshRecord } from '../../utilities/common';
import { isPasskeyLoginEnabled } from '../../utilities/passkey-login';

/**
 * Format a Unix timestamp as a date in the browser's locale.
 *
 * @param {string} timestamp
 */
const formatDate = ( timestamp ) =>
	new Date( timestamp * 1000 ).toLocaleDateString( undefined, { dateStyle: 'medium' } );

/**
 * Render the list of passkeys and security keys.
 */
export default function ListKeys() {
	const {
		user: { userRecord, totpEnabled },
		setGlobalNotice,
		passkeyRpId,
	} = useContext( GlobalContext );
	const { '2fa_webauthn_keys': keys, '2fa_required': required } = userRecord.record;

	const [ modal, setModal ] = useState( null );
	const [ modalError, setModalError ] = useState( null );
	const [ saving, setSaving ] = useState( false );

	const closeModal = useCallback( () => {
		setModal( null );
		setModalError( null );
	}, [] );

	/**
	 * POST an AJAX request that changes a key, and close the modal if it succeeds.
	 */
	const updateKey = useCallback(
		async ( action, key, data ) => {
			setSaving( true );

			try {
				await wp.ajax.post( action, {
					user_id: userRecord.record.id,
					handle: key.credential_id,
					...data,
				} );
				closeModal();
				// The change is saved. If this fails, the list is only outdated until the page is loaded again.
				refreshRecord( userRecord ).catch( () => {} );

				return true;
			} catch ( error ) {
				// The endpoint returns some errors as a string, but others as an object.
				setModalError( error?.responseJSON?.data || error?.message || error );

				return false;
			} finally {
				setSaving( false );
			}
		},
		[ userRecord, closeModal ]
	);

	const getLoginNote = ( key ) => {
		if ( ! isPasskeyLoginEnabled() ) {
			return '';
		}

		return key.can_log_in ? '' : ' · Used with your password';
	};

	const onDelete = async () => {
		const { key } = modal;

		if ( await updateKey( 'webauthn_delete_key', key, { _ajax_nonce: key.delete_nonce } ) ) {
			setGlobalNotice( `“${ key.name }” has been deleted.` );

			// Keeps the browser from offering it on the login page. Not every browser can do that.
			window.PublicKeyCredential?.signalUnknownCredential?.( {
				rpId: passkeyRpId,
				credentialId: key.credential_id,
			} )?.catch( () => {} );
		}
	};

	const onRename = async ( name ) =>
		updateKey( 'webauthn_rename_key', modal.key, {
			name,
			_ajax_nonce: modal.key.rename_nonce,
		} );

	let deleteWarning = '';
	if ( 1 === keys.length && ! totpEnabled ) {
		deleteWarning = required
			? 'This is your only passkey, and your account needs two-factor authentication. Create another one first, or your access will be limited.'
			: 'This is your only passkey. You’ll log in with just your password, which is less secure.';
	}

	return (
		<>
			<h4>Your passkeys</h4>
			<ul className="wporg-2fa__webauthn-keys-list">
				{ keys.map( ( key ) => (
					<li key={ key.id }>
						<div className="wporg-2fa__webauthn-key-name">
							{ key.name }
							<p>
								Added { formatDate( key.added ) } · Last used{ ' ' }
								{ formatDate( key.last_used ) }
								{ getLoginNote( key ) }
							</p>
						</div>

						<Button
							variant="link"
							aria-label={ `Rename ${ key.name }` }
							onClick={ () => setModal( { type: 'rename', key } ) }
						>
							Rename
						</Button>
						<Button
							variant="link"
							isDestructive
							aria-label={ `Delete ${ key.name }` }
							onClick={ () => setModal( { type: 'delete', key } ) }
						>
							Delete
						</Button>
					</li>
				) ) }
			</ul>

			{ 'delete' === modal?.type && (
				<Modal
					title="Delete passkey"
					className="wporg-2fa__edit-key"
					size="small"
					onRequestClose={ closeModal }
				>
					<p className="wporg-2fa__screen-intro">
						Delete “{ modal.key.name }”? You won’t be able to log in with it anymore.{ ' ' }
						{ deleteWarning }
					</p>

					<div className="wporg-2fa__submit-actions">
						<Button
							variant="primary"
							isBusy={ saving }
							disabled={ saving }
							isDestructive
							onClick={ onDelete }
						>
							Delete passkey
						</Button>
						<Button variant="secondary" onClick={ closeModal }>
							Cancel
						</Button>
					</div>

					<ModalError error={ modalError } />
				</Modal>
			) }

			{ 'rename' === modal?.type && (
				<RenameKey
					currentName={ modal.key.name }
					saving={ saving }
					error={ modalError }
					onClose={ closeModal }
					onRename={ onRename }
				/>
			) }
		</>
	);
}

/**
 * Ask for a passkey's new name.
 *
 * @param {Object}   props
 * @param {string}   props.currentName
 * @param {boolean}  props.saving
 * @param {string}   props.error
 * @param {Function} props.onClose
 * @param {Function} props.onRename
 */
function RenameKey( { currentName, saving, error, onClose, onRename } ) {
	const [ name, setName ] = useState( currentName );

	return (
		<Modal
			title="Rename passkey"
			className="wporg-2fa__edit-key"
			size="small"
			onRequestClose={ onClose }
			focusOnMount="firstContentElement"
		>
			<form
				onSubmit={ ( event ) => {
					event.preventDefault();

					// The endpoint reports an unchanged name as a failure.
					if ( name === currentName ) {
						onClose();
					} else {
						onRename( name );
					}
				} }
			>
				<TextControl
					label="Name"
					value={ name }
					onChange={ setName }
					required
					data-1p-ignore // Prevent 1Password from showing up
				/>

				<div className="wporg-2fa__submit-actions">
					<Button type="submit" variant="primary" isBusy={ saving } disabled={ saving }>
						Save
					</Button>
					<Button variant="secondary" onClick={ onClose }>
						Cancel
					</Button>
				</div>
			</form>

			<ModalError error={ error } />
		</Modal>
	);
}

/**
 * Show why a passkey couldn't be changed.
 *
 * @param {Object} props
 * @param {string} props.error
 */
function ModalError( { error } ) {
	return (
		error && (
			<Notice status="error" isDismissible={ false }>
				<Icon icon={ closeSmall } />
				{ error }
			</Notice>
		)
	);
}
