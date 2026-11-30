# Agent Instructions for wporg-two-factor

## Overview

WordPress.org-specific customizations for the [Two Factor](https://github.com/WordPress/two-factor) plugin: encrypted TOTP, WebAuthn, a React settings UI (Gutenberg block), session revalidation ("sudo mode"), and capability restrictions for privileged users without 2FA. Network-activated.

- **Languages:** PHP (namespace `WordPressdotorg\Two_Factor`), JavaScript/React in `settings/`.
- **Runtime:** PHP 8.4 and Node 26 (`.nvmrc`), both matched by CI. Docker for wp-env.

## Repository Layout

```
wporg-two-factor.php               # Main plugin file — hooks, filters, capability logic
class-encrypted-totp-provider.php  # Extends Two_Factor_Totp with encryption
class-wporg-webauthn-provider.php  # Extends the WebAuthn provider with caching/filters
stats.php                          # WordPress.org stats tracking
revalidation/                      # 2FA session revalidation; API documented in its README.md
settings/                          # Gutenberg block (npm workspace)
  settings.php                     # Block registration, replaces the bbPress account screen
  rest-api.php                     # REST API endpoints and user fields
  src/                             # React source: components/, hooks/, utilities/, tests/
    block.json, render.php         # Block metadata and server-side render
  build/                           # Compiled output (gitignored)
  eslint.config.js, vitest.config.mjs, vitest.setup.js
tests/
  bootstrap.php                    # Loads the plugin and its dependencies, mocks w.org functions
  test-wporg-two-factor.php        # PHP tests for the main plugin
  settings/                        # PHP tests for the REST API and application passwords
.wp-env.json                       # Multisite dev site, single-site tests site
.wp-env/after-start.sh             # composer install in both containers, activates plugins and theme
.wp-env/mu-plugins/mu-plugin.php   # Mimics w.org locally
```

## Commands

```sh
npm install                      # Root and settings/ workspace dependencies
npm run build --workspaces       # Build the block into settings/build/
npm run start --workspaces       # Rebuild on change
npx wp-env start                 # Dev: http://localhost:8888, tests: http://localhost:8889
```

Settings UI: `http://localhost:8888/users/admin/edit/account/` (log in as `admin` / `password`).

### Tests

```sh
npm test                               # PHPUnit in the tests-cli container; needs wp-env running
npm test -- --filter test_name         # A single PHP test
npm run test:js                        # Vitest; no Docker needed
npm run test:js -- src/tests/password  # A single JS test file or directory
```

### Lint

```sh
npm run lint:js                          # ESLint; warnings fail too (--max-warnings=0)
composer run lint -- path/to/file.php    # PHPCS for the files you touched
composer run format -- path/to/file.php  # PHPCBF; without a path it reformats every file
```

PHPCS is not run in CI and the existing files have hundreds of violations. Lint the files you change and don't add new violations; don't reformat untouched code.

## CI

- `lint.yml` (PRs and trunk): `npm run lint:js`.
- `test.yml` (PRs and trunk): starts wp-env, then `npm test` and `npm run test:js`.
- `build.yml` (trunk only): builds and force-pushes the result to the `build` branch. Never commit `settings/build/`.

## Conventions

- **WordPress Coding Standards**, tabs for indentation, text domain `wporg`. `phpcs.xml` customizes the rules.
- **PR titles** read `Component: What changed`, e.g. `Settings: Require a string provider on the provider-status endpoint`.
- **PHP tests** are `tests/**/test-*.php`, extend `WP_UnitTestCase`, and run as multisite. This is a security plugin: cover the testable code, and mark what isn't worth testing with `@codeCoverageIgnore`.
- **JS tests** are `settings/src/tests/**/*.test.js`.
- **Never use `remove_all_filters()` or `remove_all_actions()` in tests.** Keep the callback in a variable and add/remove that specific one.

## Gotchas

- **JS tests run on Vitest, not Jest.** `wp-scripts test-unit-js` picks up `vitest.config.mjs`. Use `vi.mock()` / `vi.fn()`; `jest` is undefined. `describe`, `it`, `expect` and `vi` are globals, so there's no need to import them.
- **Mocking the app context:** mock `@wordpress/element` with `useContext: vi.fn( actual.useContext )`, then call `mockGlobalContext()` from `settings/src/tests/mock-global-context.js`. WordPress components read their own contexts through the same `useContext`, so a blanket mock breaks them.
- **JSX lives in `.js` files.** The Vitest config handles that; don't rename files to `.jsx`.
- **w.org functions are mocked.** `is_special_user()` comes from `.wp-env/mu-plugins/mu-plugin.php` in the dev site (`admin` is a special user and super admin) and from `tests/bootstrap.php` in PHPUnit, where tests set `$GLOBALS['mock_is_special_user']`.
- **The dev site enables the `Two_Factor_Dummy` provider** for convenience. It is not available in PHPUnit or production.
- **`vendor/` is installed by wp-env.** `after-start.sh` runs `composer install` inside the containers; `composer run` on the host needs PHP and that `vendor/` to exist.
- **Dependencies come from `.wp-env.json`:** `WordPress/two-factor`, `two-factor-provider-webauthn`, `bbpress`, `gutenberg`, `WordPress/wporg-mu-plugins#build`, and the themes `wporg-parent-2021#build` and `wporg-support-2024`. The settings UI renders on bbPress's user edit screen, so it needs the theme and bbPress active.
