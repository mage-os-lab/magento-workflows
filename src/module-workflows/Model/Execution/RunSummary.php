<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Execution;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * What happened in a run, in one line: what it did, what it waits for, why it stopped
 * or why nothing happened. The same words in the list, on the page of a run, on the page
 * of an order and in the editor.
 */
class RunSummary
{
    public const DONE = 'done';
    public const NOTHING = 'nothing';
    public const PROBLEM = 'problem';
    public const WAITING = 'waiting';
    public const CANCELED = 'canceled';

    private const EXECUTION_TABLE = 'mageos_workflow_execution';
    private const STEP_TABLE = 'mageos_workflow_execution_step';

    private const STEPS_READ = 5;
    private const REASONS_SHOWN = 2;
    private const ERROR_LENGTH = 200;
    /** Longer ones belong to runs that aren't over */
    private const RESULT_LENGTH = 20000;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly RunAccess $runAccess,
        private readonly RunDefinitions $runDefinitions,
        private readonly StepNames $stepNames,
        private readonly StepOutcome $stepOutcome,
        private readonly TriggerRegistry $triggerRegistry,
        private readonly RunHistory $history,
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * @param int[] $executionIds one page of runs
     * @return array<int, array{level: string, text: string}> by execution ID
     */
    public function get(array $executionIds): array
    {
        if ($executionIds === []) {
            return [];
        }
        $runs = $this->loadRuns($executionIds);
        // An error, a condition or a result can name a customer or an order
        $hidden = array_flip($this->runAccess->findHidden($executionIds));
        $stops = $this->loadStops($executionIds);
        $failedItems = $this->loadFailedItems($executionIds);
        $complete = $canceled = $named = [];
        foreach ($runs as $executionId => $run) {
            $isComplete = $run['status'] === WorkflowExecutionInterface::STATUS_COMPLETE;
            if ($isComplete || $this->isProblem($run)) {
                $named[] = $executionId; // steps have their names in the definition
            }
            if ($isComplete) {
                $complete[] = $executionId;
            } elseif ($run['status'] === WorkflowExecutionInterface::STATUS_CANCELLED) {
                $canceled[] = $executionId;
            }
        }
        $definitions = $this->runDefinitions->get($named);
        $steps = $this->loadSteps($complete, $definitions, $hidden);
        $cancellations = $this->loadCancellations($canceled);

        $summaries = [];
        foreach ($runs as $executionId => $run) {
            $isHidden = isset($hidden[$executionId]);
            $definition = $definitions[$executionId] ?? null;
            $itemProblem = $this->describeFailedItems($definition, $failedItems[$executionId] ?? null, $isHidden);
            $stop = $stops[$executionId] ?? [];
            [$level, $text] = match ($run['status']) {
                WorkflowExecutionInterface::STATUS_SKIPPED => [self::NOTHING, StepOutcome::describeChecks(
                    $isHidden ? [] : (array) json_decode((string) $run['condition_checks'], true)
                )],
                WorkflowExecutionInterface::STATUS_COMPLETE => $this->describeComplete(
                    $definition,
                    $steps[$executionId] ?? [],
                    $itemProblem,
                    $isHidden
                ),
                WorkflowExecutionInterface::STATUS_CANCELLED => [
                    self::CANCELED,
                    $cancellations[$executionId] ?? $this->getError($stop, $isHidden),
                ],
                WorkflowExecutionInterface::STATUS_FAILED => [
                    self::PROBLEM,
                    $this->describeProblem($definition, $stop, $isHidden) ?: $itemProblem,
                ],
                WorkflowExecutionInterface::STATUS_WAITING => match ($this->isProblem($run)) {
                    true => [
                        self::PROBLEM,
                        self::toSentence($this->describeProblem($definition, $stop, $isHidden))
                            . ' ' . __('Next attempt: %1.', $this->getTime($stop['resume_at'] ?? null)),
                    ],
                    false => [self::WAITING, $this->describeWaiting($run, $stop)],
                },
                // Queued or running, an earlier error doesn't count any more
                default => [self::WAITING, $itemProblem],
            };
            $summaries[$executionId] = ['level' => $level, 'text' => trim($text)];
        }
        return $summaries;
    }

    /**
     * @param array<string, mixed> $run
     */
    private function isProblem(array $run): bool
    {
        return $run['status'] === WorkflowExecutionInterface::STATUS_FAILED
            || $run['status'] === WorkflowExecutionInterface::STATUS_WAITING
            && $run['waiting_for'] === WorkflowExecutionInterface::WAITING_FOR_RETRY;
    }

    /**
     * @param array<int, array<string, mixed>> $steps see loadSteps()
     * @return array{string, string} level and text
     */
    private function describeComplete(
        ?Definition $definition,
        array $steps,
        string $itemProblem,
        bool $isHidden
    ): array {
        $done = $idle = [];
        $isTrial = false;
        foreach ($definition === null ? [] : $steps as $step) {
            $key = (string) $step['step_key'];
            if (!$step['is_visible']) {
                continue;
            }
            if ($step['is_idle']) {
                $idle[] = $this->stepNames->getNameIn($definition, $key) . ($isHidden ? '' : ': ' . $this->shorten(
                    (string) ($step['result']['output']['reason'] ?? __('Nothing to do'))
                ));
                continue;
            }
            $done[] = $this->stepOutcome->describe($definition, $key, $step['result'], (int) $step['count']);
            $isTrial = $isTrial || $step['is_trial'];
        }
        $nothing = $idle === []
            ? $this->describeEnd($definition, $steps, $isHidden)
            : StepOutcome::join(array_unique($idle), '; ', self::REASONS_SHOWN);
        if ($done === []) {
            return $itemProblem === '' ? [self::NOTHING, $nothing] : [self::PROBLEM, $itemProblem];
        }
        $text = StepOutcome::join($done);
        if ($isTrial) {
            $text = (string) __('Trial run, this only would have happened: %1', $text);
        }
        if ($itemProblem !== '') {
            return [self::PROBLEM, self::toSentence($itemProblem) . ' ' . __('The rest is done: %1', $text)];
        }
        return [
            self::DONE,
            $idle === [] ? $text : self::toSentence($text) . ' ' . __('Nothing to do: %1', $nothing),
        ];
    }

    /**
     * No step did or tried anything: say where the way ended
     *
     * @param array<int, array<string, mixed>> $steps
     */
    private function describeEnd(?Definition $definition, array $steps, bool $isHidden): string
    {
        // Items of a loop each have a way of their own
        $steps = array_filter($steps, static fn (array $step): bool => !$step['is_item']);
        $last = end($steps);
        $reason = $definition === null || $last === false || $isHidden ? '' : $this->stepOutcome->describeEnd(
            $definition,
            (string) $last['step_key'],
            $last['result'] ?? []
        );
        return $reason ?: (string) __('There was nothing to do.');
    }

    /**
     * @param array<string, mixed> $run
     * @param array<string, mixed> $stop
     */
    private function describeWaiting(array $run, array $stop): string
    {
        $time = $this->getTime($stop['resume_at'] ?? null);
        if ($run['waiting_for'] === WorkflowExecutionInterface::WAITING_FOR_APPROVAL) {
            return (string) __('Waits for a decision until %1.', $time);
        }
        if ((string) $run['waiting_event'] === '') {
            return $time === '' ? '' : (string) __('Goes on %1.', $time);
        }
        $event = $this->triggerRegistry->getByEvent((string) $run['waiting_event']);

        return (string) __('Waits for "%1", at most until %2.', __($event['label'] ?? $run['waiting_event']), $time);
    }

    /**
     * @param array<string, mixed> $stop the step where the run stopped
     */
    private function describeProblem(?Definition $definition, array $stop, bool $isHidden): string
    {
        return implode(': ', array_filter([
            $definition === null || empty($stop['step_key'])
                ? ''
                : $this->stepNames->getNameIn($definition, (string) $stop['step_key']),
            $this->getError($stop, $isHidden),
        ]));
    }

    /**
     * A loop goes on after an item that failed, and so does the run.
     *
     * @param array{count: int|string, step_key: string, error: string}|null $failedItems
     */
    private function describeFailedItems(?Definition $definition, ?array $failedItems, bool $isHidden): string
    {
        return $failedItems === null ? '' : trim(
            ((int) $failedItems['count'] === 1 ? __('1 item failed.') : __('%1 items failed.', $failedItems['count']))
            . ' ' . $this->describeProblem($definition, $failedItems, $isHidden)
        );
    }

    /**
     * @param array<string, mixed> $stop
     */
    private function getError(array $stop, bool $isHidden): string
    {
        return $isHidden ? '' : $this->shorten((string) ($stop['error'] ?? ''));
    }

    private static function toSentence(string $text): string
    {
        return $text === '' || preg_match('/[.!?…]$/u', $text) ? $text : $text . '.';
    }

    private function getTime(?string $utc): string
    {
        return $utc ? $this->timezone->formatDateTime(
            new \DateTime($utc, new \DateTimeZone('UTC')),
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::SHORT
        ) : '';
    }

    private function shorten(string $text): string
    {
        return StepOutcome::shorten($text, self::ERROR_LENGTH);
    }

    /**
     * @param int[] $executionIds
     * @return array<int, array<string, mixed>>
     */
    private function loadRuns(array $executionIds): array
    {
        return $this->getConnection()->fetchAssoc(
            $this->getConnection()->select()
                ->from($this->resourceConnection->getTableName(self::EXECUTION_TABLE), [
                    'execution_id', 'status', 'waiting_for', 'waiting_event', 'condition_checks',
                ])
                ->where('execution_id IN (?)', $executionIds, \Zend_Db::INT_TYPE)
        );
    }

    /**
     * @param int[] $executionIds
     * @return array<int, array<string, mixed>> the last step that failed or waits, by execution ID
     */
    private function loadStops(array $executionIds): array
    {
        return array_column($this->getConnection()->fetchAll(
            $this->getConnection()->select()
                ->from(
                    $this->resourceConnection->getTableName(self::STEP_TABLE),
                    ['execution_id', 'step_key', 'error', 'resume_at']
                )
                ->where('execution_id IN (?)', $executionIds, \Zend_Db::INT_TYPE)
                ->where('status IN (?)', ['failed', 'waiting', 'skipped'])
                ->where('iteration IS NULL')
                ->order('step_execution_id')
        ), null, 'execution_id');
    }

    /**
     * @param int[] $executionIds
     * @return array<int, array{count: int|string, step_key: string, error: string}> how many items failed and why the
     *     first one did
     */
    private function loadFailedItems(array $executionIds): array
    {
        $connection = $this->getConnection();
        $table = $this->resourceConnection->getTableName(self::STEP_TABLE);
        $counts = $connection->fetchAssoc(
            $connection->select()
                ->from($table, [
                    'first_id' => new Expression('MIN(step_execution_id)'),
                    'count' => new Expression('COUNT(*)'),
                ])
                ->where('execution_id IN (?)', $executionIds, \Zend_Db::INT_TYPE)
                ->where('iteration IS NOT NULL')
                ->where('status = ?', 'failed')
                ->group('execution_id')
        );
        $failed = [];
        foreach ($counts === [] ? [] : $connection->fetchAll(
            $connection->select()
                ->from($table, ['step_execution_id', 'execution_id', 'step_key', 'error'])
                ->where('step_execution_id IN (?)', array_keys($counts), \Zend_Db::INT_TYPE)
        ) as $row) {
            $failed[(int) $row['execution_id']] = $row + $counts[$row['step_execution_id']];
        }
        return $failed;
    }

    /**
     * @param int[] $executionIds
     * @return array<int, string> who canceled the run, or why it was canceled
     */
    private function loadCancellations(array $executionIds): array
    {
        $texts = [];
        foreach ($this->history->get($executionIds) as $executionId => $events) {
            foreach ($events as $event) {
                if ($event['type'] === RunHistory::CANCELLED) {
                    $texts[$executionId] = trim(
                        ($event['author'] === null ? '' : __('Canceled by %1.', $event['author']))
                        . ' ' . __((string) $event['message'])
                    );
                }
            }
        }
        return array_filter($texts);
    }

    /**
     * What the steps of finished runs did, in the order they ran. Results are only read where the text needs them.
     *
     * @param int[] $executionIds
     * @param array<int, Definition> $definitions
     * @param array<int, mixed> $hidden runs whose results the user may not see, by ID
     * @return array<int, array<int, array{step_key: string, count: int, is_visible: bool, is_idle: bool,
     *     is_item: bool, is_trial: bool, result: ?array<string, mixed>}>> by execution ID and row ID
     */
    private function loadSteps(array $executionIds, array $definitions, array $hidden): array
    {
        if ($executionIds === []) {
            return [];
        }
        $isIdle = 'result LIKE \'{"status":"skipped"%\'';
        $rows = $this->getConnection()->fetchAll(
            $this->getConnection()->select()
                ->from($this->resourceConnection->getTableName(self::STEP_TABLE), [
                    'execution_id',
                    'step_key',
                    'count' => new Expression('COUNT(*)'),
                    'is_idle' => new Expression("MAX(COALESCE($isIdle, 0))"),
                    'is_item' => new Expression('MAX(iteration IS NOT NULL)'),
                    'is_trial' => new Expression('MAX(result LIKE \'%"simulated":true%\')'),
                    'last_id' => new Expression('MAX(step_execution_id)'),
                ])
                ->where('execution_id IN (?)', $executionIds, \Zend_Db::INT_TYPE)
                ->where('status = ?', 'complete')
                ->group(['execution_id', 'step_key', new Expression("COALESCE($isIdle, 0)")])
                ->order('MIN(step_execution_id)')
        );
        $steps = $wanted = [];
        foreach ($rows as $row) {
            $executionId = (int) $row['execution_id'];
            $stepKey = (string) $row['step_key'];
            $definition = $definitions[$executionId] ?? null;
            $steps[$executionId][(int) $row['last_id']] = [
                'step_key' => $stepKey,
                'count' => (int) $row['count'],
                'is_visible' => $definition?->hasStep($stepKey)
                    && $this->stepOutcome->isVisible($definition->getStep($stepKey)),
                'is_idle' => (bool) $row['is_idle'],
                'is_item' => (bool) $row['is_item'],
                'is_trial' => (bool) $row['is_trial'],
                'result' => null,
            ];
        }
        foreach (array_diff_key($steps, $hidden) as $ofRun) {
            $visible = array_filter($ofRun, static fn (array $step): bool => $step['is_visible']);
            // Without one, the last step says why
            $read = $visible ?: array_slice(
                array_filter($ofRun, static fn (array $step): bool => !$step['is_item']),
                -1,
                null,
                true
            );
            $wanted = [...$wanted, ...array_slice(array_keys($read), 0, self::STEPS_READ)];
        }
        $results = $wanted === [] ? [] : $this->getConnection()->fetchPairs(
            $this->getConnection()->select()
                ->from($this->resourceConnection->getTableName(self::STEP_TABLE), ['step_execution_id', 'result'])
                ->where('step_execution_id IN (?)', $wanted, \Zend_Db::INT_TYPE)
                ->where('LENGTH(result) < ?', self::RESULT_LENGTH)
        );
        foreach ($steps as $executionId => $ofRun) {
            foreach (array_intersect_key($results, $ofRun) as $rowId => $result) {
                $decoded = json_decode((string) $result, true);
                $steps[$executionId][$rowId]['result'] = is_array($decoded) ? $decoded : null;
            }
        }
        return $steps;
    }

    private function getConnection(): AdapterInterface
    {
        return $this->resourceConnection->getConnection();
    }
}
