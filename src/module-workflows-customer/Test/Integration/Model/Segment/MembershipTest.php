<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Integration\Model\Segment;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\WorkflowsCustomer\Model\Segment\Membership;
use MageOS\WorkflowsCustomer\Model\Segment\Segment;
use MageOS\WorkflowsCustomer\Model\Segment\SegmentQuery;
use PHPUnit\Framework\TestCase;

class MembershipTest extends TestCase
{
    private const NO_LOCKS = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';

    public function testReadingAllOrdersDoesNotLockThemForTheCheckout(): void
    {
        self::assertSame([self::NO_LOCKS, 'INSERT SELECT', self::NO_LOCKS, 'BEGIN'], $this->statements(0));
    }

    public function testLeavesTheTransactionOfTheCallerAlone(): void
    {
        self::assertSame(['INSERT SELECT', 'BEGIN'], $this->statements(1));
    }

    public function testChangedCurrencyLeavesTheNextTransactionAtRepeatableRead(): void
    {
        $om = Bootstrap::getObjectManager();
        $resource = $om->create(ResourceConnection::class);
        $reader = $resource->getConnection();
        $writer = $om->create(ResourceConnection::class)->getConnection();
        $reader->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $membership = new Membership($resource, $om->get(SegmentQuery::class));
        $segment = new Segment('sg1', 'Spenders', 1, 'EUR', 'all', [
            ['field' => 'spent', 'operator' => 'gte', 'value' => '10'],
        ]);
        try {
            $membership->refresh($segment, [1], new \DateTimeImmutable());
            self::fail('Expected the saved currency to differ from the website currency.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString('website currency has changed', $error->getMessage());
        }

        // Session variables do not reflect a one-shot SET TRANSACTION. Check the actual snapshot.
        $table = $resource->getTableName('core_config_data');
        $path = 'workflows/test/' . bin2hex(random_bytes(8));
        $select = $reader->select()->from($table, ['value'])->where('path = ?', $path);
        $writer->insert($table, ['path' => $path, 'value' => 'before']);
        try {
            $reader->beginTransaction();
            try {
                self::assertSame('before', $reader->fetchOne($select));
                $writer->update($table, ['value' => 'after'], ['path = ?' => $path]);
                self::assertSame('before', $reader->fetchOne($select));
            } finally {
                $reader->rollBack();
            }
        } finally {
            $writer->delete($table, ['path = ?' => $path]);
        }
    }

    /**
     * @return string[]
     */
    private function statements(int $level): array
    {
        $log = [];
        $table = $this->createStub(Table::class);
        $table->method('addColumn')->willReturnSelf();
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order', 'forUpdate'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $db = $this->createStub(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturn($level);
        $db->method('newTable')->willReturn($table);
        $db->method('select')->willReturn($select);
        $db->method('fetchAll')->willReturn([]);
        $db->method('insertFromSelect')->willReturn('INSERT SELECT');
        $db->method('query')->willReturnCallback(static function (string $sql) use (&$log): void {
            $log[] = $sql;
        });
        $db->method('beginTransaction')->willReturnCallback(static function () use (&$log, $db): AdapterInterface {
            $log[] = 'BEGIN';
            return $db;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        $query = $this->createStub(SegmentQuery::class);
        $query->method('select')->willReturn($select);

        (new Membership($resource, $query))->refresh(
            new Segment('sg1', 'Buyers', 1, 'USD', 'all', [['field' => 'orders', 'operator' => 'gte', 'value' => '1']]),
            [1],
            new \DateTimeImmutable('2026-03-08')
        );
        return $log;
    }
}
