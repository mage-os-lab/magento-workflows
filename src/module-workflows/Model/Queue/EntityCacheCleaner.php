<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Queue;

/**
 * A consumer handles many messages in one process, and Magento's repositories
 * keep every entity they loaded. Clearing them between runs is what makes
 * "is the order still unpaid?" look at the order as it is now.
 */
class EntityCacheCleaner
{
    /**
     * @param object[] $caches repositories and registries that support _resetState() (di.xml)
     */
    public function __construct(
        private readonly array $caches = []
    ) {
    }

    public function clean(): void
    {
        foreach ($this->caches as $cache) {
            // Magento's own reset hook, available since 2.4.7
            if (is_callable([$cache, '_resetState'])) {
                $cache->_resetState();
            }
        }
    }
}
