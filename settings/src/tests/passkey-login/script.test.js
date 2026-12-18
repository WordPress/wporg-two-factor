/**
 * The passkey login script is a standalone file outside the block, loaded here as the login page would load it.
 */
const OPTIONS_URL = '/wp-json/wporg-two-factor/1.0/passkey-login-options';
const HINT = 'wporg_passkey=1';

const BUTTON = `
	<p class="wporg-passkey-login" hidden>
		<button type="button" class="button wporg-passkey-login__button">Log in with a passkey</button>
		<span class="wporg-passkey-login__message" role="alert"></span>
	</p>`;

let listeners = [];
let visibility = 'visible';
let navigationType = 'navigate';
let credentials;

/**
 * Renders a login form as the server prints it.
 *
 * @param {Object}  args
 * @param {boolean} args.core Whether it's the form of `wp-login.php`, which gets the button inside it.
 */
const renderForm = ( { core = false } = {} ) => {
	document.body.innerHTML = `
		<form id="loginform" method="post" action="/wp-login.php">
			<p class="login-username">
				<input type="text" name="log" id="user_login" value="typed" required ${
					core ? 'autocomplete="username"' : ''
				} />
			</p>
			<p><input type="password" name="pwd" id="user_pass" value="secret" /></p>
			<input type="hidden" name="wporg_passkey_response" value="" />
			<input type="hidden" name="wporg_passkey_challenge" value="" />
			${ core ? BUTTON : '' }
			<input type="submit" name="wp-submit" id="wp-submit" value="Log In" />
		</form>
		${ core ? '' : BUTTON }`;
};

/**
 * Stands in for the browser's WebAuthn API.
 *
 * Requests for autofill stay pending until a test settles them, as they do in browsers. The prompt answers
 * with what the test queued in `modal`, and is cancelled by default.
 *
 * @return {Object} The mocked `get()`, the pending autofill requests and the answers for the prompt.
 */
const mockWebAuthn = () => {
	const mock = { conditional: [], modal: [] };

	mock.get = vi.fn( ( { mediation, signal } ) => {
		if ( 'conditional' !== mediation ) {
			const answer = mock.modal.shift() || new DOMException( 'Cancelled', 'NotAllowedError' );

			return answer.response ? Promise.resolve( answer ) : Promise.reject( answer );
		}

		return new Promise( ( resolve, reject ) => {
			mock.conditional.push( { resolve, reject } );
			signal.addEventListener( 'abort', () =>
				reject( new DOMException( 'Aborted', 'AbortError' ) )
			);
		} );
	} );

	Object.defineProperty( navigator, 'credentials', { configurable: true, value: mock } );

	window.PublicKeyCredential = {
		isConditionalMediationAvailable: vi.fn().mockResolvedValue( true ),
		signalUnknownCredential: vi.fn().mockResolvedValue(),
	};

	return mock;
};

/**
 * Makes what a passkey answers with.
 *
 * @return {Object} A credential, as `navigator.credentials.get()` resolves with.
 */
const getCredential = () => ( {
	id: 'a2V5',
	type: 'public-key',
	getClientExtensionResults: () => ( {} ),
	response: {
		clientDataJSON: new TextEncoder().encode( 'client' ).buffer,
		authenticatorData: new TextEncoder().encode( 'auth' ).buffer,
		// Bytes that base64 and base64url encode differently.
		signature: new Uint8Array( [ 251, 255 ] ).buffer,
		userHandle: new TextEncoder().encode( 'user' ).buffer,
	},
} );

/**
 * Runs the script against the current document, as the login page would.
 *
 * @param {Object} settings Settings that differ from a login page without anything special.
 * @return {Object} What the script exports. Its `ready` resolves when the page waits for the visitor.
 */
const loadScript = async ( settings = {} ) => {
	vi.resetModules();
	globalThis.wporgPasskeyLogin = {
		// The challenge decodes to bytes that base64 and base64url encode differently.
		options: { challenge: '-__-.1700000600.signature', rpId: 'example.org', lifetime: 600 },
		optionsUrl: OPTIONS_URL,
		promptOnLoad: false,
		passwordStep: false,
		unknownCredential: '',
		responseField: 'wporg_passkey_response',
		challengeField: 'wporg_passkey_challenge',
		hintCookie: 'wporg_passkey',
		cookieDomain: '',
		l10n: { failed: 'That passkey could not be used.' },
		...settings,
	};

	await import( '../../../../passkey-login/script.js' );

	return window.wp.wporgPasskeyLogin;
};

/**
 * Gets the requests the script made, by kind.
 *
 * @param {string|undefined} mediation `conditional` for autofill, nothing for the prompt.
 * @return {Object[]} What `navigator.credentials.get()` was called with.
 */
const getRequests = ( mediation ) =>
	credentials.get.mock.calls
		.map( ( [ request ] ) => request )
		.filter( ( request ) => request.mediation === mediation );

describe( 'passkey login script', () => {
	let submit;

	beforeEach( () => {
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'clearTimeout', 'Date' ] } );

		// Each test loads the script anew, and the listeners of the one before must not answer.
		listeners = [];
		[ window, document ].forEach( ( target ) => {
			const add = target.addEventListener.bind( target );

			vi.spyOn( target, 'addEventListener' ).mockImplementation( ( type, listener ) => {
				listeners.push( [ target, type, listener ] );
				add( type, listener );
			} );
		} );

		visibility = 'visible';
		navigationType = 'navigate';

		Object.defineProperty( document, 'visibilityState', {
			configurable: true,
			get: () => visibility,
		} );
		Object.defineProperty( navigator, 'webdriver', { configurable: true, value: false } );
		vi.spyOn( document, 'hasFocus' ).mockReturnValue( true );
		window.performance.getEntriesByType = vi.fn( () => [ { type: navigationType } ] );

		window.fetch = vi.fn().mockResolvedValue( {
			ok: true,
			json: async () => ( {
				challenge: 'bmV3.1700001200.signature',
				rpId: 'example.org',
				lifetime: 600,
			} ),
		} );

		submit = vi
			.spyOn( window.HTMLFormElement.prototype, 'submit' )
			.mockImplementation( () => {} );
		credentials = mockWebAuthn();
		document.cookie = HINT + '; path=/';

		renderForm();
	} );

	afterEach( () => {
		listeners.forEach( ( [ target, type, listener ] ) =>
			target.removeEventListener( type, listener )
		);

		vi.restoreAllMocks();
		vi.useRealTimers();

		delete window.PublicKeyCredential;
		delete navigator.credentials;
		delete window.wp.wporgPasskeyLogin;

		window.sessionStorage.clear();
		window.localStorage.clear();
		document.cookie = 'wporg_passkey=; path=/; max-age=0';
		document.body.replaceChildren();
	} );

	describe( 'without passkey support', () => {
		it( 'leaves the form alone in browsers without WebAuthn', async () => {
			delete window.PublicKeyCredential;

			const { ready } = await loadScript( { promptOnLoad: true } );
			await ready;

			expect( credentials.get ).not.toHaveBeenCalled();
			expect( document.querySelector( '.wporg-passkey-login' ).hidden ).toBe( true );
			expect( document.getElementById( 'user_login' ).hasAttribute( 'autocomplete' ) ).toBe(
				false
			);
		} );

		it( 'does nothing on pages without the login form', async () => {
			document.body.replaceChildren();

			const { ready } = await loadScript( { promptOnLoad: true } );
			await ready;

			expect( credentials.get ).not.toHaveBeenCalled();
		} );

		it( 'does nothing when the server sent no settings', async () => {
			await loadScript();
			delete window.wp.wporgPasskeyLogin;

			vi.resetModules();
			delete globalThis.wporgPasskeyLogin;
			await import( '../../../../passkey-login/script.js' );

			expect( window.wp.wporgPasskeyLogin ).toBeUndefined();
		} );
	} );

	describe( 'autofill', () => {
		it( 'offers passkeys in the fields, and shows nothing else', async () => {
			const { ready } = await loadScript();
			await ready;

			expect( getRequests() ).toHaveLength( 0 );
			expect( getRequests( 'conditional' ) ).toHaveLength( 1 );

			const { publicKey, signal } = getRequests( 'conditional' )[ 0 ];

			expect( Array.from( publicKey.challenge ) ).toEqual( [ 251, 255, 254 ] );
			expect( publicKey ).toMatchObject( {
				rpId: 'example.org',
				allowCredentials: [],
				userVerification: 'preferred',
			} );
			expect( signal.aborted ).toBe( false );

			expect( document.getElementById( 'user_login' ).getAttribute( 'autocomplete' ) ).toBe(
				'username webauthn'
			);
			expect( document.getElementById( 'user_pass' ).getAttribute( 'autocomplete' ) ).toBe(
				'current-password webauthn'
			);
		} );

		it( 'keeps the tokens of a page that has them', async () => {
			document
				.getElementById( 'user_login' )
				.setAttribute( 'autocomplete', 'username webauthn' );

			const { ready } = await loadScript();
			await ready;

			expect( document.getElementById( 'user_login' ).getAttribute( 'autocomplete' ) ).toBe(
				'username webauthn'
			);
		} );

		it( 'is skipped by browsers that cannot offer passkeys in autofill', async () => {
			window.PublicKeyCredential.isConditionalMediationAvailable.mockResolvedValue( false );

			const { ready } = await loadScript();
			await ready;

			expect( credentials.get ).not.toHaveBeenCalled();

			delete window.PublicKeyCredential.isConditionalMediationAvailable;
			await window.wp.wporgPasskeyLogin.startConditional();

			expect( credentials.get ).not.toHaveBeenCalled();
		} );

		it( 'sends the passkey with the form, in place of what was typed', async () => {
			const { ready } = await loadScript();
			await ready;

			credentials.conditional[ 0 ].resolve( getCredential() );
			await vi.waitFor( () => expect( submit ).toHaveBeenCalledTimes( 1 ) );

			const form = document.getElementById( 'loginform' );

			expect( submit.mock.contexts[ 0 ] ).toBe( form );
			expect( form.elements.wporg_passkey_challenge.value ).toBe(
				'-__-.1700000600.signature'
			);
			expect( JSON.parse( form.elements.wporg_passkey_response.value ) ).toEqual( {
				id: 'a2V5',
				type: 'public-key',
				clientExtensionResults: {},
				response: {
					clientDataJSON: 'Y2xpZW50',
					authenticatorData: 'YXV0aA',
					signature: '-_8',
					userHandle: 'dXNlcg',
				},
			} );
			expect( form.elements.log.value ).toBe( '' );
			expect( form.elements.pwd.value ).toBe( '' );

			// Nothing asks for another passkey while the form is on its way.
			await window.wp.wporgPasskeyLogin.startConditional();
			expect( credentials.get ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'sends keys that do not name their user, for the server to turn down', async () => {
			const credential = getCredential();
			credential.response.userHandle = null;

			const { ready } = await loadScript();
			await ready;

			credentials.conditional[ 0 ].resolve( credential );
			await vi.waitFor( () => expect( submit ).toHaveBeenCalledTimes( 1 ) );

			const { response } = JSON.parse(
				document.getElementById( 'loginform' ).elements.wporg_passkey_response.value
			);

			expect( response.userHandle ).toBeNull();
		} );

		it( 'is offered again after a passkey was picked and then cancelled', async () => {
			const { ready } = await loadScript();
			await ready;

			vi.setSystemTime( Date.now() + 5000 );
			credentials.conditional[ 0 ].reject(
				new DOMException( 'Cancelled', 'NotAllowedError' )
			);

			await vi.waitFor( () => expect( getRequests( 'conditional' ) ).toHaveLength( 2 ) );
			expect( submit ).not.toHaveBeenCalled();
		} );

		it( 'is not offered again when the browser refuses it right away', async () => {
			const { ready, stopConditional } = await loadScript();
			await ready;

			credentials.conditional[ 0 ].reject( new DOMException( 'Refused', 'NotAllowedError' ) );
			await stopConditional();
			await Promise.resolve();

			expect( getRequests( 'conditional' ) ).toHaveLength( 1 );
		} );

		it( 'is not offered again after another kind of failure', async () => {
			const { ready, stopConditional } = await loadScript();
			await ready;

			vi.setSystemTime( Date.now() + 5000 );
			credentials.conditional[ 0 ].reject(
				new DOMException( 'Wrong site', 'SecurityError' )
			);
			await stopConditional();
			await Promise.resolve();

			expect( getRequests( 'conditional' ) ).toHaveLength( 1 );
		} );
	} );

	describe( 'prompt on load', () => {
		it( 'opens once for a browser with a passkey, and logs in', async () => {
			credentials.modal.push( getCredential() );

			const { ready } = await loadScript( { promptOnLoad: true } );
			await ready;

			expect( getRequests() ).toHaveLength( 1 );
			expect( getRequests()[ 0 ].publicKey.allowCredentials ).toEqual( [] );
			expect( getRequests( 'conditional' ) ).toHaveLength( 0 );
			expect( submit ).toHaveBeenCalledTimes( 1 );
			expect( window.sessionStorage.getItem( 'wporgPasskeyPrompted' ) ).toBe( '1' );
		} );

		it.each( [
			[ 'the server did not ask for it', () => ( { promptOnLoad: false } ) ],
			[ 'the browser is automated', () => vi.spyOn( navigator, 'webdriver', 'get' ) ],
			[ 'the page was reached with Back', () => ( navigationType = 'back_forward' ) ],
			[
				'it opened in this tab before',
				() => window.sessionStorage.setItem( 'wporgPasskeyPrompted', '1' ),
			],
			[
				'it was closed too often',
				() => window.localStorage.setItem( 'wporgPasskeyDismissals', '3' ),
			],
		] )( 'stays closed when %s', async ( reason, arrange ) => {
			const settings = arrange();

			if ( 'the browser is automated' === reason ) {
				settings.mockReturnValue( true );
			}

			const { ready } = await loadScript( { promptOnLoad: true, ...settings } );
			await ready;

			expect( getRequests() ).toHaveLength( 0 );
			expect( getRequests( 'conditional' ) ).toHaveLength( 1 );
		} );

		it( 'waits until the visitor looks at the page', async () => {
			visibility = 'hidden';
			credentials.modal.push( getCredential() );

			const { ready } = await loadScript( { promptOnLoad: true } );
			await Promise.resolve();

			expect( credentials.get ).not.toHaveBeenCalled();

			// Visible, but another window has the focus.
			visibility = 'visible';
			document.hasFocus.mockReturnValue( false );
			document.dispatchEvent( new window.Event( 'visibilitychange' ) );
			await Promise.resolve();

			expect( credentials.get ).not.toHaveBeenCalled();

			document.hasFocus.mockReturnValue( true );
			window.dispatchEvent( new window.Event( 'focus' ) );
			await ready;

			expect( getRequests() ).toHaveLength( 1 );
			expect( submit ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'falls back to autofill when it is closed, and remembers that', async () => {
			const { ready } = await loadScript( { promptOnLoad: true } );
			await ready;

			expect( getRequests() ).toHaveLength( 1 );
			expect( getRequests( 'conditional' ) ).toHaveLength( 1 );
			expect( submit ).not.toHaveBeenCalled();
			expect( window.localStorage.getItem( 'wporgPasskeyDismissals' ) ).toBe( '1' );
			expect( document.cookie ).toContain( HINT );
		} );

		it( 'stops opening after it was closed three times in a row', async () => {
			window.localStorage.setItem( 'wporgPasskeyDismissals', '2' );

			const { ready } = await loadScript( { promptOnLoad: true } );
			await ready;

			expect( document.cookie ).not.toContain( HINT );
			expect( window.localStorage.getItem( 'wporgPasskeyDismissals' ) ).toBeNull();
		} );

		it( 'starts counting anew after a passkey was used', async () => {
			window.localStorage.setItem( 'wporgPasskeyDismissals', '2' );
			credentials.modal.push( getCredential() );

			const { ready } = await loadScript( { promptOnLoad: true } );
			await ready;

			expect( window.localStorage.getItem( 'wporgPasskeyDismissals' ) ).toBeNull();
			expect( document.cookie ).toContain( HINT );
		} );

		it( 'does not count a prompt that failed as closed', async () => {
			credentials.modal.push( new DOMException( 'Wrong site', 'SecurityError' ) );

			const { ready } = await loadScript( { promptOnLoad: true } );
			await ready;

			expect( window.localStorage.getItem( 'wporgPasskeyDismissals' ) ).toBeNull();
			expect( getRequests( 'conditional' ) ).toHaveLength( 1 );
		} );

		it( 'works where the browser keeps storage away from the page', async () => {
			vi.spyOn( window.Storage.prototype, 'getItem' ).mockImplementation( () => {
				throw new DOMException( 'Denied', 'SecurityError' );
			} );
			vi.spyOn( window.Storage.prototype, 'setItem' ).mockImplementation( () => {
				throw new DOMException( 'Denied', 'SecurityError' );
			} );

			const { ready } = await loadScript( { promptOnLoad: true } );
			await ready;

			expect( getRequests() ).toHaveLength( 1 );
			expect( getRequests( 'conditional' ) ).toHaveLength( 1 );
		} );
	} );

	describe( 'button', () => {
		it( 'is shown below the form', async () => {
			const { ready } = await loadScript();
			await ready;

			const wrapper = document.querySelector( '.wporg-passkey-login' );

			expect( wrapper.hidden ).toBe( false );
			expect( wrapper.previousElementSibling ).toBe( document.getElementById( 'loginform' ) );
		} );

		it( 'moves out of the form of wp-login.php', async () => {
			renderForm( { core: true } );

			const { ready } = await loadScript();
			await ready;

			const form = document.getElementById( 'loginform' );
			const wrapper = document.querySelector( '.wporg-passkey-login' );

			expect( form.contains( wrapper ) ).toBe( false );
			expect( form.nextElementSibling ).toBe( wrapper );
			expect( wrapper.hidden ).toBe( false );
		} );

		it( 'opens the prompt in place of autofill, and logs in', async () => {
			credentials.modal.push( getCredential() );

			const { ready } = await loadScript();
			await ready;

			const button = document.querySelector( '.wporg-passkey-login button' );
			button.click();

			await vi.waitFor( () => expect( submit ).toHaveBeenCalledTimes( 1 ) );

			// Browsers allow one request at a time.
			expect( getRequests( 'conditional' )[ 0 ].signal.aborted ).toBe( true );
			expect( getRequests() ).toHaveLength( 1 );
			expect( button.disabled ).toBe( true );
			expect( getRequests( 'conditional' ) ).toHaveLength( 1 );
		} );

		it( 'returns to autofill when the prompt is closed', async () => {
			const { ready } = await loadScript();
			await ready;

			const button = document.querySelector( '.wporg-passkey-login button' );
			button.click();

			await vi.waitFor( () => expect( getRequests( 'conditional' ) ).toHaveLength( 2 ) );

			expect( button.disabled ).toBe( false );
			expect( document.querySelector( '.wporg-passkey-login__message' ).textContent ).toBe(
				''
			);
			expect( window.localStorage.getItem( 'wporgPasskeyDismissals' ) ).toBeNull();
		} );

		it( 'can be used again after an answer the script cannot read', async () => {
			credentials.modal.push( { response: {} } );
			credentials.modal.push( getCredential() );

			const { ready } = await loadScript();
			await ready;

			const button = document.querySelector( '.wporg-passkey-login button' );

			button.click();
			await vi.waitFor( () => expect( getRequests( 'conditional' ) ).toHaveLength( 2 ) );

			expect( submit ).not.toHaveBeenCalled();
			expect( button.disabled ).toBe( false );

			button.click();
			await vi.waitFor( () => expect( submit ).toHaveBeenCalledTimes( 1 ) );
		} );

		it( 'says when the passkey could not be used', async () => {
			credentials.modal.push( new DOMException( 'Wrong site', 'SecurityError' ) );
			credentials.modal.push( new DOMException( 'Cancelled', 'NotAllowedError' ) );

			const { ready } = await loadScript();
			await ready;

			const button = document.querySelector( '.wporg-passkey-login button' );
			const message = document.querySelector( '.wporg-passkey-login__message' );

			button.click();
			await vi.waitFor( () => expect( getRequests( 'conditional' ) ).toHaveLength( 2 ) );

			expect( message.textContent ).toBe( 'That passkey could not be used.' );
			expect( button.disabled ).toBe( false );

			// The message goes away with the next attempt.
			button.click();
			await vi.waitFor( () => expect( getRequests( 'conditional' ) ).toHaveLength( 3 ) );

			expect( message.textContent ).toBe( '' );
		} );
	} );

	describe( 'challenge', () => {
		it( 'is replaced before it expires, also for the pending autofill', async () => {
			const { ready } = await loadScript();
			await ready;

			await vi.advanceTimersByTimeAsync( 479 * 1000 );
			expect( window.fetch ).not.toHaveBeenCalled();

			await vi.advanceTimersByTimeAsync( 1000 );
			await vi.waitFor( () => expect( getRequests( 'conditional' ) ).toHaveLength( 2 ) );

			expect( window.fetch ).toHaveBeenCalledWith( OPTIONS_URL, {
				method: 'POST',
				credentials: 'same-origin',
			} );
			expect( getRequests( 'conditional' )[ 0 ].signal.aborted ).toBe( true );
			expect(
				new TextDecoder().decode( getRequests( 'conditional' )[ 1 ].publicKey.challenge )
			).toBe( 'new' );

			credentials.conditional[ 1 ].resolve( getCredential() );
			await vi.waitFor( () => expect( submit ).toHaveBeenCalledTimes( 1 ) );

			expect(
				document.getElementById( 'loginform' ).elements.wporg_passkey_challenge.value
			).toBe( 'bmV3.1700001200.signature' );

			// And again, before the new one expires.
			await vi.advanceTimersByTimeAsync( 480 * 1000 );
			expect( window.fetch ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'is replaced without starting autofill that was not running', async () => {
			window.PublicKeyCredential.isConditionalMediationAvailable.mockResolvedValue( false );

			const { ready, refreshOptions } = await loadScript();
			await ready;
			await refreshOptions();

			expect( window.fetch ).toHaveBeenCalledTimes( 1 );
			expect( credentials.get ).not.toHaveBeenCalled();
		} );

		it.each( [
			[ 'an error', { ok: false } ],
			[ 'something else', { ok: true, json: async () => ( { code: 'rest_no_route' } ) } ],
		] )( 'is kept when the server answers with %s', async ( kind, response ) => {
			window.fetch.mockResolvedValue( response );

			const { ready, refreshOptions } = await loadScript();
			await ready;
			await refreshOptions();

			expect( getRequests( 'conditional' ) ).toHaveLength( 1 );
			expect( getRequests( 'conditional' )[ 0 ].signal.aborted ).toBe( false );
		} );

		it( 'is kept when the server cannot be reached', async () => {
			window.fetch.mockRejectedValue( new TypeError( 'Failed to fetch' ) );

			const { ready, refreshOptions } = await loadScript();
			await ready;

			await expect( refreshOptions() ).resolves.toBeUndefined();
			expect( getRequests( 'conditional' ) ).toHaveLength( 1 );
		} );

		it( 'is replaced when the visitor returns to a page that slept through its timer', async () => {
			const { ready } = await loadScript();
			await ready;

			document.dispatchEvent( new window.Event( 'visibilitychange' ) );
			expect( window.fetch ).not.toHaveBeenCalled();

			vi.setSystemTime( Date.now() + 500 * 1000 );

			visibility = 'hidden';
			document.dispatchEvent( new window.Event( 'visibilitychange' ) );
			expect( window.fetch ).not.toHaveBeenCalled();

			visibility = 'visible';
			document.dispatchEvent( new window.Event( 'visibilitychange' ) );
			expect( window.fetch ).toHaveBeenCalledTimes( 1 );
		} );
	} );

	describe( 'a response belongs to one submission', () => {
		it( 'is not sent with a form that is submitted by hand', async () => {
			const { ready } = await loadScript();
			await ready;

			const form = document.getElementById( 'loginform' );

			// What a browser brings back with the Back button.
			form.elements.wporg_passkey_response.value = '{"id":"old"}';
			form.elements.wporg_passkey_challenge.value = 'old.1.signature';
			form.addEventListener( 'submit', ( event ) => event.preventDefault() );
			form.dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );

			expect( form.elements.wporg_passkey_response.value ).toBe( '' );
			expect( form.elements.wporg_passkey_challenge.value ).toBe( '' );
			expect( form.elements.log.value ).toBe( 'typed' );
		} );

		it( 'is forgotten by a page that comes back from the browser’s cache', async () => {
			credentials.modal.push( getCredential() );

			const { ready } = await loadScript();
			await ready;

			const form = document.getElementById( 'loginform' );
			const button = document.querySelector( '.wporg-passkey-login button' );

			button.click();
			await vi.waitFor( () => expect( submit ).toHaveBeenCalledTimes( 1 ) );

			const pageshow = new window.Event( 'pageshow' );
			pageshow.persisted = true;
			window.dispatchEvent( pageshow );

			expect( form.elements.wporg_passkey_response.value ).toBe( '' );
			expect( form.elements.wporg_passkey_challenge.value ).toBe( '' );
			expect( button.disabled ).toBe( false );
			expect( window.fetch ).toHaveBeenCalledTimes( 1 );

			// Passkeys are offered again.
			await window.wp.wporgPasskeyLogin.startConditional();
			expect( getRequests( 'conditional' ) ).toHaveLength( 2 );
		} );

		it( 'is not touched by a page that is shown for the first time', async () => {
			const { ready } = await loadScript();
			await ready;

			window.dispatchEvent( new window.Event( 'pageshow' ) );

			expect( window.fetch ).not.toHaveBeenCalled();
		} );
	} );

	describe( 'after the server turned a key down', () => {
		it( 'lets the browser forget a key the server does not know', async () => {
			const { ready } = await loadScript( { unknownCredential: 'a2V5' } );
			await ready;

			expect( window.PublicKeyCredential.signalUnknownCredential ).toHaveBeenCalledWith( {
				rpId: 'example.org',
				credentialId: 'a2V5',
			} );
			expect( document.cookie ).not.toContain( HINT );
			expect( getRequests( 'conditional' ) ).toHaveLength( 1 );
		} );

		it( 'carries on in browsers that cannot forget keys', async () => {
			window.PublicKeyCredential.signalUnknownCredential.mockRejectedValue(
				new DOMException( 'Refused', 'SecurityError' )
			);

			const first = await loadScript( { unknownCredential: 'a2V5' } );
			await first.ready;

			expect( getRequests( 'conditional' ) ).toHaveLength( 1 );

			await first.stopConditional();
			delete window.PublicKeyCredential.signalUnknownCredential;

			const second = await loadScript( { unknownCredential: 'a2V5' } );
			await second.ready;

			expect( getRequests( 'conditional' ) ).toHaveLength( 2 );
		} );
	} );

	describe( 'password step', () => {
		it( 'asks for the password alone, after a key that did not verify its user', async () => {
			const { ready } = await loadScript( { passwordStep: true, promptOnLoad: true } );
			await ready;

			const username = document.getElementById( 'user_login' );

			expect( username.closest( 'p' ).hidden ).toBe( true );
			expect( username.required ).toBe( false );
			expect( username.value ).toBe( '' );
			expect( document.activeElement ).toBe( document.getElementById( 'user_pass' ) );
			expect( document.querySelector( '.wporg-passkey-login' ).hidden ).toBe( true );
			expect( credentials.get ).not.toHaveBeenCalled();
		} );

		it( 'hides a username field that stands on its own', async () => {
			const username = document.getElementById( 'user_login' );
			document.getElementById( 'loginform' ).prepend( username );

			const { ready } = await loadScript( { passwordStep: true } );
			await ready;

			expect( username.hidden ).toBe( true );
		} );
	} );
} );
