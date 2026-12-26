<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManagerInterface;

/**
 * The stock of single inventory sources. Shops can remove Magento's inventory
 * modules, so their classes are only looked up when they exist.
 *
 * @workflows-dependency-allowlist Magento\InventoryApi
 */
class SourceStock
{
    public function __construct(private readonly ObjectManagerInterface $objectManager)
    {
    }

    /**
     * @return array<string, string> names by source code, empty without inventory sources
     */
    public function getSources(): array
    {
        if (!interface_exists(\Magento\InventoryApi\Api\SourceRepositoryInterface::class)) {
            return [];
        }
        $sources = [];
        $list = $this->objectManager->get(\Magento\InventoryApi\Api\SourceRepositoryInterface::class)->getList();
        foreach ($list->getItems() as $source) {
            $sources[(string)$source->getSourceCode()] = (string)$source->getName();
        }
        asort($sources);
        return $sources;
    }

    /**
     * @return array{qty: float, is_in_stock: bool}|null null when the product isn't kept there
     */
    public function get(string $sku, string $sourceCode): ?array
    {
        $items = $this->objectManager->get(\Magento\InventoryApi\Api\GetSourceItemsBySkuInterface::class)
            ->execute($sku);
        foreach ($items as $item) {
            if (strcasecmp((string)$item->getSourceCode(), $sourceCode) === 0) {
                return ['qty' => (float)$item->getQuantity(), 'is_in_stock' => (int)$item->getStatus() === 1];
            }
        }
        return null;
    }

    /**
     * @throws LocalizedException
     */
    public function save(string $sku, string $sourceCode, float $qty, bool $isInStock): void
    {
        $item = $this->objectManager->create(\Magento\InventoryApi\Api\Data\SourceItemInterface::class);
        $item->setSku($sku);
        $item->setSourceCode($sourceCode);
        $item->setQuantity($qty);
        $item->setStatus($isInStock ? 1 : 0);
        $this->objectManager->get(\Magento\InventoryApi\Api\SourceItemsSaveInterface::class)->execute([$item]);
    }
}
