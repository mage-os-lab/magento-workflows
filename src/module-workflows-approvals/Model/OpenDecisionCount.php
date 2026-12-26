<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;

/**
 * How many questions wait for an admin user, without those only somebody else can decide
 */
class OpenDecisionCount
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Assignee $assignee
    ) {
    }

    public function get(int $userId): int
    {
        $connection = $this->resourceConnection->getConnection();
        $count = 0;
        foreach ($connection->fetchAll(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('mageos_workflow_approval'),
                    [
                        ApprovalInterface::ASSIGNEE_ROLE,
                        ApprovalInterface::ASSIGNEE_USER,
                        ApprovalInterface::ASSIGNEE_USER_ID,
                        'count' => new Expression('COUNT(*)'),
                    ]
                )
                ->where('status = ?', ApprovalInterface::STATUS_OPEN)
                ->group([
                    ApprovalInterface::ASSIGNEE_ROLE,
                    ApprovalInterface::ASSIGNEE_USER,
                    ApprovalInterface::ASSIGNEE_USER_ID,
                ])
        ) as $row) {
            $count += $this->assignee->includes(
                ApprovalInterface::DECIDER_ADMIN,
                (string) $userId,
                $row[ApprovalInterface::ASSIGNEE_ROLE],
                $row[ApprovalInterface::ASSIGNEE_USER],
                (int) $row[ApprovalInterface::ASSIGNEE_USER_ID]
            ) ? (int) $row['count'] : 0;
        }
        return $count;
    }
}
