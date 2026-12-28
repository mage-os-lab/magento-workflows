<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model;

use Magento\Sales\Model\Order;

/**
 * Order fields a workflow may change: texts nothing is calculated from. The
 * list is in di.xml, so a module that adds a column to the order (a delivery
 * date, for example) can add it here.
 */
class OrderFields
{
    /**
     * @param array<string, string> $fields column in sales_order => label
     */
    public function __construct(
        private readonly array $fields = []
    ) {
    }

    /**
     * Choices for the field select
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function getOptions(): array
    {
        $options = [];
        foreach ($this->fields as $code => $label) {
            $options[] = ['value' => $code, 'label' => (string)__($label)];
        }
        return $options;
    }

    /**
     * Name of the field, or null when workflows must not change it
     *
     * @param string $code
     * @return string|null
     */
    public function getLabel(string $code): ?string
    {
        return isset($this->fields[$code]) ? (string)__($this->fields[$code]) : null;
    }

    /**
     * How many characters fit, or null when there is no limit
     *
     * @param Order $order
     * @param string $code
     * @return int|null
     */
    public function getMaxLength(Order $order, string $code): ?int
    {
        $resource = $order->getResource();
        $columns = $resource->getConnection()->describeTable($resource->getMainTable());

        return (int)($columns[$code]['LENGTH'] ?? 0) ?: null;
    }
}
