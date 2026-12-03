#!/bin/bash

# One call, since each `wp-env run` takes a few seconds.
# wp-env's own setup can leave this plugin network-active without two-factor, so activate with no plugins loaded.
# WP-CLI logs in as `admin` by default, whose capabilities this plugin removes until 2FA is set up; `--context=cli` doesn't log in.
# `_bbp_include_root` drops bbPress's root prefix for forums.
wp-env run cli -- bash -c '
	wp plugin activate --network --all --skip-plugins &&
	wp theme activate wporg-support-2024 --context=cli &&
	wp option update _bbp_include_root 0 --context=cli &&
	wp rewrite flush --context=cli
'
