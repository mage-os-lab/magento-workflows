#!/usr/bin/env bash
# Runs a shop made by install.sh like a server does: web server, cron, and the
# consumers the cron starts. Ends with Ctrl+C.
#
#   serve.sh <shop folder> [address:port]
set -euo pipefail

shop=$(realpath "$1")
listen=${2:-127.0.0.1:8082}
here=$(realpath "$(dirname "${BASH_SOURCE[0]}")")
cd "$shop"
if [[ ! -f var/workflows-test-shop ]]; then
    echo "Use a disposable shop created with dev/tests/shop/install.sh." >&2
    exit 2
fi

cron=
server=
stop() {
    trap - EXIT INT TERM
    # Each child owns its own process group. Only stop this shop's workers.
    for pid in "$cron" "$server"; do
        if [[ -n "$pid" ]]; then
            kill -TERM -- "-$pid" 2>/dev/null || true
        fi
    done
    wait || true
}
trap stop EXIT INT TERM

# The tests open admin pages by their address, and nobody reads the emails
bin/magento config:set admin/security/use_form_key 0
bin/magento config:set system/smtp/disable 1
bin/magento cache:flush
fixture=$(php -d display_errors=stderr "$here/prepare.php" "$shop")
if [[ "$fixture" == import ]]; then
    bin/magento workflow:import "$here/large-orders.json" --activate
    fixture=$(php -d display_errors=stderr "$here/prepare.php" "$shop")
fi
if [[ "$fixture" != ready ]]; then
    echo "Could not verify the order workflow in the test shop." >&2
    exit 1
fi

setsid bash -c '
    while true; do
        php "$PWD/bin/magento" cron:run >> var/log/cron-loop.log 2>&1 || true
        sleep 5
    done
' &
cron=$!
PHP_CLI_SERVER_WORKERS=4 setsid php -d memory_limit=2G -S "$listen" -t pub phpserver/router.php >> var/log/server.log 2>&1 &
server=$!
wait "$server"
