/**
 * External dependencies
 */
import { render, fireEvent, waitFor } from '@testing-library/react';

/**
 * Local dependencies
 */
import RegisterKey from '../../components/webauthn/register-key';
import { mockGlobalContext } from '../mock-global-context';

vi.mock( '@wordpress/element', async () => {
	const actual = await vi.importActual( '@wordpress/element' );

	return { ...actual, useContext: vi.fn( actual.useContext ) };
} );

vi.mock( '../../script', () => ( { GlobalContext: {} } ) );
vi.mock( '../../utilities/common', () => ( { refreshRecord: vi.fn() } ) );

const createCredential = vi.fn();

// Submit the form and return the user entity the browser is asked to save the key under.
const registerKey = async ( keyName ) => {
	const { container } = render( <RegisterKey onSuccess={ vi.fn() } onCancel={ vi.fn() } /> );

	fireEvent.change( container.querySelector( 'input' ), { target: { value: keyName } } );
	fireEvent.submit( container.querySelector( 'form' ) );

	await waitFor( () => expect( createCredential ).toHaveBeenCalled() );

	return createCredential.mock.calls[ 0 ][ 0 ].publicKey.user;
};

describe( 'RegisterKey', () => {
	beforeEach( () => {
		mockGlobalContext( {
			user: { userRecord: { record: { id: 1 } } },
		} );

		window.wp = {
			ajax: {
				post: vi.fn().mockResolvedValue( {
					options: {
						challenge: 'Y2hhbGxlbmdl',
						user: { id: 'MQ', name: 'janedoe', displayName: 'Jane Doe' },
					},
				} ),
			},
		};

		// Behave like a user who cancels the browser prompt.
		createCredential.mockRejectedValue( new DOMException( 'Cancelled', 'NotAllowedError' ) );
		Object.defineProperty( window.navigator, 'credentials', {
			configurable: true,
			value: { create: createCredential },
		} );
	} );

	afterEach( () => {
		vi.clearAllMocks();
	} );

	it( 'should label the credential with the username and key name', async () => {
		const user = await registerKey( ' Blue YubiKey ' );

		expect( user.displayName ).toBe( 'janedoe (Blue YubiKey)' );
		expect( user.name ).toBe( 'janedoe' );
	} );

	it( 'should keep the display name when the key name is blank', async () => {
		const user = await registerKey( '   ' );

		expect( user.displayName ).toBe( 'Jane Doe' );
	} );
} );
