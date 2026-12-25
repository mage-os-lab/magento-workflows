<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Execution;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterfaceFactory;
use MageOS\Workflows\Api\Data\WorkflowInterface;

/**
 * A run that is about to start, with the steps the workflow has right now. Saving
 * it is up to the caller.
 */
class ExecutionBuilder
{
    public function __construct(
        private readonly WorkflowExecutionInterfaceFactory $executionFactory
    ) {
    }

    /**
     * @param array<string, mixed> $trigger what the run knows about its record
     * @param int[] $chain the workflows that led to this run
     * @param string|null $root the first event of the chain, null when this run is the start of one
     */
    public function build(
        WorkflowInterface $workflow,
        array $trigger,
        int $entityId,
        int $storeId,
        array $chain = [],
        ?string $root = null
    ): WorkflowExecutionInterface {
        $uuid = Uuid::create();
        $context = [
            'trigger' => $trigger,
            'steps' => new \stdClass(),
            'workflow' => [
                'id' => (int) $workflow->getWorkflowId(),
                'name' => $workflow->getName(),
                'version' => $workflow->getVersion(),
                'entity_type' => $workflow->getEntityType(),
                'root' => $root ?? 'run:' . $uuid,
            ] + ($chain === [] ? [] : ['chain' => $chain]),
        ];

        $execution = $this->executionFactory->create();
        $execution->setUuid($uuid);
        $execution->setWorkflowId((int) $workflow->getWorkflowId());
        $execution->setWorkflowVersion($workflow->getVersion());
        $execution->setDefinitionSnapshot($workflow->getDefinition());
        $execution->setEntityId($entityId);
        $execution->setStoreId($storeId);
        $execution->setStatus(WorkflowExecutionInterface::STATUS_PENDING);
        $execution->setContext(json_encode($context, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $execution->setChainDepth(count($chain));
        $execution->setCurrentStep(null);

        return $execution;
    }
}
