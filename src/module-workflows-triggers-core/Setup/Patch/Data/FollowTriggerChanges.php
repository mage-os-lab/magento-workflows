<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Setup\Patch\Data;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\WorkflowsTriggersCore\Model\SubscriptionManager;
use MageOS\WorkflowsTriggersCore\Model\WorkflowNotifier;

/**
 * Workflows that had got another trigger still started with the old one
 */
class FollowTriggerChanges implements DataPatchInterface
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly SubscriptionManager $subscriptionManager
    ) {
    }

    /**
     * @inheritDoc
     */
    public function apply(): self
    {
        $connection = $this->resourceConnection->getConnection();
        $workflowIds = $connection->fetchCol(
            $connection->select()
                ->distinct()
                ->from(['workflow' => $this->resourceConnection->getTableName('mageos_workflow')], 'workflow_id')
                ->join(
                    ['subscription' => $this->resourceConnection->getTableName('async_event_subscriber')],
                    $connection->quoteInto(
                        'subscription.recipient_url = CONCAT(?, workflow.workflow_id)',
                        WorkflowNotifier::RECIPIENT_PREFIX
                    ),
                    []
                )
                ->where('subscription.status = 1')
                ->where('subscription.event_name != workflow.trigger_ref')
                ->where('workflow.trigger_type = ?', WorkflowInterface::TRIGGER_TYPE_EVENT)
        );
        foreach ($workflowIds as $workflowId) {
            $this->subscriptionManager->ensureSubscription($this->workflowRepository->getById((int) $workflowId));
        }

        return $this;
    }

    /**
     * @inheritDoc
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function getAliases(): array
    {
        return [];
    }
}
