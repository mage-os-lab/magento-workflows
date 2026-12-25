<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Stub;

use Magento\Customer\Api\CustomerMetadataInterface;
use Magento\Customer\Model\Data\AttributeMetadata;
use Magento\Customer\Model\Data\Option;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * Attributes from plain data: code => data of AttributeMetadata, with options as ID => name
 */
class FakeCustomerMetadata implements CustomerMetadataInterface
{
    /** @var string[] */
    public array $lookedUp = [];

    /**
     * @param array<string, array<string, mixed>> $attributes
     */
    public function __construct(private readonly array $attributes)
    {
    }

    /**
     * The denylist the module ships, read from its etc/di.xml
     *
     * @return string[]
     */
    public static function shippedDenylist(): array
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/etc/di.xml');
        $items = $xml->xpath(
            '//type[@name="MageOS\WorkflowsCustomer\Model\CustomerAttributes"]'
            . '//argument[@name="deniedAttributes"]/item'
        );
        return array_map('strval', $items);
    }

    public function getAttributeMetadata($attributeCode)
    {
        $this->lookedUp[] = $attributeCode;
        if (!isset($this->attributes[$attributeCode])) {
            throw NoSuchEntityException::singleField('attribute_code', $attributeCode);
        }
        return $this->attribute($attributeCode);
    }

    public function getAllAttributesMetadata()
    {
        return array_map(fn (string $code) => $this->attribute($code), array_keys($this->attributes));
    }

    public function getAttributes($formCode)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function getCustomAttributesMetadata($dataObjectClassName = self::DATA_INTERFACE_NAME)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    private function attribute(string $code): AttributeMetadata
    {
        $data = $this->attributes[$code] + ['attribute_code' => $code, 'user_defined' => true, 'backend_type' => 'varchar'];
        foreach ($data['options'] ?? [] as $id => $name) {
            $data['options'][$id] = new Option(['value' => (string)$id, 'label' => $name]);
        }
        return new AttributeMetadata($data);
    }
}
