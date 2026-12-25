<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\WorkflowsScheduler\Model\SchedulePlanner;

/**
 * Plans the next run as soon as a scheduled workflow is switched on or gets a
 * new schedule, and forgets the plan when it is switched off.
 */
class PlanScheduleObserver implements ObserverInterface
{
    public function __construct(
        private readonly SchedulePlanner $planner
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $workflow = $observer->getEvent()->getData('data_object');
        if (!$workflow instanceof WorkflowInterface) {
            return;
        }
        if ($observer->getEvent()->getName() === 'mageos_workflow_delete_after') {
            $this->planner->forget((int) $workflow->getWorkflowId());
            return;
        }
        $active = $workflow->getTriggerType() === WorkflowInterface::TRIGGER_TYPE_SCHEDULE
            && in_array(
                $workflow->getStatus(),
                [WorkflowInterface::STATUS_ENABLED, WorkflowInterface::STATUS_SHADOW],
                true
            );
        if (!$active) {
            $this->planner->cancel((int) $workflow->getWorkflowId());
            return;
        }
        try {
            $this->planner->plan($workflow, new \DateTimeImmutable());
        } catch (\InvalidArgumentException $e) {
            // Validation rejects broken schedules. If one gets here anyway, nothing runs.
            $this->planner->cancel((int) $workflow->getWorkflowId());
        }
    }
}
