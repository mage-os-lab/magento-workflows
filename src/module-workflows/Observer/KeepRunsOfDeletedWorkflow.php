<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Lifecycle\Author;
use MageOS\Workflows\Model\ResourceModel\DeletedWorkflows;

/**
 * A deleted workflow does nothing any more, but what it did stays visible until the runs
 * are old enough to be cleaned up.
 */
class KeepRunsOfDeletedWorkflow implements ObserverInterface
{
    public function __construct(
        private readonly RunControl $runControl,
        private readonly DeletedWorkflows $deletedWorkflows,
        private readonly Author $author
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        /** @var WorkflowInterface $workflow */
        $workflow = $observer->getEvent()->getData('workflow');
        $workflowId = (int) $workflow->getWorkflowId();
        $this->runControl->cancelAll($workflowId, (string) __('The workflow was deleted.'));
        $this->deletedWorkflows->add($workflowId, $workflow->getName(), $this->author->getName());
    }
}
