# Passkey Login

Logging in to WordPress.org with a passkey, without typing a username or a password.

A passkey is a security key that the browser can find without being told whose it is. Nothing tells the two apart in the settings or on the login page: a key that can log its owner in does, and one that can't is used after the password, as before.

It needs the Two Factor plugin with the `two_factor_pre_authenticated_provider` filter. Without it, a passkey login ends at Two Factor’s own prompt.

## What visitors get

- **Autofill.** The username and password fields offer the passkeys of the device. Visitors without one see nothing new.
- **A button**, “Log in with a passkey”, below the form. It reaches passkeys that autofill doesn't offer, such as one on a phone or on a security key.
- **The prompt opens by itself** on the login page, for browsers that have used a passkey here. Not after a failed login, after logging out, when the page is reached with Back or Forward, a second time in the same tab, or in automated browsers. After three prompts that were closed in a row it stops opening.

A key that verified its user, with a PIN or biometrics, logs them in. A key that only noticed its user stands in for the username and the two-factor prompt, and the form comes back asking for the password. Chrome only finds keys that verify their user, so this step is for other browsers.

## How a login works

1. `render_login_form_fields()` prints two hidden fields into the login form and hands the script a challenge. The challenge isn't stored: it is signed together with its expiry, and good for 10 minutes. Pages that stay open get a new one from `POST wporg-two-factor/1.0/passkey-login-options`.
2. `script.js` asks the browser for a passkey, puts its answer into the hidden fields, empties the username and password, and submits the form to `wp-login.php`.
3. `authenticate_passkey()` runs on core’s `wp_authenticate` action, before anything looks at the username. It verifies the answer and fills in the username of the key's owner, so that the WordPress.org checks for blocked accounts treat the login like any other.
4. `authenticate_verified_user()` (`authenticate`, priority 19) returns the user when the key verified them. When it only noticed them, the form is shown again with a token that is good for one login and three attempts at the password, and `authenticate_password_step()` (priority 21) finishes the login once core has checked the password. A login that an earlier `authenticate` callback turned down stays turned down.
5. `get_pre_authenticated_provider()` tells Two Factor that the key was already presented, and core’s `wp_signon()` sets the cookies. “Remember Me” and `redirect_to` come from the form.

An answer is turned down when its challenge isn't ours, has expired or was answered before, when the form wasn't submitted from the login page (`Origin` header), when the key isn't registered, belongs to no user, or when its owner turned “Security Keys” off. All of these show the same error. The reason goes to `wporg_two_factor_passkey_login_failed`.

A `Referrer-Policy: no-referrer` on the login page would make browsers send `Origin: null`, and every passkey login would be turned down.

## Rolling it out

The `wporg_two_factor_passkey_login_mode` filter decides how much of it is on. It defaults to `off`. The dev site runs with `auto`.

| Mode | What it does |
|---|---|
| `off` | Nothing is printed, and passkey answers are ignored. |
| `testers` | Like `conditional`, for browsers that opted in with `?passkey-tester=1`, and for the users whose logins the `wporg_two_factor_passkey_login_testers` filter returns. `?passkey-tester=0` opts out. |
| `conditional` | Autofill and the button. |
| `auto` | The prompt also opens by itself. |

```php
add_filter(
	'wporg_two_factor_passkey_login_mode',
	static function () {
		return 'testers';
	}
);
```

## Hooks

- `wporg_two_factor_passkey_login_mode` (filter): the mode, see above.
- `wporg_two_factor_passkey_login_testers` (filter): the logins that can use passkey login in `testers` mode.
- `wporg_two_factor_passkey_login` (action): a user logged in with a passkey. Receives the user and `verification` or `password`, whichever stood next to the key.
- `wporg_two_factor_passkey_login_failed` (action): a passkey logged nobody in. Receives a `WP_Error` whose code is the reason.
- `wporg_login_after_form` (action): fired by the login theme below its form, for the button. Core’s `wp-login.php` has no such place, so there the button is printed inside the form and the script moves it.

## Cookies and browser storage

None of them is a security measure. They hold no user data and only decide whether the prompt opens by itself.

| Name | Kind | Purpose |
|---|---|---|
| `wporg_passkey` | Cookie, one year | This browser has a passkey. Set after a passkey login, after a two-factor prompt that was answered by a key that names its user, and after registering a key that the browser reports as a passkey. Removed when the server doesn't know the presented key, when the user deletes their last key, and after three closed prompts. |
| `wporg_passkey_skip` | Cookie, one minute | Set on logout, so that the login page that follows doesn't offer to log straight back in. |
| `wporg_passkey_tester` | Cookie, one year | Opts a browser in to `testers` mode. |
| `wporgPasskeyPrompted` | `sessionStorage` | The prompt opened in this tab before. |
| `wporgPasskeyDismissals` | `localStorage` | How many prompts were closed in a row. |

## Testing

PHPUnit covers the server in `tests/test-passkey-login.php`, with a software authenticator (`tests/class-virtual-authenticator.php`) that signs real answers. Vitest covers the script in `settings/src/tests/passkey-login/`.

Neither opens a browser's passkey prompt. To see that, use the dev site:

1. Log in as `admin` and register a key at `http://localhost:8888/users/admin/edit/account/?screen=webauthn`. Chrome’s DevTools have a virtual authenticator under *More tools → WebAuthn*: enable “Supports resident keys” and “Supports user verification”.
2. Log out. The login page that follows offers the passkey in the username field's autofill and behind the button, and doesn't open the prompt.
3. A minute later, open the login page in a new tab. The prompt opens by itself, and using the passkey logs in without the two-factor prompt.
4. Log in with the username and password instead. The two-factor prompt comes up, as before. The WebAuthn plugin doesn't ask for a key over http, which is all the dev site serves, so pick another method there.

Worth trying in Safari and Firefox as well, on a phone, with a passkey from a password manager, with a hardware key with and without a PIN, and in a browser without any passkey, which should look as it did before.
