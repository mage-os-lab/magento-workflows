<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Execution;

use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface as Run;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\WaitResults;
use MageOS\Workflows\Model\Lifecycle\WorkflowFields;
use MageOS\Workflows\Model\ResourceModel\Workflow as WorkflowResource;
use MageOS\Workflows\Model\ResourceModel\WorkflowRevision;

/**
 * The workflow row is the first lock in both publication and resumption.
 * The queue consumer saves the snapshot, version, cursor and completed delay
 * in that same transaction, before it executes any new action.
 */
class PublishedDelay
{
    public function __construct(
        private readonly WorkflowResource $resource,
        private readonly WorkflowRepositoryInterface $workflows,
        private readonly WorkflowRevision $revisions,
        private readonly WorkflowFields $fields,
        private readonly RunControl $runs
    ) {
    }

    /**
     * @return bool false when the run ended instead of continuing
     */
    public function prepare(Run $run, Definition $original, string $key): bool
    {
        $id = $run->getWorkflowId();
        $this->resource->lock($id);
        if (!$this->runs->lockClaimedDelay($id, (int) $run->getExecutionId())) {
            return false;
        }
        try {
            $workflow = $this->workflows->getById($id);
        } catch (NoSuchEntityException) {
            return $this->cancel($run, (string) __('The workflow was deleted.'));
        }
        if (!in_array($workflow->getStatus(), [WorkflowInterface::STATUS_ENABLED, WorkflowInterface::STATUS_SHADOW], true)) {
            return $this->cancel($run, (string) __('The workflow was turned off.'));
        }
        $context = json_decode((string) $run->getContext(), true);
        if (!is_array($context) || !is_array($context['workflow'] ?? null)) {
            return $this->cancel($run, (string) __('The saved run could not be read.'));
        }
        if (is_array($context['steps'] ?? null)) {
            foreach (array_keys($context['steps']) as $source) {
                if ($original->hasStep((string) $source) && WaitResults::expires($original->getStep((string) $source))) {
                    unset($context['steps'][$source]);
                }
            }
        }
        if ($workflow->getVersion() === $run->getWorkflowVersion()) {
            $this->saveContext($run, $context);
            return true;
        }

        $revision = $this->revisions->getRevisions($id, $run->getWorkflowVersion(), 1)[0] ?? [];
        $before = json_decode((string) ($revision['settings'] ?? ''), true);
        try {
            $published = Definition::fromJson($workflow->getDefinition());
            $after = $this->fields->read($workflow) + ['aggregation' => $workflow->getAggregation()];
            $safe = is_array($before) && ($revision['definition'] ?? null) === $run->getDefinitionSnapshot()
                && WorkflowFields::sameBeforeDelay($before, $original, $after, $published, $key);
        } catch (\InvalidArgumentException) {
            $safe = false;
        }
        if (!$safe) {
            return $this->cancel($run, (string) __(
                'The published workflow no longer matches this wait or the steps that led to it.'
            ));
        }

        $context['workflow']['name'] = $workflow->getName();
        $context['workflow']['version'] = $workflow->getVersion();
        $this->saveContext($run, $context);
        $run->setWorkflowVersion($workflow->getVersion());
        $run->setDefinitionSnapshot($workflow->getDefinition());
        $run->setCurrentStep($published->getStepEdges($key)['next']);
        return true;
    }

    /** @param array<string, mixed> $context */
    private function saveContext(Run $run, array $context): void
    {
        foreach (['steps', 'trigger'] as $map) {
            if (($context[$map] ?? null) === []) {
                $context[$map] = new \stdClass();
            }
        }
        $run->setContext(json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function cancel(Run $run, string $reason): bool
    {
        $this->runs->cancelMany([(int) $run->getExecutionId()], $reason);
        return false;
    }
}
