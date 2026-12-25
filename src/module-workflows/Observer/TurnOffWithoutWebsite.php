<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Observer;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Store\Model\Website;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\ResourceModel\Workflow as WorkflowResource;

/**
 * A workflow without a website runs for the whole shop. So one that was only for
 * the website that is being deleted goes off, and the admin says why.
 */
class TurnOffWithoutWebsite implements ObserverInterface
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly NotifierInterface $notifier
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        /** @var Website $website */
        $website = $observer->getEvent()->getData('website');
        $connection = $this->resourceConnection->getConnection();
        $workflowIds = $connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName(WorkflowResource::LINK_TABLE), 'workflow_id')
                ->group('workflow_id')
                ->having('COUNT(*) = 1 AND MAX(website_id) = ?', (int) $website->getId())
        );
        foreach ($workflowIds as $workflowId) {
            $workflow = $this->workflowRepository->getById((int) $workflowId);
            $workflow->setStatus(WorkflowInterface::STATUS_DISABLED);
            $this->workflowRepository->save($workflow);
            $this->notifier->addMajor(
                (string) __('The workflow "%1" has no website any more', $workflow->getName()),
                (string) __(
                    'It was only for "%1", which was deleted, so it is off now. Choose where it runs before you turn '
                    . 'it on again. Otherwise it runs for the whole shop.',
                    $website->getName()
                )
            );
        }
    }
}
