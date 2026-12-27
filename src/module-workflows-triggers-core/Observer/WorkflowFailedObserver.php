<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Observer;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Engine\WorkflowChain;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes workflow.failed for a run that ends with an error.
 *
 * Not for workflows that handle failures themselves: if their email can't be
 * sent, the next one can't either. The workflow chain stops longer circles.
 */
class WorkflowFailedObserver implements ObserverInterface
{
    public const EVENT_NAME = 'workflow.failed';

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly WorkflowChain $workflowChain,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly UrlInterface $backendUrl,
        private readonly StepNames $stepNames
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $execution = $observer->getEvent()->getData('execution');
        if (!$execution instanceof WorkflowExecutionInterface) {
            return;
        }
        // A run can also be ended from outside, then nothing has set its chain
        $context = json_decode((string) $execution->getContext(), true);
        $this->workflowChain->follow(
            [...(array) ($context['workflow']['chain'] ?? []), $execution->getWorkflowId()],
            fn () => $this->eventPublisher->publishSafely(
                self::EVENT_NAME,
                fn (): ?array => $this->getData($execution, $observer->getEvent())
            ),
            $context['workflow']['root'] ?? null
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getData(WorkflowExecutionInterface $execution, \Magento\Framework\Event $event): ?array
    {
        try {
            $workflow = $this->workflowRepository->getById($execution->getWorkflowId());
        } catch (NoSuchEntityException) {
            return null;
        }
        if ($workflow->getTriggerRef() === self::EVENT_NAME) {
            return null;
        }

        $executionId = (int) $execution->getExecutionId();
        return [
            'entity_id' => $executionId,
            'run_id' => $executionId,
            'run_url' => $this->backendUrl->getUrl(
                'mageos_workflows/execution/view',
                ['execution_id' => $executionId, '_nosecret' => true]
            ),
            'failed_workflow_id' => $execution->getWorkflowId(),
            'failed_workflow_name' => $workflow->getName(),
            'failed_step' => $this->getStepName($execution, (string) $event->getData('step_key')),
            'error' => (string) $event->getData('error'),
            'record_type' => $workflow->getEntityType(),
            'record_id' => $execution->getEntityId(),
            'store_id' => $execution->getStoreId(),
        ];
    }

    /**
     * What the editor calls the step
     */
    private function getStepName(WorkflowExecutionInterface $execution, string $stepKey): string
    {
        try {
            $definition = Definition::fromJson($execution->getDefinitionSnapshot());
        } catch (\InvalidArgumentException) {
            return $stepKey;
        }
        return $definition->hasStep($stepKey) ? $this->stepNames->getNameIn($definition, $stepKey) : $stepKey;
    }
}
