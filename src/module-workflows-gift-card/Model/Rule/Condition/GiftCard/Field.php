<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Model\Rule\Condition\GiftCard;

use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Option\DirectoryOptions;
use MageOS\Workflows\Model\Rule\Condition\Record\AbstractField;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\WorkflowsGiftCard\Model\GiftCardData;
use MageOS\WorkflowsGiftCard\Model\GiftCardOptions;

class Field extends AbstractField
{
    public const ENTITY_TYPE = GiftCardData::ENTITY_TYPE;

    protected const INPUT_TYPES = [
        'entity_id' => 'numeric',
        'balance' => 'numeric',
        'initial_balance' => 'numeric',
        'customer_id' => 'numeric',
        'status' => 'select',
        'currency' => 'select',
        'created_at' => 'date',
        'sent_at' => 'date',
        'expires_at' => 'date',
    ];

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        TriggerRegistry $triggerRegistry,
        private readonly GiftCardOptions $options,
        private readonly DirectoryOptions $directory,
        array $data = []
    ) {
        parent::__construct($context, $triggerRegistry, $data);
    }

    protected function getChoices(string $field): array
    {
        return $field === 'currency' ? $this->directory->getCurrencies() : $this->options->getStatuses();
    }
}
