<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use MageOS\Workflows\Model\Health\HealthCheck;
use MageOS\Workflows\Model\Lifecycle\FormerOwners;
use MageOS\Workflows\Model\Queue\LostRuns;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;
use MageOS\WorkflowsAdminUi\Model\Execution\RecordLinks;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Tells above the workflow list why workflows don't run, in words for a merchant.
 * `bin/magento workflow:health` has the technical side (docs/15-operations.md).
 *
 * Never throws: the list must open even if the checks can't run.
 */
class Health extends Template
{
    private const LOST_RUNS_SHOWN = 10;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly HealthCheck $healthCheck,
        private readonly LoggerInterface $logger,
        private readonly LostRuns $lostRuns,
        private readonly RecordLinks $recordLinks,
        private readonly FormerOwners $formerOwners,
        private readonly EditorUrl $editorUrl,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return string[] empty when all is well
     */
    public function getProblems(): array
    {
        try {
            $checks = array_filter(
                $this->healthCheck->runChecks(),
                static fn (array $check): bool => $check['status'] !== HealthCheck::STATUS_OK
            );
        } catch (Throwable $e) {
            $this->logger->error('Workflow health checks could not run: ' . $e->getMessage(), ['exception' => $e]);
            return [(string) __('We couldn\'t check whether workflows run. Ask your developer to look at the log.')];
        }

        return self::describe(array_column($checks, null, 'code'));
    }

    /**
     * Runs that never started, for the merchant to decide about
     *
     * @return array{count: int, runs: array<int, array{
     *     id: int, workflow: string, record: string, time: string, url: string
     * }>}
     */
    public function getLostRuns(): array
    {
        try {
            $count = $this->lostRuns->countOld();
            $rows = $count === 0 ? [] : $this->lostRuns->getOld(self::LOST_RUNS_SHOWN);
            $records = $this->recordLinks->get($rows);
        } catch (Throwable $e) {
            // Said once already by getProblems()
            return ['count' => 0, 'runs' => []];
        }
        return ['count' => $count, 'runs' => array_map(fn (array $row): array => [
            'id' => (int) $row['execution_id'],
            'workflow' => (string) $row['workflow_name'],
            'record' => $records[(int) $row['execution_id']]['label'] ?? '',
            'time' => $this->_localeDate->formatDateTime(
                new \DateTime($row['queued_at'], new \DateTimeZone('UTC')),
                \IntlDateFormatter::MEDIUM,
                \IntlDateFormatter::SHORT
            ),
            'url' => $this->getUrl('mageos_workflows/execution/view', ['execution_id' => $row['execution_id']]),
        ], $rows)];
    }

    public function canStartRuns(): bool
    {
        return $this->_authorization->isAllowed('MageOS_Workflows::manual_run');
    }

    /**
     * Workflows whose owner has left
     *
     * @return array<int, array{name: string, url: string, reason: string}>
     */
    public function getOwnerlessWorkflows(): array
    {
        try {
            $workflows = $this->formerOwners->getWorkflows();
        } catch (Throwable $e) {
            // Said once already by getProblems()
            return [];
        }
        return array_map(fn (array $workflow): array => [
            'name' => $workflow['name'],
            'url' => $this->editorUrl->get($workflow['id']),
            'reason' => (string) ($workflow['hasLeft']
                ? __('turned on by %1, who can no longer log in', $workflow['owner'])
                : __('turned on by %1, who may no longer turn workflows on', $workflow['owner'])),
        ], $workflows);
    }

    public function canTakeOver(): bool
    {
        return $this->_authorization->isAllowed('MageOS_Workflows::enable');
    }

    public function getTakeOverPostData(): string
    {
        return (string) json_encode([
            'action' => $this->getUrl('mageos_workflows/workflow/takeOver'),
            'data' => ['form_key' => $this->getFormKey()],
        ]);
    }

    /**
     * For mage/dataPost
     *
     * @param string $decision "start" or "end"
     * @param int|null $executionId null for all
     */
    public function getPostData(string $decision, ?int $executionId, string $question = ''): string
    {
        return (string) json_encode([
            'action' => $this->getUrl('mageos_workflows/execution/lost'),
            'data' => ['decision' => $decision, 'form_key' => $this->getFormKey()]
                + ($executionId === null ? [] : ['execution_id' => $executionId])
                + ($question === '' ? [] : ['confirmation' => true, 'confirmationMessage' => $question]),
        ]);
    }

    /**
     * @param array<string, array{code: string, status: string, message: string, detail: string}> $checks
     * @return string[]
     */
    private static function describe(array $checks): array
    {
        if (isset($checks[HealthCheck::CODE_CRON_ALIVE])) {
            // Without cron the waiting steps are late, too. One thing to fix, one notice.
            unset($checks[HealthCheck::CODE_SWEEPER_SCHEDULED], $checks[HealthCheck::CODE_OVERDUE_RESUMES]);
        }
        $problems = [];
        foreach ($checks as $code => $check) {
            $failed = $check['status'] === HealthCheck::STATUS_FAIL;
            $problems[] = match (true) {
                $code === HealthCheck::CODE_CRON_ALIVE && $failed => __(
                    'The scheduled tasks of this shop (cron) are not running. Workflows start late or not at all, '
                    . 'and waiting steps don\'t continue. Ask your developer or hosting provider to turn cron on.'
                ),
                $code === HealthCheck::CODE_SWEEPER_SCHEDULED => __(
                    'The task that continues waiting steps hasn\'t run for a while. Steps after a wait may be late. '
                    . 'Ask your developer to check the cron of this shop.'
                ),
                $code === HealthCheck::CODE_STUCK_EXECUTIONS && $failed => __(
                    'The background process for workflows doesn\'t seem to run. Runs that have been waiting for '
                    . 'more than 15 minutes: %1. Ask your developer or hosting provider to start it.',
                    $check['detail']
                ),
                $code === HealthCheck::CODE_OVERDUE_RESUMES && $failed => __(
                    'The background process for workflows doesn\'t seem to run. Steps that should have continued '
                    . 'by now: %1. Ask your developer or hosting provider to start it.',
                    $check['detail']
                ),
                $code === HealthCheck::CODE_ASYNC_EVENTS_MODULE && $failed => __(
                    'Workflows don\'t start by themselves, because the extension that reports new orders, customers '
                    . 'and other events is turned off. Ask your developer to turn on Mage-OS Async Events.'
                ),
                $code === HealthCheck::CODE_QUEUE_BACKEND && $failed && $check['detail'] !== '' => __(
                    'Workflows don\'t start, because the background process for events doesn\'t seem to run. Events '
                    . 'that have been waiting for more than 15 minutes: %1. Ask your developer or hosting provider to '
                    . 'start it.',
                    $check['detail']
                ),
                $code === HealthCheck::CODE_QUEUE_BACKEND && $failed => __(
                    'Workflows don\'t start by themselves, because the installed version of Mage-OS Async Events '
                    . 'needs RabbitMQ. Ask your developer to set it up or to update the extension.'
                ),
                $code === HealthCheck::CODE_QUEUE_MISMATCH => __(
                    'New orders and other events cannot start workflows. Ask your developer to check the queue settings.'
                ),
                $code === HealthCheck::CODE_QUEUE_UNREACHABLE => __(
                    'Workflows don\'t start by themselves, because the shop can\'t reach the program that delivers its '
                    . 'events (RabbitMQ). Ask your developer or hosting provider to check it.'
                ),
                $code === HealthCheck::CODE_TRIGGERS && $failed => __(
                    'These workflows are on but never start, because no installed extension reports their trigger: '
                    . '%1. Open them and choose another trigger, or turn them off.',
                    $check['detail']
                ),
                // Running without RabbitMQ is fine. If runs get stuck, that is reported above.
                $code === HealthCheck::CODE_QUEUE_BACKEND => null,
                // Listed one by one, see getLostRuns() and getOwnerlessWorkflows()
                in_array($code, [HealthCheck::CODE_LOST_RUNS, HealthCheck::CODE_FORMER_OWNERS], true)
                    && $check['detail'] !== '' => null,
                default => __('We couldn\'t check whether workflows run. Ask your developer to look at the log.'),
            };
        }

        return array_values(array_unique(array_map('strval', array_filter($problems))));
    }
}
