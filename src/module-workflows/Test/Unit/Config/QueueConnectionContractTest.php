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
 * Publisher, topology and consumer must agree on the queue connection. If one
 * of them names "db" and the others leave it to env.php, a shop on RabbitMQ
 * writes messages to MySQL and waits for them on RabbitMQ.
 */
class QueueConnectionContractTest extends TestCase
{
    public function testNoQueueFileNamesAConnection(): void
    {
        $etc = PackageLocator::packageRoots()['MageOS_Workflows'] . '/etc';
        $nodes = [
            'queue_publisher.xml' => ['//publisher/connection', 'name'],
            'queue_topology.xml' => ['//exchange', 'connection'],
            'queue_consumer.xml' => ['//consumer', 'connection'],
        ];
        foreach ($nodes as $file => [$path, $attribute]) {
            $found = simplexml_load_file($etc . '/' . $file)->xpath($path);
            $this->assertTrue($found !== [], "$file declares no $path");
            foreach ($found as $node) {
                $this->assertNull($node[$attribute], "$file must leave the connection to env.php");
            }
        }
    }
}
