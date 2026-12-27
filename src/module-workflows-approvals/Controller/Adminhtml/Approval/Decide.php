<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Controller\Adminhtml\Approval;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use MageOS\WorkflowsApprovals\Api\ApprovalRepositoryInterface;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use MageOS\WorkflowsApprovals\Model\ApprovalService;
use MageOS\WorkflowsApprovals\Model\DecisionEffects;
use MageOS\WorkflowsApprovals\Model\Exception\ApprovalDecisionException;
use MageOS\WorkflowsApprovals\Model\GateConfigReader;
use Psr\Log\LoggerInterface;

/**
 * Yes or no to an approval, from its page, from the page of the run or from the list
 */
class Decide extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_WorkflowsApprovals::approvals_decide';

    public function __construct(
        Action\Context $context,
        private readonly ApprovalService $approvalService,
        private readonly ApprovalRepositoryInterface $approvalRepository,
        private readonly GateConfigReader $gateConfigReader,
        private readonly DecisionEffects $effects,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $uuid = (string) $this->getRequest()->getParam('uuid');
        $decision = (string) $this->getRequest()->getParam('decision');
        $payload = $this->getRequest()->getParam('payload', []);
        $payload = is_array($payload) ? $payload : [];

        $adminUserId = (string) ($this->_auth->getUser()?->getId() ?? '');

        try {
            $result = $this->approvalService->decide(
                $uuid,
                $decision,
                $this->getText('note'),
                $payload,
                'admin',
                $adminUserId,
                $this->getText('internal_note')
            );
            $this->addMessage($uuid, $decision, $result->getExecutionId());
        } catch (ApprovalDecisionException $e) {
            if (in_array($e->getApprovalCode(), [
                ApprovalDecisionException::CODE_ALREADY_DECIDED,
                ApprovalDecisionException::CODE_EXECUTION_GONE,
            ], true)) {
                $this->messageManager->addWarningMessage($e->getMessage());
            } else {
                $this->messageManager->addErrorMessage($e->getMessage());
                return $this->redirectTo('mageos_workflows_approvals/approval/view', ['uuid' => $uuid]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('An approval could not be decided: ' . $e->getMessage(), ['exception' => $e]);
            $this->messageManager->addErrorMessage(__('The decision could not be saved. Please try again.'));
            return $this->redirectTo('mageos_workflows_approvals/approval/view', ['uuid' => $uuid]);
        }
        $executionId = (int) $this->getRequest()->getParam('execution_id');

        return $executionId > 0
            ? $this->redirectTo('mageos_workflows/execution/view', ['execution_id' => $executionId])
            : $this->redirectTo('mageos_workflows_approvals/approval/index');
    }

    private function getText(string $name): ?string
    {
        $text = $this->getRequest()->getParam($name);

        return is_string($text) && trim($text) !== '' ? $text : null;
    }

    /**
     * What was decided and what the workflow does now
     */
    private function addMessage(string $uuid, string $decision, int $executionId): void
    {
        $approval = $this->approvalRepository->getByUuid($uuid);
        $isApproved = $decision === ApprovalInterface::STATUS_APPROVED;
        $definition = $this->gateConfigReader->getDefinition($executionId);
        $effect = $definition === null ? '' : $this->effects->get(
            $definition,
            $approval->getStepKey(),
            $isApproved ? DecisionEffects::APPROVED : DecisionEffects::REJECTED
        );
        $this->messageManager->addComplexSuccessMessage('mageosWorkflowsLink', [
            'text' => trim(
                ($isApproved
                    ? __('You approved "%1".', $approval->getTitle())
                    : __('You rejected "%1".', $approval->getTitle()))
                . ' ' . ($effect === '' ? '' : __('What happens now: %1.', $effect))
            ),
            'label' => (string) __('Show the run'),
            'url' => $this->getUrl('mageos_workflows/execution/view', ['execution_id' => $executionId]),
        ]);
    }

    /**
     * @param array<string, int|string> $params
     */
    private function redirectTo(string $path, array $params = []): Redirect
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);

        return $redirect->setPath($path, $params);
    }
}
