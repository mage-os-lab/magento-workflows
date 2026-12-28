<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule\Condition\Record;

use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCombine;
use MageOS\Workflows\Model\Rule\Condition\TriggerData;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * Root conditions of a record type whose fields are described in
 * workflow_triggers.xml. A type needs this and an AbstractField class.
 */
abstract class AbstractCombine extends AbstractWorkflowCombine
{
    /** @var class-string<AbstractField> */
    protected const FIELD_CLASS = AbstractField::class;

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
     * @return array<int, array<string, mixed>>
     */
    public function getNewChildSelectOptions()
    {
        $entity = $this->triggerRegistry->getEntity((static::FIELD_CLASS)::ENTITY_TYPE);
        $fields = [];
        foreach ($entity['fields'] ?? [] as $field) {
            $fields[] = ['value' => static::FIELD_CLASS . '|' . $field['name'], 'label' => __($field['label'])];
        }
        return array_merge_recursive(
            parent::getNewChildSelectOptions(),
            [
                ['value' => static::class, 'label' => __('Conditions Combination')],
                ['value' => TriggerData::class, 'label' => __('Trigger Data (advanced)')],
                ['label' => __($entity['label'] ?? ''), 'value' => $fields],
            ]
        );
    }
}
