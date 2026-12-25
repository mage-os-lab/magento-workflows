<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment\Transaction;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use MageOS\WorkflowsTriggersCore\Service\FirstSave;

/**
 * Publishes sales.payment.transaction_created for every new transaction of an
 * order. The provider's raw answer stays out, it can hold card data.
 */
class PaymentTransactionObserver implements ObserverInterface
{
    public const EVENT_NAME = 'sales.payment.transaction_created';

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly FirstSave $firstSave
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $transaction = $observer->getEvent()->getData('data_object');
        if (!$transaction instanceof Transaction || !$this->firstSave->isFirst($transaction, 'transaction_id')) {
            return;
        }
        $this->eventPublisher->publishSafely(self::EVENT_NAME, static function () use ($transaction): array {
            /** @var Order $order */
            $order = $transaction->getOrder();
            return [
                'entity_id' => (int) $transaction->getId(),
                'order_id' => (int) $transaction->getOrderId(),
                'txn_id' => (string) $transaction->getTxnId(),
                'parent_txn_id' => (string) $transaction->getParentTxnId(),
                'txn_type' => (string) $transaction->getTxnType(),
                'is_closed' => (int) $transaction->getIsClosed(),
                'store_id' => (int) $order->getStoreId(),
            ];
        });
    }
}
