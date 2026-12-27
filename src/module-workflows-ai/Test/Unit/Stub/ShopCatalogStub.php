<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Test\Unit\Stub;

use MageOS\WorkflowsAi\Model\Draft\ShopCatalog;

/**
 * A small shop: orders, a few steps, schedules
 */
class ShopCatalogStub extends ShopCatalog
{
    public function __construct(private readonly bool $hasApprovals = false)
    {
    }

    public function getActions(): array
    {
        $text = static fn (string $name, array $more = []): array
            => $more + ['name' => $name, 'label' => ucfirst($name), 'type' => 'text'];

        return [
            'order.hold' => ['label' => 'Hold Order', 'form' => [], 'output' => []],
            'product.delete' => ['label' => 'Delete Product', 'output' => [], 'form' => [
                $text('confirm', ['type' => 'boolean', 'label' => 'Yes, delete the product']),
            ]],
            'notify.email' => ['label' => 'Send Email', 'output' => [], 'form' => [
                $text('to', ['format' => 'emails']), $text('subject'), $text('body'),
                $text('format', ['options' => [['value' => 'text', 'label' => 'Text'], ['value' => 'html', 'label' => 'HTML']]]),
            ]],
            'notify.webhook' => ['label' => 'Send HTTP Request', 'output' => [], 'form' => [
                $text('url'), $text('body'), $text('headers', ['secrets' => true]), $text('auth_secret', ['type' => 'secret']),
            ]],
            'customer.set_group' => ['label' => 'Change Customer Group', 'output' => [], 'form' => [
                $text('group', ['options_search' => ['source' => 'customer_group']]),
            ]],
            'data.find_orders' => ['label' => 'Get Orders', 'output' => ['items' => '', 'count' => ''], 'form' => [
                $text('limit', ['type' => 'number']),
            ]],
        ];
    }

    public function getTriggers(): array
    {
        return [
            ['event' => 'order.created', 'record' => 'sales_order', 'label' => 'Order Created', 'description' => ''],
        ];
    }

    public function hasSchedules(): bool
    {
        return true;
    }

    public function hasApprovals(): bool
    {
        return $this->hasApprovals;
    }

    public function triggerSummary(array $workflow): ?string
    {
        return null;
    }

    public function getTriggerForm(string $event): array
    {
        return $event === 'order.created' ? [['name' => 'days', 'label' => 'Days']] : [];
    }

    public function getRecordTypes(): array
    {
        return ['sales_order' => 'Order', 'none' => 'None'];
    }

    public function describe(): string
    {
        return 'CATALOG';
    }
}
