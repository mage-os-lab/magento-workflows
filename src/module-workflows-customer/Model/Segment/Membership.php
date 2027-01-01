<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Segment;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\DB\Sql\Expression;

/**
 * Compute a segment once for all interested workflows. Only the changing rows
 * need writes in the permanent tables. The temporary table is connection-local.
 */
class Membership
{
    public const WATCH = 'mageos_workflow_segment_watch';
    public const MEMBER = 'mageos_workflow_segment_member';
    private const MATCHES = 'mageos_workflow_segment_scan';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly SegmentQuery $query
    ) {
    }

    /**
     * @param int[] $watchIds Subscriptions due for a check, from before this scan started.
     */
    public function refresh(Segment $segment, array $watchIds, \DateTimeImmutable $at): void
    {
        if (!$watchIds) {
            return;
        }
        $db = $this->resource->getConnection();
        $matches = $this->resource->getTableName(self::MATCHES);
        $table = $db->newTable($matches)->addColumn('customer_id', Table::TYPE_INTEGER, null, [
            'primary' => true, 'unsigned' => true, 'nullable' => false,
        ], 'Matching Customer ID');
        $db->createTemporaryTable($table);
        try {
            $insert = $db->insertFromSelect($this->query->select($segment, null, $at), $matches, ['customer_id']);
            $this->withoutReadLocks();
            $db->query($insert);
            $this->record($segment, $watchIds, $at);
        } finally {
            $db->dropTemporaryTable($matches);
        }
    }

    /**
     * INSERT ... SELECT locks every row it reads by default. New orders and customer saves would wait
     * until the whole shop is scanned. Applies to the next transaction only, like in Magento's indexer.
     */
    private function withoutReadLocks(): void
    {
        $db = $this->resource->getConnection();
        if ($db->getTransactionLevel() === 0) {
            $db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
    }

    /**
     * Recheck the subscriptions under lock. An admin might have changed the
     * trigger or switched a workflow off while the segment was being computed.
     *
     * @param int[] $watchIds
     */
    private function record(Segment $segment, array $watchIds, \DateTimeImmutable $at): void
    {
        $db = $this->resource->getConnection();
        $watch = $this->resource->getTableName(self::WATCH);
        $this->withoutReadLocks();
        $db->beginTransaction();
        try {
            $active = $db->fetchAll($db->select()->from($watch, ['watch_id', 'event', 'checked_at'])
                ->where('segment_code = ?', $segment->code)
                ->where('watch_id IN (?)', array_map('intval', $watchIds))->order('watch_id')->forUpdate(true));
            foreach ($active as $row) {
                $id = (int) $row['watch_id'];
                $joined = $row['event'] === SegmentStart::JOINED;
                $first = $row['checked_at'] === null;
                if (!$first) {
                    $this->departures($id, $joined);
                }
                $this->arrivals($id, $joined && !$first);
            }
            if ($active) {
                $db->update($watch, [
                    'checked_at' => $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                ], ['watch_id IN (?)' => array_column($active, 'watch_id')]);
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    /**
     * For a join trigger, forget departed accounts so they can join again.
     * For a leave trigger, keep them until delivery. If they return before the
     * event has been delivered, they are no longer eligible.
     */
    private function departures(int $watchId, bool $joined): void
    {
        $db = $this->resource->getConnection();
        $member = $db->quoteIdentifier($this->resource->getTableName(self::MEMBER));
        $matches = $db->quoteIdentifier($this->resource->getTableName(self::MATCHES));
        $tables = "$member AS m LEFT JOIN $matches AS s ON s.customer_id = m.customer_id";
        $sql = $joined
            ? "DELETE m FROM $tables WHERE m.watch_id = ? AND s.customer_id IS NULL"
            : "UPDATE $tables SET m.pending = (s.customer_id IS NULL)"
                . ' WHERE m.watch_id = ? AND m.pending <> (s.customer_id IS NULL)';
        $db->query($sql, [$watchId]);
    }

    private function arrivals(int $watchId, bool $notify): void
    {
        $db = $this->resource->getConnection();
        $member = $this->resource->getTableName(self::MEMBER);
        $new = $db->select()->from(['s' => $this->resource->getTableName(self::MATCHES)], [
            'watch_id' => new Expression((string) $watchId),
            'customer_id',
            'pending' => new Expression($notify ? '1' : '0'),
        ])->joinInner(
            ['c' => $this->resource->getTableName('customer_entity')],
            'c.entity_id = s.customer_id',
            []
        )->joinLeft(
            ['m' => $member],
            $db->quoteInto('m.watch_id = ? AND m.customer_id = s.customer_id', $watchId),
            []
        )->where('m.member_id IS NULL');
        $db->query($db->insertFromSelect($new, $member, ['watch_id', 'customer_id', 'pending']));
    }
}
