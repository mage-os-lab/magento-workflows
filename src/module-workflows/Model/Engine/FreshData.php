<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Engine;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\FindRecords;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;
use MageOS\Workflows\Model\Trigger\TriggerPayload;

/**
 * Loads the records a run knows again before it goes on after a wait, an event, a decision
 * or an error. An email with the price from last week would be wrong.
 *
 * Results of steps stay as they are, except for the records that "Get data" found.
 */
class FreshData
{
    private const ITEMS_PER_CACHE_CLEAN = 25;

    public function __construct(
        private readonly TriggerPayload $triggerPayload,
        private readonly ActionPool $actionPool,
        private readonly EntityCacheCleaner $entityCacheCleaner
    ) {
    }

    /**
     * @param string $list what the loop goes through in which the run stopped, or nothing
     * @param int $started so many items of it have their results already, so these keep their places
     * @param string[] $pinnedLists lists used by inner loops must keep the same positions across deliveries
     */
    public function load(
        ExecutionContext $ctx,
        Definition $definition,
        string $entityType,
        ?string $event,
        string $list = '',
        int $started = 0,
        array $pinnedLists = []
    ): void {
        $trigger = $ctx->getTrigger();
        $keepFields = [];
        foreach ($pinnedLists as $path) {
            $keepFields += $this->keepList($trigger, $path);
        }
        $ctx->setTrigger(!empty($trigger['batch'])
            ? $keepFields + $this->refreshDigest($trigger, $entityType, $event, $list === 'trigger.items' ? $started : 0)
            : $keepFields + $this->keepList($trigger, $started > 0 ? $list : '') + $this->triggerPayload->refresh(
                $entityType,
                $ctx->getEntityId(),
                $trigger,
                $event,
                $ctx->getEventFields()
            ));

        foreach ($ctx->getSteps() as $stepKey => $output) {
            $code = $definition->hasStep((string) $stepKey)
                ? (string) ($definition->getStep((string) $stepKey)['action'] ?? '')
                : '';
            $action = $this->actionPool->has($code) ? $this->actionPool->get($code) : null;
            if (!$action instanceof FindRecords || !is_array($output['items'] ?? null) || $output['items'] === []) {
                continue;
            }
            if (in_array('steps.' . $stepKey . '.items', $pinnedLists, true)) {
                continue;
            }
            $keep = $list === 'steps.' . $stepKey . '.items' ? $started : 0;
            $output['items'] = [
                ...array_slice($output['items'], 0, $keep),
                ...$action->refresh(array_slice($output['items'], $keep)),
            ];
            $ctx->setStepOutput((string) $stepKey, $output);
        }
    }

    /**
     * Collecting records takes hours or days
     *
     * @param array<string, mixed> $trigger
     * @return array<string, mixed>
     */
    private function refreshDigest(array $trigger, string $entityType, ?string $event, int $keep): array
    {
        $items = array_slice((array) ($trigger['items'] ?? []), 0, $keep);
        foreach (array_slice((array) ($trigger['items'] ?? []), $keep) as $index => $item) {
            $item = is_array($item) ? $this->triggerPayload->refreshItem($entityType, $item, $event) : $item;
            if ($item === null) {
                $trigger['count'] = max(0, (int) ($trigger['count'] ?? 0) - 1);
            } else {
                $items[] = $item;
            }
            if (($index + 1) % self::ITEMS_PER_CACHE_CLEAN === 0) {
                $this->entityCacheCleaner->clean();
            }
        }
        return ['items' => $items] + $trigger;
    }

    /**
     * The items of an order have no places of their own
     *
     * @param array<string, mixed> $trigger
     * @return array<string, mixed>
     */
    private function keepList(array $trigger, string $list): array
    {
        [$root, $field] = explode('.', $list, 3) + ['', ''];

        return $root === 'trigger' ? array_intersect_key($trigger, [$field => true]) : [];
    }
}
