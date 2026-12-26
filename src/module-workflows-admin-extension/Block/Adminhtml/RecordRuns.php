<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Block\Adminhtml;

use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Model\Execution\RunSummary;
use MageOS\Workflows\Model\ResourceModel\DeletedWorkflows;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\WorkflowsAdminExtension\Model\IdleWorkflows;
use MageOS\WorkflowsAdminExtension\Model\RecordHistory;
use MageOS\WorkflowsAdminExtension\Model\StartableWorkflows;
use MageOS\WorkflowsAdminUi\Model\Execution\RecordLinks;
use MageOS\WorkflowsAdminUi\Model\Execution\RunState;
use MageOS\WorkflowsAdminUi\Model\Source\ExecutionStatus;

/**
 * "Workflow runs" on the page of an order, customer or product
 */
class RecordRuns extends RecordTab
{
    private const LIMIT = 20;

    /**
     * @var string
     */
    protected $_template = 'MageOS_WorkflowsAdminExtension::record/runs.phtml';

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly ResourceConnection $resourceConnection,
        private readonly StartableWorkflows $startableWorkflows,
        private readonly DeletedWorkflows $deletedWorkflows,
        private readonly RunSummary $runSummary,
        private readonly RecordHistory $history,
        private readonly RecordLinks $recordLinks,
        private readonly IdleWorkflows $idleWorkflows,
        private readonly PauseSwitch $pauseSwitch,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * The newest runs for this record
     *
     * @return array<int, array{name: string, state: string, label: string, note: string, started: string,
     *     url: string, record: array{label: string, url: string}|null}> record only for a customer
     */
    public function getRuns(): array
    {
        $runIds = $this->history->getRunIds($this->getEntityType(), $this->getEntityId(), self::LIMIT);
        if ($runIds === []) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(
                    ['execution' => $this->resourceConnection->getTableName('mageos_workflow_execution')],
                    ['execution_id', 'workflow_id', 'entity_type', 'entity_id', 'status', 'waiting_for', 'triggered_at']
                )
                ->joinLeft(
                    ['workflow' => $this->resourceConnection->getTableName('mageos_workflow')],
                    'workflow.workflow_id = execution.workflow_id',
                    ['name']
                )
                ->where('execution.execution_id IN (?)', $runIds, \Zend_Db::INT_TYPE)
                ->order('execution.execution_id DESC')
        );
        $deleted = $this->deletedWorkflows->getLabels(array_map('intval', array_column($rows, 'workflow_id')));
        $summaries = $this->runSummary->get($runIds);
        $records = $this->hasOtherRecords() ? $this->recordLinks->get($rows) : [];

        return array_map(function (array $row) use ($deleted, $summaries, $records): array {
            $summary = $summaries[(int) $row['execution_id']] ?? ['level' => null, 'text' => ''];
            $state = RunState::of((string) $row['status'], $row['waiting_for'], $summary['level']);

            return [
                'name' => (string) ($row['name'] ?? $deleted[(int) $row['workflow_id']] ?? ''),
                'state' => $state,
                'label' => ExecutionStatus::getLabel($state),
                'note' => $summary['text'],
                'started' => $this->getTime((string) $row['triggered_at']),
                'url' => $this->getRunPageUrl((int) $row['execution_id']),
                'record' => $records[(int) $row['execution_id']] ?? null,
            ];
        }, $rows);
    }

    /**
     * The runs of a customer are also about orders, carts and reviews
     */
    public function hasOtherRecords(): bool
    {
        return $this->getEntityType() === HydrationProviderInterface::TYPE_CUSTOMER;
    }

    /**
     * Why other workflows didn't run here, like "Hold large orders: off since Dec 24, 2026, 10:21 AM"
     *
     * @return string[]
     */
    public function getIdleWorkflows(): array
    {
        $lines = [];
        foreach ($this->idleWorkflows->get($this->getEntityType(), $this->getEntityId()) as $workflow) {
            $name = $workflow['name'];
            $since = $workflow['since'] === null ? '' : $this->getTime($workflow['since']);
            $lines[] = trim(match (true) {
                $since === '' => $workflow['isOn'] ? __('%1: on.', $name) : __('%1: off.', $name),
                $workflow['isOn'] => __('%1: on since %2.', $name, $since),
                default => __('%1: off since %2.', $name, $since),
            } . ' ' . ($workflow['trigger'] === '' ? '' : __('Starts with "%1".', $workflow['trigger'])));
        }
        return $lines;
    }

    /**
     * "Anna paused all workflows on …", also when that is over but the order came in meanwhile
     */
    public function getPauseNotice(): string
    {
        $notice = $this->pauseSwitch->getNotice();
        $createdAt = $this->history->getCreatedAt($this->getEntityType(), $this->getEntityId());
        $pause = $notice !== null || $createdAt === null ? null : $this->pauseSwitch->findPauseAt($createdAt);
        if ($pause === null) {
            return (string) $notice;
        }
        $from = $this->pauseSwitch->formatTime($pause['from']);
        $to = $this->pauseSwitch->formatTime((string) $pause['to']);

        return (string) ($this->hasOtherRecords()
            ? __('This customer signed up while all workflows were paused, from %1 to %2. So none started then.', $from, $to)
            : __('This order came in while all workflows were paused, from %1 to %2. So none started then.', $from, $to));
    }

    /**
     * @return array<int, string>
     */
    public function getStartableWorkflows(): array
    {
        return $this->getEntityId() > 0 && !$this->pauseSwitch->isPaused()
            ? $this->startableWorkflows->get($this->getEntityType())
            : [];
    }

    public function getRunUrl(): string
    {
        return $this->getUrl('mageos_workflows/workflow/run');
    }

    /**
     * @inheritDoc
     */
    public function getTabLabel()
    {
        return __('Workflow runs');
    }
}
