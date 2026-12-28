<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Aggregation;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use Psr\Log\LoggerInterface;

/**
 * Adds the record of an event to the open batch of the workflow instead of
 * starting a run. The conditions are checked with the data of the event only,
 * which ProfileCheck makes sure of when the workflow is saved: this runs for
 * every single event of an import.
 *
 * With a schedule, the window follows from the time, so all events end up in the
 * same batch. With an interval, the first event opens it.
 */
class BatchAccumulator
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly BatchStoreInterface $store,
        private readonly MembershipEvaluatorInterface $membershipEvaluator,
        private readonly ItemProjector $itemProjector,
        private readonly WindowKeyCalculator $windowKeyCalculator,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param array<string, mixed> $payload the pre-hydrated event snapshot
     * @return bool true when the event was accumulated (a member)
     */
    public function accumulate(WorkflowInterface $workflow, AggregationConfig $config, array $payload): bool
    {
        $workflowId = (int) $workflow->getWorkflowId();
        $entityId = $this->extractEntityId($payload);
        if ($entityId <= 0) {
            return false;
        }

        if (!$this->membershipEvaluator->matches($workflow, $payload)) {
            return false;
        }

        $fields = $this->itemProjector->fieldsFor($config->getProjection(), $workflow->getConditionsSerialized());
        $item = $this->itemProjector->project($payload, $fields);
        $item['entity_id'] = $entityId;
        $snapshot = (string) json_encode($item, JSON_UNESCAPED_SLASHES);

        $time = time();
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                $batch = $this->resolveBatch($workflowId, $config, $time);
            } catch (\InvalidArgumentException $e) {
                $this->logger->error(sprintf(
                    'Workflow batch accumulation skipped: bad window policy for workflow %d: %s',
                    $workflowId,
                    $e->getMessage()
                ));
                return false;
            }
            if ($this->store->upsertItem($batch['batch_id'], $entityId, $snapshot)) {
                return true;
            }
            // It is being sent right now, so the event belongs to the next one
            $time = max($time + 1, (int) strtotime($batch['flush_due_at'] . ' UTC'));
        }
        throw new \RuntimeException(sprintf('Workflow %d has no open batch for record %d', $workflowId, $entityId));
    }

    /**
     * @return array{batch_id: int, flush_due_at: string}
     */
    private function resolveBatch(int $workflowId, AggregationConfig $config, int $time): array
    {
        if ($config->getWindowType() === AggregationConfig::WINDOW_INTERVAL) {
            $open = $this->store->findOpenBatch($workflowId);
            if ($open !== null) {
                return ['batch_id' => (int) $open['batch_id'], 'flush_due_at' => (string) $open['flush_due_at']];
            }
        }
        $window = $this->windowKeyCalculator->resolve($config, $time);

        return [
            'batch_id' => $this->store->openBatch($workflowId, $window['window_key'], $window['flush_due_at'], 0),
            'flush_due_at' => $window['flush_due_at'],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function extractEntityId(array $payload): int
    {
        return (int) ($payload['entity_id'] ?? $payload['id'] ?? 0);
    }
}
