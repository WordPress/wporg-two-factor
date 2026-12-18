window.wp = window.wp || {};

( function ( settings, wp ) {
	if ( ! settings ) {
		return;
	}

	// The prompt opens by itself once per tab.
	const PROMPTED_KEY = 'wporgPasskeyPrompted';

	// After this many cancelled prompts in a row, the browser stops being treated as having a passkey.
	const DISMISSALS_KEY = 'wporgPasskeyDismissals';
	const MAX_DISMISSALS = 3;

	// The share of a challenge's lifetime after which the page gets a new one.
	const REFRESH_AFTER = 0.8;

	// An autofill request that ends sooner than this, in milliseconds, isn't started again.
	const CONDITIONAL_RESTART_AFTER = 1000;

	let options = settings.options;
	let optionsTime = Date.now();
	let conditionalController = null;
	let conditionalRequest = null;
	let refreshTimer = null;
	let submitted = false;

	const form = document.getElementById( 'loginform' );
	const wrapper = document.querySelector( '.wporg-passkey-login' );
	const button = wrapper?.querySelector( 'button' );
	const message = wrapper?.querySelector( '.wporg-passkey-login__message' );

	/**
	 * Decodes a base64url string, as the server sends challenges.
	 *
	 * @param {string} value The encoded value.
	 * @return {Uint8Array} The bytes.
	 */
	const base64UrlToBytes = function ( value ) {
		const base64 = value.replace( /-/g, '+' ).replace( /_/g, '/' );
		const padded = base64 + '='.repeat( ( 4 - ( base64.length % 4 ) ) % 4 );

		return Uint8Array.from( window.atob( padded ), ( character ) => character.charCodeAt( 0 ) );
	};

	/**
	 * Encodes bytes as base64url, as the server reads responses.
	 *
	 * @param {ArrayBuffer} buffer The bytes.
	 * @return {string} The encoded value.
	 */
	const bytesToBase64Url = function ( buffer ) {
		return window
			.btoa( String.fromCharCode( ...new Uint8Array( buffer ) ) )
			.replace( /\+/g, '-' )
			.replace( /\//g, '_' )
			.replace( /=+$/, '' );
	};

	/**
	 * Reads a value that outlives the page, where the browser allows it.
	 *
	 * @param {string} storage `sessionStorage` or `localStorage`.
	 * @param {string} key     The name of the value.
	 * @return {string|null} The value.
	 */
	const read = function ( storage, key ) {
		try {
			return window[ storage ].getItem( key );
		} catch {
			return null;
		}
	};

	/**
	 * Keeps a value beyond the page, where the browser allows it.
	 *
	 * @param {string}      storage `sessionStorage` or `localStorage`.
	 * @param {string}      key     The name of the value.
	 * @param {string|null} value   The value, or null to remove it.
	 */
	const write = function ( storage, key, value ) {
		try {
			if ( null === value ) {
				window[ storage ].removeItem( key );
			} else {
				window[ storage ].setItem( key, value );
			}
		} catch {}
	};

	/**
	 * Forgets that this browser has a passkey, so that the prompt stops opening by itself.
	 */
	const clearHint = function () {
		const domain = settings.cookieDomain ? '; domain=' + settings.cookieDomain : '';

		document.cookie = settings.hintCookie + '=; path=/; max-age=0' + domain;
	};

	/**
	 * Whether this page can ask for a passkey at all.
	 *
	 * @return {boolean} False in browsers without WebAuthn, and inside frames.
	 */
	const isSupported = function () {
		return (
			!! window.PublicKeyCredential && !! navigator.credentials && window.top === window.self
		);
	};

	/**
	 * Gets what a passkey request asks for: any key of this site, without naming a user.
	 *
	 * @return {Object} The `publicKey` member of the request.
	 */
	const getPublicKey = function () {
		return {
			challenge: base64UrlToBytes( options.challenge.split( '.' )[ 0 ] ),
			rpId: options.rpId,
			allowCredentials: [],
			userVerification: 'preferred',
		};
	};

	/**
	 * Sends the passkey's response with the login form, in place of a username and a password.
	 *
	 * @param {PublicKeyCredential} credential What the browser returned.
	 */
	const submit = function ( credential ) {
		const response = credential.response;
		const value = JSON.stringify( {
			id: credential.id,
			type: credential.type,
			clientExtensionResults: credential.getClientExtensionResults(),
			response: {
				clientDataJSON: bytesToBase64Url( response.clientDataJSON ),
				authenticatorData: bytesToBase64Url( response.authenticatorData ),
				signature: bytesToBase64Url( response.signature ),
				userHandle: response.userHandle ? bytesToBase64Url( response.userHandle ) : null,
			},
		} );

		submitted = true;
		window.clearTimeout( refreshTimer );
		write( 'localStorage', DISMISSALS_KEY, null );

		form.elements[ settings.challengeField ].value = options.challenge;
		form.elements[ settings.responseField ].value = value;

		// The passkey says who logs in. A password that the browser filled in stays here.
		form.elements.log.value = '';
		form.elements.pwd.value = '';

		// Not `requestSubmit()`: the empty fields may be required. Not `form.submit()`: a field can be named "submit".
		window.HTMLFormElement.prototype.submit.call( form );
	};

	/**
	 * Empties the passkey fields, so that a response only ever travels with the submission it was made for.
	 *
	 * Browsers bring a form's values back with the Back button.
	 */
	const clearResponse = function () {
		form.elements[ settings.responseField ].value = '';
		form.elements[ settings.challengeField ].value = '';
	};

	/**
	 * Stops offering passkeys in the fields' autofill, and waits until the browser has let go of the request.
	 *
	 * @return {Promise} Resolves when another request can start.
	 */
	const stopConditional = async function () {
		const request = conditionalRequest;

		conditionalController?.abort();
		conditionalController = null;
		conditionalRequest = null;

		await request;
	};

	/**
	 * Offers passkeys in the autofill of the username and password fields.
	 *
	 * It shows nothing to visitors who have no passkey for this site.
	 *
	 * @return {Promise} Resolves once the request is pending, or isn't possible.
	 */
	const startConditional = async function () {
		if (
			submitted ||
			conditionalRequest ||
			! window.PublicKeyCredential.isConditionalMediationAvailable
		) {
			return;
		}

		if ( ! ( await window.PublicKeyCredential.isConditionalMediationAvailable() ) ) {
			return;
		}

		const controller = new window.AbortController();
		const started = Date.now();
		let restart = false;

		conditionalController = controller;
		conditionalRequest = navigator.credentials
			.get( {
				publicKey: getPublicKey(),
				mediation: 'conditional',
				signal: controller.signal,
			} )
			.then( submit )
			.catch( ( error ) => {
				/*
				 * Some browsers end the request when the visitor picks a passkey and then cancels. Offer
				 * passkeys again, unless the request ended right away, which it would do again.
				 */
				restart =
					! controller.signal.aborted &&
					'NotAllowedError' === error?.name &&
					Date.now() - started > CONDITIONAL_RESTART_AFTER;
			} )
			.finally( () => {
				if ( conditionalController === controller ) {
					conditionalController = null;
					conditionalRequest = null;
				}

				if ( restart ) {
					startConditional();
				}
			} );
	};

	/**
	 * Opens the browser's passkey prompt.
	 *
	 * @return {Promise<string>} `submitted`, `dismissed` when it was cancelled or timed out, or `failed`.
	 */
	const prompt = async function () {
		await stopConditional();

		try {
			submit( await navigator.credentials.get( { publicKey: getPublicKey() } ) );

			return 'submitted';
		} catch ( error ) {
			return 'NotAllowedError' === error?.name || 'AbortError' === error?.name
				? 'dismissed'
				: 'failed';
		}
	};

	/**
	 * Whether the prompt opens by itself on this page.
	 *
	 * The server said that this browser has a passkey and that the visit is a fresh one. The rest is what
	 * only the browser knows.
	 *
	 * @return {boolean} Whether to open it.
	 */
	const shouldPromptOnLoad = function () {
		const navigation = window.performance?.getEntriesByType?.( 'navigation' )[ 0 ];

		return (
			!! settings.promptOnLoad &&
			! navigator.webdriver &&
			'back_forward' !== navigation?.type &&
			! read( 'sessionStorage', PROMPTED_KEY ) &&
			parseInt( read( 'localStorage', DISMISSALS_KEY ) || 0, 10 ) < MAX_DISMISSALS
		);
	};

	/**
	 * Waits for the visitor to look at the page. Browsers refuse a prompt from a background tab.
	 *
	 * @return {Promise} Resolves when the page is visible and has the focus.
	 */
	const whenActive = function () {
		return new Promise( ( resolve ) => {
			const check = function () {
				if ( 'visible' !== document.visibilityState || ! document.hasFocus() ) {
					return;
				}

				document.removeEventListener( 'visibilitychange', check );
				window.removeEventListener( 'focus', check );
				resolve();
			};

			document.addEventListener( 'visibilitychange', check );
			window.addEventListener( 'focus', check );
			check();
		} );
	};

	/**
	 * Opens the prompt by itself, once, and remembers when the visitor keeps closing it.
	 *
	 * @return {Promise} Resolves when the prompt is closed.
	 */
	const promptOnLoad = async function () {
		await whenActive();

		write( 'sessionStorage', PROMPTED_KEY, '1' );

		if ( 'dismissed' !== ( await prompt() ) ) {
			return;
		}

		const dismissals = parseInt( read( 'localStorage', DISMISSALS_KEY ) || 0, 10 ) + 1;

		if ( dismissals >= MAX_DISMISSALS ) {
			clearHint();
			write( 'localStorage', DISMISSALS_KEY, null );
		} else {
			write( 'localStorage', DISMISSALS_KEY, String( dismissals ) );
		}
	};

	/**
	 * Gets a new challenge before the one on the page expires, for login pages that are left open.
	 *
	 * @return {Promise} Resolves when the pending request uses the new challenge.
	 */
	const refreshOptions = async function () {
		try {
			// With the cookies, among them the one of a browser that tests passkey login.
			const response = await window.fetch( settings.optionsUrl, {
				method: 'POST',
				credentials: 'same-origin',
			} );

			if ( ! response.ok ) {
				return;
			}

			const fresh = await response.json();

			if ( ! fresh?.challenge ) {
				return;
			}

			const pending = !! conditionalRequest;

			options = fresh;
			optionsTime = Date.now();
			scheduleRefresh();

			if ( pending ) {
				await stopConditional();
				await startConditional();
			}
		} catch {}
	};

	/**
	 * Plans the next challenge, for when most of this one's lifetime has passed.
	 */
	const scheduleRefresh = function () {
		window.clearTimeout( refreshTimer );
		refreshTimer = window.setTimeout( refreshOptions, options.lifetime * REFRESH_AFTER * 1000 );
	};

	/**
	 * Gets a new challenge when the page was away for so long that its timer didn't run in time.
	 *
	 * @param {Event} event A `pageshow` or `visibilitychange` event.
	 */
	const onReturn = function ( event ) {
		// A page from the browser's cache may have been submitted before.
		if ( event.persisted ) {
			submitted = false;
			clearResponse();

			if ( button ) {
				button.disabled = false;
			}
		}

		const stale = Date.now() - optionsTime > options.lifetime * REFRESH_AFTER * 1000;

		if ( 'visible' === document.visibilityState && ( event.persisted || stale ) ) {
			refreshOptions();
		}
	};

	/**
	 * Adds the token that makes a field's autofill offer passkeys, where the page doesn't have it.
	 *
	 * @param {string} id           The ID of the field.
	 * @param {string} autocomplete The field's own autofill token.
	 */
	const offerPasskeysIn = function ( id, autocomplete ) {
		const field = document.getElementById( id );

		if ( field && ! /\bwebauthn\b/.test( field.getAttribute( 'autocomplete' ) || '' ) ) {
			field.setAttribute( 'autocomplete', autocomplete + ' webauthn' );
		}
	};

	/**
	 * Turns the form into the one that asks for the password, after a key that didn't verify its user.
	 *
	 * The key already said who logs in, and the form doesn't.
	 */
	const showPasswordStep = function () {
		const username = form.elements.log;
		const password = form.elements.pwd;

		username.value = '';
		username.required = false;
		( username.closest( 'p' ) || username ).hidden = true;

		password.focus();
	};

	/**
	 * Handles the button that opens the prompt, for passkeys that autofill doesn't offer.
	 *
	 * @return {Promise} Resolves when the prompt is closed.
	 */
	const onButtonClick = async function () {
		message.textContent = '';
		button.disabled = true;

		const result = await prompt();

		if ( 'submitted' === result ) {
			return;
		}

		button.disabled = false;

		if ( 'failed' === result ) {
			message.textContent = settings.l10n.failed;
		}

		await startConditional();
	};

	/**
	 * Sets the login form up.
	 *
	 * @return {Promise} Resolves when the page is waiting for the visitor.
	 */
	const init = async function () {
		if ( ! form ) {
			return;
		}

		// A response is only sent by `submit()`, which doesn't fire this event.
		form.addEventListener( 'submit', clearResponse );

		if ( settings.passwordStep ) {
			showPasswordStep();
			return;
		}

		if ( ! isSupported() ) {
			return;
		}

		// The server doesn't know the key that was just presented: its passkey manager can forget it, too.
		if ( settings.unknownCredential ) {
			clearHint();

			try {
				await window.PublicKeyCredential.signalUnknownCredential?.( {
					rpId: options.rpId,
					credentialId: settings.unknownCredential,
				} );
			} catch {}
		}

		offerPasskeysIn( 'user_login', 'username' );
		offerPasskeysIn( 'user_pass', 'current-password' );

		if ( wrapper && button ) {
			// Core's login page prints the button inside its form.
			if ( form.contains( wrapper ) ) {
				form.after( wrapper );
			}

			wrapper.hidden = false;
			button.addEventListener( 'click', onButtonClick );
		}

		scheduleRefresh();
		window.addEventListener( 'pageshow', onReturn );
		document.addEventListener( 'visibilitychange', onReturn );

		if ( shouldPromptOnLoad() ) {
			await promptOnLoad();
		}

		await startConditional();
	};

	wp.wporgPasskeyLogin = {
		ready: init(),
		prompt,
		refreshOptions,
		startConditional,
		stopConditional,
	};
} )( window.wporgPasskeyLogin, window.wp );
