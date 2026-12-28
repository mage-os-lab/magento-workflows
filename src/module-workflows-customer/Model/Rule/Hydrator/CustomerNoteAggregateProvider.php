<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Rule\Hydrator;

use MageOS\Workflows\Model\Rule\AggregateProviderInterface;
use MageOS\WorkflowsCustomer\Model\CustomerNote;

/**
 * Adds the team's note to the customer data workflows see
 */
class CustomerNoteAggregateProvider implements AggregateProviderInterface
{
    /**
     * @param CustomerNote $customerNote
     */
    public function __construct(
        private readonly CustomerNote $customerNote
    ) {
    }

    /**
     * @inheritDoc
     *
     * @return array<string, array<string, mixed>>
     */
    public function getAttributeMetadata(): array
    {
        return [CustomerNote::ATTRIBUTE => ['label' => 'Internal Note', 'input_type' => 'string']];
    }

    /**
     * @inheritDoc
     */
    public function getAggregates(int $entityId): array
    {
        $note = $this->customerNote->get($entityId);

        return $note === '' ? [] : [CustomerNote::ATTRIBUTE => $note];
    }
}
