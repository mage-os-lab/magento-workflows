<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Rule\Hydrator;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Model\Rule\AggregateProviderInterface;

/**
 * What can still be done with an order, as Magento itself decides it: can_invoice,
 * can_ship, can_creditmemo. Also is_paid, is_virtual and the number of invoices
 * and shipments.
 *
 * hours_in_current_status counts from the first comment with this status after
 * another one, or from the start of the order. updated_at would be wrong, every comment changes
 * it.
 *
 * Without a value a field only matches "is not".
 */
class OrderLifecycleAggregateProvider implements AggregateProviderInterface
{
    /**
     * Attribute code => [label, workflow input type]. Labels are raw strings
     * ( __()-wrapped by the consuming condition root).
     */
    private const ATTRIBUTE_METADATA = [
        'is_paid' => ['label' => 'Fully Paid', 'input_type' => 'boolean'],
        'can_invoice' => ['label' => 'Can Be Invoiced', 'input_type' => 'boolean'],
        'can_ship' => ['label' => 'Can Be Shipped', 'input_type' => 'boolean'],
        'can_creditmemo' => ['label' => 'Can Be Refunded', 'input_type' => 'boolean'],
        'is_virtual' => ['label' => 'Is Virtual Order', 'input_type' => 'boolean'],
        'invoice_count' => ['label' => 'Invoice Count', 'input_type' => 'numeric'],
        'shipment_count' => ['label' => 'Shipment Count', 'input_type' => 'numeric'],
        'hours_in_current_status' => ['label' => 'Hours In Current Status', 'input_type' => 'numeric'],
    ];

    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository
    ) {
    }

    /**
     * @return array<string, array{label: string, input_type: string}>
     */
    public function getAttributeMetadata(): array
    {
        return self::ATTRIBUTE_METADATA;
    }

    /**
     * @return array{}|array{is_paid: int, can_invoice: int, can_ship: int, can_creditmemo: int,
     *               is_virtual: int, invoice_count: int, shipment_count: int,
     *               hours_in_current_status?: float}
     */
    public function getAggregates(int $orderId): array
    {
        try {
            $order = $this->orderRepository->get($orderId);
        } catch (NoSuchEntityException | LocalizedException) {
            return [];
        }
        if (!$order instanceof Order) {
            return [];
        }

        $aggregates = [
            'is_paid' => (int)((float)$order->getBaseTotalDue() < 0.0001),
            'can_invoice' => (int)$order->canInvoice(),
            'can_ship' => (int)$order->canShip(),
            'can_creditmemo' => (int)$order->canCreditmemo(),
            'is_virtual' => (int)(bool)$order->getIsVirtual(),
            'invoice_count' => (int)$order->getInvoiceCollection()->getSize(),
            'shipment_count' => (int)$order->getShipmentsCollection()->getSize(),
        ];

        $hours = $this->hoursInCurrentStatus($order);
        if ($hours !== null) {
            $aggregates['hours_in_current_status'] = $hours;
        }

        return $aggregates;
    }

    /**
     * Count from the first row in the latest run of the current status after
     * a different status. With no recorded transition, use the order's creation
     * time when available. A first comment alone cannot date a status change.
     */
    private function hoursInCurrentStatus(Order $order): ?float
    {
        $currentStatus = trim((string)$order->getStatus());

        $referenceTs = null;
        if ($currentStatus !== '') {
            $entered = [];
            foreach ($order->getStatusHistories() ?: [] as $history) {
                $status = trim((string)$history->getStatus());
                $ts = $this->parseUtcTimestamp($history->getCreatedAt());
                if ($status !== '' && $ts !== null) {
                    $entered[] = [$ts, $status === $currentStatus];
                }
            }
            // Newest first, at the same time the current status first
            rsort($entered);
            // A comment repeats the status. Only a different status gives evidence of a transition.
            $hasPreviousStatus = false;
            foreach ($entered as [$ts, $isCurrent]) {
                if (!$isCurrent) {
                    $hasPreviousStatus = true;
                    break;
                }
                $referenceTs = $ts;
            }
            if (!$hasPreviousStatus && $referenceTs !== null) {
                $referenceTs = $this->parseUtcTimestamp($order->getCreatedAt()) ?? $referenceTs;
            }
        }

        if ($referenceTs === null) {
            // No history row records entry into the current status: fall back to
            // when the order was created (documented in the class docblock).
            $referenceTs = $this->parseUtcTimestamp($order->getCreatedAt());
        }

        if ($referenceTs === null) {
            return null;
        }

        $elapsedSeconds = max(0, $this->currentTimestamp() - $referenceTs);
        return round($elapsedSeconds / 3600, 2);
    }

    /**
     * Parse a Magento datetime string (UTC, 'Y-m-d H:i:s') to a Unix timestamp,
     * or null when absent/unparseable.
     */
    private function parseUtcTimestamp(mixed $value): ?int
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $ts = strtotime(trim($value) . ' UTC');
        return $ts === false ? null : $ts;
    }

    /**
     * "Now" as a Unix timestamp. Isolated behind a method so tests can pin the
     * clock and assert an exact elapsed-hours value.
     */
    protected function currentTimestamp(): int
    {
        return time();
    }
}
