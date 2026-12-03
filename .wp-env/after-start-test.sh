#!/bin/bash

# PHPUnit runs from vendor/. wp-env mounts the plugin under the checkout's folder name, which differs in a git worktree.
wp-env --config=.wp-env.test.json run cli --env-cwd="wp-content/plugins/$(basename "$(pwd -P)")" composer install
