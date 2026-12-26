/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';
import { vi } from 'vitest';

/**
 * Local dependencies
 */
import PrintButton from '../../components/print-button';

describe( 'PrintButton', () => {
	const originalPrint = window.print;

	beforeEach( () => {
		window.print = vi.fn();
	} );

	afterEach( () => {
		window.print = originalPrint;
	} );

	it( 'should call window.print when clicked', () => {
		render( <PrintButton /> );

		fireEvent.click( screen.getByRole( 'button', { name: 'Print' } ) );

		expect( window.print ).toHaveBeenCalledTimes( 1 );
	} );
} );
