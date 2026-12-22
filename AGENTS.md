# Agent Instructions for wporg-two-factor

## Overview

WordPress.org-specific customizations for the [Two Factor](https://github.com/WordPress/two-factor) plugin: encrypted TOTP, WebAuthn, a React settings UI (Gutenberg block), session revalidation ("sudo mode"), and capability restrictions for privileged users without 2FA. Network-activated.

- **Languages:** PHP (namespace `WordPressdotorg\Two_Factor`), JavaScript/React in `settings/`.
- **Runtime:** PHP 8.4 and Node 26 (`.nvmrc`), both matched by CI. Docker for wp-env.

## Repository Layout

```
wporg-two-factor.php                         # Main plugin file — hooks, filters, capability logic
class-encrypted-totp-provider.php            # Extends Two_Factor_Totp with encryption
class-wporg-twofactor-provider-webauthn.php  # Extends the WebAuthn provider with caching/filters
stats.php                                    # WordPress.org stats tracking
revalidation/                                # 2FA session revalidation; API documented in its README.md
passkey-login/                               # Logging in with a passkey alone; flow and hooks in its README.md
settings/                                    # Gutenberg block (npm workspace)
  settings.php                               # Block registration, replaces the bbPress account screen
  rest-api.php                               # REST API endpoints and user fields
  src/                                       # React source: components/, hooks/, utilities/, tests/
    block.json, render.php                   # Block metadata and server-side render
  build/                                     # Compiled output (gitignored)
  eslint.config.js, vitest.config.mjs, vitest.setup.js
tests/
  bootstrap.php                              # Loads the plugin and its dependencies, mocks w.org functions
  test-wporg-two-factor.php                  # PHP tests for the main plugin
  test-passkey-login.php                     # PHP tests for passkey login
  class-virtual-authenticator.php            # A software security key that signs real WebAuthn answers
  settings/                                  # PHP tests for the REST API and application passwords
.wp-env.json                                 # Multisite dev site
.wp-env.test.json                            # Single-site tests site, with only what PHPUnit loads
.wp-env/after-start.sh                       # Activates the dev site's plugins and theme
.wp-env/after-start-test.sh                  # composer install in the tests site
.wp-env/mu-plugins/mu-plugin.php             # Mimics w.org locally
```

## How It Fits Together

- **Enforcement** lives in `wporg-two-factor.php`: `user_requires_2fa()` / `user_should_2fa()` decide who needs 2FA, and `user_has_cap` / `set_current_user` callbacks strip capabilities and super admin status until it is enabled. Several hooks depend on running before or after other plugins; keep their priorities.
- **Settings UI:** `settings.php` hooks `bbp_user_edit_account` (fired by the `wporg-support-2024` theme, not bbPress) and renders the `wporg-two-factor/settings` block. `render.php` prints a wrapper carrying `data-user-id`, and `src/script.js` (the block's `viewScript`) mounts the React app into it and provides `GlobalContext`.
- **Screens** are picked from the `?screen=` query arg by `getScreenFromUrl()` in `src/utilities/common.js`. The block's `isOnboarding` attribute swaps the settings screens for the first-time flow in `components/first-time/`. It is set only on `/profile/security`, whose template (`members/single/security.php`) comes from the w.org profiles theme and is not part of the local setup.
- **Data:** `useUser()` reads the core-data user entity (`/wp/v2/users/<id>`). `rest-api.php` adds the `2fa_*`, `svn_password_*`, `pending_email` and `application_passwords` fields to that entity and registers the `wporg-two-factor/1.0` routes (`totp-setup`, `provider-status`, `generate-svn-password`).
- **Passkey login:** `passkey-login/index.php` lets a security key that names its user log them in from the login form, without the Two Factor prompt. The form posts the key's answer to `wp-login.php`, the `wp_authenticate` action verifies it and fills in the username, and Two Factor's `two_factor_pre_authenticated_provider` filter skips the prompt. It is only on for proxied requests (`WPORG_PROXIED_REQUEST`, which the local mu-plugin defines) until the check is removed from `is_enabled()`.
- **Revalidation:** the screens listed in `twoFactorRequiredScreens` (`src/script.js`) need a recent 2FA challenge once the user has a primary provider. When it has expired, or the API answers `revalidation_required`, the app shows `RevalidateModal`.

## Commands

```sh
npm install                      # Root and settings/ workspace dependencies
npm run build --workspaces       # Build the block into settings/build/
npm run start --workspaces       # Rebuild on change
npx wp-env start                 # Dev site: http://localhost:8888
npm run test:env start           # Tests site: http://localhost:8889
```

Settings UI: `http://localhost:8888/users/admin/edit/account/` (log in as `admin` / `password`).

Onboarding: `http://localhost:8888/users/<login>/profile/security/`, for a user who has no two-factor method yet. Others are redirected away, as in production.

### Tests

```sh
npm test                               # PHPUnit in the tests site; needs `npm run test:env start`
npm test -- --filter test_name         # A single PHP test
npm run test:js                        # Vitest; no Docker needed
npm run test:js -- src/tests/password  # A single JS test file or directory
```

### Lint

```sh
npm run lint:js                          # ESLint + Prettier; warnings fail too (--max-warnings=0)
npm run lint:js -w settings -- --fix     # Autofix JS formatting (the root script drops --fix)
composer run lint                        # PHPCS; warnings fail too. Append `-- path/to/file.php` for single files
composer run format -- path/to/file.php  # PHPCBF; without a path it reformats every file
```

PHPCS runs in CI and the whole repository passes it without errors or warnings; keep it that way. Stylelint (`npm run lint:css -w settings`) is not run in CI and the existing files have violations. Lint the styles you change and don't add new violations; don't reformat untouched code.

## CI

- `lint.yml` (PRs and trunk): two parallel jobs, `npm run lint:js` and `composer run lint`. The PHP job runs Composer on the runner and caches `vendor/` by `composer.lock`. Keep both jobs at around 30 seconds.
- `test.yml` (PRs and trunk): two parallel jobs. The PHP job skips wp-env, since starting it takes minutes: it runs `composer test` on the runner's PHP and MySQL, against WordPress, the wordpress-develop test suite, two-factor, the WebAuthn provider and wporg-mu-plugins, laid out where wp-env mounts them. Its tests config matches wp-env's tests site (`WP_ENVIRONMENT_TYPE` is `local`, `WP_DEBUG` and `SCRIPT_DEBUG` are on). The JS job restores `node_modules` from a cache keyed by `.nvmrc` and `package-lock.json` and runs `npm run test:js`. Keep the workflow under a minute.
- `build.yml` (trunk only): builds and force-pushes the result to the `build` branch. Never commit `settings/build/`.

## Conventions

- **WordPress Coding Standards**, tabs for indentation, text domain `wporg`. `phpcs.xml` applies the `WordPress` standard without exclusions. Where a sniff is wrong about a line, use `phpcs:ignore` with the sniff code and the reason, never a ruleset exclusion.
- **Hooks** registered at file level go directly below the function they hook, without a blank line in between: the closing `}`, then `add_action()` / `add_filter()`. Hooks that one function registers for another, like those in `replace_core_ui_with_custom()`, stay inside it.
- **Closures** are `static function` unless they use `$this`.
- **PR titles** read `Component: What changed`, e.g. `Settings: Require a string provider on the provider-status endpoint`.
- **PHP tests** are `tests/**/test-*.php`, extend `WP_UnitTestCase`, and run as multisite (`phpunit.xml.dist` sets `WP_TESTS_MULTISITE`, whatever the tests site is installed as). This is a security plugin: cover the testable code, and mark what isn't worth testing with `@codeCoverageIgnore`.
- **JS tests** are `settings/src/tests/**/*.test.js`.
- **Never use `remove_all_filters()` or `remove_all_actions()` in tests.** Keep the callback in a variable and add/remove that specific one.

## Gotchas

- **Ports 8888 and 8889 are fixed.** To run a second checkout alongside, start it with `WP_ENV_PORT=8890 npx wp-env start` and `WP_ENV_PORT=8891 npm run test:env start`, and keep `WP_ENV_PORT=8891` set for `npm test`. Local overrides go in `.wp-env.override.json` for the dev site and `.wp-env.test.override.json` for the tests site.
- **The block is registered from `settings/build/`.** Without a build there is no settings UI, and `render.php` and `block.json` are copied by the build, so edits to them need a rebuild (or `npm run start --workspaces`) too.
- **Don't run `npm run format -w settings`.** It wraps at Prettier's default 80 columns and rewrites most of `settings/`; the 100-column width lives only in `eslint.config.js`. Use `npm run lint:js -w settings -- --fix`.
- **JS tests run on Vitest, not Jest.** `wp-scripts test-unit-js` picks up `vitest.config.mjs`. Use `vi.mock()` / `vi.fn()`; `jest` is undefined. `describe`, `it`, `expect` and `vi` are globals, so there's no need to import them.
- **Mocking the app context:** mock `@wordpress/element` with `useContext: vi.fn( actual.useContext )`, then call `mockGlobalContext()` from `settings/src/tests/mock-global-context.js`. WordPress components read their own contexts through the same `useContext`, so a blanket mock breaks them.
- **`passkey-login/script.js` and `revalidation/script.js` are served as they are**, without a build. They live outside the `settings/` workspace, so `npm run lint:js` doesn't check them, and their Vitest tests are in `settings/src/tests/`.
- **Passkey tests that log in end to end need Two Factor's `two_factor_pre_authenticated_provider` filter.** They skip themselves when the Two Factor checkout doesn't have it, because Two Factor's prompt would end the PHP process.
- **Don't fire `login_init` in PHP tests.** Other plugins send headers on it. To stand for a request to `wp-login.php`, count it as fired: `$GLOBALS['wp_actions']['login_init'] = 1`. The test case restores the counter.
- **JSX lives in `.js` files.** The Vitest config handles that; don't rename files to `.jsx`.
- **w.org functions are mocked.** `is_special_user()` comes from `.wp-env/mu-plugins/mu-plugin.php` in the dev site (`admin` is a special user and super admin) and from `tests/bootstrap.php` in PHPUnit, where tests set `$GLOBALS['mock_is_special_user']`.
- **The dev site enables the `Two_Factor_Dummy` provider** for convenience: turn it on for a user with `Two_Factor_Core::enable_provider_for_user()`, then pick "Use Dummy Method" at the login prompt. It is not available in PHPUnit or production.
- **The dev site stands in for w.org in `.wp-env/mu-plugins/mu-plugin.php`:** encryption keys for the TOTP secret, an http origin for security keys, being behind the proxy, and the onboarding route, whose template lives in the profiles theme. The keys, the origin and the dummy provider are skipped in PHPUnit.
- **Run `npm install` before `wp-env start`.** The Two Factor checkout is unbuilt, so `.wp-env.json` maps the QR code script the authenticator screen needs from `node_modules/qrcode-generator`.
- **`vendor/` is installed by the tests site.** `after-start-test.sh` runs `composer install` inside its container, which also creates `vendor/` on the host. The dev site doesn't need it. `composer run` on the host needs PHP and that directory.
- **The plugin does not run on its own.** `.wp-env.json` pulls in Two Factor, the WebAuthn provider, bbPress, `wporg-mu-plugins` and the `wporg-support-2024` theme. The settings UI renders on bbPress's user edit screen, so it needs bbPress and the theme active.
