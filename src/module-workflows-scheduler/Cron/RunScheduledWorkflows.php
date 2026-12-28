<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Cron;

use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\Search\FilterGroup;
use Magento\Framework\Api\Search\FilterGroupBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\WorkflowIndex;
use MageOS\WorkflowsScheduler\Model\QueryRunner;
use MageOS\WorkflowsScheduler\Model\SchedulePlanner;
use MageOS\WorkflowsScheduler\Model\ScheduleState;
use Psr\Log\LoggerInterface;

/**
 * Runs every minute (etc/crontab.xml, job mageos_workflows_scheduler) and
 * starts every scheduled workflow whose next run is due.
 *
 * WorkflowIndex::getScheduledWorkflowIds() gates the repository query: on a
 * tick where the cached index says there are no enabled/shadow schedule
 * workflows at all, execute() returns immediately without touching the DB.
 */
class RunScheduledWorkflows
{
    public function __construct(
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly FilterBuilder $filterBuilder,
        private readonly FilterGroupBuilder $filterGroupBuilder,
        private readonly SchedulePlanner $planner,
        private readonly ScheduleState $state,
        private readonly QueryRunner $queryRunner,
        private readonly LoggerInterface $logger,
        private readonly WorkflowIndex $workflowIndex
    ) {
    }

    public function execute(): void
    {
        $this->runDue(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    public function runDue(\DateTimeImmutable $now): void
    {
        if ($this->workflowIndex->getScheduledWorkflowIds() === []) {
            return;
        }

        foreach ($this->getScheduleWorkflows() as $workflow) {
            $workflowId = (int) $workflow->getWorkflowId();
            try {
                $run = $this->planner->claimDueRun($workflow, $now);
                if ($run === null) {
                    continue;
                }
                $watermark = $this->queryRunner->run($workflow, $run['watermark'], $run['payload']);
                $this->state->saveWatermark($workflowId, $watermark);
            } catch (\Throwable $e) {
                $this->logger->error(
                    sprintf('RunScheduledWorkflows: workflow #%d failed: %s', $workflowId, $e->getMessage()),
                    ['exception' => $e]
                );
            }
        }
    }

    /**
     * @return WorkflowInterface[]
     */
    private function getScheduleWorkflows(): array
    {
        $triggerFilter = $this->filterBuilder
            ->setField(WorkflowInterface::TRIGGER_TYPE)
            ->setValue(WorkflowInterface::TRIGGER_TYPE_SCHEDULE)
            ->setConditionType('eq')
            ->create();

        $statusFilter = $this->filterBuilder
            ->setField(WorkflowInterface::STATUS)
            ->setValue([WorkflowInterface::STATUS_ENABLED, WorkflowInterface::STATUS_SHADOW])
            ->setConditionType('in')
            ->create();

        $triggerGroup = $this->filterGroupBuilder->setFilters([$triggerFilter])->create();
        $statusGroup = $this->filterGroupBuilder->setFilters([$statusFilter])->create();

        /** @var FilterGroup $triggerGroup */
        /** @var FilterGroup $statusGroup */
        $criteria = $this->searchCriteriaBuilder
            ->setFilterGroups([$triggerGroup, $statusGroup])
            ->create();

        return array_values($this->workflowRepository->getList($criteria)->getItems());
    }
}
