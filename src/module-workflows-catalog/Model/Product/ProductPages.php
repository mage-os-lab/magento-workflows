<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsCatalog\Model\Product;

use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject\IdentityInterface;

/** Invalidate all affected product pages without loading a model per variant. */
class ProductPages implements IdentityInterface
{
    /**
     * @param array<int, int|string> $ids
     */
    public function __construct(private readonly array $ids)
    {
    }

    /**
     * @return string[]
     */
    public function getIdentities(): array
    {
        return array_map(static fn ($id): string => Product::CACHE_TAG . '_' . (int) $id, $this->ids);
    }
}
