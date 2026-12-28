<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Service;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use MageOS\AsyncEvents\Api\AsyncEventPublisherInterface;
use MageOS\Workflows\Model\Engine\WorkflowChain;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;
use MageOS\Workflows\Model\Trigger\TriggerSettings;
use Psr\Log\LoggerInterface;

/**
 * Publishes the events this package detects itself (sales.order.status_changed,
 * customer.group_changed, ...) to the async-events queue.
 *
 * The data goes with the message as it is, because the record behind the event
 * doesn't know things like the old and new status. QueuedEventPlugin delivers it.
 */
class EventPublisher
{
    public const KEY_DATA = '_workflow_event_data';
    public const KEY_CHAIN = '_workflow_chain';
    public const KEY_ROOT = '_workflow_root';
    public const KEY_SUPPRESSED = '_workflow_suppressed';

    private const SUBSCRIBER_TABLE = 'async_event_subscriber';
    // Keep the workflow's primary key usable even for an import with thousands of subscriptions.
    // Only a start of the form workflow:<id> has its own settings. A wait on the same ID does not.
    private const WORKFLOW_JOIN = "w.workflow_id = CASE WHEN s.recipient_url REGEXP '^workflow:[1-9][0-9]{0,9}$'"
        . " THEN CAST(SUBSTRING_INDEX(s.recipient_url, ':', -1) AS UNSIGNED) END";
    private const REPEAT_SECONDS = 60;
    private const MAX_REMEMBERED = 1000;

    /**
     * @var array<string, array{0: string, 1: int}> event and record => hash of the data, time
     */
    private array $sent = [];

    public function __construct(
        private readonly AsyncEventPublisherInterface $asyncEventPublisher,
        private readonly ResourceConnection $resourceConnection,
        private readonly AfterCommit $afterCommit,
        private readonly WorkflowChain $workflowChain,
        private readonly LoggerInterface $logger,
        private readonly WorkflowSuppression $suppression,
        private readonly TriggerSettings $triggerSettings
    ) {
    }

    /**
     * Whether anything listens to the event. Ask before preparing expensive data.
     *
     * During an import that keeps workflows silent, that's only a digest that
     * wants such events, or somebody else's subscription.
     */
    public function isUsed(string $eventName): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(['s' => $this->resourceConnection->getTableName(self::SUBSCRIBER_TABLE)], ['subscription_id'])
            ->where('s.event_name = ?', $eventName)
            ->where('s.status = ?', 1)
            ->limit(1);
        if ($this->suppression->isSuppressed()) {
            $select->joinLeft(
                ['w' => $this->resourceConnection->getTableName('mageos_workflow')],
                self::WORKFLOW_JOIN,
                []
            )->where(
                "s.recipient_url NOT LIKE 'workflow:%'"
                . " OR REPLACE(w.aggregation, ' ', '') LIKE '%\"aggregate_suppressed_events\":true%'"
            );
        }

        return (bool) $connection->fetchOne($select);
    }

    /**
     * The numbers for which somebody wants the event, see TriggerSettings: after 3 hours for one workflow,
     * after 24 for another. The event is published once for each, with the number in its data.
     *
     * @return int[]
     */
    public function getWantedNumbers(string $eventName): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->distinct()
            ->from(['s' => $this->resourceConnection->getTableName(self::SUBSCRIBER_TABLE)], [])
            ->joinLeft(
                ['w' => $this->resourceConnection->getTableName('mageos_workflow')],
                self::WORKFLOW_JOIN,
                // Many different workflows have the same age. Don't sort and transfer their entire graphs.
                [new Expression(
                    "CASE WHEN JSON_VALID(w.definition) THEN JSON_EXTRACT(w.definition, '$.trigger_config') END"
                )]
            )
            ->where('s.event_name = ?', $eventName)
            ->where('s.status = ?', 1);

        // Steps that wait for the event and subscriptions of others get the one of the shop
        $numbers = array_map(fn (?string $config): int => $this->triggerSettings->getValue(
            $eventName,
            (array) json_decode((string) $config, true)
        ), $connection->fetchCol($select));

        return array_values(array_unique(array_filter($numbers)));
    }

    /**
     * @param array<string, mixed> $data
     */
    public function publish(string $eventName, array $data): void
    {
        $this->publishAll($eventName, [$data]);
    }

    /**
     * The same event for many records
     *
     * @param array<int, array<string, mixed>> $records data of each event
     */
    public function publishAll(string $eventName, array $records): void
    {
        $this->send($eventName, $records, function (array $data) use ($eventName): ?array {
            if ($this->isRepeated($eventName, $data)) {
                return null;
            }
            // The ID keeps two equal changes apart, the dispatcher drops repeats
            return [self::KEY_DATA => $data + ['event_id' => bin2hex(random_bytes(8))]];
        });
    }

    /**
     * Events of mageos-common-async-events that it doesn't notice itself. Async
     * Events loads the record, as it does for its own ones.
     *
     * @param array<int, array<string, mixed>> $arguments of the event's service method, per record
     */
    public function publishUpstream(string $eventName, array $arguments): void
    {
        $this->send($eventName, $arguments, static fn (array $data): array => $data);
    }

    /**
     * @param array<int, array<string, mixed>> $records
     * @param callable $getMessage returns the message for a record, or null to leave it out
     */
    private function send(string $eventName, array $records, callable $getMessage): void
    {
        if ($records === [] || !$this->isUsed($eventName)) {
            return;
        }
        $context = [self::KEY_CHAIN => $this->workflowChain->get()];
        if ($this->workflowChain->getRoot() !== null) {
            $context[self::KEY_ROOT] = $this->workflowChain->getRoot();
        }
        if ($this->suppression->isSuppressed()) {
            $context[self::KEY_SUPPRESSED] = true;
        }
        $this->afterCommit->run(function () use ($eventName, $records, $getMessage, $context): void {
            foreach ($records as $data) {
                $message = $getMessage($data);
                if ($message !== null) {
                    $this->asyncEventPublisher->publish($eventName, $message + $context, 0);
                }
            }
        });
    }

    /**
     * A record that is saved twice in one request still looks changed the
     * second time. Only the last event counts: a price that goes up, down and
     * up again changed three times.
     *
     * @param array<string, mixed> $data
     */
    private function isRepeated(string $eventName, array $data): bool
    {
        $record = $eventName . ':' . ($data['entity_id'] ?? 0);
        $hash = hash('md5', (string) json_encode($data, JSON_PARTIAL_OUTPUT_ON_ERROR));
        [$lastHash, $lastTime] = $this->sent[$record] ?? ['', 0];
        // Newest last, so a long import only forgets old ones
        unset($this->sent[$record]);
        $this->sent[$record] = [$hash, time()];
        if (count($this->sent) > self::MAX_REMEMBERED) {
            $this->sent = array_slice($this->sent, -intdiv(self::MAX_REMEMBERED, 2), null, true);
        }
        return $lastHash === $hash && $lastTime > time() - self::REPEAT_SECONDS;
    }

    /**
     * For observers and plugins: prepares the data only if anything listens,
     * and logs a failure instead of breaking the save.
     *
     * @param callable $getData returns the data, or null for nothing to publish
     */
    public function publishSafely(string $eventName, callable $getData): void
    {
        try {
            $data = $this->isUsed($eventName) ? $getData() : null;
            if ($data !== null) {
                $this->publish($eventName, $data);
            }
        } catch (\Throwable $exception) {
            $this->logger->error(
                sprintf('Failed to publish %s: %s', $eventName, $exception->getMessage()),
                ['exception' => $exception]
            );
        }
    }
}
