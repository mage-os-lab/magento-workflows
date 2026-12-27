<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Test\Unit\Stub;

use Magento\Framework\App\ResourceConnection;

/**
 * The columns of the company table, with some that another module added
 */
class CompanyTable extends ResourceConnection
{
    public function __construct()
    {
    }

    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION)
    {
        return (string) $modelEntity;
    }

    public function getConnection($resourceName = self::DEFAULT_CONNECTION)
    {
        return new class () {
            /**
             * @return array<string, array<string, mixed>>
             */
            public function describeTable(string $table): array
            {
                $columns = [];
                foreach ([
                    'entity_id' => ['int', null], 'name' => ['varchar', '255', false], 'status' => ['smallint', null],
                    'website_id' => ['smallint', null], 'customer_group_id' => ['int', null],
                    'main_member_id' => ['int', null], 'payment_terms' => ['varchar', '32'],
                    'email' => ['varchar', '255'], 'created_at' => ['timestamp', null],
                    'updated_at' => ['timestamp', null], 'internal_rating' => ['varchar', '16'],
                    'credit_limit' => ['decimal', null, true, ['PRECISION' => '12', 'SCALE' => '4']],
                    'priority' => ['smallint', null, true, ['UNSIGNED' => true]],
                    'balance_days' => ['int', null],
                    'review_on' => ['date', null],
                ] as $name => $column) {
                    $columns[$name] = [
                        'DATA_TYPE' => $column[0],
                        'LENGTH' => $column[1],
                        'NULLABLE' => $column[2] ?? true,
                    ] + ($column[3] ?? []);
                }
                return $columns;
            }
        };
    }
}
