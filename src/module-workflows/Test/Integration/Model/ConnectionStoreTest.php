<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\Workflows\Test\Integration\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 */
class ConnectionStoreTest extends TestCase
{
    public function testSetupFollowsChangesWithoutReadingTheListOfAccounts(): void
    {
        $om = Bootstrap::getObjectManager();
        $store = $om->get(ConnectionStore::class);
        $store->save('OtherService', 'other', 'fixture');
        self::assertFalse($store->hasType('chat'));
        $store->save('FirstAccount', 'chat', 'fixture', ['label' => 'First']);
        $store->save('SecondAccount', 'chat', 'fixture', ['label' => 'Second']);

        $profiler = $om->get(ResourceConnection::class)->getConnection()->getProfiler();
        $wasEnabled = $profiler->getEnabled();
        try {
            $profiler->clear()->setEnabled(true);
            self::assertTrue($store->hasType('chat'));
            $queries = $profiler->getQueryProfiles(\Zend_Db_Profiler::SELECT) ?: [];
            self::assertCount(1, $queries);
            $sql = reset($queries)->getQuery();
            self::assertMatchesRegularExpression('/\bLIMIT\s+1\b/i', $sql);
            self::assertDoesNotMatchRegularExpression('/\b(key|details|updated_at|value)\b|\*/i', $sql);
        } finally {
            $profiler->clear()->setEnabled($wasEnabled);
        }

        $store->delete('FirstAccount');
        self::assertTrue($store->hasType('chat'));
        $store->delete('SecondAccount');
        self::assertFalse($store->hasType('chat'));
    }
}
