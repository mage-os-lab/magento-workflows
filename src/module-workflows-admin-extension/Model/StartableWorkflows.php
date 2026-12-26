<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Model;

use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\ResourceModel\Workflow\CollectionFactory;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * Workflows that the user can start by hand for an order, a customer or a product.
 */
class StartableWorkflows
{
    /**
     * @var array<string, array<int, string>>
     */
    private array $workflows = [];

    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly TriggerRegistry $triggerRegistry,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * @return array<int, string> ID => name, empty without the permission
     */
    public function get(string $entityType): array
    {
        if (!$this->authorization->isAllowed('MageOS_Workflows::manual_run')) {
            return [];
        }
        if (isset($this->workflows[$entityType])) {
            return $this->workflows[$entityType];
        }
        $collection = $this->collectionFactory->create()
            ->addFieldToFilter('entity_type', $entityType)
            ->addFieldToFilter('status', ['in' => [
                WorkflowInterface::STATUS_ENABLED,
                WorkflowInterface::STATUS_SHADOW,
            ]])
            ->addFieldToFilter('aggregation', ['null' => true])
            ->setOrder('name', 'ASC');

        $workflows = [];
        /** @var WorkflowInterface $workflow */
        foreach ($collection->getItems() as $workflow) {
            if (!$this->needsDocument($workflow)) {
                $workflows[(int) $workflow->getWorkflowId()] = $workflow->getName();
            }
        }
        return $this->workflows[$entityType] = $workflows;
    }

    /**
     * A workflow that starts with an invoice of an order has nothing to work with without one
     */
    private function needsDocument(WorkflowInterface $workflow): bool
    {
        return $workflow->getTriggerType() === WorkflowInterface::TRIGGER_TYPE_EVENT
            && !empty($this->triggerRegistry->getByEvent($workflow->getTriggerRef())['document']);
    }
}
