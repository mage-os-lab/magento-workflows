<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml\Workflow;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Phrase;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\WorkflowsAdminUi\Model\Execution\RunState;
use MageOS\WorkflowsAdminUi\Model\Source\RunPeriod;

/**
 * Above the workflows: what ran today, what went wrong and what waits for a decision.
 * Each number opens exactly the runs it counts.
 */
class Overview extends Template
{
    private const CONFIG_ERROR_EMAIL = 'mageos_workflows/notifications/error_email';

    /**
     * @param string $decisionsRoute page with the open decisions, set by the package for approvals
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly ResourceConnection $resourceConnection,
        private readonly RunPeriod $runPeriod,
        private readonly string $decisionsRoute = '',
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return array<string, array{count: int, label: Phrase, url: string}>
     */
    public function getNumbers(): array
    {
        $today = $this->count([
            'status IN (?)' => [
                ...RunControl::OPEN_STATUSES,
                ...RunControl::RETRY_STATUSES,
                WorkflowExecutionInterface::STATUS_COMPLETE,
            ],
            'triggered_at >= ?' => $this->runPeriod->getStart(RunPeriod::TODAY),
        ]);
        $failed = $this->count([
            'status = ?' => WorkflowExecutionInterface::STATUS_FAILED,
            'triggered_at >= ?' => $this->runPeriod->getStart(RunPeriod::WEEK),
        ]);
        $retrying = $this->countWaitingFor(RunState::RETRYING);
        $decisions = $this->countWaitingFor(RunState::DECISION);

        return array_filter([
            'today' => [
                'count' => $today,
                'label' => $today === 1 ? __('run today') : __('runs today'),
                'url' => $today === 0 ? '' : $this->getRunsUrl(['period' => RunPeriod::TODAY]),
            ],
            'failed' => [
                'count' => $failed,
                'label' => __('failed in the last 7 days'),
                'url' => $failed === 0 ? '' : $this->getRunsUrl([
                    'status' => [WorkflowExecutionInterface::STATUS_FAILED],
                    'period' => RunPeriod::WEEK,
                ]),
            ],
            'retrying' => $retrying === 0 ? null : [
                'count' => $retrying,
                'label' => __('being tried again after an error'),
                'url' => $this->getRunsUrl(['status' => [RunState::RETRYING]]),
            ],
            'decision' => $decisions === 0 ? null : [
                'count' => $decisions,
                'label' => $decisions === 1 ? __('waits for a decision') : __('wait for a decision'),
                'url' => $this->decisionsRoute !== ''
                    && $this->_authorization->isAllowed('MageOS_WorkflowsApprovals::approvals_view')
                    ? $this->getUrl($this->decisionsRoute)
                    : $this->getRunsUrl(['status' => [RunState::DECISION]]),
            ],
        ]);
    }

    /**
     * Where to say who hears about errors. Empty when someone does, or for people who can't change it.
     */
    public function getErrorEmailUrl(): string
    {
        return trim((string) $this->_scopeConfig->getValue(self::CONFIG_ERROR_EMAIL)) === ''
            && $this->_authorization->isAllowed('MageOS_Workflows::manage')
            && $this->_authorization->isAllowed('Magento_Config::config')
            ? $this->getUrl('adminhtml/system_config/edit', ['section' => 'mageos_workflows'])
                . '#mageos_workflows_notifications-link'
            : '';
    }

    private function countWaitingFor(string $state): int
    {
        return $this->count([
            'waiting_for = ?' => RunState::WAITING_FOR[$state],
            'status = ?' => WorkflowExecutionInterface::STATUS_WAITING,
        ]);
    }

    /**
     * @param array<string, mixed> $conditions
     */
    private function count(array $conditions): int
    {
        $connection = $this->resourceConnection->getConnection();
        /** @var Select $select */
        $select = $connection->select()
            ->from(
                $this->resourceConnection->getTableName('mageos_workflow_execution'),
                [new Expression('COUNT(*)')]
            )
            ->where('mode = ?', WorkflowExecutionInterface::MODE_LIVE);
        foreach ($conditions as $condition => $value) {
            $select->where($condition, $value);
        }
        return (int) $connection->fetchOne($select);
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function getRunsUrl(array $filters): string
    {
        return $this->getUrl('mageos_workflows/execution/index', ['_query' => ['filters' => $filters]]);
    }
}
