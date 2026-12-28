<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Import;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Lifecycle\WorkflowHistory;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Validation\WorkflowValidator;
use MageOS\Workflows\Model\WorkflowFactory;

/**
 * Makes a workflow from the format of an export, for the command line, templates and data
 * patches. Everything is checked before anything is stored.
 *
 * The caller says whose permissions count: those of the admin user who is logged in, or nobody's
 * (ValidationContext::MODE_SYSTEM). The workflow is off unless the caller asks for something else.
 */
class WorkflowImporter
{
    /**
     * Export envelope format tag (docs/04-definition-format.md). The single
     * source of truth — ExportCommand emits it, this class requires it.
     */
    public const FORMAT = 'mageos-workflow-export/1';

    private const ALLOWED_STATUSES = [
        WorkflowInterface::STATUS_DISABLED,
        WorkflowInterface::STATUS_ENABLED,
        WorkflowInterface::STATUS_SHADOW,
    ];

    public function __construct(
        private readonly WorkflowFactory $workflowFactory,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly WorkflowValidator $validator,
        private readonly WorkflowHistory $history
    ) {
    }

    /**
     * @param array<string, mixed> $envelope decoded `workflow:export` JSON envelope
     * @param string $authMode ValidationContext::MODE_ADMIN_CONTEXT | MODE_SYSTEM
     * @param int $status initial status; disabled unless explicitly overridden
     * @throws LocalizedException on an invalid envelope, failed validation, or failed save
     */
    public function import(
        array $envelope,
        string $authMode,
        int $status = WorkflowInterface::STATUS_DISABLED
    ): ImportResult {
        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new LocalizedException(__('Imported workflows may only start disabled, enabled, or shadow.'));
        }
        self::assertEnvelope($envelope);

        $conditionsSerialized = $envelope['conditions_serialized'] ?? null;
        $conditionsSerialized = is_string($conditionsSerialized) ? $conditionsSerialized : null;

        $result = $this->validator->validate(
            new ValidationSubject(
                (string) json_encode($envelope['definition']),
                $conditionsSerialized,
                fanOut: self::encodeOptional($envelope, 'fan_out')
            ),
            new ValidationContext($authMode)
        );
        if ($result->hasErrors()) {
            throw new LocalizedException(__(
                'This workflow can\'t be imported. %1',
                implode(' ', array_map([ValidationMessage::class, 'toText'], $result->getErrors()))
            ));
        }

        // Normalize through the parsed contract so the stored JSON matches
        // what the validator saw (and what export will emit).
        $definition = Definition::fromArray($envelope['definition']);

        $workflow = $this->workflowFactory->create();
        $workflow->setName((string) $envelope['name']);
        $workflow->setEntityType((string) $envelope['entity_type']);
        $workflow->setTriggerType((string) $envelope['trigger_type']);
        $workflow->setTriggerRef((string) $envelope['trigger_ref']);
        $workflow->setConditionsSerialized($conditionsSerialized);
        $workflow->setDefinition($definition->toJson());
        $workflow->setLoopGuardDepth((int) ($envelope['loop_guard_depth'] ?? 1));
        $workflow->setFanOut(self::encodeOptional($envelope, 'fan_out'));
        $workflow->setAggregation(self::encodeOptional($envelope, 'aggregation'));
        $workflow->setStatus($status);

        $saved = $this->workflowRepository->save($workflow);
        $this->history->add((int) $saved->getWorkflowId(), WorkflowHistory::IMPORTED);

        return new ImportResult($saved, $result);
    }

    /**
     * @param array<string, mixed> $envelope
     */
    private static function encodeOptional(array $envelope, string $field): ?string
    {
        return is_array($envelope[$field] ?? null) && $envelope[$field] !== []
            ? (string) json_encode($envelope[$field], JSON_UNESCAPED_SLASHES)
            : null;
    }

    /**
     * Structural envelope contract, independent of any service state so the
     * shape rules are unit-testable on their own.
     *
     * @param array<string, mixed> $envelope
     * @throws LocalizedException
     */
    public static function assertEnvelope(array $envelope): void
    {
        $format = $envelope['format'] ?? null;
        if ($format !== self::FORMAT) {
            throw new LocalizedException(
                __('Unsupported export format "%1"; expected "%2".', (string) $format, self::FORMAT)
            );
        }
        if (!is_array($envelope['definition'] ?? null)) {
            throw new LocalizedException(__('Envelope "definition" must be an object.'));
        }
        foreach (['name', 'entity_type', 'trigger_type', 'trigger_ref'] as $field) {
            $value = $envelope[$field] ?? null;
            // Only what starts by itself has a reference, see TriggerRefCheck
            if (!is_string($value) || ($value === '' && $field !== 'trigger_ref')) {
                throw new LocalizedException(__(
                    'Envelope is missing required field(s): name, entity_type, trigger_type, trigger_ref.'
                ));
            }
        }
        $conditions = $envelope['conditions_serialized'] ?? null;
        if ($conditions !== null && !is_string($conditions)) {
            throw new LocalizedException(__('Envelope "conditions_serialized" must be a string or null.'));
        }
    }
}
