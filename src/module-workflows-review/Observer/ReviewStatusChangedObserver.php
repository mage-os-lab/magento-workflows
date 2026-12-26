<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsReview\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Review\Model\Review;
use MageOS\WorkflowsReview\Model\ReviewPayload;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes 'review.status_changed' on 'review_save_after' when the
 * status of an existing product review changes. A new review is
 * catalog.product.review_submitted (see ReviewSubmittedPlugin).
 */
class ReviewStatusChangedObserver implements ObserverInterface
{
    public const EVENT_NAME = 'review.status_changed';

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly ReviewPayload $reviewPayload
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $review = $observer->getEvent()->getData('object')
            ?? $observer->getEvent()->getData('data_object');
        if (!$review instanceof Review || !$review->getId() || $review->getOrigData('status_id') === null) {
            return;
        }

        $fromStatus = (int) $review->getOrigData('status_id');
        $toStatus = (int) $review->getStatusId();
        if ($fromStatus === $toStatus) {
            return;
        }

        $this->eventPublisher->publishSafely(self::EVENT_NAME, function () use ($review, $fromStatus, $toStatus) {
            $data = $this->reviewPayload->build($review);
            return $data === null ? null : $data + [
                'from_status' => $fromStatus,
                'to_status' => $toStatus,
                'from_status_label' => $this->reviewPayload->getStatusLabel($fromStatus),
                'to_status_label' => $this->reviewPayload->getStatusLabel($toStatus),
            ];
        });
    }
}
