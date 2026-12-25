<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Model\Option;

use Magento\Variable\Model\ResourceModel\Variable\CollectionFactory;
use MageOS\Workflows\Model\Option\AbstractOptionSource;

/**
 * Magento's custom variables.
 */
class CustomVariableOptionSource extends AbstractOptionSource
{
    public function __construct(private readonly CollectionFactory $collectionFactory)
    {
    }

    public function getCode(): string
    {
        return 'custom_variables';
    }

    /**
     * @inheritDoc
     */
    protected function loadOptions(): array
    {
        $options = [];
        foreach ($this->collectionFactory->create()->setOrder('name', 'ASC') as $variable) {
            $code = (string)$variable->getData('code');
            $options[] = ['value' => $code, 'label' => $variable->getData('name') . ' (' . $code . ')'];
        }
        return $options;
    }
}
