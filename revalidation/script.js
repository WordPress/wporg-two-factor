window.wp = window.wp || {};

( function( settings, wp ) {
	let revalidateModal = false;
	let triggerEvent = false

	// The two-factor page is always on the site that printed these settings.
	const revalidationOrigin = new URL( settings.url, window.location.href ).origin;

	// Returns the expiry time of the sudo cookie.
	const getRevalidateExpiry = function() {
		const sudoCookieValue = document.cookie.split( /;\s*/ ).filter(
			(cookie) => cookie.startsWith( settings.cookieName + '=' )
		)[0]?.split('=')[1] || false;

		if ( ! sudoCookieValue ) {
			return false;
		}

		const expiry = new Date( parseInt( sudoCookieValue ) * 1000 );
		if ( expiry < new Date() ) {
			return false;
		}

		return expiry;
	};

	// Whether or not revalidation is required.
	const revalidateRequired = function() {
		return ! getRevalidateExpiry();
	};

	/**
	 * Is the provided URL this site's revalidation url?
	 *
	 * @param {string} url The address, absolute or relative to this page.
	 * @return {boolean} Whether it is.
	 */
	const urlLooksLikeRevalidationURL = function( url ) {
		try {
			const parsed = new URL( url, window.location.href );

			return (
				parsed.origin === revalidationOrigin &&
				parsed.pathname.endsWith( '/wp-login.php' ) &&
				'revalidate_2fa' === parsed.searchParams.get( 'action' )
			);
		} catch {
			return false;
		}
	};

	/**
	 * Returns the address to continue to, if it is on this site or an https wordpress.org one.
	 *
	 * @param {string|null} url The address, absolute or relative to this page.
	 * @return {string|false} The full address, or false when the script should not continue to it.
	 */
	const getContinueURL = function( url ) {
		if ( ! url ) {
			return false;
		}

		let parsed;
		try {
			parsed = new URL( url, window.location.href );
		} catch {
			return false;
		}

		const isThisSite     = parsed.origin === window.location.origin;
		const isWordPressOrg = 'https:' === parsed.protocol &&
			( 'wordpress.org' === parsed.hostname || parsed.hostname.endsWith( '.wordpress.org' ) );

		return ( isThisSite || isWordPressOrg ) ? parsed.href : false;
	};

	// Display a modal dialog asking to revalidate.
	const displayModal = function() {
		// Remove any existing dialog from the DOM.
		if ( revalidateModal ) {
			revalidateModal.remove();
		}

		const triggerElement = triggerEvent?.submitter || triggerEvent?.currentTarget || triggerEvent?.target;

		revalidateModal = document.createElement( 'dialog' );
		revalidateModal.className = 'wporg-2fa-revalidate-modal';

		// A dismissed dialog goes away, along with the action that was waiting for it.
		const modal = revalidateModal;
		modal.addEventListener( 'close', function() {
			modal.remove();

			if ( revalidateModal === modal ) {
				revalidateModal = false;
				triggerEvent    = false;
			}
		} );

		const heading = document.createElement( 'h1' );
		heading.textContent = settings.l10n.title;
		revalidateModal.appendChild( heading );

		const revalidationMessage = document.createElement( 'p' );
		revalidationMessage.textContent = triggerElement?.dataset['2faMessage'] || settings.l10n.message;
		revalidateModal.appendChild( revalidationMessage );

		const linkHref  = triggerElement?.href || triggerElement?.action || triggerElement?.formAction || '';
		const iframeSrc = urlLooksLikeRevalidationURL( linkHref ) ? linkHref : settings.url;

		const iframe = document.createElement( 'iframe' );
		iframe.src = iframeSrc + '&interim-login=1';
		revalidateModal.appendChild( iframe );

		const closeButton = document.createElement( 'button' );
		closeButton.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M13 11.8l6.1-6.3-1-1-6.1 6.2-6.1-6.2-1 1 6.1 6.3-6.5 6.7 1 1 6.5-6.6 6.5 6.6 1-1z"></path></svg>';
		closeButton.addEventListener( 'click', function() {
			revalidateModal.close();
		} );
		revalidateModal.appendChild( closeButton );

		document.body.appendChild( revalidateModal );

		revalidateModal.showModal();
	};

	// Remove the revalidate URL from the link/form/formbutton, replacing it with the redirect_to if present.
	const maybeRemoveRevalidateURL = function( element ) {
		// If we're on a element within the target element (as denoted by the data attribute, or href), run up the tree.
		while (
			element &&
			(
				(
					// Elements designated with data-2fa-required.
					element.dataset &&
					! ( '2faRequired' in element.dataset )
				) || (
					// Elements with a href that appears to be a revalidation URL.
					'A' === element.tagName.toUpperCase() &&
					! element.href.includes( 'action=revalidate_2fa' )
				)
			) &&
			element.parentElement
		) {
			element = element.parentElement;
		}

		if ( ! element ) {
			return false;
		}

		const attributesToCheckFor = [ 'href', 'action', 'formAction' ];
		let linkUrl      = '';
		let targetAttr   = '';

		for ( var attr of attributesToCheckFor ) {
			if ( element.hasAttribute( attr ) && element.getAttribute( attr ) ) {
				linkUrl    = element.getAttribute( attr );
				targetAttr = attr;
				break;
			}
		}

		if (
			! linkUrl ||
			! targetAttr ||
			! urlLooksLikeRevalidationURL( linkUrl ) ||
			! linkUrl.includes( 'redirect_to=' )
		) {
			return false;
		}

		const href     = new URL( linkUrl, window.location.href );
		const redirect = getContinueURL( href.searchParams.get( 'redirect_to' ) );

		if ( ! redirect ) {
			return false;
		}

		// Overwrite.
		element.setAttribute( targetAttr, redirect );

		return true;
	};

	// Handle the click event on a link, checking if revalidation is required prior to proceeding.
	const maybeRevalidateOnLinkNavigate = function( e ) {
		// Check to see if revalidation is required, otherwise we're in Sudo mode.
		if ( ! revalidateRequired() ) {
			maybeRemoveRevalidateURL( e.submitter || e.currentTarget || e.target );
			return;
		}

		triggerEvent = e;

		// Prevent the default action.
		e.preventDefault();

		// If we're here, we need to revalidate the session, trigger the modal.
		displayModal();
	};

	// Wait for the revalidation to complete.
	const messageHandler = function( event ) {
		const frame = revalidateModal?.open ? revalidateModal.querySelector( 'iframe' ) : null;

		// Only the two-factor page in the open dialog can report that it is done.
		if (
			event?.data?.type !== 'reValidationComplete' ||
			! frame?.contentWindow ||
			event.source !== frame.contentWindow ||
			event.origin !== revalidationOrigin
		) {
			return;
		}

		// Import and reset, before closing the dialog runs its close listener.
		const modal           = revalidateModal;
		const theTriggerEvent = triggerEvent;
		revalidateModal = false;
		triggerEvent    = false;

		modal.close();
		modal.remove();

		// Maybe remove the revalidate URL from the last target.
		if ( theTriggerEvent?.target ) {
			maybeRemoveRevalidateURL( theTriggerEvent.target );
		}
		// If it's a form, remove it from the element that's triggering us.
		if ( theTriggerEvent?.submitter ) {
			maybeRemoveRevalidateURL( theTriggerEvent.submitter );
		}

		// Finally, notify others.
		( theTriggerEvent?.target || window ).dispatchEvent( new Event( 'reValidationComplete', { bubbles: true } ) );

		// If the last event was a click, throw that again, but by re-creating it.
		if ( theTriggerEvent?.type === 'click' ) {
			theTriggerEvent.target.dispatchEvent(
				new theTriggerEvent.constructor( theTriggerEvent.type, theTriggerEvent )
			);
		} else if ( theTriggerEvent?.type === 'submit' ) {
			// Request the form submit in the context of the original submitter (to ensure form* attributes are respected).
			theTriggerEvent.target.requestSubmit( theTriggerEvent.submitter || theTriggerEvent.target );
		}
	};

	// Export these functions for other scripts and debugging.
	wp.wporg2faRevalidation = {
		getRevalidateExpiry,
		revalidateRequired,
		urlLooksLikeRevalidationURL,
		displayModal,
		maybeRemoveRevalidateURL,
		maybeRevalidateOnLinkNavigate,
		messageHandler,
	};

	/*
	 * Attach event listeners to all revalidate links and those that require 2FA sessions.
	 *
	 * If the element is an action inside a form, we'll listen on submit.
	 *  (The .form attribute is only present on input & submission elements).
	 * If the element is a form, we listen on submit.
	 * Otherwise, we listen on click of the element.
	 */
	document.querySelectorAll( 'a[href*="action=revalidate_2fa"], [data-2fa-required]' ).forEach(
		(el) => {
			// A link that only resembles a revalidation link is left to work like any other link.
			if ( ! ( '2faRequired' in el.dataset ) && ! urlLooksLikeRevalidationURL( el.href ) ) {
				return;
			}

			if ( 'form' in el && el.form ) {
				el.form.addEventListener( 'submit', maybeRevalidateOnLinkNavigate );
			} else if ( 'FORM' == el.tagName.toUpperCase() ) {
				el.addEventListener( 'submit', maybeRevalidateOnLinkNavigate );
			} else {
				el.addEventListener( 'click', maybeRevalidateOnLinkNavigate );
			}
		}
	);

	// Watch for revalidation completion.
	window.addEventListener( 'message', messageHandler );

} )( wporgTwoFactorRevalidation, window.wp );
