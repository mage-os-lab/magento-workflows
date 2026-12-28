<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Action\Customer;

use Magento\Customer\Api\Data\AttributeMetadataInterface;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;

/**
 * customer.set_attribute: writes one attribute of the customer.
 */
class SetAttribute extends AbstractAttributeAction implements SimulateableActionInterface, DescribesOutputInterface
{
    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'customer.set_attribute';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Set Customer Attribute');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Changes one attribute of the customer, such as the tax number or a field you added.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            $this->attributeSelect(),
            [
                'name' => 'value',
                'label' => (string)__('New value'),
                'type' => 'text',
                'required' => true,
                'help' => (string)__(
                    'For a list, enter the name of the choice. For a date, use the format 2026-12-31.'
                ),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return [
            'value' => (string)__('New value'),
            'previous_value' => (string)__('Value before the change'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$attribute, $value] = $prepared;
        $code = (string)$attribute->getAttributeCode();

        $customer = $this->loadCustomer($ctx);
        $previous = $this->attributes->get($customer, $code);
        if ($this->isSame($attribute, $previous, $value)) {
            return ActionResult::skipped((string)__('"%1" already has this value', $attribute->getFrontendLabel()));
        }

        return $this->store($customer, $code, $value) ?? ActionResult::success([
            'attribute_code' => $code,
            'value' => $value,
            'previous_value' => $previous,
        ]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        return $this->simulated((string)__(
            'Set "%1" of %2 to "%3"',
            $prepared[0]->getFrontendLabel() ?: $prepared[0]->getAttributeCode(),
            $this->customerName($ctx),
            $this->stringConfig($config, 'value')
        ));
    }

    /**
     * The attribute and the value to store, or why there is nothing to store
     *
     * @param array<string, mixed> $config
     * @return array{AttributeMetadataInterface, string}|ActionResult
     */
    private function prepare(array $config): array|ActionResult
    {
        $attribute = $this->chosenAttribute($config);
        if ($attribute instanceof ActionResult) {
            return $attribute;
        }
        if (!array_key_exists('value', $config)) {
            return $this->missingConfig('value');
        }
        $value = $this->stringConfig($config, 'value');
        if ($value === null) {
            return ActionResult::skipped((string)__(
                'There\'s no new value. Use "Clear Customer Attribute" to remove one.'
            ));
        }
        try {
            return [$attribute, $this->attributes->toStored($attribute, $value)];
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }
    }

    /**
     * Whether the customer already has the value
     *
     * @param AttributeMetadataInterface $attribute
     * @param string $current
     * @param string $value
     * @return bool
     */
    private function isSame(AttributeMetadataInterface $attribute, string $current, string $value): bool
    {
        // Dates are stored with a time
        return $attribute->getFrontendInput() === 'date' ? str_starts_with($current, $value) : $current === $value;
    }
}
