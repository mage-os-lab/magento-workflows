<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Search;

use Magento\Sales\Model\Order\Invoice;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;

class InvoiceSource extends RecordSource
{
    public function __construct(
        private readonly SalesOptions $options
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Invoices');
    }

    public function getDescription(): string
    {
        return (string) __('Finds invoices, for example those that are still open.');
    }

    public function getRecordType(): string
    {
        return 'sales_invoice';
    }

    public function getTable(): string
    {
        return 'sales_invoice';
    }

    public function getConnectionName(): string
    {
        return 'sales';
    }

    public function getAclResource(): string
    {
        return 'Magento_Sales::sales_invoice';
    }

    public function getScopeFields(): array
    {
        return ['store' => 'store_id'];
    }

    public function getFields(): array
    {
        return [
            'increment_id' => Field::text((string) __('Invoice Number'), 'main.increment_id'),
            'state' => Field::select((string) __('Invoice Status'), 'main.state', static fn (): array => [
                Invoice::STATE_OPEN => __('Pending'),
                Invoice::STATE_PAID => __('Paid'),
                Invoice::STATE_CANCELED => __('Canceled'),
            ]),
            'created_at' => Field::date((string) __('Invoice Date'), 'main.created_at'),
            'updated_at' => Field::date((string) __('Last Change'), 'main.updated_at'),
            'grand_total' => Field::number((string) __('Invoice Total'), 'main.grand_total'),
            'base_grand_total' => Field::number((string) __('Invoice Total (Base Currency)'), 'main.base_grand_total'),
            'subtotal' => Field::number((string) __('Subtotal'), 'main.subtotal'),
            'tax_amount' => Field::number((string) __('Tax Amount'), 'main.tax_amount'),
            'shipping_amount' => Field::number((string) __('Shipping Cost'), 'main.shipping_amount'),
            'discount_amount' => Field::number((string) __('Discount'), 'main.discount_amount'),
            'order_currency_code' => Field::select(
                (string) __('Currency'),
                'main.order_currency_code',
                $this->options->getCurrencies(...)
            ),
            'total_qty' => Field::number((string) __('Number of Items'), 'main.total_qty'),
            'store_id' => Field::select((string) __('Store View'), 'main.store_id', $this->options->getStores(...)),
            'order_id' => Field::number((string) __('Order ID'), 'main.order_id'),
            'order_increment_id' => Field::text((string) __('Order Number'), 'orders.increment_id'),
            'order_status' => Field::select(
                (string) __('Order Status'),
                'orders.status',
                $this->options->getStatuses(...)
            ),
            'customer_id' => Field::number((string) __('Customer ID'), 'orders.customer_id'),
            'customer_email' => Field::text((string) __('Customer Email'), 'orders.customer_email'),
        ];
    }

    public function getJoins(): array
    {
        return ['orders' => ['sales_order', 'orders.entity_id = main.order_id']];
    }
}
