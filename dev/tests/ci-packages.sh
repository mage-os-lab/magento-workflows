#!/usr/bin/env bash
# Assert that CI and PHPStan agree on the installed and excluded package sets.
set -euo pipefail
cd "$(dirname "$0")/../.."
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
selector=dev/tools/ci-packages.php
suite="$PWD/dev/tools/suite-packages.php"
lock="$work/composer.lock"

check_shop() {
    printf '{"packages":[%s,{"name":"%s/inventory-metapackage"}]}\n' "$1" "$4" > "$lock"
    for flag in '' '--excluded'; do
        php "$selector" "$lock" "$flag" > "$work/actual"
        php "$selector" "$2" "$flag" > "$work/expected"
        if [[ $(< "$work/expected") != "$(< "$work/actual")" ]]; then
            echo "Package selection differs from $2 $flag" >&2
            exit 1
        fi
    done
    php "$selector" "$lock" > "$work/installed"
    grep -Fxq 'mage-os/workflows:@dev' "$work/installed"
    if [[ $3 == yes ]] && php -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);'; then
        grep -Fxq 'mage-os/workflows-mago:@dev' "$work/installed"
        if grep -Fq 'src/module-workflows-mago' "$work/actual"; then exit 1; fi
    else
        if grep -Fq 'mage-os/workflows-mago:' "$work/installed"; then exit 1; fi
        grep -Fxq 'src/module-workflows-mago' "$work/actual"
    fi
}

check_shop '{"name":"magento/framework","version":"103.0.7-p1"}' 2.4.7-p1 no magento
check_shop '{"name":"magento/framework","version":"103.0.8"}' magento/project-community-edition:2.4.8 yes magento
framework='{"name":"mage-os/framework","version":"4.2.0","replace":{"magento/framework":"103.0.9"}}'
check_shop "$framework" 2.4.9 yes mage-os
grep -Fxq 'mage-os/workflows-msi:@dev' "$work/installed"

# Minimal has neither the inventory services nor the pickup tables, even if an API package is present.
printf '{"packages":[%s,{"name":"mage-os/module-inventory-api"}]}\n' "$framework" > "$lock"
php "$selector" "$lock" > "$work/installed"
php "$selector" "$lock" --excluded > "$work/actual"
grep -Fxq 'mage-os/workflows-inventory:@dev' "$work/installed"
if grep -Fq 'mage-os/workflows-msi:' "$work/installed"; then exit 1; fi
grep -Fxq 'src/module-workflows-msi' "$work/actual"
# PHPStan refuses a path that doesn't exist.
while read -r path; do [[ -e $path ]]; done < "$work/actual"
grep -Fxq 'src/module-workflows-inventory/Model/SourceStock.php' "$work/actual"

# The source install gives Composer a stability flag for every local dependency, including
# the tags module two levels down. Unrelated integrations stay optional.
(
    cd "$work"
    php "$suite" > default
    php "$suite" --without-mago > plain
    grep -Fxq 'mage-os/workflows-suite:@dev' plain
    grep -Fxq 'mage-os/workflows-canvas:@dev' plain
    grep -Fxq 'mage-os/module-tags:@dev' plain
    if grep -Eq 'workflows-(mago|ai|slack|msi):|module-tags-graph-ql:' plain; then exit 1; fi
    if php -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);'; then
        grep -Fxq 'mage-os/workflows-mago:@dev' default
        grep -Fxq 'mage-os/workflows-ai:@dev' default
    fi
    [[ $(grep -Ev 'workflows-(mago|ai):' default) == "$(< plain)" ]]
    printf '{"packages":[{"name":"magento/framework","version":"103.0.7-p1"}]}\n' > composer.lock
    [[ $(php "$suite") == "$(< plain)" ]]
    printf '{"packages":[%s],"platform-overrides":{"php":"8.1.34"}}\n' "$framework" > composer.lock
    [[ $(php "$suite") == "$(< plain)" ]]
    if php "$suite" --unknown >/dev/null 2>&1; then exit 1; fi
)

for invalid in '{}' '{"packages":[{"name":"mage-os/framework","version":"4.2.0"}]}' \
    '{"packages":[{"name":"magento/framework","version":"unknown"}]}' 'invalid json'; do
    printf '%s\n' "$invalid" > "$lock"
    if php "$selector" "$lock" >/dev/null 2>&1; then
        echo "Package selection accepted an invalid lock" >&2
        exit 1
    fi
    if (cd "$work" && php "$suite" >/dev/null 2>&1); then exit 1; fi
done
echo "Shop package selection passed."
