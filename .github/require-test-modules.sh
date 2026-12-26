#!/usr/bin/env bash
# Run in the disposable project returned by setup-magento.
set -euo pipefail

bash "$GITHUB_WORKSPACE/.github/prepare-test-shop.sh"
composer config repositories.mageos-workflows path "$GITHUB_WORKSPACE/src/module-*"
# create-project --no-install may not supply a lock. Resolve the shop before selecting extensions.
composer update --no-install --no-progress
packages=$(php "$GITHUB_WORKSPACE/dev/tools/ci-packages.php" composer.lock)
mapfile -t pkgs <<< "$packages"
printf 'Requiring %s\n' "${pkgs[@]}"
composer require "${pkgs[@]}" --no-install --no-progress
