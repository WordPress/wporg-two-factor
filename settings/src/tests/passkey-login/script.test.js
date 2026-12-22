/**
 * The passkey login script is a standalone file outside the block, loaded here as the login page would load it.
 */
const STORAGE_KEY = 'wporg-passkey-login';
const LOGIN_FORM = `
	<form id="loginform" action="${ window.location.origin }/wp-login.php" method="post">
		<input name="log" autocomplete="username">
		<input name="pwd" type="password" autocomplete="current-password">
		<input name="rememberme" type="checkbox">
		<button name="wp-submit">Log In</button>
	</form>
`;

const bytes = ( text ) => new TextEncoder().encode( text ).buffer;
const credential = {
	id: 'cGFzc2tleQ',
	type: 'public-key',
	authenticatorAttachment: 'platform',
	response: {
		clientDataJSON: bytes( 'client data' ),
		authenticatorData: bytes( 'authenticator data' ),
		signature: bytes( 'signature' ),
		userHandle: bytes( 'user' ),
	},
};

/**
 * Lets the script's promises settle.
 */
const settle = () => new Promise( ( resolve ) => setTimeout( resolve ) );

/**
 * Ends a request the way browsers do when it is aborted, and leaves it open otherwise.
 *
 * @param {Object}      options
 * @param {AbortSignal} options.signal
 */
const waitForAnswer = ( { signal } ) =>
	new Promise( ( resolve, reject ) => {
		signal.addEventListener( 'abort', () => reject( signal.reason ) );
	} );

/**
 * Runs the script against a login page.
 *
 * @param {string} html     The page.
 * @param {number} lifetime How long the challenge is valid, in seconds.
 */
const loadPage = async ( html = LOGIN_FORM, lifetime = 3600 ) => {
	vi.resetModules();
	document.body.innerHTML = html;
	window.wporgPasskeyLogin = {
		options: { challenge: 'b2xk', rpId: 'example.org', lifetime },
		l10n: { button: 'Log in with a passkey', busy: 'Logging in…', failed: 'Try again.' },
	};

	await import( '../../../../passkey-login/script.js' );
	await settle();
};

const getButton = () => document.querySelector( '.wporg-passkey-login button' );
const getNote = () => document.querySelector( '.wporg-passkey-login [role="status"]' ).textContent;
const getChallenge = ( [ { publicKey } ] ) => new TextDecoder().decode( publicKey.challenge );

describe( 'passkey login script', () => {
	const get = vi.fn();
	let submit, posted, scripts;

	beforeEach( () => {
		get.mockImplementation( waitForAnswer );
		vi.stubGlobal( 'PublicKeyCredential', {
			isConditionalMediationAvailable: vi.fn().mockResolvedValue( true ),
			signalUnknownCredential: vi.fn().mockResolvedValue(),
		} );
		Object.defineProperty( navigator, 'credentials', { configurable: true, value: { get } } );
		vi.spyOn( document, 'hasFocus' ).mockReturnValue( true );
		submit = vi
			.spyOn( window.HTMLFormElement.prototype, 'submit' )
			.mockImplementation( function () {
				posted = new FormData( this ).get( 'wporg_passkey' );
			} );

		// Every page has its own window, so the timer and listeners of one test must not affect the next.
		scripts = new AbortController();
		const addEventListener = window.addEventListener;
		vi.spyOn( window, 'addEventListener' ).mockImplementation( ( type, listener ) =>
			addEventListener.call( window, type, listener, { signal: scripts.signal } )
		);
		vi.spyOn( window, 'setInterval' ).mockImplementation( () => {} );
	} );

	afterEach( () => {
		scripts.abort();
		window.localStorage.clear();
		document.cookie = 'wporg_passkey_logged_out=; max-age=0';
		vi.restoreAllMocks();
		vi.unstubAllGlobals();
		get.mockReset();
	} );

	it( 'leaves the page alone in browsers without passkeys', async () => {
		vi.stubGlobal( 'PublicKeyCredential', undefined );
		await loadPage();

		expect( getButton() ).toBeNull();
	} );

	it( 'offers passkeys in the username field and with a button, without a dialog', async () => {
		await loadPage();

		expect( getButton().textContent ).toBe( 'Log in with a passkey' );
		expect( document.querySelector( '[name="log"]' ).getAttribute( 'autocomplete' ) ).toBe(
			'username webauthn'
		);
		expect( get ).toHaveBeenCalledTimes( 1 );
		expect( get.mock.calls[ 0 ][ 0 ] ).toMatchObject( {
			mediation: 'conditional',
			publicKey: { rpId: 'example.org', userVerification: 'required' },
		} );
	} );

	it( 'offers passkeys in username fields without an autocomplete attribute', async () => {
		await loadPage( LOGIN_FORM.replace( ' autocomplete="username"', '' ) );

		expect( document.querySelector( '[name="log"]' ).getAttribute( 'autocomplete' ) ).toBe(
			'webauthn'
		);
		expect( get ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'posts the answer with the login form', async () => {
		get.mockResolvedValue( credential );
		await loadPage();

		const answer = JSON.parse( posted );
		expect( answer ).toMatchObject( { id: credential.id, type: 'public-key' } );
		expect( window.atob( answer.response.signature ) ).toBe( 'signature' );
		expect( window.atob( answer.response.userHandle ) ).toBe( 'user' );
		expect( submit ).toHaveBeenCalledTimes( 1 );
		expect( getButton().disabled ).toBe( true );
	} );

	it( 'leaves the password login usable when the answer gets stuck', async () => {
		get.mockResolvedValue( credential );
		await loadPage();

		expect( document.querySelector( '[name="wp-submit"]' ).disabled ).toBe( false );
		expect( document.querySelector( '[name="wporg_passkey"]' ) ).toBeNull();
	} );

	it( 'stays out of the way when only the password is missing', async () => {
		window.localStorage.setItem( STORAGE_KEY, '1' );
		await loadPage(
			LOGIN_FORM.replace(
				'</form>',
				'<input type="hidden" name="wporg_verified_passkey"></form>'
			)
		);
		document.getElementById( 'loginform' ).dispatchEvent( new Event( 'submit' ) );

		expect( getButton() ).toBeNull();
		expect( get ).not.toHaveBeenCalled();
		// The next login can be automatic.
		expect( window.localStorage.getItem( STORAGE_KEY ) ).toBe( '1' );
	} );

	it( 'ends the offer in the username field before the button opens the dialog', async () => {
		await loadPage();
		get.mockResolvedValue( credential );
		getButton().click();
		await settle();

		expect( get.mock.calls[ 0 ][ 0 ].signal.aborted ).toBe( true );
		expect( get.mock.calls[ 1 ][ 0 ].mediation ).toBeUndefined();
		expect( submit ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'waits for the browser to end one request before making the next', async () => {
		let end;
		get.mockReturnValueOnce( new Promise( ( resolve, reject ) => ( end = reject ) ) );
		await loadPage();
		getButton().click();
		await settle();
		expect( get ).toHaveBeenCalledTimes( 1 );

		end( new DOMException( '', 'AbortError' ) );
		await settle();
		expect( get ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'explains what to do after the dialog was closed, and offers passkeys in the field again', async () => {
		await loadPage();
		get.mockRejectedValueOnce( new DOMException( '', 'NotAllowedError' ) );
		getButton().click();
		await settle();

		expect( getNote() ).toBe( 'Try again.' );
		expect( submit ).not.toHaveBeenCalled();
		expect( get.mock.lastCall[ 0 ].mediation ).toBe( 'conditional' );
	} );

	it.each( [
		[ true, '1' ],
		[ false, '0' ],
	] )( 'remembers a passkey on this device, with "Remember me" %p', async ( checked, stored ) => {
		await loadPage();
		document.querySelector( '[name="rememberme"]' ).checked = checked;
		get.mockResolvedValue( credential );
		getButton().click();
		await settle();

		expect( window.localStorage.getItem( STORAGE_KEY ) ).toBe( stored );
	} );

	it( 'does not remember a passkey on another device', async () => {
		window.localStorage.setItem( STORAGE_KEY, '1' );
		get.mockResolvedValue( { ...credential, authenticatorAttachment: 'cross-platform' } );
		await loadPage();

		expect( window.localStorage.getItem( STORAGE_KEY ) ).toBeNull();
	} );

	it( 'opens the dialog right away after the last login used a passkey', async () => {
		window.localStorage.setItem( STORAGE_KEY, '1' );
		get.mockResolvedValue( credential );
		await loadPage();

		expect( get.mock.calls[ 0 ][ 0 ].mediation ).toBeUndefined();
		expect( document.querySelector( '[name="rememberme"]' ).checked ).toBe( true );
		expect( submit ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does not open the dialog again after it was closed', async () => {
		window.localStorage.setItem( STORAGE_KEY, '0' );
		get.mockRejectedValueOnce( new DOMException( '', 'NotAllowedError' ) );
		await loadPage();

		expect( getNote() ).toBe( '' );
		expect( window.localStorage.getItem( STORAGE_KEY ) ).toBeNull();
	} );

	it.each( [
		[ 'logging out', () => ( document.cookie = 'wporg_passkey_logged_out=1' ), LOGIN_FORM ],
		[
			'a failed login',
			() => {},
			`<div id="login_error">Wrong password.</div>${ LOGIN_FORM }`,
		],
		[
			'opening the page in the background',
			() => document.hasFocus.mockReturnValue( false ),
			LOGIN_FORM,
		],
	] )( 'does not open the dialog after %s', async ( name, prepare, html ) => {
		window.localStorage.setItem( STORAGE_KEY, '1' );
		prepare();
		await loadPage( html );

		expect( get ).toHaveBeenCalledTimes( 1 );
		expect( get.mock.calls[ 0 ][ 0 ].mediation ).toBe( 'conditional' );
	} );

	it( 'forgets the passkey when someone logs in with a password', async () => {
		await loadPage();
		window.localStorage.setItem( STORAGE_KEY, '1' );
		document.getElementById( 'loginform' ).dispatchEvent( new Event( 'submit' ) );

		expect( window.localStorage.getItem( STORAGE_KEY ) ).toBeNull();
	} );

	it( 'gets a new challenge when the page was open for too long', async () => {
		const json = async () => ( { challenge: 'bmV3', rpId: 'example.org', lifetime: 3600 } );
		const fetch = vi.fn().mockResolvedValue( { json } );
		vi.stubGlobal( 'fetch', fetch );
		await loadPage( LOGIN_FORM, 0 );

		expect( fetch.mock.calls[ 0 ][ 0 ].search ).toBe( '?action=passkey_challenge' );
		expect( getChallenge( get.mock.calls[ 0 ] ) ).toBe( 'new' );
	} );

	it.each( [
		[ 'while the page is in use', () => window.setInterval.mock.calls[ 0 ][ 0 ]() ],
		[ 'when coming back to it', () => window.dispatchEvent( new Event( 'focus' ) ) ],
	] )( 'renews the challenge %s', async ( name, trigger ) => {
		const json = async () => ( { challenge: 'bmV3', rpId: 'example.org', lifetime: 3600 } );
		vi.stubGlobal( 'fetch', vi.fn().mockResolvedValue( { json } ) );
		await loadPage();
		trigger();
		await settle();
		expect( get ).toHaveBeenCalledTimes( 1 );

		vi.spyOn( Date, 'now' ).mockReturnValue( Date.now() + 3600 * 1000 );
		trigger();
		await settle();
		expect( getChallenge( get.mock.lastCall ) ).toBe( 'new' );
	} );

	it( 'reloads when the browser brings back a page whose challenge was used', async () => {
		const reload = vi.fn();
		vi.stubGlobal( 'location', { ...window.location, search: '', reload } );
		await loadPage();

		window.dispatchEvent( new window.PageTransitionEvent( 'pageshow', { persisted: false } ) );
		expect( reload ).not.toHaveBeenCalled();
		window.dispatchEvent( new window.PageTransitionEvent( 'pageshow', { persisted: true } ) );
		expect( reload ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'has the browser remove a passkey that is no longer in the account', async () => {
		await loadPage(
			`<div id="login_error"><span data-unknown-passkey="Z29uZQ">Unknown.</span></div>${ LOGIN_FORM }`
		);

		expect( window.PublicKeyCredential.signalUnknownCredential ).toHaveBeenCalledWith( {
			rpId: 'example.org',
			credentialId: 'Z29uZQ',
		} );
	} );
} );
