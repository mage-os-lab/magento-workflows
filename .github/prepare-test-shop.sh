#!/usr/bin/env bash
# Run only in the throwaway CI project after graycoreio/setup-magento.
# Magento 2.4.9 requires Predis 2. These two advisories have no fix in 2.x.
# Remove once Graycore's fix-magento-install covers them. Keep them in audits.
set -euo pipefail

if [[ ${GITHUB_ACTIONS:-} == true ]] && \
    jq -e '.require["magento/product-community-edition"] == "2.4.9"' composer.json >/dev/null; then
    composer config --no-interaction --merge --json audit.ignore '{
        "PKSA-hqv4-17sz-1xjt": {"apply":"block","reason":"Magento 2.4.9 test fixture, GHSA-694h-p8j6-pw4j"},
        "PKSA-9dc3-9gw5-3ypy": {"apply":"block","reason":"Magento 2.4.9 test fixture, GHSA-wq5p-q267-q2qv"}
    }'
fi
