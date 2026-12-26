<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Block\Adminhtml;

use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Model\Execution\RunAccess;
use MageOS\Workflows\Model\ResourceModel\DeletedWorkflows;
use MageOS\WorkflowsAdminExtension\Model\RecordHistory;

/**
 * "Workflow emails": which emails workflows sent because of an order, or to a customer
 */
class RecordEmails extends RecordTab
{
    private const LIMIT = 50;

    /**
     * @var string
     */
    protected $_template = 'MageOS_WorkflowsAdminExtension::record/emails.phtml';

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly RecordHistory $history,
        private readonly ResourceConnection $resourceConnection,
        private readonly DeletedWorkflows $deletedWorkflows,
        private readonly RunAccess $runAccess,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * The newest emails
     *
     * @return array<int, array{sent: string, recipient: string, isToCustomer: bool, subject: string,
     *     workflow: string, url: string}>
     */
    public function getEmails(): array
    {
        $emails = $this->history->getEmails($this->getEntityType(), $this->getEntityId(), self::LIMIT);
        $executionIds = array_values(array_unique(array_column($emails, 'execution_id')));
        $names = $this->getWorkflowNames($executionIds);
        // Both can come from other records the run worked with
        $hidden = array_fill_keys($this->runAccess->findHidden($executionIds), [
            'recipient' => '',
            'is_to_customer' => false,
            'subject' => (string) __('You don\'t have the permission to see this.'),
        ]);
        $emails = array_map(
            static fn (array $email): array => ($hidden[$email['execution_id']] ?? []) + $email,
            $emails
        );

        return array_map(fn (array $email): array => [
            'sent' => $this->getTime($email['sent_at']),
            'recipient' => $email['recipient'],
            'isToCustomer' => $email['is_to_customer'],
            'subject' => $email['subject'],
            'workflow' => $names[$email['execution_id']] ?? '',
            'url' => $this->getRunPageUrl($email['execution_id']),
        ], $emails);
    }

    /**
     * @inheritDoc
     */
    public function getTabLabel()
    {
        return __('Workflow emails');
    }

    /**
     * @param int[] $executionIds
     * @return array<int, string> by execution ID
     */
    private function getWorkflowNames(array $executionIds): array
    {
        if ($executionIds === []) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        $runs = $connection->fetchAll(
            $connection->select()
                ->from(
                    ['execution' => $this->resourceConnection->getTableName('mageos_workflow_execution')],
                    ['execution_id', 'workflow_id']
                )
                ->joinLeft(
                    ['workflow' => $this->resourceConnection->getTableName('mageos_workflow')],
                    'workflow.workflow_id = execution.workflow_id',
                    ['name']
                )
                ->where('execution.execution_id IN (?)', $executionIds, \Zend_Db::INT_TYPE)
        );
        $deleted = $this->deletedWorkflows->getLabels(array_map('intval', array_column($runs, 'workflow_id')));

        return array_map(
            static fn (array $run): string => (string) ($run['name'] ?? $deleted[(int) $run['workflow_id']] ?? ''),
            array_column($runs, null, 'execution_id')
        );
    }
}
