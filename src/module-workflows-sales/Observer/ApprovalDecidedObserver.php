<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Status\History;

/**
 * Writes a decision about an order into its comments: who decided what and why. The customer
 * doesn't see it. The event comes from the package for approvals.
 */
class ApprovalDecidedObserver implements ObserverInterface
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderStatusHistoryRepositoryInterface $historyRepository
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $decision = $observer->getEvent();
        if ($decision->getData('entity_type') !== 'sales_order') {
            return;
        }
        $order = $this->orderRepository->get((int) $decision->getData('entity_id'));
        if (!$order instanceof Order) {
            return;
        }
        /** @var History $comment */
        $comment = $order->addCommentToStatusHistory($this->getText($decision->getData()));
        $comment->setData(OrderCommentAddedObserver::IS_INTERNAL, true);
        // Only the comment is stored: the workflow goes on and may change the order at the same moment
        $this->historyRepository->save($comment);
    }

    /**
     * @param array<string, mixed> $decision
     */
    private function getText(array $decision): string
    {
        $sentences = [
            $decision['decision'] === 'approved'
                ? __('%1 approved: "%2".', $decision['decided_by'], $decision['title'])
                : __('%1 rejected: "%2".', $decision['decided_by'], $decision['title']),
        ];
        if ($decision['internal_note'] !== '') {
            $sentences[] = __('Internal note: "%1".', $decision['internal_note']);
        }
        if ($decision['note'] !== '') {
            $sentences[] = $decision['is_for_customer']
                ? __('Note for the customer: "%1".', $decision['note'])
                : __('Note for the next steps: "%1".', $decision['note']);
        }
        return implode(' ', $sentences);
    }
}
