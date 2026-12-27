<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Stub;

use Magento\Catalog\Model\ResourceModel\Eav\Attribute;

/**
 * An attribute without a database: input type, storage type and options.
 */
class FakeAttribute extends Attribute
{
    /**
     * @param array<int|string, string|\Stringable> $options option ID => name
     * @param array<string, mixed> $flags is_required, is_unique, is_visible, apply_to
     */
    public function __construct(
        private string $code = 'color',
        private string $input = 'text',
        private string $type = 'varchar',
        private array $options = [],
        private array $flags = []
    ) {
    }

    public function getId()
    {
        return 77;
    }

    public function getAttributeCode()
    {
        return $this->code;
    }

    public function getFrontendInput()
    {
        return $this->input;
    }

    public function getBackendType()
    {
        return $this->type;
    }

    public function getDefaultFrontendLabel()
    {
        return ucfirst($this->code);
    }

    public function getFrontendLabel()
    {
        return ucfirst($this->code);
    }

    public function getIsRequired()
    {
        return $this->flags['is_required'] ?? false;
    }

    public function getIsUnique()
    {
        return $this->flags['is_unique'] ?? false;
    }

    public function getApplyTo()
    {
        return $this->flags['apply_to'] ?? [];
    }

    public function isScopeGlobal()
    {
        return $this->flags['is_global'] ?? false;
    }

    public function getData($key = '', $index = null)
    {
        return $key === 'is_visible' ? ($this->flags['is_visible'] ?? true) : null;
    }

    public function usesSource()
    {
        return $this->options !== [];
    }

    public function getSource()
    {
        $options = [];
        foreach ($this->options as $id => $name) {
            $options[] = ['value' => $id, 'label' => $name];
        }
        return new class($options) {
            public function __construct(private readonly array $options)
            {
            }

            public function getAllOptions(bool $withEmpty = true): array
            {
                return $this->options;
            }
        };
    }
}
