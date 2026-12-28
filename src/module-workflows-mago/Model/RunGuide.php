<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Model;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface as Run;
use MageOS\Workflows\Model\Execution\RunSummary;
use MageOS\WorkflowsAdminUi\Model\Execution\RunState;
use MageOS\WorkflowsAdminUi\Model\Source\ExecutionStatus;

/**
 * Explain one run using only its public status and counters. No record, step names, inputs, outputs or errors.
 */
class RunGuide
{
    public const STATES = [
        Run::STATUS_PENDING, Run::STATUS_RUNNING, Run::STATUS_WAITING,
        Run::STATUS_COMPLETE, Run::STATUS_SKIPPED, Run::STATUS_FAILED, Run::STATUS_CANCELLED,
    ];

    /**
     * @param ResourceConnection $resource
     * @param UrlInterface $url
     * @param TimezoneInterface $timezone
     * @param RunSummary $summary
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly UrlInterface $url,
        private readonly TimezoneInterface $timezone,
        private readonly RunSummary $summary
    ) {
    }

    /**
     * Read the run as it happened, even if the workflow has since changed.
     *
     * @param int $id
     * @return array<string, mixed>
     */
    public function explain(int $id): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow(
            $db->select()->from(
                $this->resource->getTableName('mageos_workflow_execution'),
                ['workflow_id', 'workflow_version', 'status', 'waiting_for', 'mode', 'triggered_at']
            )->where('execution_id = ?', $id)
        );
        if (!$row || !in_array($row['mode'], [Run::MODE_LIVE, Run::MODE_DRY_RUN], true)
            || !in_array($row['status'], self::STATES, true)
        ) {
            return [
                'run_id' => $id,
                'progress' => (string) __('Run #%1 is unavailable.', $id),
                'guidance' => (string) __('Check the run number in the history. Older runs may have been cleared.'),
                'admin_url' => $this->url->getUrl('mageos_workflows/execution/index'),
            ];
        }

        $counts = $db->fetchRow(
            $db->select()->from(
                $this->resource->getTableName('mageos_workflow_execution_step'),
                [
                    'recorded' => new Expression('COUNT(*)'),
                    'completed' => new Expression("COUNT(CASE WHEN status = 'complete' THEN 1 END)"),
                    'due' => new Expression("MIN(CASE WHEN status = 'waiting' THEN resume_at END)"),
                ]
            )->where('execution_id = ?', $id)
        );
        $test = $row['mode'] === Run::MODE_DRY_RUN;
        $status = (string) $row['status'];
        $wait = $status === Run::STATUS_WAITING ? (string) $row['waiting_for'] : '';
        $when = $this->localTime((string) $row['triggered_at']);
        $label = $test ? __('Test run') : __('Live run');
        // The same state as on the page of the run. Its text can name a record, so that stays there.
        $state = RunState::of($status, $wait, $this->summary->get([$id])[$id]['level'] ?? null);
        $progress = (string) __('%1 · %2', $label, ExecutionStatus::getLabel($state)) . "\n" . $when;
        if ((int) $counts['recorded'] > 1) {
            $progress .= "\n" . (string) __('%1 of %2 recorded steps completed.', $counts['completed'], $counts['recorded']);
        } elseif ((int) $counts['completed'] === 1) {
            $progress .= "\n" . (string) __('One step completed.');
        }
        if ($counts['due'] && in_array($wait, [Run::WAITING_FOR_TIME, Run::WAITING_FOR_PUBLISHED, Run::WAITING_FOR_RETRY], true)) {
            $progress .= "\n" . (string) __('Scheduled for %1.', $this->localTime($counts['due']));
        }

        return [
            'run_id' => $id,
            'workflow_id' => (int) $row['workflow_id'],
            'version' => (int) $row['workflow_version'],
            'mode' => $row['mode'],
            'status' => $status,
            'started_local' => $when,
            'progress' => $progress,
            'guidance' => $this->guidance($state, $status, $wait, $test),
            'admin_url' => $this->url->getUrl('mageos_workflows/execution/view', ['execution_id' => $id]),
        ];
    }

    /**
     * Format the timestamps in the same time zone as the runs list.
     *
     * @param string $utc
     * @return string
     */
    private function localTime(string $utc): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone($this->timezone->getConfigTimezone()))->format('Y-m-d H:i:s T');
    }

    /**
     * Never infer a cause from the workflow's current definition or offer to retry in chat.
     *
     * @param string $state see RunState
     * @param string $status
     * @param string $wait
     * @param bool $test
     * @return string
     */
    private function guidance(string $state, string $status, string $wait, bool $test): string
    {
        if ($test) {
            return (string) __('This was a test. Review the path in the editor before making changes to the live workflow.');
        }
        if ($state === RunState::PARTLY) {
            return (string) __('The run finished with errors. Check the failed steps before repeating anything.');
        }
        if ($state === RunState::NOTHING && $status === Run::STATUS_COMPLETE) {
            return (string) __('The run finished, but there was nothing to do. Open the run to see why.');
        }
        return (string) match ($status) {
            Run::STATUS_COMPLETE => __('Open the run to see which path it followed. No further steps are pending.'),
            Run::STATUS_SKIPPED => __('Review the starting conditions and run history to see what was skipped.'),
            Run::STATUS_FAILED => __('Open the run and review the failed step. Check which actions already finished before retrying.'),
            Run::STATUS_CANCELLED => __('This run has stopped. Actions that already finished may still have taken effect.'),
            Run::STATUS_PENDING => __('Refresh the run. If it stays queued, ask an administrator to check the consumers.'),
            Run::STATUS_RUNNING => __('Refresh the run to see the latest step before taking any action.'),
            default => match ($wait) {
                Run::WAITING_FOR_APPROVAL => __('An approver needs to review the request. Check the approvals inbox.'),
                Run::WAITING_FOR_RETRY => __('An automatic retry is scheduled. Check the run again after the retry.'),
                Run::WAITING_FOR_EVENT => __('Open the waiting step to see which event can continue the run.'),
                default => __('Open the waiting step for its timing and any conditions to continue.'),
            },
        };
    }
}
