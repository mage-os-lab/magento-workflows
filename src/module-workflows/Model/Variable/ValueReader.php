<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Variable;

use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Text\ShopFormat;

/**
 * Reads out the values of one run, for texts that people read
 */
class ValueReader
{
    /**
     * @param \Closure(string): mixed $lookup plain value of a path of the run
     * @param string $entityType the record of the workflow
     */
    public function __construct(
        private readonly ReadableValue $readableValue,
        private readonly ShopFormat $shopFormat,
        private readonly \Closure $lookup,
        private readonly string $entityType
    ) {
    }

    /**
     * @param string $path trigger.grand_total, or product.price inside of {% for product in … %}
     * @param mixed $record the entry of the list the value is from, null for a value of the run
     */
    public function read(string $path, mixed $value, mixed $record = null): string
    {
        [$field, $recordType, $record, $parent] = $this->locate($path, $record);

        return $this->readableValue->toText(
            $value,
            $field,
            $this->shopFormat,
            $recordType,
            $record,
            $parent,
            $this->getCurrency($field, $record)
        );
    }

    /**
     * @return string one of the kinds of ReadableValue
     */
    public function getKind(string $path, mixed $value, mixed $record = null): string
    {
        [$field, $recordType, $record, $parent] = $this->locate($path, $record);

        return $this->readableValue->getKind($value, $field, $recordType, $record, $parent);
    }

    /**
     * @param mixed $record see read()
     * @return string|null null when the record names none, then it's the currency of the shop
     */
    public function getCurrencyOf(string $path, mixed $record = null): ?string
    {
        [$field, , $record] = $this->locate($path, $record);

        return $this->readableValue->getCurrency($field, $record) ?? $this->getCurrency($field, $record);
    }

    /**
     * @return array<int, array{value: string, label: string}> what the value can be, nothing when it can be anything
     */
    public function getOptions(string $path, mixed $value, mixed $record = null): array
    {
        $kind = $this->getKind($path, $value, $record);
        [$field, $recordType, , $parent] = $this->locate($path, $record);

        return $this->readableValue->getOptions($kind, $field, $recordType, $parent);
    }

    /**
     * @return array{0: string, 1: string, 2: array<array-key, mixed>, 3: string} field, record type, record and the
     *     part of the record the field is in
     */
    private function locate(string $path, mixed $record): array
    {
        $segments = explode('.', $path);
        $field = (string) array_pop($segments);
        $isEntry = $record !== null || $segments === ['item'];
        $record ??= $segments === [] ? null : ($this->lookup)(implode('.', $segments));
        $record = is_array($record) ? $record : [];

        return [
            $field,
            $this->getRecordType($record, $isEntry ? [] : $segments),
            $record,
            !$isEntry && count($segments) > 1 ? (string) end($segments) : '',
        ];
    }

    /**
     * @param array<array-key, mixed> $record an entry of a list
     */
    public function getLabel(string $field, array $record): string
    {
        return $this->readableValue->getLabel($field, $this->getRecordType($record, []));
    }

    /**
     * Whether a column of such values is easier to compare when they end below each other
     *
     * @param array<array-key, mixed> $record
     */
    public function isAmount(string $field, mixed $value, array $record): bool
    {
        return in_array($this->getKind($field, $value, $record), [ReadableValue::NUMBER, ReadableValue::MONEY], true);
    }

    /**
     * @param array<array-key, mixed> $record
     * @param string[] $path of the record, nothing for an entry of a list
     */
    private function getRecordType(array $record, array $path): string
    {
        if (is_string($record[LoopItems::RECORD_TYPE] ?? null)) {
            return $record[LoopItems::RECORD_TYPE];
        }
        if ($path === []) {
            // The entries of a digest are records of the workflow's own kind
            return empty(($this->lookup)('trigger.batch')) ? '' : $this->entityType;
        }
        // The document of an event, such as trigger.invoice. Everything else is about the record of the
        // workflow, also what a step says: "Hold Order" returns the new status.
        return match ($path[0] === 'trigger' ? $path[1] ?? '' : '') {
            'invoice', 'shipment' => 'sales_' . $path[1],
            'member' => 'company_member',
            default => $this->entityType,
        };
    }

    /**
     * The lines of an order don't say which currency it has
     *
     * @param array<array-key, mixed> $record
     */
    private function getCurrency(string $field, array $record): ?string
    {
        if (isset($record[LoopItems::RECORD_TYPE])) {
            return null;
        }
        $candidates = str_starts_with($field, 'base_')
            ? ['base_currency_code']
            : ['order_currency_code', 'quote_currency_code', 'store_currency_code', 'currency'];
        foreach ($candidates as $candidate) {
            $currency = ($this->lookup)('trigger.' . $candidate);
            if (is_string($currency) && $currency !== '') {
                return $currency;
            }
        }
        return null;
    }
}
