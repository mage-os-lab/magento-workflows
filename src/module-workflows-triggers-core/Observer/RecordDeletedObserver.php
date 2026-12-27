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
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes a deleted record with its last data on its "..._delete_before"
 * event. It goes out once the record is really gone. Packs configure event name
 * and record type as a virtual type in di.xml.
 */
class RecordDeletedObserver implements ObserverInterface
{
    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly TriggerPayload $triggerPayload,
        private readonly string $eventName = '',
        private readonly string $entityType = ''
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $record = $observer->getEvent()->getData('data_object');
        if ($record instanceof AbstractModel && $record->getId()) {
            $this->eventPublisher->publishSafely(
                $this->eventName,
                fn (): array => $this->triggerPayload->snapshot($this->entityType, (int) $record->getId())
            );
        }
    }
}
