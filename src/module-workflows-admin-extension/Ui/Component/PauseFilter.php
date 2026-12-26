<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Ui\Component;

use Magento\Ui\Component\Filters\Type\Select;
use MageOS\WorkflowsAdminExtension\Model\MissedOrders;

/**
 * "Came in while workflows were paused", in the list of orders and its export. Only there when it has something to
 * choose.
 */
class PauseFilter extends Select
{
    /**
     * @inheritDoc
     */
    public function prepare()
    {
        if ($this->optionsProvider?->toOptionArray() === []) {
            $this->setData('config', ['visible' => false] + (array) $this->getData('config'));
        }
        parent::prepare();
    }

    /**
     * Ask for the time of the pause
     */
    protected function applyFilter()
    {
        $key = $this->filterData[$this->getName()] ?? null;
        if (!is_numeric($key) || !$this->optionsProvider instanceof MissedOrders) {
            return;
        }
        foreach ($this->optionsProvider->getFilterCondition((int) $key) ?? ['null' => true] as $type => $value) {
            $this->getContext()->getDataProvider()->addFilter(
                $this->filterBuilder->setField('created_at')->setConditionType($type)->setValue($value)->create()
            );
        }
    }
}
