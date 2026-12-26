/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Local dependencies
 */
import { mockGlobalContext } from '../mock-global-context';
import ScreenLink from '../../components/screen-link';

vi.mock( '@wordpress/element', async () => {
	const actual = await vi.importActual( '@wordpress/element' );

	return { ...actual, useContext: vi.fn( actual.useContext ) };
} );

vi.mock( '../../script', () => ( { GlobalContext: {} } ) );

describe( 'ScreenLink', () => {
	let navigateToScreen;
	let setBackupCodesVerified;

	beforeEach( () => {
		navigateToScreen = vi.fn();
		setBackupCodesVerified = vi.fn();
		mockGlobalContext( { navigateToScreen, setBackupCodesVerified } );
	} );

	afterEach( () => {
		vi.clearAllMocks();
	} );

	it( 'should render a link with the screen query param and navigate on click', () => {
		render( <ScreenLink screen="totp" anchorText="Set up 2FA" ariaLabel="Open 2FA setup" /> );

		const link = screen.getByRole( 'link', { name: 'Open 2FA setup' } );
		const href = new URL( link.getAttribute( 'href' ) );

		expect( href.searchParams.get( 'screen' ) ).toBe( 'totp' );
		expect( link.textContent ).toBe( 'Set up 2FA' );
		expect( link.className ).toBe( '' );

		const event = new window.MouseEvent( 'click', { bubbles: true, cancelable: true } );
		fireEvent( link, event );

		expect( event.defaultPrevented ).toBe( true );
		expect( setBackupCodesVerified ).toHaveBeenCalledWith( true );
		expect( navigateToScreen ).toHaveBeenCalledWith( 'totp' );
	} );

	it.each( [
		[ 'primary', 'components-button is-primary' ],
		[ 'secondary', 'components-button is-secondary' ],
	] )( 'should apply %s button classes', ( buttonStyle, expectedClass ) => {
		render(
			<ScreenLink
				screen="backup-codes"
				anchorText="Backup Codes"
				buttonStyle={ buttonStyle }
			/>
		);

		expect( screen.getByRole( 'link', { name: 'Backup Codes' } ).className ).toBe(
			expectedClass
		);
	} );
} );
