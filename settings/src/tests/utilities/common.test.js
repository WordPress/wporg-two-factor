/**
 * Local dependencies
 */
import {
	refreshRecord,
	getErrorMessage,
	getWordPressOrgUrl,
	getScreenFromUrl,
} from '../../utilities/common';

describe( 'refreshRecord', () => {
	let mockRecord;

	beforeEach( () => {
		mockRecord = {
			edit: vi.fn(),
			save: vi.fn(),
		};
	} );

	afterEach( () => {
		mockRecord.edit.mockReset();
		mockRecord.save.mockReset();
	} );

	it( 'should call edit and save methods on the record object', async () => {
		await refreshRecord( mockRecord );

		expect( mockRecord.edit ).toHaveBeenCalledWith( {
			refreshRecordFakeKey: '',
		} );
		expect( mockRecord.save ).toHaveBeenCalled();
	} );
} );

describe( 'getWordPressOrgUrl', () => {
	it.each( [
		[ 'https://wordpress.org/a/edit/b', 'https://wordpress.org/a/edit/b' ],
		[ 'https://profiles.wordpress.org/tester/', 'https://profiles.wordpress.org/tester/' ],
		[ 'https://www.wordpress.org/a', 'https://www.wordpress.org/a' ],
		[ 'https://WORDPRESS.ORG/a', 'https://wordpress.org/a' ],
		[ 'https://wordpress.org', 'https://wordpress.org/' ],
		[ 'https://wordpress.org/a/', 'https://wordpress.org/a/' ],
		[ 'https://user@wordpress.org/a', 'https://user@wordpress.org/a' ],
	] )( 'returns the normalised URL for %p', ( url, expected ) => {
		expect( getWordPressOrgUrl( url ) ).toBe( expected );
	} );

	it.each( [
		[ null ],
		[ undefined ],
		[ '' ],
		[ '0' ],
		[ 'not a url' ],
		[ 'http://wordpress.org/a' ],
		[ '//wordpress.org/a' ],
		[ '/a/edit/b' ],
		[ 'https://notwordpress.org/a' ],
		[ 'https://wordpress.org.example.test/a' ],
		[ 'https://example.test/wordpress.org/a' ],
		[ 'javascript:alert(1)' ],
		[ 'javascript://wordpress.org/%0aalert(1)' ],
		[ 'data://wordpress.org/x' ],
		[ 'ftp://wordpress.org/x' ],
	] )( 'returns null for %p', ( url ) => {
		expect( getWordPressOrgUrl( url ) ).toBeNull();
	} );
} );

describe( 'getScreenFromUrl', () => {
	const url = ( search ) =>
		new URL( 'https://profiles.wordpress.org/tester/profile/security/' + search );

	it.each( [
		[ '', false, 'home' ],
		[ '?screen=home', false, 'home' ],
		[ '?screen=totp', false, 'totp' ],
		[ '?screen=application-passwords', false, 'application-passwords' ],
		[ '?screen=congratulations', false, 'home' ],
		[ '?screen=congratulations', true, 'congratulations' ],
		[ '?screen=svn-password', true, 'home' ],
		[ '?screen=nope', false, 'home' ],
		[ '?screen=nope', true, 'home' ],
		[ '?screen=', true, 'home' ],
		[ '?screen=TOTP', true, 'home' ],
	] )( 'resolves %p (onboarding: %p) to %p', ( search, isOnboarding, expected ) => {
		expect( getScreenFromUrl( url( search ), isOnboarding ) ).toBe( expected );
	} );
} );

describe( 'getErrorMessage', () => {
	it.each( [
		[ 'an error', new Error( 'Offline' ), 'Offline' ],
		[ 'a string', 'Key name cannot be empty.', 'Key name cannot be empty.' ],
		[ 'an error response', { responseJSON: { data: 'Bad request.' } }, 'Bad request.' ],
	] )( 'returns the message of %s', ( name, error, message ) => {
		expect( getErrorMessage( error ) ).toBe( message );
	} );

	it.each( [
		[ 'a request that never arrived', { status: 0, statusText: 'error' } ],
		[ 'a response that is not a message', { responseJSON: { data: [ { code: 'failed' } ] } } ],
		[ 'a rejected nonce', -1 ],
		[ 'nothing', undefined ],
	] )( 'returns something readable for %s', ( name, error ) => {
		expect( getErrorMessage( error ) ).toBe( 'Something went wrong. Please try again.' );
	} );
} );
