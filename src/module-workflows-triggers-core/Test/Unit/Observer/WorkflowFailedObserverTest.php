<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Test\Unit\Observer;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Engine\WorkflowChain;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\Workflows\Test\Unit\Stub\WorkflowStub;
use MageOS\WorkflowsTriggersCore\Observer\WorkflowFailedObserver;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class WorkflowFailedObserverTest extends TestCase
{
    /** @var int[] workflows that led to the event */
    private array $chain = [];

    /**
     * @return array<int, array{event: string, data: array}> what is published when a run of the workflow fails
     */
    private function publishedFor(?WorkflowInterface $workflow, string $definition = ''): array
    {
        $chain = new WorkflowChain();
        $publisher = new class (fn () => $this->chain = $chain->get()) extends RecordingEventPublisher {
            public function __construct(private readonly \Closure $onPublish)
            {
                parent::__construct();
            }

            public function publish(string $eventName, array $data): void
            {
                ($this->onPublish)();
                parent::publish($eventName, $data);
            }
        };
        $repository = new class ($workflow) implements WorkflowRepositoryInterface {
            public function __construct(private readonly ?WorkflowInterface $workflow)
            {
            }

            public function getById(int $workflowId): WorkflowInterface
            {
                return $this->workflow ?? throw new NoSuchEntityException(new Phrase('Gone'));
            }

            public function save(WorkflowInterface $workflow): WorkflowInterface
            {
                return $workflow;
            }

            public function getList(SearchCriteriaInterface $searchCriteria): SearchResultsInterface
            {
                throw new \LogicException('Not used');
            }

            public function delete(WorkflowInterface $workflow): bool
            {
                return true;
            }

            public function deleteById(int $workflowId): bool
            {
                return true;
            }
        };
        $execution = (new WorkflowExecutionStub(entityId: 42, storeId: 2))->setExecutionId(9)->setWorkflowId(7)
            ->setContext('{"workflow":{"chain":[3,5]}}')->setDefinitionSnapshot($definition);

        $observer = new WorkflowFailedObserver(
            $publisher,
            $chain,
            $repository,
            new StubBackendUrl(),
            new StepNames(new ActionPool(), new StubTriggerRegistry())
        );
        $observer->execute(new Observer(['event' => new Event([
            'execution' => $execution,
            'error' => 'No answer from https://crm.test/***crm_key***',
            'step_key' => 'webhook',
        ])]));

        return $publisher->published;
    }

    private function workflow(string $triggerRef): WorkflowInterface
    {
        return (new WorkflowStub())->setName('Thank you')->setEntityType('sales_order')->setTriggerRef($triggerRef);
    }

    public function testFailedRunIsPublishedWithItsError(): void
    {
        $this->assertSame([[
            'event' => 'workflow.failed',
            'data' => [
                'entity_id' => 9,
                'run_id' => 9,
                'run_url' => 'https://shop.test/admin/mageos_workflows/execution/view/execution_id/9',
                'failed_workflow_id' => 7,
                'failed_workflow_name' => 'Thank you',
                'failed_step' => 'webhook',
                'error' => 'No answer from https://crm.test/***crm_key***',
                'record_type' => 'sales_order',
                'record_id' => 42,
                'store_id' => 2,
            ],
        ]], $this->publishedFor($this->workflow('sales.order.created')));
        $this->assertSame([3, 5, 7], $this->chain);
    }

    public function testStepIsCalledWhatTheEditorCallsIt(): void
    {
        $getName = fn (array $definition): string => $this->publishedFor(
            $this->workflow('sales.order.created'),
            (string) json_encode($definition + ['schema' => 5, 'entry' => 'webhook'])
        )[0]['data']['failed_step'];
        $steps = ['webhook' => ['type' => 'delay', 'config' => ['duration' => 'P1D'], 'next' => null]];
        $title = ['nodes' => ['webhook' => ['title' => 'Tell the CRM']]];

        $this->assertSame('Tell the CRM', $getName(['steps' => $steps, 'ui' => $title]));
        $this->assertSame('Wait 1 day', $getName(['steps' => $steps]));
        $this->assertSame('webhook', $getName(['entry' => 'other', 'steps' => ['other' => ['type' => 'stop']]]));
    }

    public function testWorkflowsForFailuresDontStartEachOther(): void
    {
        $this->assertSame([], $this->publishedFor($this->workflow('workflow.failed')));
    }

    public function testDeletedWorkflowIsIgnored(): void
    {
        $this->assertSame([], $this->publishedFor(null));
    }
}
