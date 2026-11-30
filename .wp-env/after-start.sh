#!/bin/bash

# wp-env mounts the plugin under the checkout's folder name, which differs in a git worktree.
plugin_dir="wp-content/plugins/$(basename "$(pwd -P)")"

# Install Composer dependencies for both CLI and test environments.
wp-env run cli --env-cwd="$plugin_dir" composer install
wp-env run tests-cli --env-cwd="$plugin_dir" composer install

# Activate all plugins network-wide.
wp-env run cli wp plugin activate --network --all

# Activate the theme.
wp-env run cli wp theme activate wporg-support-2024

# Configure bbPress to not use a root prefix for forums.
wp-env run cli wp option update _bbp_include_root 0

# Flush rewrite rules.
wp-env run cli wp rewrite flush
