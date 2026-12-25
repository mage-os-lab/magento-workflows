<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;

/**
 * Orders with one field of each kind
 */
class StubRecordSource extends RecordSource
{
    public function getLabel(): string
    {
        return 'Orders';
    }

    public function getRecordType(): string
    {
        return 'sales_order';
    }

    public function getTable(): string
    {
        return 'sales_order';
    }

    public function getAclResource(): string
    {
        return 'Magento_Sales::actions_view';
    }

    public function getFields(): array
    {
        return [
            'email' => Field::text('Customer Email', 'main.customer_email'),
            'total' => Field::number('Grand Total', 'main.grand_total'),
            'created' => Field::date('Created At', 'main.created_at'),
            'birthday' => Field::day('Date of Birth', 'main.dob'),
            'status' => Field::select('Status', 'main.status', static fn (): array => ['new' => 'New']),
            'guest' => Field::boolean('Guest', 'main.is_guest'),
            'rules' => Field::list('Rules', 'main.rule_ids', static fn (): array => []),
            'sku' => Field::related('SKU', 'main.entity_id', 'sales_order_item', 'order_id', 'sku'),
            'note' => Field::text('Note', 'main.note')->onlySearch(),
            'status_label' => Field::text('Status', 'main.status_label')->onlyResult(),
            'tags' => Field::names('Tags', static fn (string $operator, array $names, \Closure $quote, \Closure $table)
                => $operator . ' ' . implode(' ', array_map($quote, $names)) . ' ' . $table('tag'))->addedLater(),
        ];
    }
}
