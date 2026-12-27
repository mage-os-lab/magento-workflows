<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Stub;

use Magento\Framework\App\ResourceConnection;

/**
 * Knows how long the columns of the customer tables are
 */
class FakeColumns extends ResourceConnection
{
    private const LENGTHS = [
        'customer_entity' => ['taxvat' => ['LENGTH' => '50'], 'firstname' => ['LENGTH' => '255']],
        'customer_entity_varchar' => ['value' => ['LENGTH' => '255']],
        'customer_entity_text' => ['value' => ['LENGTH' => null]],
    ];

    public function __construct()
    {
    }

    public function getConnection($resourceName = self::DEFAULT_CONNECTION)
    {
        return $this;
    }

    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION)
    {
        return $modelEntity;
    }

    public function describeTable(string $table): array
    {
        return self::LENGTHS[$table];
    }
}
