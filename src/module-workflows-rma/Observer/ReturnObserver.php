<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Model\AbstractModel;
use MageOS\RMA\Model\RMA\StatusCodes;
use MageOS\RMA\Model\RMA\StatusResolver;
use MageOS\WorkflowsRma\Model\ReturnEvents;

/**
 * Publishes new returns and what their status means.
 */
class ReturnObserver implements ObserverInterface
{
    public const EVENT_REQUESTED = 'sales.return.requested';
    public const EVENT_REOPENED = 'sales.return.reopened';

    private const STATUS_EVENTS = [
        StatusCodes::APPROVED => 'sales.return.approved',
        StatusCodes::REJECTED => 'sales.return.declined',
        StatusCodes::CANCELED_BY_CUSTOMER => 'sales.return.canceled',
        StatusCodes::RECEIVED_BY_ADMIN => 'sales.return.processed',
        StatusCodes::RESOLVED => 'sales.return.closed',
    ];

    /** A return that leaves one of these is open again */
    private const FINAL_STATUSES = [
        StatusCodes::REJECTED,
        StatusCodes::CANCELED_BY_CUSTOMER,
        StatusCodes::RESOLVED,
    ];

    public function __construct(
        private readonly ReturnEvents $returnEvents,
        private readonly StatusResolver $statusResolver
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $return = $event->getData('rma');
        if (!$return instanceof AbstractModel) {
            return;
        }

        $newStatus = (string) $this->statusResolver->getCodeById((int) $return->getData('status_id'));
        // Only set when an existing return changes
        $oldStatusId = $event->getData('old_status_id');
        $events = [];
        if ($oldStatusId === null) {
            $events[] = self::EVENT_REQUESTED;
        } elseif ($this->isFinal((string) $this->statusResolver->getCodeById((int) $oldStatusId))
            && !$this->isFinal($newStatus)
        ) {
            $events[] = self::EVENT_REOPENED;
        }
        if (isset(self::STATUS_EVENTS[$newStatus])) {
            $events[] = self::STATUS_EVENTS[$newStatus];
        }

        $this->returnEvents->publish($events, (int) $return->getId());
    }

    private function isFinal(string $status): bool
    {
        return in_array($status, self::FINAL_STATUSES, true);
    }
}
