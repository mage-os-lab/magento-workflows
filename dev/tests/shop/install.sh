#!/usr/bin/env bash
# Installs a shop and then the workflow packages, step by step like README.md says.
#
#   install.sh <folder of a new Magento project> <rabbitmq|mysql>
#
# Services come from the environment, see README.md in this folder.
set -euo pipefail

shop=$(realpath "$1")
queue=$2
repository=$(realpath "$(dirname "${BASH_SOURCE[0]}")/../../..")
if [[ "$queue" != rabbitmq && "$queue" != mysql ]]; then
    echo "Choose rabbitmq or mysql." >&2
    exit 2
fi
if [[ -f "$shop/app/etc/env.php" || ! -f "$shop/composer.json" ]]; then
    echo "Use a new, uninstalled Magento project and a dedicated empty database." >&2
    exit 2
fi
: "${SHOP_ADMIN_PASSWORD:?Set a temporary password for this test shop}"
: "${DB_NAME:?Set the name of an empty database for this test shop}"

say() { printf '\n== %s\n' "$*"; }

cd "$shop"
# Copies, not links: Magento reads no templates from outside of its folder.
export COMPOSER_MEMORY_LIMIT=-1 COMPOSER_NO_INTERACTION=1 COMPOSER_MIRROR_PATH_REPOS=1

say "Install the shop, with the queue in ${queue}"
composer install --no-progress
amqp=()
search=(
    --search-engine=opensearch --opensearch-host="${SEARCH_HOST:-127.0.0.1}" --opensearch-port=9200
    --opensearch-index-prefix="${SEARCH_PREFIX:-magento}"
)
# Magento 2.4.5 predates the separate OpenSearch setup arguments.
help=$(bin/magento setup:install --help)
if ! grep -q -- '--opensearch-host' <<< "$help"; then
    search=(
        --search-engine=elasticsearch7 --elasticsearch-host="${SEARCH_HOST:-127.0.0.1}" --elasticsearch-port=9200
        --elasticsearch-index-prefix="${SEARCH_PREFIX:-magento}"
    )
fi
if [ "$queue" = rabbitmq ]; then
    amqp=(
        --amqp-host="${AMQP_HOST:-127.0.0.1}" --amqp-port=5672 --amqp-virtualhost="${AMQP_VHOST:-/}"
        --amqp-user="${AMQP_USER:-guest}" --amqp-password="${AMQP_PASSWORD:-guest}"
    )
fi
bin/magento setup:install \
    --base-url="${BASE_URL:-http://127.0.0.1:8082/}" --backend-frontname=backend --use-rewrites=1 \
    --db-host="${DB_HOST:-127.0.0.1}" --db-name="$DB_NAME" \
    --db-user="${DB_USER:-root}" --db-password="${DB_PASSWORD:-password}" \
    "${search[@]}" \
    --admin-user=admin --admin-password="$SHOP_ADMIN_PASSWORD" --admin-email=admin@example.com \
    --admin-firstname=Ada --admin-lastname=Admin "${amqp[@]}"

# The browser can't answer a second factor or a question about usage data
modules=$(bin/magento module:status --enabled)
for module in Magento_AdminAdobeImsTwoFactorAuth MageOS_PasskeyAuth Magento_TwoFactorAuth Magento_AdminAnalytics; do
    if grep -qx "$module" <<< "$modules"; then
        bin/magento module:disable "$module"
    fi
done

say "Install the workflow packages"
# Use the same packages as the extension checks. Mage-OS declares the Magento version it replaces.
version=$(php -r '
    $lock = json_decode(file_get_contents("composer.lock"), true, 512, JSON_THROW_ON_ERROR);
    foreach ($lock["packages"] as $package) {
        if ($package["name"] === "magento/product-community-edition") {
            echo $package["version"];
            break;
        }
        if (isset($package["replace"]["magento/product-community-edition"])) {
            echo $package["replace"]["magento/product-community-edition"];
            break;
        }
    }')
selected=$(php "$repository/dev/tools/ci-packages.php" "$version")
mapfile -t packages <<< "$selected"
packages+=("mage-os/workflows-suite:@dev")
composer config repositories.workflows path "$repository/src/*"
if [ -n "${ASYNC_EVENTS_VERSION:-}" ]; then
    composer config repositories.async-events git https://github.com/mage-os/mageos-async-events.git
    packages+=("mage-os/mageos-async-events:$ASYNC_EVENTS_VERSION")
fi
composer require --no-progress "${packages[@]}"
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy --force --area=adminhtml en_US
touch var/workflows-test-shop
