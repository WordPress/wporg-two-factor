/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';
import { vi } from 'vitest';

/**
 * Local dependencies
 */
import DownloadTxtButton from '../../components/download-button';

describe( 'DownloadTxtButton', () => {
	const originalCreateObjectURL = URL.createObjectURL;

	beforeEach( () => {
		URL.createObjectURL = vi.fn( () => 'blob:mock-url' );
	} );

	afterEach( () => {
		URL.createObjectURL = originalCreateObjectURL;
		vi.restoreAllMocks();
	} );

	it( 'should download a text file with the default filename', () => {
		const clickSpy = vi
			.spyOn( window.HTMLAnchorElement.prototype, 'click' )
			.mockImplementation( () => {} );

		render( <DownloadTxtButton contents="code-1\ncode-2" /> );
		fireEvent.click( screen.getByRole( 'button', { name: 'Download' } ) );

		expect( URL.createObjectURL ).toHaveBeenCalledTimes( 1 );
		expect( URL.createObjectURL.mock.calls[ 0 ][ 0 ] ).toBeInstanceOf( Blob );
		expect( clickSpy ).toHaveBeenCalledTimes( 1 );
		expect( clickSpy.mock.instances[ 0 ].download ).toBe( 'wordpress-org-backup-codes.txt' );
		expect( clickSpy.mock.instances[ 0 ].href ).toBe( 'blob:mock-url' );
		expect( document.body.querySelector( 'a' ) ).toBeNull();
	} );

	it( 'should use a custom filename when provided', () => {
		const clickSpy = vi
			.spyOn( window.HTMLAnchorElement.prototype, 'click' )
			.mockImplementation( () => {} );

		render( <DownloadTxtButton contents="hello" fileName="custom-codes.txt" /> );
		fireEvent.click( screen.getByRole( 'button', { name: 'Download' } ) );

		expect( clickSpy ).toHaveBeenCalledTimes( 1 );
		expect( clickSpy.mock.instances[ 0 ].download ).toBe( 'custom-codes.txt' );
	} );
} );
