<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Model\Option;

use MageOS\Workflows\Model\Option\AbstractOptionSource;
use MageOS\WorkflowsInventory\Model\SourceStock;

/**
 * Inventory sources that product.set_stock can write to.
 */
class StockSourceOptionSource extends AbstractOptionSource
{
    public function __construct(private readonly SourceStock $sourceStock)
    {
    }

    public function getCode(): string
    {
        return 'stock_sources';
    }

    /**
     * @inheritDoc
     */
    protected function loadOptions(): array
    {
        $options = [];
        foreach ($this->sourceStock->getSources() as $code => $name) {
            $options[] = ['value' => (string)$code, 'label' => $name . ' (' . $code . ')'];
        }
        return $options;
    }
}
