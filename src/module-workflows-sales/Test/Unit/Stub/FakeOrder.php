<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Stub;

use Magento\Framework\DataObject;
use Magento\Sales\Model\Order;

/**
 * An order made of plain data. Holding works like in Magento.
 */
class FakeOrder extends Order
{
    /** @var string[] */
    public array $comments = [];
    /** @var object[] ID => shipment */
    public array $shipments = [];
    /** @var object[] ID => invoice */
    public array $invoices = [];
    /** @var object[] ID => credit memo */
    public array $creditmemos = [];
    /** @var object[] */
    public array $histories = [];
    /** @var object[] */
    public array $items = [];

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(public array $values = [])
    {
        $this->values += ['entity_id' => 42, 'increment_id' => '100000042', 'state' => 'new', 'status' => 'pending'];
    }

    public function getData($key = '', $index = null)
    {
        return $key === '' ? $this->values : ($this->values[$key] ?? null);
    }

    public function setData($key, $value = null)
    {
        $this->values[$key] = $value;
        return $this;
    }

    public function getEntityId(): int
    {
        return $this->values['entity_id'];
    }

    public function getIncrementId(): string
    {
        return $this->values['increment_id'];
    }

    public function getStoreId()
    {
        return 1;
    }

    public function getState(): string
    {
        return $this->values['state'];
    }

    public function setState($state): self
    {
        return $this->setData('state', $state);
    }

    public function getStatus()
    {
        return $this->values['status'];
    }

    public function setStatus($status)
    {
        return $this->setData('status', $status);
    }

    public function getStatusLabel()
    {
        return ucfirst($this->values['status']);
    }

    public function canHold()
    {
        return in_array($this->values['state'], [Order::STATE_NEW, Order::STATE_PROCESSING], true);
    }

    public function hold()
    {
        $this->values['hold_before_state'] = $this->values['state'];
        $this->values['hold_before_status'] = $this->values['status'];
        return $this->setState(Order::STATE_HOLDED)->setStatus('holded');
    }

    public function canUnhold()
    {
        return $this->values['state'] === Order::STATE_HOLDED;
    }

    public function unhold()
    {
        $before = $this->values;
        unset($this->values['hold_before_state'], $this->values['hold_before_status']);
        return $this->setState($before['hold_before_state'])->setStatus($before['hold_before_status']);
    }

    public function canCancel()
    {
        return in_array($this->values['state'], [Order::STATE_NEW, Order::STATE_PROCESSING], true)
            && $this->getTotalPaid() <= 0;
    }

    public function cancel()
    {
        return $this->setState(Order::STATE_CANCELED)->setStatus('canceled');
    }

    public function addCommentToStatusHistory($comment, $status = false, $isVisibleOnFront = false)
    {
        if ($status !== false) {
            $this->setStatus($status);
        }
        $this->comments[] = (string)$comment;
        $history = new DataObject([
            'entity_id' => count($this->comments),
            'comment' => (string)$comment,
            'is_visible_on_front' => $isVisibleOnFront,
            'created_at' => '2026-12-24 10:00:0' . count($this->comments),
        ]);
        $this->histories[] = $history;
        return $history;
    }

    public function getTotalDue()
    {
        return $this->values['total_due'] ?? 0.0;
    }

    public function formatPriceTxt($price)
    {
        return '$' . number_format((float)$price, 2);
    }

    public function getCustomerEmail()
    {
        return $this->values['customer_email'] ?? 'jane@example.com';
    }

    public function getCustomerIsGuest()
    {
        return $this->values['customer_is_guest'] ?? 0;
    }

    public function getCustomerName()
    {
        return 'Jane Doe';
    }

    public function getBillingAddress()
    {
        return new DataObject(['firstname' => 'Jane', 'lastname' => 'Guest']);
    }

    public function getPayment()
    {
        return new FakePayment($this->values['payment'] ?? []);
    }

    public function getStore()
    {
        return new DataObject(['store_id' => 1]);
    }

    public function getCreatedAt()
    {
        return $this->values['created_at'] ?? '2026-12-24 10:00:00';
    }

    public function getShippingMethod($asObject = false)
    {
        return new DataObject(['carrier_code' => 'dhl', 'method' => 'express']);
    }

    public function getShippingDescription()
    {
        return 'DHL Express';
    }

    public function getShippingAddress()
    {
        return new DataObject(['country_id' => 'DE']);
    }

    public function getShipmentsCollection()
    {
        return $this->collection($this->shipments);
    }

    public function getInvoiceCollection()
    {
        return $this->collection($this->invoices);
    }

    public function getCreditmemosCollection()
    {
        return $this->collection($this->creditmemos);
    }

    public function getStatusHistories()
    {
        return $this->histories;
    }

    public function getAllItems()
    {
        return $this->items;
    }

    public function canInvoice()
    {
        return $this->values['can_invoice'] ?? true;
    }

    public function canCreditmemo(): bool
    {
        return $this->values['can_creditmemo'] ?? true;
    }

    public function getTotalPaid()
    {
        return $this->values['total_paid'] ?? null;
    }

    public function getTotalRefunded()
    {
        return $this->values['total_refunded'] ?? null;
    }

    public function getBaseTotalPaid()
    {
        return $this->values['base_total_paid'] ?? $this->getTotalPaid();
    }

    public function getBaseTotalRefunded()
    {
        return $this->values['base_total_refunded'] ?? $this->getTotalRefunded();
    }

    public function getBaseToOrderRate()
    {
        return $this->values['base_to_order_rate'] ?? 1.0;
    }

    public function getOrderCurrencyCode()
    {
        return 'EUR';
    }

    private function collection(array $items): object
    {
        return new class ($items) {
            public function __construct(private readonly array $items)
            {
            }

            public function getItems(): array
            {
                return $this->items;
            }
        };
    }
}
