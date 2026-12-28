<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml\Execution;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Backend\Block\Widget\Button;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\Phrase;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\AbstractBlock;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionStepInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Email\SentEmails;
use MageOS\Workflows\Model\Engine\StepRows;
use MageOS\Workflows\Model\Execution\RunAccess;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Execution\RunHistory;
use MageOS\Workflows\Model\Execution\RunSummary;
use MageOS\Workflows\Model\Lifecycle\Author;
use MageOS\Workflows\Model\ResourceModel\DeletedWorkflows;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;
use MageOS\WorkflowsAdminUi\Model\Execution\RecordLinks;
use MageOS\WorkflowsAdminUi\Model\Execution\RunState;
use MageOS\WorkflowsAdminUi\Model\Execution\StepDescriber;
use MageOS\WorkflowsAdminUi\Model\Source\ExecutionStatus;

/**
 * The page of a run: what started it, each step, and how it ended.
 */
class View extends Template
{
    /** Minutes without progress after which a run counts as stuck */
    private const STUCK_AFTER = 60;

    /** Seconds until the page looks for news: soon while steps run, now and then while the run waits */
    private const REFRESH_RUNNING = 3;
    private const REFRESH_WAITING = 15;

    private const MAX_ITEM_STEPS = 1000;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $row = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $context = null;

    private ?bool $mayRead = null;

    /** @var array{level: ?string, text: string}|null */
    private ?array $summary = null;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Registry $coreRegistry,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly ResourceConnection $resourceConnection,
        private readonly ModuleManager $moduleManager,
        private readonly TriggerRegistry $triggerRegistry,
        private readonly RecordLinks $recordLinks,
        private readonly StepDescriber $stepDescriber,
        private readonly StepNames $stepNames,
        private readonly EditorUrl $editorUrl,
        private readonly RunControl $runControl,
        private readonly RunAccess $runAccess,
        private readonly DeletedWorkflows $deletedWorkflows,
        private readonly RunSummary $runSummary,
        private readonly RunHistory $history,
        private readonly SentEmails $sentEmails,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return WorkflowExecution|null
     */
    public function getExecution(): ?WorkflowExecutionInterface
    {
        return $this->coreRegistry->registry('mageos_current_execution');
    }

    /**
     * Whether the user may open the records of this run in the admin. If not, the
     * page shows its steps, but nothing they worked with. The same for people who
     * only decide and don't have the permission for runs.
     */
    public function mayReadRecords(): bool
    {
        return $this->mayRead ??= $this->getExecution() !== null
            && $this->_authorization->isAllowed('MageOS_Workflows::view')
            && $this->runAccess->isAllowed($this->getExecution());
    }

    public function isDryRun(): bool
    {
        return $this->getExecution()?->getMode() === WorkflowExecutionInterface::MODE_DRY_RUN;
    }

    public function getStatus(): string
    {
        return (string) $this->getExecution()?->getStatus();
    }

    /**
     * The status in more detail, see RunState
     */
    public function getState(): string
    {
        return RunState::of(
            $this->getStatus(),
            $this->getExecution()?->getWaitingFor(),
            $this->loadSummary()['level']
        );
    }

    public function getStatusLabel(): string
    {
        return ExecutionStatus::getLabel($this->getState());
    }

    /**
     * What happened, in one sentence. The same as in the list of runs.
     */
    public function getSummary(): string
    {
        return $this->loadSummary()['text'];
    }

    /**
     * @return array{level: ?string, text: string}
     */
    private function loadSummary(): array
    {
        $executionId = (int) $this->getExecution()?->getExecutionId();

        return $this->summary ??= $this->runSummary->get([$executionId])[$executionId]
            ?? ['level' => null, 'text' => ''];
    }

    public function getStepStatusLabel(string $status): string
    {
        return ExecutionStatus::getLabel($status);
    }

    /**
     * @return array{label: string, url: string}
     */
    public function getRecord(): array
    {
        $row = $this->getRow();

        return $this->recordLinks->get([$row])[(int) $row['execution_id']];
    }

    /**
     * @return array{name: string, version: int, url: string}
     */
    public function getWorkflow(): array
    {
        $workflowId = (int) $this->getExecution()?->getWorkflowId();
        $workflow = $this->loadWorkflow();

        return [
            'name' => $workflow?->getName()
                ?? $this->deletedWorkflows->getLabels([$workflowId])[$workflowId]
                ?? (string) __('Workflow %1', $workflowId),
            'version' => (int) $this->getExecution()?->getWorkflowVersion(),
            'url' => $workflow === null ? '' : $this->editorUrl->get($workflowId),
        ];
    }

    /**
     * What started the run, like "Order created" or a user
     */
    public function getOrigin(): string
    {
        $row = $this->getRow();
        $user = Author::getLabel($row['started_by']);
        if ($this->isDryRun()) {
            return (string) __('A test. Nothing was changed or sent.');
        }
        if ($user !== null) {
            return $row['retry_of'] ? (string) __('%1, starting over', $user) : $user;
        }
        if ($row['trigger_type'] === WorkflowInterface::TRIGGER_TYPE_SCHEDULE) {
            return (string) __('The schedule of the workflow');
        }
        $trigger = $this->triggerRegistry->getByEvent((string) $this->loadWorkflow()?->getTriggerRef());

        return (string) (isset($trigger['label']) ? __($trigger['label']) : __('The workflow itself'));
    }

    /**
     * The run this one repeats, and the one that repeats this one
     *
     * @return array<int, array{label: string, url: string}>
     */
    public function getRelatedRuns(): array
    {
        $row = $this->getRow();
        $related = [];
        if ($row['retry_of']) {
            $related[(int) $row['retry_of']] = (string) __('Original run %1', $row['retry_of']);
        }
        $retryId = $this->runControl->findRetry((int) $row['execution_id']);
        if ($retryId !== null) {
            $related[$retryId] = (string) __('Started over as run %1', $retryId);
        }
        return array_map(fn (string $label, int $executionId): array => [
            'label' => $label,
            'url' => $this->getUrl('mageos_workflows/execution/view', ['execution_id' => $executionId]),
        ], $related, array_keys($related));
    }

    /**
     * What the conditions of the workflow found
     *
     * @return array<int, array<string, mixed>>
     */
    public function getConditionChecks(): array
    {
        $checks = json_decode((string) $this->getRow()['condition_checks'], true);

        return is_array($checks) && $this->mayReadRecords() ? $checks : [];
    }

    /**
     * The steps in the order they ran. A loop holds the steps of its items.
     *
     * @return array<int, array<string, mixed>> what StepDescriber returns, plus the state of the step
     */
    public function getSteps(): array
    {
        try {
            $definition = Definition::fromJson((string) $this->getExecution()?->getDefinitionSnapshot());
        } catch (\InvalidArgumentException) {
            $definition = null; // the run failed because of it, and has no steps
        }
        $steps = [];
        $loopOf = [];
        $attempts = $this->getAttempts();
        $emails = $this->getEmails();
        foreach ($this->loadStepRows() as $row) {
            $key = (string) $row['step_key'];
            $step = $definition?->hasStep($key) ? $definition->getStep($key) : [];
            $described = $this->describe($row, $step) + [
                'name' => (string) $definition?->getStepTitle($key),
                'status' => $this->getStepStatus((string) $row['status']),
                'attempts' => $row['iteration'] === null ? $attempts[$key] ?? [] : [],
                // Most steps say in their result to whom they wrote
                'emails' => $row['iteration'] === null ? array_values(array_filter(
                    $emails[$key] ?? [],
                    static fn (string $address): bool => !str_contains((string) $row['result'], $address),
                    ARRAY_FILTER_USE_KEY
                )) : [],
                'finished_at' => in_array($row['status'], ['complete', 'failed'], true) ? $row['finished_at'] : null,
                'started_at' => $row['started_at'],
                'resume_at' => $row['status'] === 'waiting' && $this->getStatus() === 'waiting'
                    ? $row['resume_at']
                    : null,
                'items' => [],
                'item_count' => (int) (json_decode((string) $row['result'], true)['output']['count'] ?? 0),
            ];
            if ($row['iteration'] === null) {
                $steps[$key] = $described;
                foreach (($step['type'] ?? '') === Definition::STEP_FOREACH ? $definition->getLoopSteps($key) : [] as $inner) {
                    $loopOf[$inner] = $key;
                }
            } elseif (isset($loopOf[$key])) {
                $index = (int) ($row['parent_iteration'] ?? $row['iteration']);
                $item = &$steps[$loopOf[$key]]['items'][$index + 1];
                $item['name'] ??= $this->getItemName($definition->getStep($loopOf[$key]), $index);
                if (isset($row['parent_iteration'])) {
                    $described['name'] = (string) __(
                        'Item %1.%2 · %3',
                        $index + 1,
                        (int) $row['iteration'] + 1,
                        $described['name'] ?: $described['title']
                    );
                }
                $item['steps'][] = $described;
                $item['failed'] = ($item['failed'] ?? false) || $row['status'] === 'failed';
                unset($item);
            }
        }
        return array_values($steps);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $step
     * @return array<string, mixed>
     */
    private function describe(array $row, array $step): array
    {
        $hidden = ['note' => '', 'error' => '', 'input' => [], 'output' => [], 'more' => [], 'checks' => []];

        return ($this->mayReadRecords() ? [] : $hidden) + $this->stepDescriber->describe(
            $row,
            $step,
            (string) $this->getExecution()?->getData('entity_type'),
            (int) $this->getExecution()?->getStoreId()
        );
    }

    /**
     * A step only knows its last state, the run knows more
     */
    private function getStepStatus(string $status): string
    {
        return match (true) {
            // The step where a run was canceled counts as skipped, or as running when the server stopped there
            in_array($status, [
                WorkflowExecutionStepInterface::STATUS_SKIPPED,
                WorkflowExecutionStepInterface::STATUS_RUNNING,
            ], true) && $this->getStatus() === WorkflowExecutionInterface::STATUS_CANCELLED,
            // It goes on any moment, for example after a decision
            $status === WorkflowExecutionStepInterface::STATUS_WAITING => $this->getState(),
            default => $status,
        };
    }

    /**
     * @return array<string, array<string, string>> lines by step and recipient
     */
    private function getEmails(): array
    {
        $lines = [];
        $executionId = (int) $this->getExecution()?->getExecutionId();
        foreach ($this->mayReadRecords() ? $this->sentEmails->getOfRun($executionId) : [] as $email) {
            $lines[$email['step_key']][$email['recipient']] = (string) __(
                'Email to %1: %2',
                $email['recipient'],
                $email['subject']
            );
        }
        return $lines;
    }

    /**
     * The attempts that failed and how the run went on after them. The last one is the state of the step itself.
     *
     * @return array<string, string[]> lines by step
     */
    private function getAttempts(): array
    {
        $lines = [];
        foreach ($this->history->getAttempts((int) $this->getExecution()?->getExecutionId()) as $stepKey => $attempts) {
            $isOver = !in_array($this->getState(), RunState::PROBLEMS, true);
            foreach ($attempts as $index => $attempt) {
                if (!$isOver && $index === array_key_last($attempts) && $attempt['continued_at'] === null) {
                    break;
                }
                $lines[$stepKey][] = (string) ($this->mayReadRecords()
                    ? __('%1: failed. %2', $this->getTime($attempt['at']), $this->stepDescriber->redact($attempt['error']))
                    : __('%1: failed.', $this->getTime($attempt['at'])));
                if ($attempt['continued_at'] !== null) {
                    $lines[$stepKey][] = (string) __(
                        '%1: tried again by %2.',
                        $this->getTime($attempt['continued_at']),
                        $attempt['continued_by'] ?? __('System')
                    );
                }
            }
        }
        return $lines;
    }

    /**
     * @param array<string, mixed> $step one of getSteps()
     */
    public function getHiddenItemsNote(array $step): string
    {
        return $step['items'] !== [] && $step['item_count'] > StepRows::LOOP_ITEMS_SHOWN
            ? (string) __(
                'Of a long list, only the first %1 items and the failed ones are shown.',
                StepRows::LOOP_ITEMS_SHOWN
            )
            : '';
    }

    /**
     * One event can start a run for each of many related records, up to a limit
     */
    public function getLimitNote(): string
    {
        $origin = $this->getRunContext()['trigger']['origin'] ?? [];

        return isset($origin['related'], $origin['limit'])
            ? (string) __(
                'The event behind this run is about %1 records, but the workflow only started for the first %2.'
                . ' The limit is in the settings of the workflow and of the shop.',
                $origin['related'],
                $origin['limit']
            )
            : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function getRunContext(): array
    {
        return $this->context
            ??= (array) json_decode((string) $this->getExecution()?->getContext(), true);
    }

    /**
     * @param array<string, mixed> $loop
     */
    private function getItemName(array $loop, int $index): string
    {
        $list = $this->mayReadRecords() ? $this->getRunContext() : [];
        foreach (explode('.', (string) ($loop['list'] ?? '')) as $key) {
            $list = is_array($list) ? $list[$key] ?? null : null;
        }
        $name = is_array($list) && isset($list[$index]) ? $this->stepDescriber->getItemName($list[$index]) : '';

        return $name === ''
            ? (string) __('Item %1', $index + 1)
            : (string) __('Item %1: %2', $index + 1, mb_strimwidth($name, 0, 80, '…'));
    }

    /**
     * Of a long loop, the first items and the ones that failed
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadStepRows(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName('mageos_workflow_execution_step'))
            ->where('execution_id = ?', (int) $this->getExecution()?->getExecutionId())
            ->order('step_execution_id');
        $itemSelect = (clone $select)
            ->where('iteration IS NOT NULL')
            ->where(
                '(' . $connection->quoteInto('iteration < ?', StepRows::LOOP_ITEMS_SHOWN)
                . $connection->quoteInto(' AND (parent_iteration IS NULL OR parent_iteration < ?))', StepRows::LOOP_ITEMS_SHOWN)
                . ' OR ' . $connection->quoteInto('status = ?', WorkflowExecutionStepInterface::STATUS_FAILED)
            )
            ->limit(self::MAX_ITEM_STEPS);

        return [
            ...$connection->fetchAll($select->where('iteration IS NULL')),
            ...$connection->fetchAll($itemSelect),
        ];
    }

    /**
     * Everything the steps could use, for whoever has to find out more
     */
    public function getStoredData(): string
    {
        $data = json_decode((string) $this->getExecution()?->getContext(), true);

        return $this->stepDescriber->redact((string) json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ));
    }

    /**
     * UTC database time in the time zone of the admin
     */
    public function getTime(?string $utc): string
    {
        return $utc ? $this->_localeDate->formatDateTime(
            new \DateTime($utc, new \DateTimeZone('UTC')),
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::SHORT
        ) : '';
    }

    public function canRetry(): bool
    {
        return !$this->isDryRun()
            && in_array($this->getStatus(), RunControl::RETRY_STATUSES, true)
            && $this->_authorization->isAllowed('MageOS_Workflows::manual_run')
            && $this->loadWorkflow() !== null
            && $this->runControl->findRetry((int) $this->getExecution()?->getExecutionId()) === null;
    }

    /**
     * The step to go on with right away, after an error or because someone canceled the run
     *
     * @return array{step: array<string, mixed>, title: string}|null
     */
    private function getNextStep(): ?array
    {
        return $this->canRetry()
            || $this->getState() === RunState::RETRYING
            && $this->_authorization->isAllowed('MageOS_Workflows::manual_run')
            ? $this->runControl->getNextStep($this->getExecution())
            : null;
    }

    public function canCancel(): bool
    {
        return in_array($this->getStatus(), RunControl::OPEN_STATUSES, true)
            && $this->_authorization->isAllowed('MageOS_Workflows::manual_run');
    }

    /**
     * Seconds after which the page looks for news, 0 when the run is over
     */
    public function getRefreshSeconds(): int
    {
        return match ($this->getStatus()) {
            WorkflowExecutionInterface::STATUS_PENDING,
            WorkflowExecutionInterface::STATUS_RUNNING => self::REFRESH_RUNNING,
            WorkflowExecutionInterface::STATUS_WAITING => self::REFRESH_WAITING,
            default => 0,
        };
    }

    /**
     * Runs from before failed steps were tried again hang here for good.
     */
    public function isStuck(): bool
    {
        if ($this->getStatus() !== WorkflowExecutionInterface::STATUS_RUNNING) {
            return false;
        }
        $connection = $this->resourceConnection->getConnection();
        $lastStart = $connection->fetchOne(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('mageos_workflow_execution_step'),
                    [new Expression('MAX(started_at)')]
                )
                ->where('execution_id = ?', (int) $this->getExecution()?->getExecutionId())
        ) ?: $this->getRow()['triggered_at'];

        return strtotime($lastStart . ' UTC') < time() - self::STUCK_AFTER * 60;
    }

    /**
     * The canvas with the path of this run, if its module is on
     */
    public function getCanvasUrl(): ?string
    {
        $execution = $this->getExecution();
        if ($execution === null
            || $this->loadWorkflow() === null
            || !$this->moduleManager->isEnabled('MageOS_WorkflowsCanvas')
            || !$this->_authorization->isAllowed('MageOS_Workflows::view')
        ) {
            return null;
        }
        return $this->getUrl('mageos_workflows_canvas/canvas/view', [
            'workflow_id' => $execution->getWorkflowId(),
            'execution_id' => $execution->getExecutionId(),
        ]);
    }

    /**
     * @inheritDoc
     */
    protected function _prepareLayout()
    {
        $toolbar = $this->getLayout()->getBlock('page.actions.toolbar');
        if ($toolbar instanceof AbstractBlock) {
            foreach ($this->getButtons() as $name => $button) {
                $toolbar->addChild($name . '_button', Button::class, $button);
            }
        }
        return parent::_prepareLayout();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getButtons(): array
    {
        $buttons = ['back' => [
            'label' => __('Back'),
            'class' => 'back',
            'data_attribute' => ['mage-init' => ['MageOS_WorkflowsAdminUi/js/back' => [
                'url' => $this->getUrl($this->getData('back_route') ?: 'mageos_workflows/execution/index'),
            ]]],
        ]];
        if ($this->getCanvasUrl() !== null) {
            $buttons['canvas'] = [
                'label' => __('Show it in the workflow'),
                // The picture explains a run best, but something to do comes first
                'class' => $this->canRetry() || in_array($this->getState(), array_keys(RunState::WAITING_FOR), true)
                    ? ''
                    : 'primary',
                'data_attribute' => ['mage-init' => ['mage/redirect-url' => ['url' => $this->getCanvasUrl()]]],
            ];
        }
        if ($this->canCancel()) {
            $buttons['cancel'] = [
                'label' => __('Cancel run'),
                'data_attribute' => $this->getAskPost('cancel', [
                    'title' => __('Cancel this run?'),
                    'message' => __('The remaining steps won\'t run. What is done already stays.'),
                    'yes' => __('Cancel the run'),
                    'no' => __('Keep it running'),
                    'danger' => true,
                ]),
            ];
        }
        $next = $this->getNextStep();
        if ($this->canRetry()) {
            $buttons['retry'] = [
                'label' => __('Start over'),
                'class' => $next === null ? 'primary' : '',
                'data_attribute' => $this->getAskPost('retry', [
                    'title' => __('Start over?'),
                    'message' => __(
                        'The workflow starts at its first step with the data of this run. '
                        . 'Steps that worked run again, too. Emails or refunds could happen twice.'
                    ),
                    'yes' => __('Start over'),
                ]),
            ];
        }
        if ($next !== null) {
            $label = $this->getStatus() === WorkflowExecutionInterface::STATUS_CANCELLED
                ? __('Continue')
                : __('Try again now');
            $buttons['resume'] = [
                'label' => $label,
                'class' => 'primary',
                'data_attribute' => $this->getAskPost('resume', [
                    'title' => $this->escapeHtml(__(
                        'Go on with "%1"?',
                        $this->stepNames->getName($next['step'], $next['title'])
                    )),
                    'message' => __(
                        'Steps that worked aren\'t repeated. '
                        . 'If you changed the workflow in the meantime, the live version is used.'
                    ),
                    'yes' => $label,
                ]),
            ];
        }
        return $buttons;
    }

    /**
     * For ask-post.js, which asks and then sends a POST
     *
     * @param array<string, mixed> $question
     * @return array<string, string>
     */
    private function getAskPost(string $action, array $question): array
    {
        // The button leaves "&quot;" as it is, which would end the text too early
        return ['mage-init' => (string) json_encode(['MageOS_WorkflowsAdminUi/js/ask-post' => [
            'url' => $this->getUrl(
                'mageos_workflows/execution/' . $action,
                ['execution_id' => $this->getExecution()?->getExecutionId()]
            ),
            'question' => array_map(
                static fn (mixed $text): mixed => $text instanceof Phrase ? (string) $text : $text,
                $question
            ),
        ]], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT)];
    }

    private function loadWorkflow(): ?WorkflowInterface
    {
        try {
            return $this->workflowRepository->getById((int) $this->getExecution()?->getWorkflowId());
        } catch (NoSuchEntityException) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getRow(): array
    {
        if ($this->row === null) {
            $connection = $this->resourceConnection->getConnection();
            $this->row = (array) $connection->fetchRow(
                $connection->select()
                    ->from($this->resourceConnection->getTableName('mageos_workflow_execution'), [
                        'execution_id', 'entity_type', 'entity_id', 'trigger_type', 'triggered_at', 'completed_at',
                        'retry_of', 'started_by', 'condition_checks',
                    ])
                    ->where('execution_id = ?', (int) $this->getExecution()?->getExecutionId())
            );
        }
        return $this->row;
    }
}
