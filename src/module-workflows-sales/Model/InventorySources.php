<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model;

use Magento\Framework\ObjectManagerInterface;

/**
 * The shop's inventory sources. Shops can remove the inventory modules, so
 * their interfaces are only touched at runtime.
 *
 * @workflows-dependency-allowlist Magento\InventoryApi
 */
class InventorySources
{
    /**
     * @param ObjectManagerInterface $objectManager
     */
    public function __construct(
        private readonly ObjectManagerInterface $objectManager
    ) {
    }

    /**
     * Enabled sources, or nothing without the inventory modules
     *
     * @return array<string, string> source code => name
     */
    public function getEnabled(): array
    {
        if (!interface_exists(\Magento\InventoryApi\Api\SourceRepositoryInterface::class)) {
            return [];
        }
        $sources = [];
        try {
            $list = $this->objectManager->get(\Magento\InventoryApi\Api\SourceRepositoryInterface::class)->getList();
            foreach ($list->getItems() as $source) {
                if ($source->isEnabled()) {
                    $sources[(string)$source->getSourceCode()] = (string)$source->getName();
                }
            }
        } catch (\Throwable $e) {
            // Installed but switched off
            return [];
        }
        return $sources;
    }
}
