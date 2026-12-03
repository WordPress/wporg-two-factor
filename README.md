# WPorg Two-Factor

WordPress.org-specific customizations for the Two Factor plugin

## Setup

1. `npm install`
1. `npm run build --workspaces`
1. `npx wp-env start`
1. Visit `https://localhost:8888/users/admin/edit/account/` to view the custom settings UI.
1. Visit `http://localhost:8888/users/<login>/profile/security/` as a user without a two-factor method to view the onboarding flow.
1. If you want to make JS changes, run `npm run start --workspaces`.

## Testing

PHP unit tests run in their own wp-env site: start it with `npm run test:env start`, then run `npm test`. For a coverage report, start it with `npm run test:env start -- --xdebug=coverage`.

JavaScript unit tests can be run with `npm run test:js`.

## Security

Please privately report any potential security issues to the [WordPress HackerOne](https://hackerone.com/wordpress) program.
