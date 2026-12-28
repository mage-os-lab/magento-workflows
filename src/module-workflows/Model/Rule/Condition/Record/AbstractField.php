<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule\Condition\Record;

use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCondition;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * Condition on the fields a record type describes in workflow_triggers.xml.
 * Enough for small records like a coupon or a CMS page.
 */
abstract class AbstractField extends AbstractWorkflowCondition
{
    public const ENTITY_TYPE = '';

    /** field name => numeric, date, boolean or select. Everything else is text */
    protected const INPUT_TYPES = [];

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly TriggerRegistry $triggerRegistry,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->setType(static::class);
    }

    /**
     * @return $this
     */
    public function loadAttributeOptions()
    {
        $options = [];
        foreach ($this->triggerRegistry->getEntity(static::ENTITY_TYPE)['fields'] ?? [] as $field) {
            $options[$field['name']] = __($field['label']);
        }
        $this->setAttributeOption($options);
        return $this;
    }

    /**
     * @return string
     */
    public function getInputType()
    {
        return static::INPUT_TYPES[(string) $this->getAttribute()] ?? 'string';
    }

    /**
     * @return string
     */
    public function getValueElementType()
    {
        return match ($this->getInputType()) {
            'date' => 'date',
            'boolean', 'select' => 'select',
            default => 'text',
        };
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getValueSelectOptions()
    {
        return $this->getInputType() !== 'boolean' ? $this->getChoices((string) $this->getAttribute()) : [
            ['value' => 1, 'label' => __('Yes')],
            ['value' => 0, 'label' => __('No')],
        ];
    }

    /**
     * The choices of a "select"
     *
     * @return array<int|string, mixed>
     */
    protected function getChoices(string $field): array
    {
        return [];
    }
}
