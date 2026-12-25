<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface;
use MageOS\Workflows\Api\ApprovalTaskManagerInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Engine\CircuitBreaker;
use MageOS\Workflows\Model\Engine\ChainGuard;
use MageOS\Workflows\Model\Engine\DelayCalculator;
use MageOS\Workflows\Model\Engine\Executor;
use MageOS\Workflows\Model\Engine\FreshData;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Engine\LoopRunner;
use MageOS\Workflows\Model\Engine\RunState;
use MageOS\Workflows\Model\Engine\StepRows;
use MageOS\Workflows\Model\Engine\WorkflowChain;
use MageOS\Workflows\Model\Execution\RunDetails;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;
use MageOS\Workflows\Model\Rule\ConditionEvaluator;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Secrets\SecretMask;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use Psr\Log\NullLogger;

/**
 * An Executor with real parts where they need no database
 */
class ExecutorFactory
{
    public static function create(
        WorkflowExecutionRepositoryInterface $executions,
        WorkflowRepositoryInterface $workflows,
        ConditionEvaluator $conditions,
        ActionPool $actions,
        ResourceConnection $resource,
        ManagerInterface $events,
        CircuitBreaker $circuitBreaker = new RecordingCircuitBreaker(),
        ScopeConfigInterface $config = new StubScopeConfig(['general/locale/timezone' => 'UTC']),
        HydrationProviderInterface $records = new StubHydrationProvider(),
        StubVariableResolver $redactingResolver = new StubVariableResolver(),
        SecretMask $secretMask = new SecretMask(),
        ?ApprovalTaskManagerInterface $approvals = null
    ): Executor {
        $triggerPayload = new TriggerPayload(new StubTriggerRegistry(), $records, new StubRecordAccess());
        $cacheCleaner = new EntityCacheCleaner();

        $loopItems = new LoopItems($config);
        $logger = new NullLogger();
        $stepRows = new StepRows($resource, $secretMask, $logger);
        $runState = new RunState(
            $executions,
            $resource,
            $circuitBreaker,
            $events,
            new RecordingRunHistory(),
            $secretMask,
            $logger,
            $approvals
        );

        return new Executor(
            $executions,
            $workflows,
            $conditions,
            $actions,
            new StubVariableResolver(),
            $logger,
            new DelayCalculator(),
            $config,
            $triggerPayload,
            new WorkflowChain(),
            $redactingResolver,
            $loopItems,
            new RunDetails(new StubBackendUrl()),
            $secretMask,
            new FreshData($triggerPayload, $actions, $cacheCleaner),
            new ChainGuard($resource),
            $stepRows,
            $runState,
            new LoopRunner($loopItems, $stepRows, $runState, new RecordingPublisher(), $cacheCleaner, $events),
            $approvals
        );
    }
}
