<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Model\AbstractModel;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes a new record on its "..._save_after" event. Packs configure the
 * event name as a virtual type in di.xml.
 */
class RecordCreatedObserver implements ObserverInterface
{
    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly string $eventName = ''
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $record = $observer->getEvent()->getData('data_object');
        if ($record instanceof AbstractModel && $record->isObjectNew() && $record->getId()) {
            // The run loads the rest
            $this->eventPublisher->publishSafely($this->eventName, static fn (): array => [
                'entity_id' => (int) $record->getId(),
            ]);
        }
    }
}
