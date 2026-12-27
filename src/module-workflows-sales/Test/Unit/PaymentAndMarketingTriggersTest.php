<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit;

use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\SalesRule\Model\Coupon;
use MageOS\WorkflowsSales\Observer\PaymentTransactionObserver;
use MageOS\WorkflowsSales\Observer\SuspectedFraudObserver;
use MageOS\WorkflowsSales\Plugin\CouponCreatedPlugin;
use MageOS\WorkflowsTriggersCore\Service\FirstSave;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\FakeOrder;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class PaymentAndMarketingTriggersTest extends TestCase
{
    private RecordingEventPublisher $publisher;

    public function setUp(): void
    {
        $this->publisher = new RecordingEventPublisher();
    }

    public function testOrderBecomesSuspectedFraudOnce(): void
    {
        $observer = new SuspectedFraudObserver($this->publisher);
        foreach ([['processing', 'pending'], ['fraud', 'fraud'], ['fraud', null], ['fraud', 'pending']] as [$to, $from]) {
            $order = new FakeOrder(11, $to, $from, '100000011');
            $observer->execute(new Observer(['event' => new Event(['order' => $order])]));
        }

        $this->assertSame([
            ['event' => 'sales.order.suspected_fraud', 'data' => [
                'entity_id' => 11, 'from_status' => '', 'store_id' => 3,
            ]],
            ['event' => 'sales.order.suspected_fraud', 'data' => [
                'entity_id' => 11, 'from_status' => 'pending', 'store_id' => 3,
            ]],
        ], $this->publisher->published);
    }

    public function testNewTransactionIsPublishedOnceWithoutTheRawAnswer(): void
    {
        $observer = new PaymentTransactionObserver($this->publisher, new FirstSave());
        $transaction = $this->transaction(null);

        $save = new Observer(['event' => new Event(['data_object' => $transaction])]);
        $observer->execute($save);
        $observer->execute($save);
        $observer->execute(new Observer(['event' => new Event(['data_object' => $this->transaction('4')])]));

        $this->assertSame([[
            'event' => 'sales.payment.transaction_created',
            'data' => [
                'entity_id' => 4,
                'order_id' => 11,
                'txn_id' => 'TX1',
                'parent_txn_id' => '',
                'txn_type' => 'capture',
                'is_closed' => 1,
                'store_id' => 3,
            ],
        ]], $this->publisher->published);
    }

    private function transaction(?string $origId): Transaction
    {
        return new class ($origId) extends Transaction {
            public function __construct(private readonly ?string $origId)
            {
            }

            public function getId()
            {
                return '4';
            }

            public function getOrigData($key = null)
            {
                return $this->origId;
            }

            public function getOrderId()
            {
                return '11';
            }

            public function getTxnId()
            {
                return 'TX1';
            }

            public function getParentTxnId()
            {
                return null;
            }

            public function getTxnType()
            {
                return 'capture';
            }

            public function getIsClosed()
            {
                return '1';
            }

            public function getOrder()
            {
                return new DataObject(['store_id' => 3]);
            }
        };
    }

    public function testOnlyNewCouponsArePublished(): void
    {
        $plugin = new CouponCreatedPlugin($this->publisher);
        foreach ([true, false] as $isNew) {
            $coupon = new class extends Coupon {
                public function __construct()
                {
                }

                public function getId()
                {
                    return '345';
                }
            };
            $coupon->isObjectNew($isNew);
            $this->assertSame($coupon, $plugin->afterAfterSave($coupon, $coupon));
        }

        $this->assertSame(
            [['event' => 'marketing.coupon.created', 'data' => ['entity_id' => 345]]],
            $this->publisher->published
        );
    }
}
