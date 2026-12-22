const BROWSERS = [
	[ /Edg(e|A|iOS)?\//, 'Edge' ],
	[ /OPR\//, 'Opera' ],
	[ /(Firefox|FxiOS)\//, 'Firefox' ],
	[ /(Chrome|CriOS)\//, 'Chrome' ],
	[ /Safari\//, 'Safari' ],
];

const SYSTEMS = [
	[ /iPhone/, 'iPhone' ],
	[ /iPad/, 'iPad' ],
	[ /Android/, 'Android' ],
	[ /Mac OS X/, 'macOS' ],
	[ /Windows/, 'Windows' ],
	[ /CrOS/, 'ChromeOS' ],
	[ /Linux/, 'Linux' ],
];

/**
 * Name a new passkey, so that people don't have to. They can rename it later.
 *
 * @param {PublicKeyCredential} credential The credential the browser created.
 * @param {string}              userAgent  The browser's user agent string.
 *
 * @return {string} For example "Chrome on macOS", or "Security key".
 */
export function getPasskeyName( credential, userAgent = navigator.userAgent ) {
	if ( 'cross-platform' === credential.authenticatorAttachment ) {
		return credential.response.getTransports?.().includes( 'hybrid' )
			? 'Phone or tablet'
			: 'Security key';
	}

	const find = ( names ) => names.find( ( [ pattern ] ) => pattern.test( userAgent ) )?.[ 1 ];

	return [ find( BROWSERS ), find( SYSTEMS ) ].filter( Boolean ).join( ' on ' ) || 'Passkey';
}
