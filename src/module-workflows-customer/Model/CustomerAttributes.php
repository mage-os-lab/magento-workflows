<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model;

use Magento\Customer\Api\CustomerMetadataInterface;
use Magento\Customer\Api\Data\AttributeMetadataInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Api\SimpleDataObjectConverter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * Reads and writes customer attributes for workflows.
 *
 * SECURITY (docs/10-security.md): workflows run with system privileges, so
 * credentials, the email address, the group and everything Magento maintains
 * itself are refused. The list is in di.xml; extensions can add to it.
 */
class CustomerAttributes
{
    /**
     * @param CustomerMetadataInterface $metadata
     * @param ResourceConnection $resourceConnection
     * @param string[] $deniedAttributes codes a workflow must never write
     */
    public function __construct(
        private readonly CustomerMetadataInterface $metadata,
        private readonly ResourceConnection $resourceConnection,
        private readonly array $deniedAttributes = []
    ) {
    }

    /**
     * Whether workflows must not write this attribute
     *
     * @param string $code
     * @return bool
     */
    public function isDenied(string $code): bool
    {
        return in_array(strtolower($code), array_map('strtolower', $this->deniedAttributes), true);
    }

    /**
     * The attribute, or null when it doesn't exist
     *
     * @param string $code
     * @return AttributeMetadataInterface|null
     */
    public function find(string $code): ?AttributeMetadataInterface
    {
        try {
            return $this->metadata->getAttributeMetadata($code);
        } catch (NoSuchEntityException $e) {
            return null;
        }
    }

    /**
     * The stored value, '' when there is none
     *
     * @param CustomerInterface $customer
     * @param string $code
     * @return string
     */
    public function get($customer, string $code): string
    {
        $getter = 'get' . SimpleDataObjectConverter::snakeCaseToUpperCamelCase($code);
        $value = method_exists($customer, $getter)
            ? $customer->$getter()
            : $customer->getCustomAttribute($code)?->getValue();

        return is_array($value) ? implode(',', $value) : (string)$value;
    }

    /**
     * Whether the value means "nothing stored"; built-in attributes use 0 for that
     *
     * @param AttributeMetadataInterface $attribute
     * @param string $value
     * @return bool
     */
    public function isEmpty(AttributeMetadataInterface $attribute, string $value): bool
    {
        return $value === '' || ($value === '0' && !$attribute->isUserDefined());
    }

    /**
     * Change the value on the customer; saving is up to the caller
     *
     * Built-in attributes such as the tax number have their own setter.
     * Magento silently ignores them, and unknown ones, in setCustomAttribute().
     *
     * @param CustomerInterface $customer
     * @param string $code
     * @param string $value '' removes the value
     * @return bool false when Magento doesn't let anyone change it
     */
    public function set($customer, string $code, string $value): bool
    {
        $setter = 'set' . SimpleDataObjectConverter::snakeCaseToUpperCamelCase($code);
        if (method_exists($customer, $setter)) {
            $customer->$setter($value);
            return true;
        }
        $customer->setCustomAttribute($code, $value);

        return $customer->getCustomAttribute($code) !== null;
    }

    /**
     * Turn what a merchant enters into what Magento stores
     *
     * Choices can be entered by name or ID, several of them separated by commas.
     *
     * @param AttributeMetadataInterface $attribute
     * @param string $value
     * @return string
     * @throws LocalizedException when the value doesn't fit the attribute
     */
    public function toStored(AttributeMetadataInterface $attribute, string $value): string
    {
        switch ($attribute->getFrontendInput()) {
            case 'boolean':
                return $this->toBoolean($attribute, $value);
            case 'select':
                return $this->toOption($attribute, $value);
            case 'multiselect':
                return implode(',', array_unique(array_map(
                    fn (string $choice): string => $this->toOption($attribute, $choice),
                    array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== '')
                )));
            case 'date':
                $time = strtotime($value);
                if ($time === false) {
                    throw new LocalizedException(__('"%1" isn\'t a date. Use the format 2026-12-31.', $value));
                }
                return date('Y-m-d', $time);
            default:
                $this->checkLength($attribute, $value);
                return $value;
        }
    }

    /**
     * MySQL cuts off what doesn't fit without a word
     *
     * @param AttributeMetadataInterface $attribute
     * @param string $value
     * @return void
     * @throws LocalizedException
     */
    private function checkLength(AttributeMetadataInterface $attribute, string $value): void
    {
        $isStatic = $attribute->getBackendType() === 'static';
        $columns = $this->resourceConnection->getConnection()->describeTable($this->resourceConnection->getTableName(
            $isStatic ? 'customer_entity' : 'customer_entity_' . $attribute->getBackendType()
        ));
        $max = (int)($columns[$isStatic ? (string)$attribute->getAttributeCode() : 'value']['LENGTH'] ?? 0);
        if ($max > 0 && mb_strlen($value) > $max) {
            throw new LocalizedException(__(
                '"%1" can have at most %2 characters, but the new text has %3',
                $attribute->getFrontendLabel(),
                $max,
                mb_strlen($value)
            ));
        }
    }

    /**
     * Yes or no in any usual spelling
     *
     * @param AttributeMetadataInterface $attribute
     * @param string $value
     * @return string
     * @throws LocalizedException
     */
    private function toBoolean(AttributeMetadataInterface $attribute, string $value): string
    {
        $value = mb_strtolower($value);
        if (in_array($value, ['1', 'yes', 'true', 'on', mb_strtolower((string)__('Yes'))], true)) {
            return '1';
        }
        if (in_array($value, ['0', 'no', 'false', 'off', mb_strtolower((string)__('No'))], true)) {
            return '0';
        }
        throw new LocalizedException(
            __('"%1" can only be "Yes" or "No"', $attribute->getFrontendLabel())
        );
    }

    /**
     * ID of the choice with this name or ID
     *
     * @param AttributeMetadataInterface $attribute
     * @param string $value
     * @return string
     * @throws LocalizedException
     */
    private function toOption(AttributeMetadataInterface $attribute, string $value): string
    {
        $names = [];
        foreach ($attribute->getOptions() ?: [] as $option) {
            $id = (string)$option->getValue();
            $name = trim((string)$option->getLabel());
            if ($id === '') {
                continue;
            }
            if ($id === $value || mb_strtolower($name) === mb_strtolower($value)) {
                return $id;
            }
            $names[] = $name;
        }
        throw new LocalizedException(__(
            '"%1" isn\'t a choice of "%2". Choose from: %3',
            $value,
            $attribute->getFrontendLabel(),
            implode(', ', $names)
        ));
    }
}
