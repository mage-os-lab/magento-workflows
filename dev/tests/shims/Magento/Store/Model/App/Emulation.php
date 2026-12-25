<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Store\Model\App;

/**
 * Standalone-runner shim, see README.md.
 */
class Emulation
{
    /**
     * @param int $storeId
     * @param string $area
     * @param bool $force
     * @return void
     */
    public function startEnvironmentEmulation($storeId, $area = 'frontend', $force = false)
    {
        throw new \RuntimeException('startEnvironmentEmulation() not implemented in shim');
    }

    /**
     * @return $this
     */
    public function stopEnvironmentEmulation()
    {
        throw new \RuntimeException('stopEnvironmentEmulation() not implemented in shim');
    }
}
