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
vi.mock( '../../components/success', () => ( { default: () => 'Success' } ) );

// "challenge" and "user", as the server encodes them.
const OPTIONS = {
	challenge: 'Y2hhbGxlbmdl',
	user: { id: 'dXNlcg', name: 'admin' },
	extensions: { appidExclude: 'https://example.org' },
};

const getCredential = () => ( {
	id: 'a2V5',
	type: 'public-key',
	rawId: new Uint8Array( [ 1, 2, 3 ] ).buffer,
	getClientExtensionResults: () => ( { credProps: { rk: true } } ),
	response: {
		attestationObject: new Uint8Array( [ 4, 5, 6 ] ).buffer,
		clientDataJSON: new Uint8Array( [ 7, 8, 9 ] ).buffer,
	},
} );

describe( 'RegisterKey', () => {
	let create;

	beforeEach( () => {
		mockGlobalContext( {
			user: { userRecord: { record: { id: 1, '2fa_webauthn_register_nonce': 'nonce' } } },
		} );

		create = vi.fn().mockResolvedValue( getCredential() );
		Object.defineProperty( navigator, 'credentials', {
			configurable: true,
			value: { create },
		} );

		window.wp = {
			ajax: {
				post: vi.fn( ( action ) =>
					Promise.resolve( 'webauthn_preregister' === action ? { options: OPTIONS } : {} )
				),
			},
		};
	} );

	afterEach( () => {
		delete navigator.credentials;
		delete window.wp;
		vi.clearAllMocks();
	} );

	it( 'asks the browser whether the new key can log in alone, and tells the server', async () => {
		const { container, findByText } = render(
			<RegisterKey onSuccess={ vi.fn() } onCancel={ vi.fn() } />
		);

		fireEvent.change( container.querySelector( 'input' ), { target: { value: 'My key' } } );
		fireEvent.submit( container.querySelector( 'form' ) );

		await findByText( 'Success' );

		const { publicKey } = create.mock.calls[ 0 ][ 0 ];

		expect( publicKey.extensions ).toEqual( {
			appidExclude: 'https://example.org',
			credProps: true,
		} );
		expect( new TextDecoder().decode( publicKey.challenge ) ).toBe( 'challenge' );

		await waitFor( () => expect( window.wp.ajax.post ).toHaveBeenCalledTimes( 2 ) );

		const [ action, data ] = window.wp.ajax.post.mock.calls[ 1 ];

		expect( action ).toBe( 'webauthn_register' );
		expect( data ).toMatchObject( { user_id: 1, _ajax_nonce: 'nonce', name: 'My key' } );
		expect( JSON.parse( data.credential ).clientExtensionResults ).toEqual( {
			credProps: { rk: true },
		} );
	} );
} );
