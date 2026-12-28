<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Search;

use MageOS\WorkflowsCustomer\Model\Option\CustomerGroupOptionSource;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Search\EavFields;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;
use Magento\Customer\Api\CustomerMetadataInterface;
use Magento\Customer\Model\Config\Share;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Store\Model\System\Store as StoreOptions;
use MageOS\Workflows\Model\Option\DirectoryOptions;

class CustomerSource extends RecordSource
{
    private const TYPE = CustomerMetadataInterface::ENTITY_TYPE_CUSTOMER;

    public function __construct(
        private readonly EavFields $eavFields,
        private readonly EavConfig $eavConfig,
        private readonly CustomerGroupOptionSource $groupOptions,
        private readonly StoreOptions $storeOptions,
        private readonly DirectoryOptions $directory,
        private readonly Share $share,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Customers');
    }

    public function getDescription(): string
    {
        return (string) __('Finds customers, for example by group or last order. Gives you name and email of each.');
    }

    public function getRecordType(): string
    {
        return HydrationProviderInterface::TYPE_CUSTOMER;
    }

    public function getTable(): string
    {
        return 'customer_entity';
    }

    public function getAclResource(): string
    {
        return 'Magento_Customer::manage';
    }

    /**
     * Accounts that all websites share belong to every website
     */
    public function getScopeFields(): array
    {
        return $this->share->isWebsiteScope() ? ['website' => 'website_id'] : [];
    }

    public function getFields(): array
    {
        $orders = 'FROM ' . $this->resourceConnection->getTableName('sales_order')
            . " AS orders WHERE orders.customer_id = main.entity_id AND orders.state <> 'canceled'";
        return [
            'entity_id' => Field::number((string) __('Customer ID'), 'main.entity_id'),
            'email' => Field::text((string) __('Email'), 'main.email'),
            'firstname' => Field::text((string) __('First Name'), 'main.firstname'),
            'lastname' => Field::text((string) __('Last Name'), 'main.lastname'),
            'group_id' => Field::select(
                (string) __('Customer Group'),
                'main.group_id',
                fn (): array => $this->groupOptions->all()
            ),
            'website_id' => Field::select(
                (string) __('Website'),
                'main.website_id',
                fn (): array => $this->storeOptions->getWebsiteValuesForForm()
            ),
            'store_id' => Field::select(
                (string) __('Created In Store'),
                'main.store_id',
                fn (): array => $this->storeOptions->getStoreValuesForForm()
            ),
            'created_at' => Field::date((string) __('Customer Since'), 'main.created_at'),
            'updated_at' => Field::date((string) __('Last Change'), 'main.updated_at'),
            'dob' => Field::day((string) __('Date of Birth'), 'main.dob'),
            'gender' => Field::select(
                (string) __('Gender'),
                'main.gender',
                fn (): array => $this->eavConfig->getAttribute(self::TYPE, 'gender')->getSource()
                    ->getAllOptions(false) // @phpstan-ignore arguments.count (only some sources know it)
            ),
            'taxvat' => Field::text((string) __('Tax/VAT Number'), 'main.taxvat'),
            'company' => Field::text((string) __('Company'), 'billing.company'),
            'country_id' => Field::select(
                (string) __('Country'),
                'billing.country_id',
                $this->directory->getCountries(...)
            ),
            'city' => Field::text((string) __('City'), 'billing.city'),
            'postcode' => Field::text((string) __('Postcode'), 'billing.postcode'),
            'orders_count' => Field::number((string) __('Number of Orders'), "(SELECT COUNT(*) $orders)")
                ->comparedBy('COALESCE(order_totals.orders_count, 0)'),
            'lifetime_sales' => Field::number(
                (string) __('Total Spent'),
                "(SELECT COALESCE(SUM(orders.base_grand_total), 0) $orders)"
            )->comparedBy('COALESCE(order_totals.lifetime_sales, 0)'),
            'last_order_at' => Field::date((string) __('Last Order'), "(SELECT MAX(orders.created_at) $orders)")
                ->comparedBy('order_totals.last_order_at'),
        ] + $this->eavFields->getFields(self::TYPE);
    }

    public function getJoins(): array
    {
        $orderTotals = $this->resourceConnection->getConnection()->select()
            ->from($this->resourceConnection->getTableName('sales_order'), [
                'customer_id',
                'orders_count' => new Expression('COUNT(*)'),
                'lifetime_sales' => new Expression('SUM(base_grand_total)'),
                'last_order_at' => new Expression('MAX(created_at)'),
            ])
            ->where("state <> 'canceled'")
            ->where('customer_id IS NOT NULL')
            ->group('customer_id');

        return [
            'billing' => ['customer_address_entity', 'billing.entity_id = main.default_billing'],
            'order_totals' => [$orderTotals, 'order_totals.customer_id = main.entity_id'],
        ] + $this->eavFields->getJoins(self::TYPE, false);
    }

    public function complete(array $records): array
    {
        return $this->eavFields->complete(self::TYPE, $records, $this->getFields(), false);
    }
}
