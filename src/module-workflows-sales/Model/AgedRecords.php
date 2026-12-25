<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use Psr\Log\LoggerInterface;

/**
 * Publishes an event once for every record that reaches an age: a cart nobody touched for 3 hours, an
 * invoice open for 14 days. Each workflow can ask for another age, see TriggerSettings.
 *
 * Every run only looks at what got that old since the last one, so it stays fast however many records there
 * are. It also means that a workflow which is switched on doesn't start for all the old ones.
 */
class AgedRecords
{
    private const BATCH_SIZE = 500;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly EventPublisher $eventPublisher,
        private readonly FlagManager $flagManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param string $event
     * @param int $unit seconds of an hour or a day
     * @param string $table remembers what was published: the ID of the record as first column, and the age
     * @param string $idField first column of that table
     * @param callable(string, string): Select $select records between two times, with "entity_id"
     * @param callable(array<string, mixed>, int): array<string, mixed> $getData of the event, from a row and the age
     */
    public function publish(
        string $event,
        int $unit,
        string $table,
        string $idField,
        callable $select,
        callable $getData
    ): void {
        $now = time();
        $lastLook = (array) $this->flagManager->getFlagData($this->getFlagCode($event));
        $looked = [];
        foreach ($this->eventPublisher->getWantedNumbers($event) as $age) {
            // Asked for the first time: from now on
            $since = (int) ($lastLook[$age] ?? $now);
            $looked[$age] = $now;
            if ($since >= $now) {
                continue;
            }
            try {
                $records = $select(
                    gmdate('Y-m-d H:i:s', $since - $age * $unit),
                    gmdate('Y-m-d H:i:s', $now - $age * $unit)
                );
                $this->publishNew($event, $records, $table, $idField, $age, $getData);
            } catch (\Throwable $e) {
                // The next run looks again
                $looked[$age] = $since;
                $this->logger->error(
                    sprintf('%s could not be published: %s', $event, $e->getMessage()),
                    ['exception' => $e]
                );
            }
        }
        if ($looked !== [] || $lastLook !== []) {
            $this->flagManager->saveFlag($this->getFlagCode($event), $looked);
        }
    }

    public static function getFlagCode(string $event): string
    {
        return 'mageos_workflows_' . str_replace('.', '_', $event);
    }

    private function publishNew(
        string $event,
        Select $records,
        string $table,
        string $idField,
        int $age,
        callable $getData
    ): void {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName($table);
        $records
            ->joinLeft(['published' => $table], "published.$idField = main.entity_id AND published.age = $age", [])
            ->where("published.$idField IS NULL")
            ->limit(self::BATCH_SIZE);
        do {
            $rows = $connection->fetchAll($records);
            if ($rows === []) {
                return;
            }
            // The events go out with the commit, so none is published twice
            $connection->beginTransaction();
            try {
                $connection->insertMultiple($table, array_map(
                    static fn (array $row): array => [$idField => $row['entity_id'], 'age' => $age],
                    $rows
                ));
                $this->eventPublisher->publishAll(
                    $event,
                    array_map(static fn (array $row): array => $getData($row, $age), $rows)
                );
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollBack();
                throw $e;
            }
        } while (count($rows) === self::BATCH_SIZE);
    }
}
