<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Variable;

use Magento\Framework\Phrase;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * What people call a value: "Order total" for trigger.grand_total
 */
class ValueNames
{
    private const COMMON = [
        'sku' => 'SKU',
        'qty' => 'Quantity',
        'qty_ordered' => 'Quantity',
        'entity_id' => 'ID',
        'id' => 'ID',
        'count' => 'Number of results',
        'country_id' => 'Country',
        'telephone' => 'Phone',
        'firstname' => 'First name',
        'lastname' => 'Last name',
        'postcode' => 'Postcode',
        'taxvat' => 'VAT number',
        'vat_id' => 'VAT number',
        'dob' => 'Date of birth',
        'url' => 'Link',
        'created_at' => 'Created',
        'updated_at' => 'Last change',
        'store_id' => 'Store view',
        'website_id' => 'Website',
        'is_paid' => 'Fully paid',
        'can_invoice' => 'Can be invoiced',
        'can_ship' => 'Can be shipped',
        'can_creditmemo' => 'Can be refunded',
        'other_amount' => 'Other amounts',
        'included_tax' => 'Including tax',
    ];

    private const ENDINGS = ['_incl_tax' => '%1 with tax', '_excl_tax' => '%1 without tax'];

    public function __construct(
        private readonly TriggerRegistry $triggerRegistry
    ) {
    }

    /**
     * @param string $path trigger.grand_total, item.sku, steps.find_orders.count
     * @param string $entityType the record of the workflow
     */
    public function get(string $path, string $entityType = ''): string
    {
        $segments = explode('.', $path);
        if ($segments[0] === 'trigger') {
            $name = substr($path, strlen('trigger.'));
            $fields = [
                ...($this->triggerRegistry->getEntity($entityType)['fields'] ?? []),
                ...array_merge(...array_column($this->triggerRegistry->getAll(), 'fields')),
            ];
            foreach ($fields as $field) {
                if ($field['name'] === $name) {
                    return (string) new Phrase((string) $field['label']);
                }
            }
        }
        if ($segments[0] === 'steps' && ($segments[2] ?? '') === 'note') {
            return (string) __('Note about the decision');
        }
        $isFirst = $segments[0] === 'steps' && ($segments[2] ?? '') === 'first';
        $label = self::humanize((string) end($segments));

        return $isFirst ? (string) __('First found: %1', $label) : $label;
    }

    /**
     * A name for a field that nobody has named
     */
    public static function humanize(string $field): string
    {
        if (isset(self::COMMON[$field])) {
            return (string) new Phrase(self::COMMON[$field]);
        }
        foreach (self::ENDINGS as $end => $label) {
            if (str_ends_with($field, $end)) {
                return (string) __($label, self::humanize(substr($field, 0, -strlen($end))));
            }
        }
        return ucfirst(str_replace('_', ' ', $field));
    }
}
