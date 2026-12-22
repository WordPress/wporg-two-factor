/**
 * Local dependencies
 */
import { getPasskeyName } from '../../utilities/passkey-name';

const createCredential = ( authenticatorAttachment, transports ) => ( {
	authenticatorAttachment,
	response: { getTransports: () => transports },
} );

describe( 'getPasskeyName', () => {
	it.each( [
		[
			'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36',
			'Chrome on macOS',
		],
		[
			'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36 Edg/140.0.0.0',
			'Edge on Windows',
		],
		[
			'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.6 Mobile/15E148 Safari/604.1',
			'Safari on iPhone',
		],
		[
			'Mozilla/5.0 (Android 16; Mobile; rv:143.0) Gecko/143.0 Firefox/143.0',
			'Firefox on Android',
		],
		[ 'Something else', 'Passkey' ],
	] )( 'names a passkey after the browser and device: %s', ( userAgent, expected ) => {
		expect( getPasskeyName( createCredential( 'platform', [ 'internal' ] ), userAgent ) ).toBe(
			expected
		);
	} );

	it( 'does not name a passkey on another device after this one', () => {
		expect( getPasskeyName( createCredential( 'cross-platform', [ 'usb' ] ) ) ).toBe(
			'Security key'
		);
		expect( getPasskeyName( createCredential( 'cross-platform', [ 'hybrid' ] ) ) ).toBe(
			'Phone or tablet'
		);
	} );
} );
