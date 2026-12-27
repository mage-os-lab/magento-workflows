<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Execution;

use MageOS\Workflows\Model\Option\OptionSourcePool;
use MageOS\Workflows\Model\Text\ListLayout;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\Workflows\Model\Variable\ReadableValue;
use MageOS\Workflows\Model\Variable\ValueReader;

/**
 * Values of a run as text for people: "Yes", "Processing", "#000000012"
 */
class ValueFormatter
{
    private const LIST_LENGTH = 10;

    /** What a record is called, by its first field that has a value */
    private const NAME_FIELDS = ['increment_id', 'sku', 'name', 'title', 'customer_email', 'email', 'code', 'identifier'];
    private const NUMBER_FIELDS = ['increment_id', 'entity_id', 'id'];

    /**
     * @var array<string, array<string, string>>
     */
    private array $labels = [];

    public function __construct(
        private readonly OptionSourcePool $optionSourcePool,
        private readonly ListLayout $listLayout,
        private readonly ReadableValue $readableValue,
        private readonly ShopFormats $shopFormats
    ) {
    }

    /**
     * What a step returned, the way it shows in texts: "On Hold" for holded
     *
     * @param string $recordType what the run is for, such as "sales_order"
     * @param array<array-key, mixed> $results everything the step returned
     */
    public function formatResult(mixed $value, string $name, string $recordType, array $results, int $storeId): string
    {
        return is_scalar($value) && !is_bool($value)
            ? $this->readableValue->toText($value, $name, $this->shopFormats->get($storeId), $recordType, $results)
            : $this->format($value);
    }

    /**
     * @param array<string, mixed> $field entry of getConfigForm(), empty for results
     */
    public function format(mixed $value, array $field = []): string
    {
        if (is_bool($value) || ($field['type'] ?? '') === 'boolean') {
            return (string) (filter_var($value, FILTER_VALIDATE_BOOLEAN) ? __('Yes') : __('No'));
        }
        if (!is_array($value)) {
            return $this->getOptionLabels((string) $value, $field);
        }
        if ($value === ['parse_error' => true]) {
            return ''; // an answer that is no JSON says nothing here, its text has a line of its own
        }
        if (!array_is_list($value)) {
            return $this->toJson($value);
        }
        $names = array_map($this->getName(...), array_slice($value, 0, self::LIST_LENGTH));

        return $this->addRest(implode("\n", $names), count($value));
    }

    /**
     * User-defined columns carry no shop record semantics. Keep the names and all values in each sample row.
     */
    public function formatDeclared(mixed $value): string
    {
        if (!is_array($value)) {
            return $this->format($value);
        }
        if ($value === []) {
            return '[]';
        }
        $rows = [];
        foreach (array_slice($value, 0, self::LIST_LENGTH) as $row) {
            if (!is_array($row)) {
                $rows[] = $this->format($row);
                continue;
            }
            $fields = [];
            foreach ($row as $name => $item) {
                $fields[] = $name . ' = ' . $this->format($item);
            }
            $rows[] = implode(' · ', $fields);
        }
        return $this->addRest(implode("\n", $rows), count($value));
    }

    /**
     * Records that a step found, with what people want to know about them: "5 × Mug (24-MB01)"
     *
     * @param array<int, mixed> $records
     */
    public function formatRecords(array $records, int $storeId = 0): string
    {
        $reader = new ValueReader($this->readableValue, $this->shopFormats->get($storeId), static fn (): mixed => null, '');

        return $this->addRest(
            $this->listLayout->renderLines(array_slice($records, 0, self::LIST_LENGTH), null, $reader),
            count($records)
        );
    }

    private function addRest(string $lines, int $count): string
    {
        return $count > self::LIST_LENGTH
            ? $lines . "\n" . __('and %1 more', $count - self::LIST_LENGTH)
            : $lines;
    }

    /**
     * A short name for a record or another item of a list
     */
    public function getName(mixed $item): string
    {
        if (!is_array($item)) {
            return is_bool($item) ? $this->format($item) : (string) $item;
        }
        foreach ([...self::NAME_FIELDS, ...self::NUMBER_FIELDS] as $field) {
            if (is_scalar($item[$field] ?? null) && (string) $item[$field] !== '') {
                $name = (in_array($field, self::NUMBER_FIELDS, true) ? '#' : '') . $item[$field];

                return $field === 'sku' && is_string($item['name'] ?? null) ? $name . ', ' . $item['name'] : $name;
            }
        }
        return $this->toJson($item);
    }

    /**
     * @param array<string, mixed> $field
     */
    private function getOptionLabels(string $value, array $field): string
    {
        $labels = $this->getLabels($field);
        if ($labels === [] || isset($labels[$value])) {
            return $labels[$value] ?? $value;
        }
        return implode(', ', array_map(
            static fn (string $single): string => $labels[trim($single)] ?? trim($single),
            explode(',', $value)
        ));
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, string>
     */
    private function getLabels(array $field): array
    {
        if (!empty($field['options'])) {
            return array_map('strval', array_column($field['options'], 'label', 'value'));
        }
        $source = (string) ($field['options_search']['source'] ?? '');
        if ($source === '' || !$this->optionSourcePool->has($source)) {
            return [];
        }
        return $this->labels[$source] ??= array_column(
            $this->optionSourcePool->get($source)->all(),
            'label',
            'value'
        );
    }

    /**
     * @param array<int|string, mixed> $value
     */
    private function toJson(array $value): string
    {
        return $value === [] ? '' : (string) json_encode(
            $value,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }
}
