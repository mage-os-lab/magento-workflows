<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Model\Rule\Hydrator;

use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use MageOS\Workflows\Model\Rule\Hydrator\EntityHydratorInterface;
use MageOS\WorkflowsNewsletter\Model\UnsubscribeLink;

/**
 * Loads newsletter subscribers for conditions
 */
class SubscriberHydrator implements EntityHydratorInterface
{
    public function __construct(
        private readonly SubscriberHydrationService $hydrationService,
        private readonly DataObjectFactory $dataObjectFactory,
        private readonly UnsubscribeLink $unsubscribeLink
    ) {
    }

    public function hydrate(int $entityId): ?DataObject
    {
        $subscriber = $this->hydrationService->load($entityId);

        // Only here, because events go to other systems, too
        return $subscriber === null ? null : $this->dataObjectFactory->create(['data' => [
            UnsubscribeLink::FIELD => $this->unsubscribeLink->get($subscriber),
        ] + SubscriberHydrationService::toFlatArray($subscriber)]);
    }
}
