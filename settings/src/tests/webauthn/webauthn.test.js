/**
 * External dependencies
 */
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

/**
 * Local dependencies
 */
import WebAuthn from '../../components/webauthn/webauthn';
import { mockGlobalContext } from '../mock-global-context';

vi.mock( '@wordpress/element', async () => {
	const actual = await vi.importActual( '@wordpress/element' );

	return { ...actual, useContext: vi.fn( actual.useContext ) };
} );

vi.mock( '../../script', () => ( { GlobalContext: {} } ) );

const key = {
	id: '1',
	credential_id: 'cGFzc2tleQ',
	name: 'Chrome on macOS',
	added: '1767225600',
	last_used: '1767225600',
	can_log_in: true,
	delete_nonce: 'delete-nonce',
	rename_nonce: 'rename-nonce',
};

describe( 'WebAuthn', () => {
	const post = vi.fn();
	const create = vi.fn();
	const setGlobalNotice = vi.fn();
	const onKeyAdd = vi.fn();

	/**
	 * Render the screen.
	 *
	 * @param {Object[]} keys The keys in the account.
	 * @param {Function} save Gets the account again after a change.
	 */
	const renderScreen = (
		keys,
		save = vi.fn().mockResolvedValue( { '2fa_webauthn_keys': [ key ] } )
	) => {
		const userRecord = {
			record: { id: 1, '2fa_webauthn_keys': keys, '2fa_webauthn_register_nonce': 'nonce' },
			edit: vi.fn(),
			save,
		};

		mockGlobalContext( {
			user: { userRecord, webAuthnEnabled: keys.length > 0, totpEnabled: false },
			setGlobalNotice,
			passkeyRpId: 'example.org',
		} );
		render( <WebAuthn onKeyAdd={ onKeyAdd } /> );
	};

	const createCredential = ( extensionResults = {} ) => ( {
		id: key.credential_id,
		type: 'public-key',
		rawId: new ArrayBuffer( 1 ),
		authenticatorAttachment: 'cross-platform',
		getClientExtensionResults: () => extensionResults,
		response: {
			attestationObject: new ArrayBuffer( 1 ),
			clientDataJSON: new ArrayBuffer( 1 ),
			getTransports: () => [ 'usb' ],
		},
	} );

	beforeEach( () => {
		post.mockResolvedValue( {
			options: { challenge: 'AAAA', user: { id: 'AAAA' }, excludeCredentials: [] },
		} );
		create.mockResolvedValue( createCredential() );
		vi.stubGlobal( 'wp', { ajax: { post } } );
		Object.defineProperty( navigator, 'credentials', {
			configurable: true,
			value: { create },
		} );
	} );

	afterEach( () => {
		vi.unstubAllGlobals();
		vi.clearAllMocks();
	} );

	describe( 'creating a passkey', () => {
		it( 'takes one click, and names it', async () => {
			renderScreen( [] );
			fireEvent.click( screen.getByText( 'Create a passkey' ) );

			await waitFor( () => expect( onKeyAdd ).toHaveBeenCalled() );
			expect( post ).toHaveBeenLastCalledWith(
				'webauthn_register',
				expect.objectContaining( { name: 'Security key', _ajax_nonce: 'nonce' } )
			);
			expect( onKeyAdd ).toHaveBeenCalledWith( expect.stringContaining( 'Next time' ) );
		} );

		it( 'does not promise a login without a password if the server does not trust it', async () => {
			const untrusted = { ...key, can_log_in: false };
			renderScreen( [], vi.fn().mockResolvedValue( { '2fa_webauthn_keys': [ untrusted ] } ) );
			fireEvent.click( screen.getByText( 'Create a passkey' ) );

			await waitFor( () => expect( onKeyAdd ).toHaveBeenCalled() );
			expect( onKeyAdd ).toHaveBeenCalledWith(
				expect.stringContaining( 'after your password' )
			);
		} );

		it( 'asks the browser whether it can log in alone, and tells the server', async () => {
			create.mockResolvedValue( createCredential( { credProps: { rk: false } } ) );
			renderScreen( [] );
			fireEvent.click( screen.getByText( 'Create a passkey' ) );

			await waitFor( () => expect( onKeyAdd ).toHaveBeenCalled() );
			expect( create.mock.calls[ 0 ][ 0 ].publicKey.extensions ).toEqual( {
				credProps: true,
			} );
			expect(
				JSON.parse( post.mock.lastCall[ 1 ].credential ).clientExtensionResults
			).toEqual( { credProps: { rk: false } } );
		} );

		it( 'reports a created passkey even if the account cannot be refreshed', async () => {
			renderScreen( [], vi.fn().mockRejectedValue( new Error( 'Offline' ) ) );
			fireEvent.click( screen.getByText( 'Create a passkey' ) );

			await waitFor( () =>
				expect( setGlobalNotice ).toHaveBeenLastCalledWith(
					expect.stringContaining( 'Passkey created' )
				)
			);
			expect( onKeyAdd ).not.toHaveBeenCalled();
			expect( screen.queryByText( 'Offline' ) ).toBeNull();
		} );

		it( 'shows an error when the server cannot be reached', async () => {
			post.mockRejectedValue( { status: 0, statusText: 'error' } );
			renderScreen( [] );
			fireEvent.click( screen.getByText( 'Create a passkey' ) );

			const selector = '.components-notice__content';
			expect( await screen.findByText( /Something went wrong/, { selector } ) ).toBeTruthy();
			expect( create ).not.toHaveBeenCalled();
		} );

		it( 'does not mention the login page while passkey login is switched off', async () => {
			document.body.dataset.passkeyLogin = 'off';
			renderScreen( [] );
			fireEvent.click( screen.getByText( 'Create a passkey' ) );

			await waitFor( () => expect( onKeyAdd ).toHaveBeenCalledWith( 'Passkey created.' ) );
			delete document.body.dataset.passkeyLogin;
		} );

		it( 'explains that nothing happened after the browser dialog was closed', async () => {
			create.mockRejectedValue( new DOMException( 'The operation…', 'NotAllowedError' ) );
			renderScreen( [] );
			fireEvent.click( screen.getByText( 'Create a passkey' ) );

			// The message is also announced to screen readers, from another element.
			const selector = '.components-notice__content';
			expect(
				await screen.findByText( /No passkey was created/, { selector } )
			).toBeTruthy();
			expect( post ).toHaveBeenCalledTimes( 1 );
			expect( screen.getByText( 'Create a passkey' ).disabled ).toBe( false );
		} );
	} );

	describe( 'the list of passkeys', () => {
		it( 'tells which keys need the password', () => {
			renderScreen( [ key, { ...key, id: '2', name: 'Old key', can_log_in: false } ] );

			expect( screen.getAllByText( /Used with your password/ ) ).toHaveLength( 1 );
		} );

		it( 'renames a passkey', async () => {
			renderScreen( [ key ] );
			fireEvent.click( screen.getByText( 'Rename' ) );
			fireEvent.change( screen.getByLabelText( 'Name' ), { target: { value: 'Laptop' } } );
			fireEvent.click( screen.getByText( 'Save' ) );

			await waitFor( () => expect( screen.queryByLabelText( 'Name' ) ).toBeNull() );
			expect( post ).toHaveBeenCalledWith( 'webauthn_rename_key', {
				user_id: 1,
				handle: key.credential_id,
				name: 'Laptop',
				_ajax_nonce: 'rename-nonce',
			} );
		} );

		it( 'warns before the last passkey is deleted, and has the browser forget it', async () => {
			const signalUnknownCredential = vi.fn().mockResolvedValue();
			vi.stubGlobal( 'PublicKeyCredential', { signalUnknownCredential } );
			renderScreen( [ key ] );
			fireEvent.click( screen.getByText( 'Delete' ) );

			expect( screen.getByText( /This is your only passkey/ ) ).toBeTruthy();
			fireEvent.click( screen.getByRole( 'button', { name: 'Delete passkey' } ) );

			await waitFor( () => expect( signalUnknownCredential ).toHaveBeenCalled() );
			expect( signalUnknownCredential ).toHaveBeenCalledWith( {
				rpId: 'example.org',
				credentialId: key.credential_id,
			} );
			expect( post ).toHaveBeenCalledWith(
				'webauthn_delete_key',
				expect.objectContaining( { _ajax_nonce: 'delete-nonce' } )
			);
		} );

		it( 'reports a deleted passkey even if the list cannot be refreshed', async () => {
			renderScreen( [ key ], vi.fn().mockRejectedValue( new Error( 'Offline' ) ) );
			fireEvent.click( screen.getByText( 'Delete' ) );
			fireEvent.click( screen.getByRole( 'button', { name: 'Delete passkey' } ) );

			await waitFor( () =>
				expect( setGlobalNotice ).toHaveBeenCalledWith(
					expect.stringContaining( 'has been deleted' )
				)
			);
		} );

		it( 'only saves a new name once', () => {
			post.mockReturnValue( new Promise( () => {} ) );
			renderScreen( [ key ] );
			fireEvent.click( screen.getByText( 'Rename' ) );
			fireEvent.change( screen.getByLabelText( 'Name' ), { target: { value: 'Laptop' } } );
			fireEvent.click( screen.getByText( 'Save' ) );
			fireEvent.click( screen.getByText( 'Save' ) );

			expect( post ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'shows an error in the dialog when the server cannot be reached', async () => {
			post.mockRejectedValue( { status: 0, statusText: 'error' } );
			renderScreen( [ key ] );
			fireEvent.click( screen.getByText( 'Delete' ) );
			fireEvent.click( screen.getByRole( 'button', { name: 'Delete passkey' } ) );

			const selector = '.components-notice__content';
			expect( await screen.findByText( /Something went wrong/, { selector } ) ).toBeTruthy();
		} );

		it( 'keeps the passkey in the browser if it could not be deleted', async () => {
			const signalUnknownCredential = vi.fn();
			vi.stubGlobal( 'PublicKeyCredential', { signalUnknownCredential } );
			post.mockRejectedValue( { responseJSON: { data: 'Your session has expired.' } } );
			renderScreen( [ key ] );
			fireEvent.click( screen.getByText( 'Delete' ) );
			fireEvent.click( screen.getByRole( 'button', { name: 'Delete passkey' } ) );

			const selector = '.components-notice__content';
			expect(
				await screen.findByText( 'Your session has expired.', { selector } )
			).toBeTruthy();
			expect( signalUnknownCredential ).not.toHaveBeenCalled();
		} );
	} );
} );
