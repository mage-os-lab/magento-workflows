<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use Magento\Authorization\Model\UserContextInterface;
use MageOS\WorkflowsApprovals\Api\ApprovalManagementInterface;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalDecisionResultInterface;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;

/**
 * Decides for whoever calls the REST API: an integration or an admin user
 */
class ApprovalManagement implements ApprovalManagementInterface
{
    public function __construct(
        private readonly ApprovalService $approvalService,
        private readonly UserContextInterface $userContext
    ) {
    }

    /**
     * @inheritDoc
     */
    public function decide(
        string $uuid,
        string $decision,
        ?string $note = null,
        array $payload = []
    ): ApprovalDecisionResultInterface {
        [$actorType, $actorId] = $this->resolveActor();

        return $this->approvalService->decide($uuid, $decision, $note, $payload, $actorType, $actorId);
    }

    /**
     * @return array{0: string, 1: string} [actorType, actorId]
     */
    private function resolveActor(): array
    {
        $actorType = $this->userContext->getUserType() === UserContextInterface::USER_TYPE_INTEGRATION
            ? ApprovalInterface::DECIDER_INTEGRATION
            : ApprovalInterface::DECIDER_ADMIN;

        return [$actorType, (string) ($this->userContext->getUserId() ?? '')];
    }
}
