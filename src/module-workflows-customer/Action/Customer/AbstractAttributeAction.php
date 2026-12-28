<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Action\Customer;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AttributeMetadataInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsCustomer\Model\CustomerAttributes;

/**
 * Shared by the actions that change one attribute of the customer. The
 * attribute itself is fixed in the step; only its value can be a variable.
 */
abstract class AbstractAttributeAction extends AbstractCustomerAction
{
    private const CODE_PATTERN = '/^[a-zA-Z0-9_]+$/';

    /**
     * @param CustomerRepositoryInterface $customerRepository
     * @param CustomerAttributes $attributes
     */
    public function __construct(
        CustomerRepositoryInterface $customerRepository,
        protected readonly CustomerAttributes $attributes
    ) {
        parent::__construct($customerRepository);
    }

    /**
     * The select with the attributes a workflow may change
     *
     * @return array<string, mixed>
     */
    protected function attributeSelect(): array
    {
        return [
            'name' => 'attribute_code',
            'label' => (string)__('Attribute'),
            'type' => 'select',
            'required' => true,
            'help' => (string)__('Email, password and customer group can\'t be changed here.'),
            'options_search' => ['source' => 'customer_attributes', 'min_chars' => 0],
        ];
    }

    /**
     * The chosen attribute, or a final failure
     *
     * @param array<string, mixed> $config
     * @return AttributeMetadataInterface|ActionResult
     */
    protected function chosenAttribute(array $config): AttributeMetadataInterface|ActionResult
    {
        $code = $this->stringConfig($config, 'attribute_code');
        if ($code === null) {
            return $this->missingConfig('attribute_code');
        }
        if (!preg_match(self::CODE_PATTERN, $code)) {
            return ActionResult::failure((string)__('"%1" isn\'t a customer attribute', $code));
        }
        if ($this->attributes->isDenied($code)) {
            return $this->notAllowed($code);
        }
        return $this->attributes->find($code)
            ?? ActionResult::failure((string)__('The customer attribute "%1" doesn\'t exist', $code));
    }

    /**
     * Write the value and save the customer; null when it worked
     *
     * @param CustomerInterface $customer
     * @param string $code
     * @param string $value
     * @return ActionResult|null
     */
    protected function store($customer, string $code, string $value): ?ActionResult
    {
        if (!$this->attributes->set($customer, $code, $value)) {
            return $this->notAllowed($code);
        }
        try {
            $this->saveProfile($customer);
        } catch (\Exception $e) {
            return $this->notSaved($e);
        }
        return null;
    }

    /**
     * Refuse the attribute
     *
     * @param string $code
     * @return ActionResult
     */
    private function notAllowed(string $code): ActionResult
    {
        return ActionResult::failure((string)__('Workflows can\'t change the customer attribute "%1"', $code));
    }
}
