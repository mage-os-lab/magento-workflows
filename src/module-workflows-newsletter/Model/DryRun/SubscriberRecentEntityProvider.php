<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Model\DryRun;

use Magento\Newsletter\Model\ResourceModel\Subscriber\CollectionFactory;
use Magento\Newsletter\Model\Subscriber;
use MageOS\Workflows\Api\RecentEntityProviderInterface;
use MageOS\WorkflowsNewsletter\Model\SubscriberStatus;

/**
 * The newest newsletter subscribers, to test a workflow with
 */
class SubscriberRecentEntityProvider implements RecentEntityProviderInterface
{
    public function __construct(
        private readonly CollectionFactory $collectionFactory
    ) {
    }

    public function getEntityType(): string
    {
        return 'newsletter_subscriber';
    }

    public function getRecent(int $limit): array
    {
        $collection = $this->collectionFactory->create();
        $collection->setOrder('subscriber_id', 'DESC');
        $collection->setPageSize($limit);
        $collection->setCurPage(1);

        $rows = [];
        foreach ($collection->getItems() as $subscriber) {
            /** @var Subscriber $subscriber */
            $rows[] = [
                'id' => (int) $subscriber->getId(),
                'label' => sprintf(
                    '%s — %s',
                    (string) $subscriber->getSubscriberEmail(),
                    SubscriberStatus::label((int) $subscriber->getSubscriberStatus())
                ),
            ];
        }
        return $rows;
    }
}
