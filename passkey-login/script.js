/**
 * Lets people log in with a passkey, from the username field or with a button.
 */
( () => {
	const { l10n } = window.wporgPasskeyLogin;
	const form = document.getElementById( 'loginform' );

	// Once a passkey was verified, and only needs the password this one time, there is nothing left to do here.
	if ( ! form || ! window.PublicKeyCredential || form.elements.wporg_verified_passkey ) {
		return;
	}

	let options, expiresAt;
	const setOptions = ( newOptions ) => {
		options = newOptions;
		// Leaves five minutes for answering.
		expiresAt = Date.now() + ( options.lifetime - 300 ) * 1000;
	};
	setOptions( window.wporgPasskeyLogin.options );

	const button = document.createElement( 'button' );
	const note = document.createElement( 'p' );
	button.type = 'button';
	button.className = 'button button-secondary button-large';
	button.textContent = l10n.button;
	note.setAttribute( 'role', 'status' );

	// The login theme styles what comes after the form.
	form.after( button, note );

	const decode = ( base64url ) =>
		Uint8Array.from(
			window.atob( base64url.replace( /-/g, '+' ).replace( /_/g, '/' ) ),
			( character ) => character.charCodeAt( 0 )
		);
	const encode = ( buffer ) =>
		buffer && window.btoa( String.fromCharCode( ...new Uint8Array( buffer ) ) );

	/*
	 * Asks the browser for a passkey. It only allows one request at a time, and refuses a new one until the last one
	 * has really ended.
	 */
	let controller = new AbortController();
	let lastRequest = Promise.resolve();
	const ask = async ( mediation ) => {
		controller.abort();
		controller = new AbortController();
		const { signal } = controller;

		await lastRequest;

		if ( Date.now() > expiresAt ) {
			const url = new URL( form.action );
			url.searchParams.set( 'action', 'passkey_challenge' );
			setOptions( await ( await window.fetch( url, { signal } ) ).json() );
		}

		signal.throwIfAborted();

		const request = navigator.credentials.get( {
			mediation,
			signal,
			publicKey: {
				challenge: decode( options.challenge ),
				rpId: options.rpId,
				userVerification: 'required',
			},
		} );
		lastRequest = request.catch( () => {} );

		return request;
	};

	// Posts the answer with the login form, so that it is processed like any other login.
	const logIn = ( { id, type, response } ) => {
		const input = document.createElement( 'input' );
		input.type = 'hidden';
		input.name = 'wporg_passkey';
		input.value = JSON.stringify( {
			id,
			type,
			response: {
				clientDataJSON: encode( response.clientDataJSON ),
				authenticatorData: encode( response.authenticatorData ),
				signature: encode( response.signature ),
				userHandle: encode( response.userHandle ),
			},
		} );
		form.append( input );

		button.textContent = l10n.busy;
		button.disabled = true;
		form.submit();

		// If this login gets stuck and is stopped, the password still has to work.
		input.remove();
	};

	let isPrompting = false;

	// Offers passkeys in the username field. People who don't have one won't notice.
	const offer = async () => {
		const isAvailable = await window.PublicKeyCredential.isConditionalMediationAvailable?.();

		if ( isAvailable && ! isPrompting ) {
			ask( 'conditional' ).then( logIn, () => {} );
		}
	};

	// Opens the browser's passkey dialog.
	const prompt = async () => {
		if ( isPrompting ) {
			return;
		}

		isPrompting = true;
		note.textContent = '';

		try {
			logIn( await ask() );
		} catch {
			note.textContent = l10n.failed;
			isPrompting = false;
			offer();
		}
	};

	button.addEventListener( 'click', prompt );

	// Keeps the challenge fresh for as long as the page is in use, and when coming back to it.
	const renew = () => {
		if ( ! isPrompting && document.hasFocus() && Date.now() > expiresAt ) {
			offer();
		}
	};
	window.setInterval( renew, 60000 );
	window.addEventListener( 'focus', renew );

	// Coming back after logging in shows this page as it was left, with a challenge that has been used.
	window.addEventListener( 'pageshow', ( event ) => {
		if ( event.persisted ) {
			window.location.reload();
		}
	} );

	// Core's login form doesn't have these.
	for ( const field of [ form.elements.log, form.elements.pwd ] ) {
		const autocomplete = field.getAttribute( 'autocomplete' );

		if ( ! autocomplete.includes( 'webauthn' ) ) {
			field.setAttribute( 'autocomplete', autocomplete + ' webauthn' );
		}
	}

	// Have the browser remove a passkey that is no longer in the account, so that it isn't offered again.
	const { unknownPasskey } = document.querySelector( '[data-unknown-passkey]' )?.dataset ?? {};
	const forgotten =
		unknownPasskey &&
		window.PublicKeyCredential.signalUnknownCredential?.( {
			rpId: options.rpId,
			credentialId: unknownPasskey,
		} );

	Promise.resolve( forgotten )
		.catch( () => {} )
		.then( offer );
} )();
