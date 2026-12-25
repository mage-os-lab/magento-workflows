<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Option;

use Magento\Customer\Api\CustomerMetadataInterface;
use MageOS\Workflows\Model\Option\AbstractOptionSource;
use MageOS\WorkflowsCustomer\Model\CustomerAttributes;

/**
 * Customer attributes a workflow may write, labelled "Attribute Label (code)"
 */
class CustomerAttributeOptionSource extends AbstractOptionSource
{
    /**
     * @param CustomerMetadataInterface $customerMetadata
     * @param CustomerAttributes $attributes
     */
    public function __construct(
        private readonly CustomerMetadataInterface $customerMetadata,
        private readonly CustomerAttributes $attributes
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'customer_attributes';
    }

    /**
     * @inheritDoc
     */
    protected function loadOptions(): array
    {
        $options = [];
        foreach ($this->customerMetadata->getAllAttributesMetadata() as $attribute) {
            $code = (string) $attribute->getAttributeCode();
            if ($code === '' || $this->attributes->isDenied($code)) {
                continue;
            }
            $label = trim((string) $attribute->getFrontendLabel());
            $options[] = [
                'value' => $code,
                'label' => $label !== '' ? sprintf('%s (%s)', $label, $code) : $code,
            ];
        }
        return $options;
    }
}
