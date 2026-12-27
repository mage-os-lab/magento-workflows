<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Engine;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Notification\NotifierInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Pauses a workflow whose runs keep failing (docs/07-actions.md), so a wrong
 * address or an expired key doesn't cause errors for days. Counts runs that
 * failed one after the other, not the attempts of a step.
 */
class CircuitBreaker
{
    public const CONFIG_THRESHOLD = 'mageos_workflows/guards/circuit_breaker_threshold';
    public const DEFAULT_THRESHOLD = 10;

    /** Event with the "execution" that failed last, its "step_key" and "error" */
    public const EVENT_SUSPENDED = 'workflow_suspended';

    private const CACHE_KEY_PREFIX = 'mageos_workflows_cb_failures_';
    /** 40 days, or a workflow that runs once a day or month would start counting again each time */
    private const CACHE_LIFETIME = 3456000;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly NotifierInterface $notifier,
        private readonly LoggerInterface $logger,
        private readonly EventManagerInterface $eventManager,
        private readonly UrlInterface $backendUrl,
        private readonly LockManagerInterface $lockManager
    ) {
    }

    /**
     * A run failed for good. Too many in a row pause the workflow.
     */
    public function recordFailure(WorkflowExecutionInterface $execution, string $error, ?string $stepKey = null): void
    {
        $workflowId = $execution->getWorkflowId();
        $count = $this->getFailureCount($workflowId) + 1;
        $this->cache->save((string) $count, $this->getCacheKey($workflowId), [], self::CACHE_LIFETIME);

        if ($count >= $this->getThreshold()) {
            $this->trip($execution, $error, $stepKey, $count);
        }
    }

    /**
     * A run worked, so counting starts again.
     */
    public function recordSuccess(int $workflowId): void
    {
        $this->cache->remove($this->getCacheKey($workflowId));
    }

    public function getFailureCount(int $workflowId): int
    {
        $cached = $this->cache->load($this->getCacheKey($workflowId));
        return $cached === false ? 0 : (int) $cached;
    }

    private function trip(WorkflowExecutionInterface $execution, string $error, ?string $stepKey, int $count): void
    {
        $workflowId = $execution->getWorkflowId();
        $lock = 'mageos_workflow_pause_' . $workflowId;
        $isLocked = false;
        try {
            // Runs often fail at the same moment. One of them pauses the workflow and tells the shop.
            $isLocked = $this->lockManager->lock($lock, 10);
            if (!$isLocked) {
                return;
            }
            $workflow = $this->workflowRepository->getById($workflowId);
            // Runs that had started before can still fail when the workflow is off already
            $isOn = in_array(
                $workflow->getStatus(),
                [WorkflowInterface::STATUS_ENABLED, WorkflowInterface::STATUS_SHADOW],
                true
            );
            if ($isOn) {
                $workflow->setStatus(WorkflowInterface::STATUS_SUSPENDED);
                $this->workflowRepository->save($workflow);
            }
        } catch (\Exception $e) {
            // Still on, so the next failed run tries again
            $this->logger->error(sprintf(
                'Workflow %d failed %d times in a row, but could not be paused: %s',
                $workflowId,
                $count,
                $e->getMessage()
            ), ['exception' => $e]);
            return;
        } finally {
            if ($isLocked) {
                $this->lockManager->unlock($lock);
            }
        }
        $this->recordSuccess($workflowId);
        if ($isOn) {
            $this->tell($workflow, $execution, $error, $stepKey, $count);
        }
    }

    private function tell(
        WorkflowInterface $workflow,
        WorkflowExecutionInterface $execution,
        string $error,
        ?string $stepKey,
        int $count
    ): void {
        $this->logger->critical(sprintf(
            'Workflow %d ("%s") paused after %d failed runs in a row: %s',
            $execution->getWorkflowId(),
            $workflow->getName(),
            $count,
            $error
        ));
        try {
            $this->notifier->addCritical(
                (string) __('The workflow "%1" was turned off after errors', $workflow->getName()),
                // Everybody in the admin reads this, and an error can name a customer
                ($count === 1 ? __('Its last run failed.') : __('It failed %1 times in a row.', $count)) . ' '
                . __('It doesn\'t start any more. Look at its runs to see why, fix the cause, then turn it on again.'),
                // The link has to work for whoever opens it, so it can't have the key of one session
                $this->backendUrl->getUrl('mageos_workflows/execution/index', [
                    '_query' => ['filters[workflow_id]' => $execution->getWorkflowId()],
                    '_nosecret' => true,
                ])
            );
            $this->eventManager->dispatch(self::EVENT_SUSPENDED, [
                'execution' => $execution,
                'step_key' => $stepKey,
                'error' => $error,
                'failed_runs' => $count,
            ]);
        } catch (\Exception $e) {
            $this->logger->error(
                sprintf('Could not tell that workflow %d was paused: %s', $execution->getWorkflowId(), $e->getMessage()),
                ['exception' => $e]
            );
        }
    }

    public function getThreshold(): int
    {
        $threshold = (int) $this->scopeConfig->getValue(self::CONFIG_THRESHOLD);
        return $threshold > 0 ? $threshold : self::DEFAULT_THRESHOLD;
    }

    private function getCacheKey(int $workflowId): string
    {
        return self::CACHE_KEY_PREFIX . $workflowId;
    }
}
