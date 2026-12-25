<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Model;

use MageOS\Workflows\Api\Data\WorkflowInterface;

/**
 * Decides when a workflow runs next. A workflow is planned when it is switched
 * on or gets a new schedule, so a pause never leads to runs that are made up later.
 */
class SchedulePlanner
{
    public function __construct(
        private readonly ScheduleState $state,
        private readonly ScheduleStore $store
    ) {
    }

    /**
     * Plan the first run after the given moment, unless this schedule is planned already.
     *
     * @throws \InvalidArgumentException when the schedule is not valid
     */
    public function plan(WorkflowInterface $workflow, \DateTimeInterface $after): void
    {
        $workflowId = (int) $workflow->getWorkflowId();
        $timezone = $this->store->getTimezone($workflow->getWebsiteIds());
        $key = hash('sha256', $workflow->getTriggerRef() . '|' . $timezone->getName());
        if (($this->state->load($workflowId)['schedule_key'] ?? null) === $key) {
            return;
        }
        $this->state->plan(
            $workflowId,
            $key,
            Schedule::fromTriggerRef($workflow->getTriggerRef())->getNext($after, $timezone)
        );
    }

    public function cancel(int $workflowId): void
    {
        $this->state->clear($workflowId);
    }

    /**
     * The workflow is deleted
     */
    public function forget(int $workflowId): void
    {
        $this->state->delete($workflowId);
    }

    /**
     * Take the run that is due, if there is one. However late the cron is, and
     * however many runs it missed, the workflow runs once and then goes on as planned.
     *
     * @return array{payload: array<string, mixed>, watermark: ?string}|null
     */
    public function claimDueRun(WorkflowInterface $workflow, \DateTimeImmutable $now): ?array
    {
        $workflowId = (int) $workflow->getWorkflowId();
        $this->plan($workflow, $now->modify('-1 minute'));

        $state = $this->state->load($workflowId);
        $planned = $state['next_run_at'] ?? null;
        if ($planned === null || $this->utc($planned) > $now) {
            return null;
        }

        $timezone = $this->store->getTimezone($workflow->getWebsiteIds());
        $following = Schedule::fromTriggerRef($workflow->getTriggerRef())->getNext($now, $timezone);
        if (!$this->state->claim($workflowId, $planned, $following, $now)) {
            return null;
        }
        $local = fn (?string $time): ?string => $time !== null
            ? $this->utc($time)->setTimezone($timezone)->format('Y-m-d H:i:s')
            : null;

        return [
            // Times on the store's clock, as in the schedule
            'payload' => array_filter([
                'scheduled_at' => $local($planned),
                'last_run_at' => $local($state['last_run_at'] ?? null),
                'store_id' => $this->store->getStoreId($workflow->getWebsiteIds()),
            ]),
            'watermark' => $state['last_run_watermark'] ?? null,
        ];
    }

    private function utc(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }
}
