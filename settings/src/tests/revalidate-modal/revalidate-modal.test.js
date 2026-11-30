/**
 * External dependencies
 */
import { render, act, fireEvent, waitFor } from '@testing-library/react';

/**
 * Local dependencies
 */
import RevalidateModal from '../../components/revalidate-modal';
import { mockGlobalContext } from '../mock-global-context';

vi.mock( '@wordpress/element', async () => {
	const actual = await vi.importActual( '@wordpress/element' );

	return { ...actual, useContext: vi.fn( actual.useContext ) };
} );

vi.mock( '../../script', () => ( { GlobalContext: {} } ) );

const createMockContext = ( save ) => ( {
	navigateToScreen: vi.fn(),
	setGlobalNotice: vi.fn(),
	user: {
		userRecord: {
			record: {
				id: 1,
				'2fa_revalidation': {
					expires_at: 0,
					revalidate_url: 'about:blank',
				},
			},
			edit: vi.fn(),
			save,
		},
	},
} );

const sendRevalidationComplete = async () => {
	await act( async () => {
		window.dispatchEvent(
			new MessageEvent( 'message', { data: { type: 'reValidationComplete' } } )
		);
	} );
};

describe( 'RevalidateModal', () => {
	afterEach( () => {
		vi.clearAllMocks();
	} );

	describe( 'when refreshing the user record fails', () => {
		let context;
		let consoleError;

		beforeEach( () => {
			consoleError = vi.spyOn( console, 'error' ).mockImplementation( () => {} );
			context = createMockContext(
				vi.fn().mockRejectedValue( new Error( 'Network error' ) )
			);
			mockGlobalContext( context );
		} );

		afterEach( () => {
			consoleError.mockRestore();
		} );

		it( 'should show the error in the global notice after the modal closes', async () => {
			const { unmount } = render( <RevalidateModal /> );

			// In the app, the edit marks the session as valid, which unmounts the modal before the save fails.
			context.user.userRecord.edit.mockImplementation( unmount );

			await sendRevalidationComplete();

			expect( context.setGlobalNotice ).toHaveBeenCalledWith( {
				message: expect.stringMatching( /could not be refreshed/ ),
				isError: true,
			} );
		} );

		it( 'should show the error in the modal when it stays open', async () => {
			render( <RevalidateModal /> );

			await sendRevalidationComplete();

			// The modal renders in a portal, so query the whole document.
			expect( document.querySelector( '.components-notice.is-error' )?.textContent ).toMatch(
				/could not be refreshed/
			);
		} );
	} );

	describe( 'when refreshing the user record succeeds', () => {
		let context;

		beforeEach( () => {
			context = createMockContext( vi.fn().mockResolvedValue( true ) );
			mockGlobalContext( context );
		} );

		it( 'should not show an error notice', async () => {
			render( <RevalidateModal /> );

			await sendRevalidationComplete();

			expect( context.setGlobalNotice ).not.toHaveBeenCalled();
		} );
	} );

	describe( 'when the area outside the modal is clicked', () => {
		it( 'should go back to the overview', async () => {
			const context = createMockContext( vi.fn() );
			mockGlobalContext( context );
			render( <RevalidateModal /> );

			// The modal reports an outside click without an event, unlike Escape and the close button.
			const overlay = document.querySelector( '.components-modal__screen-overlay' );
			const press = { bubbles: true, button: 0 };

			// jsdom has no PointerEvent, and the modal only closes on the primary button.
			fireEvent( overlay, new window.MouseEvent( 'pointerdown', press ) );
			fireEvent( overlay, new window.MouseEvent( 'pointerup', press ) );

			await waitFor( () =>
				expect( context.navigateToScreen ).toHaveBeenCalledWith( 'home' )
			);
		} );
	} );
} );
