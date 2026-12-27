<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Model\Definition\Definition;

/**
 * Reads the settings of an approval step from the definition the run started with, so
 * later changes of the workflow don't matter. Nothing is found when the run is gone.
 */
class GateConfigReader
{
    public function __construct(
        private readonly WorkflowExecutionRepositoryInterface $executionRepository
    ) {
    }

    /**
     * @return array<string, mixed> the step's config.* array, or [] when unresolvable
     */
    public function getConfig(int $executionId, string $stepKey): array
    {
        return $this->read($this->getDefinition($executionId), $stepKey);
    }

    /**
     * @return array<string, mixed> the same for a run that is loaded already
     */
    public function getConfigOf(WorkflowExecutionInterface $execution, string $stepKey): array
    {
        return $this->read($this->parse($execution), $stepKey);
    }

    /**
     * @return array<string, mixed>
     */
    private function read(?Definition $definition, string $stepKey): array
    {
        $config = $definition?->hasStep($stepKey) ? $definition->getStep($stepKey)['config'] ?? null : null;

        return is_array($config) ? $config : [];
    }

    /**
     * @return array<int, array<string, mixed>>|null null when the gate declares no payload_fields
     */
    public function getPayloadFields(int $executionId, string $stepKey): ?array
    {
        $fields = $this->getConfig($executionId, $stepKey)['payload_fields'] ?? null;
        return is_array($fields) && $fields !== [] ? $fields : null;
    }

    /**
     * Whether it can be decided together with others. A yes that needs details can't, they have no field there.
     */
    public function isBulkAllowed(int $executionId, string $stepKey, bool $isApproval): bool
    {
        $config = $this->getConfig($executionId, $stepKey);
        $needsDetails = in_array(true, array_column((array) ($config['payload_fields'] ?? []), 'required'), true);

        return ($config['allow_bulk'] ?? true) === true && !($isApproval && $needsDetails);
    }

    public function getDefinition(int $executionId): ?Definition
    {
        try {
            return $this->parse($this->executionRepository->getById($executionId));
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function parse(WorkflowExecutionInterface $execution): ?Definition
    {
        try {
            return Definition::fromJson($execution->getDefinitionSnapshot());
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
