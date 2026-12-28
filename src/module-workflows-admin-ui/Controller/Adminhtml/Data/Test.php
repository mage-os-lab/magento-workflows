<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use MageOS\Workflows\Api\Data\ValidationMessageInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\DryRun\DryRunService;
use MageOS\Workflows\Model\DryRun\Trace;
use MageOS\Workflows\Model\DryRun\TraceStep;
use MageOS\Workflows\Model\DryRun\TraceSummary;
use MageOS\Workflows\Model\Lifecycle\WorkflowFields;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Validation\Check\StructuralCheck;
use MageOS\WorkflowsAdminUi\Model\Execution\StepDescriber;
use Psr\Log\LoggerInterface;

/**
 * Walks the posted workflow, saved or not, with a real record. Changes and
 * sends nothing, and leaves no run behind.
 *
 * POST the fields of AbstractTestAction
 *
 * @method \Magento\Framework\App\Request\Http getRequest()
 */
class Test extends AbstractTestAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::dry_run';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly DryRunService $dryRunService,
        private readonly EntityLookupPool $entityLookupPool,
        private readonly WorkflowLifecycle $lifecycle,
        private readonly WorkflowFields $fields,
        private readonly StepDescriber $stepDescriber,
        private readonly TraceSummary $traceSummary
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array|Json
    {
        $this->releaseSession();
        $fields = $this->fields->normalize($this->getRequest()->getPostValue());
        $request = $this->getTestRequest($fields);
        $entityId = $request->getEntityId();
        $trace = $this->dryRunService->run($request);

        return $this->traceSummary->get($trace, $fields['definition']) + [
            'messages' => $this->messagesToArray($this->getMessages($trace, $fields)),
            'matched' => !$trace->hasErrors() && !$trace->isSkipped(),
            'conditions' => $trace->getChecks(),
            'entity' => $entityId ? [
                'id' => $entityId,
                'label' => $this->entityLookupPool->getLabels($fields['entity_type'], [$entityId])[$entityId]
                    ?? '#' . $entityId,
            ] : null,
            'steps' => $this->stepsToArray($trace, $fields['definition']),
            'truncated' => $trace->isTruncated(),
        ];
    }

    /**
     * An unfinished workflow can't be walked. Say what is missing instead of what the parser says.
     *
     * @param array<string, mixed> $fields
     * @return ValidationMessageInterface[]
     */
    private function getMessages(Trace $trace, array $fields): array
    {
        foreach ($trace->getValidation() as $message) {
            if ($message->getCode() === StructuralCheck::CODE_DEFINITION_INVALID) {
                return $this->lifecycle->check($fields);
            }
        }
        return $trace->getValidation();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stepsToArray(Trace $trace, string $definition): array
    {
        if ($trace->getSteps() === []) {
            return [];
        }
        $steps = Definition::fromJson($definition)->getSteps();

        return array_map(
            fn (TraceStep $step): array => $this->stepToArray($step, $steps[$step->getStepKey()] ?? []),
            $trace->getSteps()
        );
    }

    /**
     * @param array<string, mixed> $stored the step in the definition
     * @return array<string, mixed>
     */
    private function stepToArray(TraceStep $step, array $stored): array
    {
        $data = $step->toArray();
        $details = $this->stepDescriber->describeTest($step, $stored);
        $timing = $step->getTiming();

        return [
            'step_key' => $data['step_key'],
            'type' => $data['type'],
            'status' => $data['status'],
            'would' => $data['would'],
            'notes' => $data['notes'],
            'stale' => $data['stale'],
            'edge_taken' => $data['edge_taken'],
            'path_ids' => $data['path_ids'],
            'input' => (object) array_map(
                [$this, 'fieldToText'],
                $this->stepDescriber->visibleInput($stored, $data['config'])
            ),
            'output' => (object) ($data['output'] + ($timing !== null
                ? ['resume_at' => WorkflowLifecycle::isoDate($timing['resume_at'])]
                : [])),
            'details' => ['input' => (object) $details['input'], 'output' => (object) $details['output']],
            'parent_iteration' => $step->getParentIteration(),
            'iteration' => $data['iteration'] ?? null,
        ];
    }

    private function fieldToText(mixed $value): string
    {
        return is_scalar($value) || $value === null
            ? (is_bool($value) ? (string) (int) $value : (string) $value)
            : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
