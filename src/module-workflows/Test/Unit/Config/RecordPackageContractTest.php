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
 * A trigger about orders is of little use without the package that knows orders:
 * no order data, conditions or steps. So the package of the trigger requires it.
 */
class RecordPackageContractTest extends TestCase
{
    public function testAPackageRequiresTheOneThatKnowsItsRecords(): void
    {
        $known = $used = [];
        foreach (PackageLocator::packageRoots() as $root) {
            if (!is_file($root . '/etc/workflow_triggers.xml')) {
                continue;
            }
            $package = json_decode((string) file_get_contents($root . '/composer.json'), true);
            $config = simplexml_load_file($root . '/etc/workflow_triggers.xml');
            foreach ($config->xpath('//entity') as $entity) {
                $known[(string) $entity['type']][$package['name']] = true;
            }
            foreach ($config->xpath('//trigger[@entity != "none"]') as $trigger) {
                $used[(string) $trigger['entity']][$package['name']] = [$package['name'] => '*'] + $package['require'];
            }
        }
        $this->assertTrue(isset($used['sales_order'], $used['catalog_product']));
        $missing = [];
        foreach ($used as $entity => $packages) {
            foreach ($packages as $name => $required) {
                if (array_intersect_key($known[$entity] ?? [], $required) === []) {
                    $missing[] = $name . ': ' . $entity;
                }
            }
        }
        $this->assertSame([], $missing);
    }
}
