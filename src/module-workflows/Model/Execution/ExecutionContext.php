<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Execution;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;

/**
 * The variable bag an execution carries: trigger snapshot, step outputs,
 * workflow metadata. Serialized into mageos_workflow_execution.context
 * between steps; delays rely on this being the complete resumable state.
 */
class ExecutionContext implements ExecutionContextInterface
{
    /** Position of the current item inside a loop, counted from 0; null outside of one */
    private ?int $iteration = null;

    private ?int $parentIteration = null;
    private mixed $parentItem = null;

    /** @var array<string|int, true> Hidden for just this branch of a test walk. */
    private array $hiddenResults = [];

    private mixed $item = null;

    /** The record the current item stands for, while a step works on it */
    private ?int $itemEntityId = null;

    /** @var int[]|null null uses the saved scope, [] is an explicit choice of all websites */
    private ?array $previewWebsites = null;

    /**
     * @param array<string, mixed> $trigger Pre-hydrated trigger payload snapshot
     * @param array<string, mixed> $steps step_key => action output
     * @param array<string, mixed> $workflow ['id' => .., 'name' => .., 'version' => ..]
     */
    public function __construct(
        private readonly WorkflowExecutionInterface $execution,
        private array $trigger = [],
        private array $steps = [],
        private array $workflow = [],
        private readonly bool $simulation = false
    ) {
    }

    public function getExecution(): WorkflowExecutionInterface
    {
        return $this->execution;
    }

    /**
     * Only the preview may read a draft's website selection. Keep it out of record and template data.
     *
     * @param int[] $websiteIds
     */
    public function setPreviewWebsites(array $websiteIds): void
    {
        if ($this->simulation) {
            $this->previewWebsites = $websiteIds;
        }
    }

    /**
     * @return int[]|null
     */
    public function getPreviewWebsites(): ?array
    {
        return $this->previewWebsites;
    }

    /**
     * The record a step works on: the workflow's own, or inside a loop the item's
     */
    public function getEntityId(): int
    {
        return $this->itemEntityId ?? $this->execution->getEntityId();
    }

    public function getStoreId(): int
    {
        return $this->execution->getStoreId();
    }

    /**
     * True in shadow-mode / dry-run executions: actions must not mutate anything
     */
    public function isSimulation(): bool
    {
        return $this->simulation;
    }

    /**
     * @return array<string, mixed>
     */
    public function getTrigger(): array
    {
        return $this->trigger;
    }

    /**
     * Replace the trigger data once the engine has added the entity's fields
     *
     * @param array<string, mixed> $trigger
     */
    public function setTrigger(array $trigger): void
    {
        $this->trigger = $trigger;
    }

    /**
     * The fields that only the event knows. They stay when the record is loaded again.
     *
     * @param string[] $fields
     */
    public function setEventFields(array $fields): void
    {
        $this->workflow['event_fields'] = $fields;
    }

    /**
     * @return string[]|null null for runs from before anybody noted them
     */
    public function getEventFields(): ?array
    {
        $fields = $this->workflow['event_fields'] ?? null;

        return is_array($fields) ? $fields : null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getSteps(): array
    {
        return $this->hiddenResults === [] ? $this->steps : array_diff_key($this->steps, $this->hiddenResults);
    }

    /**
     * @return array<string, mixed>
     */
    public function getWorkflow(): array
    {
        return $this->workflow;
    }

    /**
     * @param array<string, mixed> $output
     */
    public function setStepOutput(string $stepKey, array $output): void
    {
        $this->steps[$stepKey] = $output;
    }

    /** @param array<string|int, true> $expired */
    public function hideResults(array $expired): void
    {
        $this->hiddenResults = $expired;
    }

    public function enterItem(int $iteration, mixed $item): void
    {
        if ($this->parentIteration !== null) {
            throw new \LogicException('A workflow can only have two loop levels.');
        }
        $this->parentIteration = $this->iteration;
        $this->parentItem = $this->item;
        $this->iteration = $iteration;
        $this->item = $item;
        $this->itemEntityId = null;
    }

    /**
     * @param string[] $loopSteps steps whose output belonged to the item
     */
    public function leaveItem(array $loopSteps): void
    {
        $this->iteration = $this->parentIteration;
        $this->item = $this->parentItem;
        $this->parentIteration = null;
        $this->parentItem = null;
        $this->itemEntityId = null;
        $this->steps = array_diff_key($this->steps, array_flip($loopSteps));
    }

    public function getIteration(): ?int
    {
        return $this->iteration;
    }

    public function getParentIteration(): ?int
    {
        return $this->parentIteration;
    }

    public function getItem(): mixed
    {
        return $this->item;
    }

    public function setItemEntityId(?int $entityId): void
    {
        $this->itemEntityId = $entityId;
    }

    /**
     * Dot-path lookup across the bag: "trigger.grand_total", "steps.fraud.response.score"
     */
    public function resolvePath(string $path): mixed
    {
        $segments = explode('.', $path);
        $root = array_shift($segments);
        $steps = $root === 'steps' ? $this->getSteps() : [];
        // steps.find.first.email: the first record that "Get Customers" found
        if ($root === 'steps' && ($segments[1] ?? '') === 'first'
            && is_array($steps[$segments[0]]['items'] ?? null)
        ) {
            array_splice($segments, 1, 1, ['items', '0']);
        }
        $value = match ($root) {
            'trigger' => $this->trigger,
            'steps' => $steps,
            'workflow' => $this->workflow,
            'item' => $this->item,
            'loop' => $this->iteration === null ? null : ['index' => $this->iteration + 1]
                + ($this->parentIteration === null ? [] : [
                    'parent' => $this->parentItem,
                    'parent_index' => $this->parentIteration + 1,
                ]),
            default => null,
        };
        foreach ($segments as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }
        return $value;
    }

    /**
     * Per-step idempotency key for non-idempotent actions under at-least-once delivery
     */
    public function getDedupeKey(string $stepKey): string
    {
        return $this->execution->getUuid() . ':' . $stepKey
            . ($this->parentIteration === null ? '' : ':' . $this->parentIteration)
            . ($this->iteration === null ? '' : ':' . $this->iteration);
    }

    /**
     * Portion of the bag persisted between steps (execution.context column)
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'trigger' => $this->trigger,
            'steps' => $this->getSteps(),
            'workflow' => $this->workflow,
        ];
    }
}
