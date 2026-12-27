<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Model\Rule\Condition\Company;

use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Rule\Condition\Record\AbstractField;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\WorkflowsB2b\Model\CompanyData;
use MageOS\WorkflowsB2b\Model\CompanyOptions;

class Field extends AbstractField
{
    public const ENTITY_TYPE = CompanyData::ENTITY_TYPE;

    protected const INPUT_TYPES = [
        'entity_id' => 'numeric',
        'status' => 'select',
        'customer_group' => 'select',
        'website' => 'select',
        'created_at' => 'date',
        'updated_at' => 'date',
    ];

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        TriggerRegistry $triggerRegistry,
        private readonly CompanyOptions $options,
        array $data = []
    ) {
        parent::__construct($context, $triggerRegistry, $data);
    }

    /**
     * @inheritDoc
     */
    protected function getChoices(string $field): array
    {
        return match ($field) {
            'status' => $this->options->getStatuses(),
            'customer_group' => $this->options->byName($this->options->getCustomerGroups()),
            'website' => $this->options->byName($this->options->getWebsites()),
            default => [],
        };
    }
}
