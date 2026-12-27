<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Search;

use Magento\Framework\DB\Select;

/**
 * A kind of record that "Get data" steps can look up: where it is stored and
 * which fields it has. Everything a workflow can see is listed in getFields(),
 * so leave out what must not end up in an email or a run: passwords, tokens,
 * IP addresses.
 *
 * To add one, extend this class and register an action of the type
 * MageOS\Workflows\Model\Action\FindRecords with it as "source" (di.xml).
 *
 * @api
 */
abstract class RecordSource
{
    /**
     * What the records are called: "Orders"
     */
    abstract public function getLabel(): string;

    /**
     * One sentence that helps to choose between "Get Stock" and "Get Products"
     */
    public function getDescription(): string
    {
        return (string) __('Looks them up in your shop, so that the next steps can use them.');
    }

    /**
     * The entity type actions know this record by, e.g. "sales_order"
     */
    abstract public function getRecordType(): string;

    abstract public function getTable(): string;

    /**
     * @return array<string, Field> code => field. The table is called "main".
     */
    abstract public function getFields(): array;

    /**
     * The permission a user needs in the admin to see these records
     */
    abstract public function getAclResource(): string;

    public function getIdColumn(): string
    {
        return 'entity_id';
    }

    /**
     * Tables with one row per record. Only those a search needs are joined. A
     * condition can use the aliases before it.
     *
     * @return array<string, array{0: string|Select, 1: string}> alias => [table, condition]
     */
    public function getJoins(): array
    {
        return [];
    }

    /**
     * Name of the database connection ("sales" and "checkout" can be separate)
     */
    public function getConnectionName(): string
    {
        return 'default';
    }

    /**
     * Rows of the table that aren't real records, as an SQL condition to leave them out
     */
    public function getFilter(): ?string
    {
        return null;
    }

    /**
     * The field with the store views or websites of a record. A workflow for
     * some websites only finds their records.
     *
     * @return array{website?: string, store?: string, all?: bool} "all" when 0 means all of them
     */
    public function getScopeFields(): array
    {
        return [];
    }

    /**
     * Adds values that are not columns of the table
     *
     * @param array<int, array<string, mixed>> $records by ID
     * @return array<int, array<string, mixed>>
     */
    public function complete(array $records): array
    {
        return $records;
    }

    /**
     * Whether the shop has this kind of record at all
     */
    public function isAvailable(): bool
    {
        return true;
    }
}
