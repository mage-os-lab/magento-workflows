<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Execution;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use MageOS\Workflows\Model\Lifecycle\Author;

/**
 * What happened to a run besides its steps: every attempt that failed, and who continued
 * or cancelled it. The steps themselves only know their last state.
 */
class RunHistory
{
    public const FAILED = 'failed';
    public const CONTINUED = 'continued';
    public const CANCELLED = 'cancelled';

    private const TABLE = 'mageos_workflow_execution_event';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param int[] $executionIds
     * @param string|null $author as returned by Author::getName()
     * @param string|null $message the error, or why a run was cancelled, without secrets
     */
    public function add(
        array $executionIds,
        string $type,
        ?string $author = null,
        ?string $stepKey = null,
        ?string $message = null
    ): void {
        if ($executionIds === []) {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->resourceConnection->getConnection()->insertMultiple(
            $this->resourceConnection->getTableName(self::TABLE),
            array_map(static fn (int $executionId): array => [
                'execution_id' => $executionId,
                'type' => $type,
                'step_key' => $stepKey,
                'message' => $message,
                'author' => $author,
                'created_at' => $now,
            ], array_values($executionIds))
        );
    }

    /**
     * Oldest first. The error of a failed attempt can name a customer or an order: show it
     * only to people who may see the record, see RunAccess.
     *
     * @param int[] $executionIds
     * @return array<int, array<int, array{type: string, step_key: ?string, message: ?string, author: ?string,
     *     at: string}>> by run, "at" in UTC as stored
     */
    public function get(array $executionIds): array
    {
        if ($executionIds === []) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(['event' => $this->resourceConnection->getTableName(self::TABLE)])
                ->joinLeft(
                    ['user' => $this->resourceConnection->getTableName('admin_user')],
                    'user.username = event.author',
                    ['full_name' => new Expression('TRIM(CONCAT_WS(\' \', user.firstname, user.lastname))')]
                )
                ->where('event.execution_id IN (?)', $executionIds, \Zend_Db::INT_TYPE)
                ->order('event.event_id')
        );
        $history = [];
        foreach ($rows as $row) {
            $history[(int) $row['execution_id']][] = [
                'type' => (string) $row['type'],
                'step_key' => $row['step_key'],
                'message' => $row['message'],
                'author' => $row['full_name'] ?: Author::getLabel($row['author']),
                'at' => (string) $row['created_at'],
            ];
        }
        return $history;
    }

    /**
     * The attempts of the steps that failed, the last one included, and who continued the run after them.
     *
     * @return array<string, array<int, array{at: string, error: string, continued_by: ?string,
     *     continued_at: ?string}>> by step, oldest first, times in UTC as stored
     */
    public function getAttempts(int $executionId): array
    {
        $attempts = [];
        foreach ($this->get([$executionId])[$executionId] ?? [] as $event) {
            $stepKey = (string) $event['step_key'];
            if ($event['type'] === self::FAILED) {
                $attempts[$stepKey][] = [
                    'at' => $event['at'],
                    'error' => (string) $event['message'],
                    'continued_by' => null,
                    'continued_at' => null,
                ];
            } elseif ($event['type'] === self::CONTINUED && isset($attempts[$stepKey])) {
                $last = array_key_last($attempts[$stepKey]);
                $attempts[$stepKey][$last]['continued_by'] = $event['author'];
                $attempts[$stepKey][$last]['continued_at'] = $event['at'];
            }
        }
        return $attempts;
    }
}
