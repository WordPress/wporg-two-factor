/**
 * External dependencies
 */
import { render, fireEvent, waitFor, act } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Local dependencies
 */
import TOTP from '../../components/totp';
import { mockGlobalContext } from '../mock-global-context';

vi.mock( '@wordpress/element', async () => {
	const actual = await vi.importActual( '@wordpress/element' );

	return { ...actual, useContext: vi.fn( actual.useContext ) };
} );

vi.mock( '@wordpress/api-fetch' );
vi.mock( '../../script', () => ( { GlobalContext: {} } ) );
vi.mock( '../../utilities/common', () => ( { refreshRecord: vi.fn() } ) );
vi.mock( '../../components/success', () => ( { default: () => 'Success' } ) );

const totpCalls = () =>
	apiFetch.mock.calls.filter( ( [ options ] ) => '/two-factor/1.0/totp/' === options.path );

const enterCode = ( container, code ) => {
	container.querySelectorAll( '.wporg-2fa__auto-tabbing-input input' ).forEach( ( input, i ) => {
		fireEvent.change( input, { target: { value: code[ i ] } } );
	} );
};

const renderSetup = async ( totpResponse ) => {
	apiFetch.mockImplementation( ( { path } ) =>
		path.startsWith( '/wporg-two-factor/1.0/totp-setup' )
			? Promise.resolve( { secret_key: 'SECRET', qr_code_url: 'otpauth://totp/test' } )
			: totpResponse()
	);

	const view = render( <TOTP onSuccess={ vi.fn() } /> );

	await waitFor( () => expect( view.container.querySelector( 'svg' ) ).not.toBeNull() );

	return view;
};

describe( 'TOTP setup', () => {
	beforeAll( () => {
		window.qrcode = () => ( {
			addData: vi.fn(),
			make: vi.fn(),
			createSvgTag: () => '<svg></svg>',
		} );
	} );

	beforeEach( () => {
		mockGlobalContext( {
			user: { totpEnabled: false, userRecord: { record: { id: 1 } } },
		} );
	} );

	afterEach( () => {
		vi.clearAllMocks();
	} );

	it( 'should submit the code once all six digits are entered', async () => {
		const { findByText } = await renderSetup( () => Promise.resolve( {} ) );

		enterCode( document.body, '123456' );

		expect( await findByText( 'Success' ) ).not.toBeNull();
		expect( totpCalls() ).toHaveLength( 1 );
		expect( totpCalls()[ 0 ][ 0 ].data.code ).toBe( '123456' );
	} );

	it( 'should not submit an incomplete code', async () => {
		const { container } = await renderSetup( () => Promise.resolve( {} ) );

		enterCode( container, '12345' );

		expect( totpCalls() ).toHaveLength( 0 );
	} );

	it( 'should keep a failed automatic submission quiet until the button is clicked', async () => {
		const { container, getAllByText, getByText, queryAllByText } = await renderSetup( () =>
			Promise.reject( { message: 'Invalid code' } )
		);

		enterCode( container, '123456' );

		await waitFor( () => expect( getByText( 'Enable' ) ).not.toBeNull() );
		expect( queryAllByText( 'Invalid code' ) ).toHaveLength( 0 );

		await act( async () => fireEvent.click( getByText( 'Enable' ) ) );

		// We may have this message multiple times, because of 'speak'.
		expect( getAllByText( 'Invalid code' ).length ).toBeGreaterThanOrEqual( 1 );
		expect( totpCalls() ).toHaveLength( 1 );
	} );

	it( 'should show the error of a failed automatic submission when the button was clicked during it', async () => {
		let rejectTotp;
		const { container, getByText } = await renderSetup(
			() => new Promise( ( resolve, reject ) => ( rejectTotp = reject ) )
		);

		enterCode( container, '123456' );

		await waitFor( () => expect( getByText( 'Verifying' ) ).not.toBeNull() );
		await act( async () => fireEvent.click( getByText( 'Verifying' ) ) );
		await act( async () => rejectTotp( { message: 'Invalid code' } ) );

		expect( container.textContent ).toContain( 'Invalid code' );
		expect( totpCalls() ).toHaveLength( 1 );
	} );
} );
