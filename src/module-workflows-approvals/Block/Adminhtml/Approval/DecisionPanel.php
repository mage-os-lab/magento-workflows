<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Block\Adminhtml\Approval;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Registry;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Lifecycle\Author;
use MageOS\Workflows\Model\Option\OptionSourcePool;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\WorkflowsAdminUi\Model\OptionLabel;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use MageOS\WorkflowsApprovals\Controller\Adminhtml\Approval\Decide;
use MageOS\WorkflowsApprovals\Model\Assignee;
use MageOS\WorkflowsApprovals\Model\Decider;
use MageOS\WorkflowsApprovals\Model\DecisionEffects;
use MageOS\WorkflowsApprovals\Model\DueInFormatter;
use MageOS\WorkflowsApprovals\Model\GateConfigReader;
use MageOS\WorkflowsApprovals\Model\NoteFields;
use MageOS\WorkflowsApprovals\Model\OpenTaskLookup;
use MageOS\WorkflowsApprovals\Model\Source\ApprovalStatus;

/**
 * The question, what yes and no will do, and the buttons. On top of the page of an approval,
 * and of a run that waits for a decision.
 */
class DecisionPanel extends Template
{
    private ?ApprovalInterface $approval = null;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Registry $coreRegistry,
        private readonly OpenTaskLookup $openTaskLookup,
        private readonly GateConfigReader $gateConfigReader,
        private readonly Decider $decider,
        private readonly DecisionEffects $effects,
        private readonly DueInFormatter $dueInFormatter,
        private readonly ApprovalStatus $approvalStatusSource,
        private readonly Author $author,
        private readonly Assignee $assignee,
        private readonly NoteFields $noteFields,
        private readonly HydrationProviderInterface $records,
        private readonly OptionSourcePool $optionSources,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * The one of the page, or the one the run on the page waits for
     */
    public function getApproval(): ?ApprovalInterface
    {
        return $this->approval ??= $this->coreRegistry->registry('mageos_current_approval') ?? $this->findOpen();
    }

    public function isOpen(): bool
    {
        return $this->getApproval()?->getStatus() === ApprovalInterface::STATUS_OPEN;
    }

    public function canDecide(): bool
    {
        return $this->decider->mayDecide(
            $this->getApproval()?->getAssigneeRole(),
            $this->getApproval()?->getAssigneeUser(),
            $this->getApproval()?->getAssigneeUserId()
        );
    }

    /**
     * The person or role that has to decide, empty for everybody with the permission
     */
    public function getAssignee(): string
    {
        return (string) $this->assignee->getName(
            $this->getApproval()?->getAssigneeRole(),
            $this->getApproval()?->getAssigneeUser(),
            $this->getApproval()?->getAssigneeUserId()
        );
    }

    public function getRefusal(): string
    {
        return $this->getAssignee() !== '' && $this->_authorization->isAllowed(Decide::ADMIN_RESOURCE)
            ? $this->assignee->getRefusal(
                $this->getApproval()?->getAssigneeRole(),
                $this->getApproval()?->getAssigneeUser(),
                $this->getApproval()?->getAssigneeUserId()
            )
            : (string) __('You don\'t have the permission to decide.');
    }

    /**
     * @return array<int, array{name: string, label: string, hint: string, isNeededToReject: bool}>
     */
    public function getNoteFields(): array
    {
        $approval = $this->getApproval();
        $definition = $this->gateConfigReader->getDefinition((int) $approval?->getExecutionId());

        return $definition === null
            ? []
            : $this->noteFields->get($definition, $approval->getStepKey(), $approval->getEntityType());
    }

    /**
     * What was written with the decision, by the name of the field
     *
     * @return array<string, string>
     */
    public function getNotes(): array
    {
        $approval = $this->getApproval();

        return array_filter([
            (string) __('Internal note') => (string) $approval?->getInternalNote(),
            (string) __('Note') => (string) $approval?->getDecisionNote(),
        ]);
    }

    /**
     * What happens next, by decision
     *
     * @return array{approved: string, rejected: string, expired: string}|null
     */
    public function getEffects(): ?array
    {
        $approval = $this->getApproval();
        $definition = $this->gateConfigReader->getDefinition((int) $approval?->getExecutionId());

        return $definition === null ? null : array_map(
            fn (string $decision): string => $this->effects->get($definition, $approval->getStepKey(), $decision),
            [
                'approved' => DecisionEffects::APPROVED,
                'rejected' => DecisionEffects::REJECTED,
                'expired' => DecisionEffects::EXPIRED,
            ]
        );
    }

    /**
     * Until when, like "in 6 days (Dec 31, 2026, 10:45 AM)"
     */
    public function getDeadline(): string
    {
        $dueAt = (string) $this->getApproval()?->getDueAt();

        return $dueAt === '' ? '' : $this->dueInFormatter->format($dueAt) . ' (' . $this->getTime($dueAt) . ')';
    }

    /**
     * The status of the order right now, like "On Hold". Somebody may have released it since the question was asked.
     */
    public function getOrderStatus(): string
    {
        if ($this->getApproval()?->getEntityType() !== 'sales_order' || !$this->optionSources->has('order_statuses')) {
            return '';
        }
        $order = $this->records->getEntity('sales_order', $this->getApproval()->getEntityId(), true);
        $status = (string) $order?->getData('status');
        $labels = array_column($this->optionSources->get('order_statuses')->all(), 'label', 'value');

        return (string) match ($status) {
            '' => __('This order no longer exists.'),
            default => $labels[$status] ?? $status,
        };
    }

    /**
     * How it ended, like "Approved by Dora Test, Dec 24, 2026, 10:15 AM"
     */
    public function getOutcome(): string
    {
        $approval = $this->getApproval();
        $status = OptionLabel::resolve($this->approvalStatusSource, (string) $approval?->getStatus());
        if ((string) $approval?->getDecidedByType() === '') {
            return $status;
        }
        return (string) __(
            '%1 by %2, %3',
            $status,
            $approval->getDecidedByType() === 'admin'
                ? $this->author->getFullName((int) $approval->getDecidedById())
                : Author::getLabel(Author::API),
            $this->getTime((string) $approval->getDecidedAt())
        );
    }

    /**
     * Values the workflow asks for together with the decision
     *
     * @return array<int, array{key: string, label: string, type: string, required: bool}>
     */
    public function getPayloadFields(): array
    {
        $approval = $this->getApproval();
        $fields = $approval === null
            ? null
            : $this->gateConfigReader->getPayloadFields($approval->getExecutionId(), $approval->getStepKey());
        $result = [];
        foreach ($fields ?? [] as $field) {
            if (is_array($field) && isset($field['key'], $field['label'], $field['type'])) {
                $result[] = [
                    'key' => (string) $field['key'],
                    'label' => (string) $field['label'],
                    'type' => (string) $field['type'],
                    'required' => ($field['required'] ?? false) === true,
                ];
            }
        }
        return $result;
    }

    public function getDecideUrl(): string
    {
        return $this->getUrl('mageos_workflows_approvals/approval/decide');
    }

    /**
     * Whoever decides on the page of a run comes back to it, all others to the open approvals
     */
    public function isOnPageOfRun(): bool
    {
        return $this->coreRegistry->registry('mageos_current_approval') === null;
    }

    private function getTime(string $utc): string
    {
        return $this->_localeDate->formatDateTime(
            new \DateTime($utc, new \DateTimeZone('UTC')),
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::SHORT
        );
    }

    private function findOpen(): ?ApprovalInterface
    {
        $execution = $this->coreRegistry->registry('mageos_current_execution');

        return $execution instanceof WorkflowExecutionInterface
            && $execution->getStatus() === WorkflowExecutionInterface::STATUS_WAITING
            && (string) $execution->getCurrentStep() !== ''
            && $this->_authorization->isAllowed('MageOS_WorkflowsApprovals::approvals_view')
            ? $this->openTaskLookup->findOpenTask((int) $execution->getExecutionId(), $execution->getCurrentStep())
            : null;
    }
}
