<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * GET /V1/workflows/meta/secrets: the NAMES of configured
 * secrets, for the config-panel `{{ secrets.<name> }}` picker. Values are
 * write-only and never leave the server — this endpoint returns names only.
 * ACL `MageOS_Workflows::view`; empty without `MageOS_Workflows::secrets`.
 *
 * @api
 */
interface SecretMetadataProviderInterface
{
    /**
     * @return string[] secret names, sorted
     */
    public function getSecretNames(): array;
}
