<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Setup\Patch\Data;

use Magento\Customer\Model\Customer;
use Magento\Customer\Setup\CustomerSetupFactory;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use MageOS\Tags\Model\CustomerNote;

/**
 * Adds "Internal Note" to the customer page in the admin. The package
 * mage-os/workflows-customer brings the same attribute, whoever comes first adds it.
 */
class AddCustomerNote implements DataPatchInterface
{
    public function __construct(
        private readonly ModuleDataSetupInterface $setup,
        private readonly CustomerSetupFactory $customerSetupFactory
    ) {
    }

    /**
     * @inheritDoc
     */
    public function apply(): self
    {
        $customerSetup = $this->customerSetupFactory->create(['setup' => $this->setup]);
        if ($customerSetup->getAttributeId(Customer::ENTITY, CustomerNote::ATTRIBUTE)) {
            return $this;
        }
        $customerSetup->addAttribute(Customer::ENTITY, CustomerNote::ATTRIBUTE, [
            'type' => 'text',
            'label' => 'Internal Note',
            'note' => 'Only your team sees this.',
            'input' => 'textarea',
            'required' => false,
            'visible' => true,
            'system' => true,
            'user_defined' => false,
            'position' => 900,
        ]);
        $attribute = $customerSetup->getEavConfig()->getAttribute(Customer::ENTITY, CustomerNote::ATTRIBUTE);
        $attribute->setData('used_in_forms', ['adminhtml_customer']);
        $attribute->save();

        return $this;
    }

    /**
     * @inheritDoc
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function getAliases(): array
    {
        return [];
    }
}
