<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Action\Customer;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;

/**
 * customer.clear_attribute: removes the value of one attribute of the customer.
 */
class ClearAttribute extends AbstractAttributeAction implements SimulateableActionInterface, DescribesOutputInterface
{
    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'customer.clear_attribute';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Clear Customer Attribute');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Removes the value of one attribute of the customer.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [$this->attributeSelect()];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return ['previous_value' => (string)__('Removed value')];
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $attribute = $this->chosenAttribute($config);
        if ($attribute instanceof ActionResult) {
            return $attribute;
        }
        if ($attribute->isRequired()) {
            return $this->isNeeded((string)$attribute->getFrontendLabel());
        }
        $code = (string)$attribute->getAttributeCode();

        $customer = $this->loadCustomer($ctx);
        $previous = $this->attributes->get($customer, $code);
        if ($this->attributes->isEmpty($attribute, $previous)) {
            return ActionResult::skipped((string)__('"%1" is already empty', $attribute->getFrontendLabel()));
        }
        return $this->store($customer, $code, '') ?? ActionResult::success([
            'attribute_code' => $code,
            'previous_value' => $previous,
        ]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $attribute = $this->chosenAttribute($config);
        if ($attribute instanceof ActionResult) {
            return $attribute;
        }
        return $attribute->isRequired()
            ? $this->isNeeded((string)$attribute->getFrontendLabel())
            : $this->simulated((string)__(
                'Clear "%1" of %2',
                $attribute->getFrontendLabel() ?: $attribute->getAttributeCode(),
                $this->customerName($ctx)
            ));
    }

    /**
     * Every customer needs a value for this attribute
     *
     * @param string $label
     * @return ActionResult
     */
    private function isNeeded(string $label): ActionResult
    {
        return ActionResult::failure((string)__('"%1" can\'t be cleared because every customer needs one', $label));
    }
}
