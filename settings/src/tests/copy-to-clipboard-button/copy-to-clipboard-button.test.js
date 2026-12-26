/**
 * External dependencies
 */
import { act, fireEvent, render, screen } from '@testing-library/react';
import { vi } from 'vitest';

/**
 * Local dependencies
 */
import CopyToClipboardButton from '../../components/copy-to-clipboard-button';

describe( 'CopyToClipboardButton', () => {
	const originalClipboard = navigator.clipboard;

	beforeEach( () => {
		vi.useFakeTimers();
		Object.defineProperty( navigator, 'clipboard', {
			value: {
				writeText: vi.fn( () => Promise.resolve() ),
			},
			configurable: true,
		} );
	} );

	afterEach( () => {
		vi.useRealTimers();
		Object.defineProperty( navigator, 'clipboard', {
			value: originalClipboard,
			configurable: true,
		} );
	} );

	it( 'should copy contents to clipboard and temporarily show Copied!', async () => {
		render( <CopyToClipboardButton contents="secret-code" /> );

		const button = screen.getByRole( 'button', { name: 'Copy' } );
		expect( button.classList.contains( 'is-secondary' ) ).toBe( true );

		await act( async () => {
			fireEvent.click( button );
			await Promise.resolve();
		} );

		expect( navigator.clipboard.writeText ).toHaveBeenCalledWith( 'secret-code' );
		expect( screen.getByRole( 'button', { name: 'Copied!' } ) ).toBeTruthy();

		act( () => {
			vi.advanceTimersByTime( 2000 );
		} );

		expect( screen.getByRole( 'button', { name: 'Copy' } ) ).toBeTruthy();
	} );

	it( 'should apply a custom button variant', () => {
		render( <CopyToClipboardButton contents="secret-code" variant="primary" /> );

		const button = screen.getByRole( 'button', { name: 'Copy' } );
		expect( button.classList.contains( 'is-primary' ) ).toBe( true );
	} );
} );
