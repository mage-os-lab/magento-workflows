<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsReview\Plugin;

use Magento\Review\Model\Review;
use MageOS\WorkflowsReview\Model\ReviewPayload;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes catalog.product.review_submitted for a new review, whatever its
 * status. Approving it later is review.status_changed.
 *
 * aggregate() is the last step of submitting a review. The stars are saved
 * between save() and aggregate().
 */
class ReviewSubmittedPlugin
{
    public const EVENT_NAME = 'catalog.product.review_submitted';

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly ReviewPayload $reviewPayload
    ) {
    }

    /**
     * @param mixed $result
     * @return mixed
     */
    public function afterAggregate(Review $subject, $result)
    {
        // A loaded review has the status it was loaded with
        if ($subject->getId() && $subject->getOrigData('status_id') === null) {
            $this->eventPublisher->publishSafely(
                self::EVENT_NAME,
                fn (): ?array => $this->reviewPayload->build($subject)
            );
        }
        return $result;
    }
}
