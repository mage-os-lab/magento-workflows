<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Search;

use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\LineItemSourceInterface;
use MageOS\Workflows\Model\Search\RecordSource;
use MageOS\Workflows\Model\Search\SearchException;

class OrderSource extends RecordSource implements LineItemSourceInterface
{
    /** Across all selected orders. Never put a partial line list into a run. */
    private const MAX_LINES = 1000;

    private bool $includeLines = false;

    /** Products of one order in a text */
    private const PRODUCTS_SHOWN = 20;

    public function __construct(
        private readonly SalesOptions $options,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Orders');
    }

    public function getDescription(): string
    {
        return (string) __(
            'Finds orders by payment, shipment, status, date, customer or total. '
            . 'Gives you number, customer and total of each.'
        );
    }

    public function getRecordType(): string
    {
        return HydrationProviderInterface::TYPE_ORDER;
    }

    public function getTable(): string
    {
        return 'sales_order';
    }

    public function getConnectionName(): string
    {
        return 'sales';
    }

    public function getAclResource(): string
    {
        return 'Magento_Sales::actions_view';
    }

    public function getScopeFields(): array
    {
        return ['store' => 'store_id'];
    }

    public function getFields(): array
    {
        $countries = $this->options->getCountries(...);
        $shipments = $this->resourceConnection->getTableName('sales_shipment', $this->getConnectionName());
        return [
            'entity_id' => Field::number((string) __('Order ID'), 'main.entity_id'),
            'increment_id' => Field::text((string) __('Order Number'), 'main.increment_id'),
            'status' => Field::select((string) __('Order Status'), 'main.status', $this->options->getStatuses(...)),
            'state' => Field::select((string) __('Order State'), 'main.state', $this->options->getStates(...)),
            'created_at' => Field::date((string) __('Order Date'), 'main.created_at'),
            'updated_at' => Field::date((string) __('Last Change'), 'main.updated_at'),
            'grand_total' => Field::number((string) __('Order Total'), 'main.grand_total'),
            'base_grand_total' => Field::number((string) __('Order Total (Base Currency)'), 'main.base_grand_total'),
            'subtotal' => Field::number((string) __('Subtotal'), 'main.subtotal'),
            'discount_amount' => Field::number((string) __('Discount'), 'main.discount_amount'),
            'shipping_amount' => Field::number((string) __('Shipping Cost'), 'main.shipping_amount'),
            'tax_amount' => Field::number((string) __('Tax Amount'), 'main.tax_amount'),
            'total_paid' => Field::number((string) __('Amount Paid'), 'main.total_paid'),
            'total_due' => Field::number((string) __('Amount Due'), 'main.total_due'),
            'total_refunded' => Field::number((string) __('Total Refunded'), 'main.total_refunded'),
            'is_paid' => Field::boolean(
                (string) __('Fully Paid'),
                '(COALESCE(main.base_total_due, main.base_grand_total - COALESCE(main.base_total_paid, 0)) < 0.0001)'
            ),
            // A partial shipment can leave an order in processing. Check the first shipment
            // only when requested, without joining more rows into the list or count.
            'awaiting_first_shipment' => Field::boolean(
                (string) __('Awaiting First Shipment'),
                "(COALESCE(main.is_virtual, 0) = 0 AND main.state NOT IN ('canceled', 'complete', 'closed')"
                . " AND NOT EXISTS (SELECT 1 FROM $shipments AS sent WHERE sent.order_id = main.entity_id))"
            )->onlySearch(),
            'order_currency_code' => Field::select(
                (string) __('Currency'),
                'main.order_currency_code',
                $this->options->getCurrencies(...)
            ),
            'products' => Field::text((string) __('Ordered Products'), '')->addedLater()->onlyResult(),
            'total_qty_ordered' => Field::number((string) __('Number of Items'), 'main.total_qty_ordered'),
            'weight' => Field::number((string) __('Weight'), 'main.weight'),
            'sku' => Field::related(
                (string) __('SKU of a Product in the Order'),
                'main.entity_id',
                'sales_order_item',
                'order_id',
                'sku'
            ),
            'customer_id' => Field::number((string) __('Customer ID'), 'main.customer_id'),
            'customer_email' => Field::text((string) __('Customer Email'), 'main.customer_email'),
            'customer_firstname' => Field::text((string) __('Customer First Name'), 'main.customer_firstname'),
            'customer_lastname' => Field::text((string) __('Customer Last Name'), 'main.customer_lastname'),
            'customer_group_id' => Field::select(
                (string) __('Customer Group'),
                // Magento 2.4.5 stores no group for guests who order over the API
                'COALESCE(main.customer_group_id, 0)',
                $this->options->getCustomerGroups(...)
            ),
            'customer_is_guest' => Field::boolean((string) __('Is Guest Order'), 'main.customer_is_guest'),
            'store_id' => Field::select((string) __('Store View'), 'main.store_id', $this->options->getStores(...)),
            'coupon_code' => Field::text((string) __('Coupon Code'), 'main.coupon_code'),
            'applied_rule_ids' => Field::list(
                (string) __('Applied Cart Price Rules'),
                'main.applied_rule_ids',
                $this->options->getCartPriceRules(...)
            ),
            'payment_method' => Field::select(
                (string) __('Payment Method'),
                'payment.method',
                $this->options->getPaymentMethods(...)
            ),
            'shipping_method' => Field::select(
                (string) __('Shipping Method'),
                'main.shipping_method',
                $this->options->getShippingMethods(...)
            ),
            'billing_country' => Field::select((string) __('Billing Country'), 'billing.country_id', $countries),
            'billing_region' => Field::text((string) __('Billing State or Province'), 'billing.region'),
            'billing_postcode' => Field::text((string) __('Billing Postcode'), 'billing.postcode'),
            'billing_city' => Field::text((string) __('Billing City'), 'billing.city'),
            'shipping_country' => Field::select((string) __('Shipping Country'), 'shipping.country_id', $countries),
            'shipping_region' => Field::text((string) __('Shipping State or Province'), 'shipping.region'),
            'shipping_postcode' => Field::text((string) __('Shipping Postcode'), 'shipping.postcode'),
            'shipping_city' => Field::text((string) __('Shipping City'), 'shipping.city'),
        ];
    }

    public function getJoins(): array
    {
        return [
            'payment' => ['sales_order_payment', 'payment.parent_id = main.entity_id'],
            'billing' => ['sales_order_address', 'billing.entity_id = main.billing_address_id'],
            'shipping' => ['sales_order_address', 'shipping.entity_id = main.shipping_address_id'],
        ];
    }

    public function withLineItems(): RecordSource
    {
        $source = clone $this;
        $source->includeLines = true;
        return $source;
    }

    public function getLineItemFields(): array
    {
        return [
            'item_id' => (string) __('Order Item ID'),
            'order_id' => (string) __('Order ID'),
            'product_id' => (string) __('Product ID'),
            'sku' => (string) __('SKU'),
            'name' => (string) __('Product Name'),
            'qty_ordered' => (string) __('Quantity Ordered'),
            'price' => (string) __('Unit Price'),
            'row_total' => (string) __('Row Total'),
        ];
    }

    /**
     * What was ordered, as a text: "2 × Joust Duffle Bag, 1 × Strive Shoulder Pack"
     */
    public function complete(array $records): array
    {
        if ($records === []) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection($this->getConnectionName());
        $select = $connection->select()
            ->from(
                $this->resourceConnection->getTableName('sales_order_item', $this->getConnectionName()),
                $this->includeLines ? array_keys($this->getLineItemFields()) : ['order_id', 'name', 'qty_ordered']
            )
            ->where('order_id IN (?)', array_keys($records))
            ->where('parent_item_id IS NULL')
            ->order('item_id');
        if ($this->includeLines) {
            $select->limit(self::MAX_LINES + 1);
            foreach (array_keys($records) as $orderId) {
                $records[$orderId]['lines'] = [];
            }
        }
        $rows = $connection->fetchAll($select);
        if ($this->includeLines && count($rows) > self::MAX_LINES) {
            throw new SearchException((string) __(
                'More than %1 order lines matched. Reduce the number of orders or narrow the conditions.',
                self::MAX_LINES
            ));
        }
        $products = array_fill_keys(array_keys($records), []);
        foreach ($rows as $row) {
            if ($this->includeLines) {
                $records[$row['order_id']]['lines'][] = $row;
            }
            $products[$row['order_id']][] = (float) $row['qty_ordered'] . ' × ' . $row['name'];
        }
        foreach ($products as $orderId => $names) {
            $more = count($names) - self::PRODUCTS_SHOWN;
            $records[$orderId]['products'] = implode(', ', array_slice($names, 0, self::PRODUCTS_SHOWN))
                . ($more > 0 ? ' ' . __('and %1 more', $more) : '');
        }
        return $records;
    }
}
