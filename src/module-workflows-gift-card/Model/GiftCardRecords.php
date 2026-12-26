<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Model;

use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use MageOS\Workflows\Api\RecentEntityProviderInterface;
use MageOS\Workflows\Model\Rule\Hydrator\EntityHydratorInterface;
use MageOS\WorkflowsGiftCard\Model\Lookup\GiftCardLookup;

/**
 * The record type "gift card", for runs and for the list of records to test with
 */
class GiftCardRecords implements EntityHydratorInterface, RecentEntityProviderInterface
{
    public function __construct(
        private readonly GiftCardData $giftCardData,
        private readonly GiftCardLookup $giftCardLookup,
        private readonly DataObjectFactory $dataObjectFactory
    ) {
    }

    public function hydrate(int $entityId): ?DataObject
    {
        $card = $this->giftCardData->getCard($entityId);

        return $card === null ? null : $this->dataObjectFactory->create(['data' => $card]);
    }

    public function getEntityType(): string
    {
        return GiftCardData::ENTITY_TYPE;
    }

    public function getRecent(int $limit): array
    {
        return $this->giftCardLookup->search('', $limit);
    }
}
