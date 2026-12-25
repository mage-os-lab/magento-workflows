<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Config;

use MageOS\Workflows\Test\Unit\PackageLocator;
use PHPUnit\Framework\TestCase;

/**
 * Older MariaDB versions give a required timestamp without a default one of
 * their own. setup:db:status then asks for setup:upgrade forever.
 */
class TimestampDefaultContractTest extends TestCase
{
    public function testEveryRequiredTimestampHasADefault(): void
    {
        $columns = 0;
        foreach (PackageLocator::packageRoots() as $module => $root) {
            if (!is_file($root . '/etc/db_schema.xml')) {
                continue;
            }
            foreach (simplexml_load_file($root . '/etc/db_schema.xml')->xpath('//column') as $column) {
                $type = (string) $column->attributes('http://www.w3.org/2001/XMLSchema-instance')['type'];
                if ($type === 'timestamp' && (string) $column['nullable'] !== 'true') {
                    $columns++;
                    $this->assertTrue(isset($column['default']), "$module: {$column['name']}");
                }
            }
        }
        $this->assertTrue($columns > 0);
    }
}
