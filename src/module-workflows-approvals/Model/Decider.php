<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\AuthorizationInterface;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;

/**
 * Whether the signed-in user may decide: with the permission, and if the approval names a
 * person or a role, only this person or people with the role
 */
class Decider
{
    private const PERMISSION = 'MageOS_WorkflowsApprovals::approvals_decide';

    /** @var array<string, bool> */
    private array $answers = [];

    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly Assignee $assignee,
        private readonly Session $session
    ) {
    }

    public function mayDecide(?string $role, ?string $username, ?int $userId): bool
    {
        return $this->authorization->isAllowed(self::PERMISSION)
            && $this->answers[$role . "\n" . $username . "\n" . $userId] ??= $this->assignee->includes(
                ApprovalInterface::DECIDER_ADMIN,
                (string) $this->session->getUser()?->getId(),
                $role,
                $username,
                $userId
            );
    }
}
