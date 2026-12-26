<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsBlog\Model\Rule\Condition\Post;

use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Rule\Condition\Record\AbstractField;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\WorkflowsBlog\Model\PostData;
use MageOS\WorkflowsBlog\Model\PostOptions;

class Field extends AbstractField
{
    public const ENTITY_TYPE = PostData::ENTITY_TYPE;

    protected const INPUT_TYPES = [
        'entity_id' => 'numeric',
        'views_count' => 'numeric',
        'status' => 'select',
        'publish_date' => 'date',
        'created_at' => 'date',
        'updated_at' => 'date',
    ];

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        TriggerRegistry $triggerRegistry,
        private readonly PostOptions $options,
        array $data = []
    ) {
        parent::__construct($context, $triggerRegistry, $data);
    }

    /**
     * @inheritDoc
     */
    protected function getChoices(string $field): array
    {
        return $field === 'status' ? $this->options->getStatuses() : [];
    }
}
