<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Block\Adminhtml\Approval;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ResourceConnection;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use MageOS\WorkflowsApprovals\Model\Assignee;

/**
 * "This order waits for a decision", on the page of the record. The layout says which:
 * entity_type, and id_param with the name of the request parameter.
 */
class OpenDecisions extends Template
{
    private const VIEW = 'MageOS_WorkflowsApprovals::approvals_view';

    /**
     * @var array<int, array{question: string, workflow: string, assignee: string, url: string}>|null
     */
    private ?array $decisions = null;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly ResourceConnection $resourceConnection,
        private readonly Assignee $assignee,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return array<int, array{question: string, workflow: string, assignee: string, url: string}> url is empty for
     *     people who can't open approvals
     */
    public function getDecisions(): array
    {
        return $this->decisions ??= $this->load();
    }

    /**
     * For MageOS_WorkflowsApprovals/js/ask-before-unhold
     */
    public function getUnholdConfig(): string
    {
        $decision = $this->getDecisions()[0];

        return (string) json_encode(['question' => [
            'title' => __('Release this order from hold?'),
            'message' => $this->escapeHtml(__(
                'It waits for a decision: "%1". Releasing it is no answer: the workflow "%2" keeps waiting.',
                $decision['question'],
                $decision['workflow']
            )),
            'yes' => __('Release it anyway'),
        ]]);
    }

    /**
     * @return array<int, array{question: string, workflow: string, assignee: string, url: string}>
     */
    private function load(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(['approval' => $this->resourceConnection->getTableName('mageos_workflow_approval')])
                ->join(
                    ['workflow' => $this->resourceConnection->getTableName('mageos_workflow')],
                    'workflow.workflow_id = approval.workflow_id',
                    ['name']
                )
                ->where('approval.entity_type = ?', (string) $this->getData('entity_type'))
                ->where('approval.entity_id = ?', (int) $this->getRequest()->getParam((string) $this->getData('id_param')))
                ->where('approval.status = ?', ApprovalInterface::STATUS_OPEN)
                ->order('approval.approval_id')
        );
        $mayOpen = $this->_authorization->isAllowed(self::VIEW);

        return array_map(fn (array $row): array => [
            'question' => (string) $row[ApprovalInterface::TITLE],
            'workflow' => (string) $row['name'],
            'assignee' => (string) $this->assignee->getName(
                $row[ApprovalInterface::ASSIGNEE_ROLE],
                $row[ApprovalInterface::ASSIGNEE_USER],
                (int) $row[ApprovalInterface::ASSIGNEE_USER_ID]
            ),
            'url' => $mayOpen
                ? $this->getUrl('mageos_workflows_approvals/approval/view', ['uuid' => $row[ApprovalInterface::UUID]])
                : '',
        ], $rows);
    }

    /**
     * @inheritDoc
     */
    protected function _toHtml()
    {
        return $this->getDecisions() === [] ? '' : parent::_toHtml();
    }
}
