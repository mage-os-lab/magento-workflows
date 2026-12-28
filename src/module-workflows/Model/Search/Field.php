<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Search;

use MageOS\Workflows\Model\Rule\NameList;
use MageOS\Workflows\Model\Rule\Operators;

/**
 * One field of a record that conditions, the sort order or later steps can use
 */
class Field
{
    public const TEXT = 'text';
    public const NUMBER = 'number';
    /** A moment, stored in UTC */
    public const DATE = 'date';
    /** A day as the merchant typed it, without a time zone */
    public const DAY = 'day';
    public const SELECT = 'select';
    public const BOOLEAN = 'boolean';
    /** Several IDs in one column: "1,5,8" */
    public const LIST = 'list';
    /** Several names in another table, such as tags */
    public const NAMES = 'names';

    /**
     * @param string $column "main.status", an alias of RecordSource::getJoins(), or an SQL expression
     * @param (\Closure(): array<int|string, mixed>)|null $options the choices, asked for only when the editor needs them
     * @param array{of: string, table: string, id: string}|null $related the column is in another table with many rows per record
     * @param \Closure|null $sql see names()
     * @param string|null $searchColumn see comparedBy()
     */
    private function __construct(
        public readonly string $label,
        public readonly string $type,
        public readonly string $column,
        private readonly ?\Closure $options = null,
        public readonly ?array $related = null,
        public readonly bool $isInResult = true,
        public readonly bool $isAddedLater = false,
        public readonly bool $isInSearch = true,
        public readonly ?\Closure $sql = null,
        private readonly ?string $searchColumn = null
    ) {
    }

    public static function text(string $label, string $column): self
    {
        return new self($label, self::TEXT, $column);
    }

    public static function number(string $label, string $column): self
    {
        return new self($label, self::NUMBER, $column);
    }

    public static function date(string $label, string $column): self
    {
        return new self($label, self::DATE, $column);
    }

    public static function day(string $label, string $column): self
    {
        return new self($label, self::DAY, $column);
    }

    public static function boolean(string $label, string $column): self
    {
        return new self($label, self::BOOLEAN, $column);
    }

    public static function select(string $label, string $column, \Closure $options): self
    {
        return new self($label, self::SELECT, $column, $options);
    }

    public static function list(string $label, string $column, \Closure $options): self
    {
        return new self($label, self::LIST, $column, $options);
    }

    /**
     * A field with many values per record, such as the categories of a product
     *
     * @param string $of column of the record the other table points to
     * @param string $table where the values are
     * @param string $id column of that table that points to the record
     * @param string $value column of that table with the value
     * @param \Closure|null $options null for free text
     */
    public static function related(
        string $label,
        string $of,
        string $table,
        string $id,
        string $value,
        ?\Closure $options = null
    ): self {
        return new self(
            $label,
            $options === null ? self::TEXT : self::SELECT,
            $value,
            $options,
            ['of' => $of, 'table' => $table, 'id' => $id],
            false
        );
    }

    /**
     * Names such as tags, compared like NameList does
     *
     * @param \Closure(string, string[], \Closure, \Closure): string $sql the condition for an operator of
     *     NameList and names in lower case, with the functions quote and table from ConditionSql
     */
    public static function names(string $label, \Closure $sql): self
    {
        return new self($label, self::NAMES, '', null, null, false, false, true, $sql);
    }

    /**
     * For conditions only, for example because the value is long
     */
    public function onlySearch(): self
    {
        return $this->with(isInResult: false, isAddedLater: false, isInSearch: true);
    }

    /**
     * RecordSource::complete() adds the value, so finding the records needs no join for it
     */
    public function addedLater(): self
    {
        return $this->with(isInResult: true, isAddedLater: true, isInSearch: $this->isInSearch);
    }

    /**
     * For the next steps only, such as the name behind a code
     */
    public function onlyResult(): self
    {
        return $this->with(isInResult: true, isAddedLater: $this->isAddedLater, isInSearch: false);
    }

    public function labeled(string $label): self
    {
        return $this->with($this->isInResult, $this->isAddedLater, $this->isInSearch, $label);
    }

    /**
     * For a value counted per record. That's fine for the records found, but to compare all of them it's
     * faster to count once for all in a join.
     */
    public function comparedBy(string $column): self
    {
        return new self(
            $this->label,
            $this->type,
            $this->column,
            $this->options,
            $this->related,
            $this->isInResult,
            $this->isAddedLater,
            $this->isInSearch,
            $this->sql,
            $column
        );
    }

    /**
     * The field as conditions and the sort order use it
     */
    public function forSearch(): self
    {
        return $this->searchColumn === null ? $this : new self(
            $this->label,
            $this->type,
            $this->searchColumn,
            $this->options,
            $this->related,
            $this->isInResult,
            $this->isAddedLater,
            $this->isInSearch,
            $this->sql
        );
    }

    private function with(bool $isInResult, bool $isAddedLater, bool $isInSearch, ?string $label = null): self
    {
        return new self(
            $label ?? $this->label,
            $this->type,
            $this->column,
            $this->options,
            $this->related,
            $isInResult,
            $isAddedLater,
            $isInSearch,
            $this->sql,
            $this->searchColumn
        );
    }

    public function isSortable(): bool
    {
        return $this->isInSearch
            && $this->related === null
            && in_array($this->type, [self::TEXT, self::NUMBER, self::DATE, self::DAY], true);
    }

    /**
     * @return array<int, array{value: mixed, label: mixed}>
     */
    public function getOptions(): array
    {
        return $this->options !== null ? ($this->options)() : [];
    }

    /**
     * The comparisons that make sense for this field
     *
     * @return string[]
     */
    public function getOperators(): array
    {
        $operators = Operators::getByInputType();
        return match ($this->type) {
            self::TEXT => $operators['string'],
            self::NUMBER => $operators['numeric'],
            self::DATE, self::DAY => $operators['date'],
            self::BOOLEAN => $operators['boolean'],
            self::NAMES => array_keys(NameList::getOperators()),
            default => $operators['select'],
        };
    }
}
