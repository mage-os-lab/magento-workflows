<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Webapi;

use Magento\Framework\Exception\InputException;
use MageOS\Workflows\Api\Data\DryRunResultInterface;
use MageOS\Workflows\Api\WorkflowDryRunInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\DryRun\DryRunRequest;
use MageOS\Workflows\Model\DryRun\DryRunService;

/**
 * REST facade for the dry-run service. The saved-workflow entry loads the
 * pinned definition/conditions/entity-type through the repository — a NoSuchEntity
 * (including the getById('dry-run') fall-through of a mistaken GET) surfaces as
 * a 404, which is exactly why the route shapes are non-colliding.
 */
class WorkflowDryRun implements WorkflowDryRunInterface
{
    public function __construct(
        private readonly DryRunService $dryRunService,
        private readonly WorkflowRepositoryInterface $workflowRepository
    ) {
    }

    /**
     * @inheritDoc
     */
    public function runOnDefinition(
        string $definition,
        string $entityType,
        ?string $conditionsSerialized = null,
        ?int $entityId = null,
        $triggerPayload = null
    ): DryRunResultInterface {
        return DryRunResult::fromTrace(
            $this->dryRunService->run(new DryRunRequest(
                $definition,
                $conditionsSerialized,
                $entityType,
                $entityId,
                self::readPayload($triggerPayload)
            ))
        );
    }

    /**
     * @inheritDoc
     */
    public function runOnSaved(
        int $workflowId,
        ?int $entityId = null,
        $triggerPayload = null
    ): DryRunResultInterface {
        $workflow = $this->workflowRepository->getById($workflowId);

        return DryRunResult::fromTrace(
            $this->dryRunService->run(new DryRunRequest(
                $workflow->getDefinition(),
                $workflow->getConditionsSerialized(),
                $workflow->getEntityType(),
                $entityId,
                self::readPayload($triggerPayload),
                (int) $workflow->getWorkflowId(),
                $workflow->getName(),
                $workflow->getFanOut(),
                $workflow->getTriggerType(),
                $workflow->getTriggerRef(),
                [],
                $workflow->getWebsiteIds()
            ))
        );
    }

    /**
     * @param string|array<string, mixed>|null $payload
     * @return array<string, mixed>|null
     * @throws InputException
     */
    private static function readPayload(string|array|null $payload): ?array
    {
        if (is_string($payload)) {
            $payload = json_decode($payload, true);
            if (!is_array($payload)) {
                throw new InputException(
                    __('"triggerPayload" has to be a JSON text with the values of an event, such as {"entity_id": 12}.')
                );
            }
        }
        return $payload;
    }
}
