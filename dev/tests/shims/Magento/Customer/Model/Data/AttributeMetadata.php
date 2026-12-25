<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Customer\Model\Data;

use Magento\Customer\Api\Data\AttributeMetadataInterface;

/**
 * Standalone-runner shim, see README.md. A plain data object, as in Magento.
 */
class AttributeMetadata implements AttributeMetadataInterface
{
    public function __construct(private readonly array $data = [])
    {
    }

    public function getAttributeCode()
    {
        return $this->data['attribute_code'] ?? null;
    }

    public function getFrontendInput()
    {
        return $this->data['frontend_input'] ?? null;
    }

    public function getFrontendLabel()
    {
        return $this->data['frontend_label'] ?? null;
    }

    public function getOptions()
    {
        return $this->data['options'] ?? null;
    }

    public function isRequired()
    {
        return $this->data['required'] ?? null;
    }

    public function isUserDefined()
    {
        return $this->data['user_defined'] ?? null;
    }

    public function getBackendType()
    {
        return $this->data['backend_type'] ?? 'varchar';
    }
}
