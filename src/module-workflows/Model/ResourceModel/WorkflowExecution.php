<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\ResourceModel;

use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;

class WorkflowExecution extends AbstractDb
{
    protected function _construct(): void
    {
        $this->_init('mageos_workflow_execution', 'execution_id');
    }

    /**
     * A run that is executing right now may have been cancelled in the admin. Keep
     * that, and let the executor see it.
     *
     * @inheritDoc
     */
    protected function _beforeSave(AbstractModel $object)
    {
        if (!$object->getId()) {
            $context = json_decode((string) $object->getData(WorkflowExecutionInterface::CONTEXT), true);
            $object->setData('entity_type', $context['workflow']['entity_type'] ?? null);
            $object->setData('queued_at', gmdate('Y-m-d H:i:s'));
        } elseif ($this->readStatusForUpdate((int) $object->getId()) === WorkflowExecutionInterface::STATUS_CANCELLED) {
            $object->setData(WorkflowExecutionInterface::STATUS, WorkflowExecutionInterface::STATUS_CANCELLED);
        }
        if ($object->getData(WorkflowExecutionInterface::STATUS) !== WorkflowExecutionInterface::STATUS_WAITING) {
            $object->setData(WorkflowExecutionInterface::WAITING_FOR, null);
        }
        return parent::_beforeSave($object);
    }

    private function readStatusForUpdate(int $executionId): string
    {
        $connection = $this->getConnection();

        return (string) $connection->fetchOne(
            $connection->select()
                ->from($this->getMainTable(), WorkflowExecutionInterface::STATUS)
                ->where('execution_id = ?', $executionId)
                ->forUpdate()
        );
    }
}
