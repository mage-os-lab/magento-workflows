<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Observer;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\Tags\Model\RecordType;
use MageOS\Workflows\Model\Engine\ChainGuard;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use Psr\Log\LoggerInterface;

/**
 * Tells workflows about tags that were added or removed, one event per record and tag
 */
class PublishTagChangesObserver implements ObserverInterface
{
    private const EVENTS = [
        'order' => 'sales.order.tag_',
        'customer' => 'customer.tag_',
        'product' => 'catalog.product.tag_',
    ];

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly ResourceConnection $resourceConnection,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $type = (string) $observer->getData('type');
        foreach (['added', 'removed'] as $change) {
            try {
                $this->publish($type, self::EVENTS[$type] . $change, (array) $observer->getData($change));
            } catch (\Throwable $exception) {
                // The tags are changed already
                $this->logger->error(
                    sprintf('Failed to tell workflows about %s tags: %s', $change, $exception->getMessage()),
                    ['exception' => $exception]
                );
            }
        }
    }

    /**
     * @param array<int, string[]> $tags by record ID
     */
    private function publish(string $type, string $event, array $tags): void
    {
        if ($tags === [] || !$this->eventPublisher->isUsed($event)) {
            return;
        }
        $storeIds = $this->getStoreIds($type, array_keys($tags));
        foreach ($tags as $recordId => $names) {
            foreach ($names as $name) {
                $this->eventPublisher->publish($event, [
                    'entity_id' => $recordId,
                    'store_id' => $storeIds[$recordId] ?? 0,
                    'tag' => $name,
                    // Adding, removing and adding a tag again within a minute are three changes, not a repeated one
                    'event_id' => bin2hex(random_bytes(8)),
                    ChainGuard::KEY_PART => $name,
                ]);
            }
        }
    }

    /**
     * For workflows that only run for some websites. A product can be in several.
     *
     * @param int[] $recordIds
     * @return array<int, int>
     */
    private function getStoreIds(string $type, array $recordIds): array
    {
        if ($type === RecordType::Product->value) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();

        return array_map('intval', $connection->fetchPairs(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName(RecordType::from($type)->getRecordTable()),
                    ['entity_id', 'store_id']
                )
                ->where('entity_id IN (?)', $recordIds)
        ));
    }
}
