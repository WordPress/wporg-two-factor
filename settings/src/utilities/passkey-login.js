/**
 * Whether passkey login is available, which it only is behind the proxy until it launches.
 *
 * To launch it, remove this file and every check that calls it.
 *
 * @return {boolean} False if the server switched it off.
 */
export function isPasskeyLoginEnabled() {
	return ! document.querySelector( '[data-passkey-login="off"]' );
}
