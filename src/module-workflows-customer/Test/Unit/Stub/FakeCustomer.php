<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Stub;

/**
 * A customer as Magento's data object behaves: built-in attributes have their
 * own setter, and setCustomAttribute() silently ignores codes it doesn't know.
 */
class FakeCustomer
{
    /** @var array<string, mixed> */
    public array $custom = [];
    /** @var object[]|null */
    private ?array $addresses = null;

    /**
     * @param object[]|null $addresses
     */
    public function setAddresses(?array $addresses): self
    {
        $this->addresses = $addresses;
        return $this;
    }

    /**
     * @return object[]|null
     */
    public function getAddresses(): ?array
    {
        return $this->addresses;
    }

    /**
     * @param string[] $customCodes
     */
    public function __construct(private readonly array $customCodes = [], public ?string $taxvat = null)
    {
    }

    public function getFirstname(): string
    {
        return 'Jane';
    }

    public function getLastname(): string
    {
        return 'Doe';
    }

    public function getEmail(): string
    {
        return 'jane@example.com';
    }

    public function getTaxvat(): ?string
    {
        return $this->taxvat;
    }

    public function setTaxvat($taxvat): self
    {
        $this->taxvat = $taxvat;
        return $this;
    }

    public function setCustomAttribute($attributeCode, $attributeValue): self
    {
        if (in_array($attributeCode, $this->customCodes, true)) {
            $this->custom[$attributeCode] = $attributeValue;
        }
        return $this;
    }

    public function getCustomAttribute($attributeCode): ?object
    {
        if (!array_key_exists($attributeCode, $this->custom)) {
            return null;
        }
        return new class ($this->custom[$attributeCode]) {
            public function __construct(private readonly mixed $value)
            {
            }

            public function getValue(): mixed
            {
                return $this->value;
            }
        };
    }
}
