/**
 * The revalidation script is a standalone file outside the block, loaded here as the page would load it.
 */
const SITE = window.location.origin;
const REVALIDATE_URL = `${ SITE }/wp-login.php?action=revalidate_2fa`;

/**
 * Runs the script against the current document, as a page that enqueues it would.
 *
 * @return {Promise<Object>} The functions the script exports.
 */
const loadScript = async () => {
	vi.resetModules();
	globalThis.wporgTwoFactorRevalidation = {
		cookieName: 'wporg_2fa_status',
		l10n: { title: 'Two-Factor Authentication', message: 'Please verify.' },
		url: REVALIDATE_URL,
	};

	await import( '../../../../revalidation/script.js' );

	return window.wp.wporg2faRevalidation;
};

/**
 * Adds an element to the page.
 *
 * @param {string} tagName    The element's tag name.
 * @param {Object} attributes The element's attributes.
 * @return {HTMLElement} The element.
 */
const addElement = ( tagName, attributes ) => {
	const element = document.createElement( tagName );
	Object.entries( attributes ).forEach( ( [ name, value ] ) =>
		element.setAttribute( name, value )
	);
	document.body.appendChild( element );

	return element;
};

describe( 'revalidation script', () => {
	afterEach( () => {
		document.body.replaceChildren();
	} );

	describe( 'urlLooksLikeRevalidationURL', () => {
		it.each( [
			[ REVALIDATE_URL, true ],
			[
				`${ SITE }/plugins/wp-login.php?action=revalidate_2fa&redirect_to=%2Fplugins%2F`,
				true,
			],
			[ 'https://example.test/wp-login.php?action=revalidate_2fa', false ],
			[ `${ SITE }/support/?a=wp-login.php&b=action=revalidate_2fa`, false ],
		] )( 'for %p is %p', async ( url, expected ) => {
			const { urlLooksLikeRevalidationURL } = await loadScript();

			expect( urlLooksLikeRevalidationURL( url ) ).toBe( expected );
		} );
	} );

	describe( 'maybeRemoveRevalidateURL', () => {
		/**
		 * Builds this site's revalidation URL for a target, as `get_url()` does.
		 *
		 * @param {string} target The address to continue to.
		 * @return {string} The revalidation URL.
		 */
		const withTarget = ( target ) =>
			`${ REVALIDATE_URL }&redirect_to=${ encodeURIComponent( target ) }`;

		it.each( [
			[
				`${ SITE }/plugins/wp-json/confirm/?_wpnonce=abc`,
				`${ SITE }/plugins/wp-json/confirm/?_wpnonce=abc`,
			],
			[ '/themes/upload/?step=2&q=a%26b', `${ SITE }/themes/upload/?step=2&q=a%26b` ],
			[ 'https://profiles.wordpress.org/tester/', 'https://profiles.wordpress.org/tester/' ],
		] )( 'continues to %p', async ( target, expected ) => {
			const { maybeRemoveRevalidateURL } = await loadScript();
			const button = addElement( 'button', {
				formaction: withTarget( target ),
				'data-2fa-required': '',
			} );

			expect( maybeRemoveRevalidateURL( button ) ).toBe( true );
			expect( button.getAttribute( 'formaction' ) ).toBe( expected );
		} );

		it.each( [
			[ 'javascript:alert(1)' ],
			[ 'https://example.test/landing' ],
			[ 'https://notwordpress.org/a' ],
			[ 'http://profiles.wordpress.org/tester/' ],
		] )( 'leaves the element alone for %p', async ( target ) => {
			const { maybeRemoveRevalidateURL } = await loadScript();
			const href = withTarget( target );
			const link = addElement( 'a', { href, 'data-2fa-required': '' } );

			expect( maybeRemoveRevalidateURL( link ) ).toBe( false );
			expect( link.getAttribute( 'href' ) ).toBe( href );
		} );

		it( 'leaves an element alone when its address is not this site’s revalidation URL', async () => {
			const { maybeRemoveRevalidateURL } = await loadScript();
			const href = `https://example.test/wp-login.php?action=revalidate_2fa&redirect_to=${ encodeURIComponent(
				`${ SITE }/plugins/`
			) }`;
			const link = addElement( 'a', { href, 'data-2fa-required': '' } );

			expect( maybeRemoveRevalidateURL( link ) ).toBe( false );
			expect( link.getAttribute( 'href' ) ).toBe( href );
		} );
	} );

	it( 'lets a link to another site’s login page work like any other link', async () => {
		const link = addElement( 'a', {
			href: 'https://example.test/wp-login.php?action=revalidate_2fa&redirect_to=%2F',
		} );
		await loadScript();

		let prevented;
		document.addEventListener(
			'click',
			( event ) => {
				prevented = event.defaultPrevented;
				// jsdom cannot navigate.
				event.preventDefault();
			},
			{ once: true }
		);
		link.click();

		expect( prevented ).toBe( false );
		expect( document.querySelector( 'dialog' ) ).toBeNull();
	} );

	it( 'ignores a completion message that does not come from its dialog', async () => {
		const { messageHandler } = await loadScript();
		const completed = vi.fn();
		window.addEventListener( 'reValidationComplete', completed );

		messageHandler(
			new MessageEvent( 'message', {
				data: { type: 'reValidationComplete' },
				origin: SITE,
				source: addElement( 'iframe', {} ).contentWindow,
			} )
		);
		window.removeEventListener( 'reValidationComplete', completed );

		expect( completed ).not.toHaveBeenCalled();
	} );
} );
