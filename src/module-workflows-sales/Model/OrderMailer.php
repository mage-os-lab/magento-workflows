<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Email\Sender\CreditmemoSender;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderCommentSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Email\Sender\ShipmentSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Shipment;
use Magento\Store\Model\ScopeInterface;

/**
 * Sends Magento's own order emails, with the templates, sender and copies the
 * shop configured. Workflows already run in the background, so the emails go
 * out right away even if the shop sends its order emails by cron.
 */
class OrderMailer
{
    /**
     * @param OrderSender $orderSender
     * @param OrderCommentSender $commentSender
     * @param InvoiceSender $invoiceSender
     * @param ShipmentSender $shipmentSender
     * @param CreditmemoSender $creditmemoSender
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        private readonly OrderSender $orderSender,
        private readonly OrderCommentSender $commentSender,
        private readonly InvoiceSender $invoiceSender,
        private readonly ShipmentSender $shipmentSender,
        private readonly CreditmemoSender $creditmemoSender,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * Whether the shop sends this kind of email at all
     *
     * @param string $group order, order_comment, invoice, shipment or creditmemo
     * @param int $storeId
     * @return bool
     */
    public function isEnabled(string $group, int $storeId): bool
    {
        return $this->scopeConfig->isSetFlag(
            'sales_email/' . $group . '/enabled',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Send the order confirmation
     *
     * @param Order $order
     * @return bool
     */
    public function sendConfirmation(Order $order): bool
    {
        return (bool)$this->orderSender->send($order, true);
    }

    /**
     * Send a comment about the order
     *
     * @param Order $order
     * @param string $comment
     * @return bool
     */
    public function sendComment(Order $order, string $comment): bool
    {
        return (bool)$this->commentSender->send($order, true, $comment);
    }

    /**
     * Send the email that belongs to an invoice, shipment or credit memo
     *
     * @param Invoice|Shipment|Creditmemo $document
     * @return bool
     */
    public function sendDocument($document): bool
    {
        if ($document instanceof Shipment) {
            return (bool)$this->shipmentSender->send($document, true);
        }
        if ($document instanceof Creditmemo) {
            return (bool)$this->creditmemoSender->send($document, true);
        }

        // For a partial invoice the sender writes the invoice's totals into the
        // order. A later step would save them.
        $order = $document->getOrder();
        $totals = [];
        foreach (['base_subtotal', 'base_tax_amount', 'base_shipping_amount'] as $field) {
            $totals[$field] = $order->getData($field);
        }
        try {
            return (bool)$this->invoiceSender->send($document, true);
        } finally {
            foreach ($totals as $field => $value) {
                $order->setData($field, $value);
            }
        }
    }
}
