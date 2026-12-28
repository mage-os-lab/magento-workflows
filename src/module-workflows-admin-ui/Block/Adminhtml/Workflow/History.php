<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml\Workflow;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Registry;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\ResourceModel\WorkflowRevision;
use MageOS\WorkflowsAdminUi\Model\Workflow\RevisionHistory;

/**
 * The versions of a workflow below its form: a sentence for the current one and one for each
 * earlier one. Empty for a new workflow.
 */
class History extends Template
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Registry $coreRegistry,
        private readonly WorkflowRevision $revisionResource,
        private readonly RevisionHistory $revisionHistory,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getWorkflow(): ?WorkflowInterface
    {
        $workflow = $this->coreRegistry->registry('mageos_current_workflow');
        return $workflow instanceof WorkflowInterface ? $workflow : null;
    }

    /**
     * The workflow's current plain-language sentence, or '' when there is no
     * workflow being edited (new-workflow form).
     */
    public function getCurrentSentence(): string
    {
        $workflow = $this->getWorkflow();
        return $workflow === null ? '' : $this->revisionHistory->getCurrentSentence($workflow);
    }

    /**
     * Archived revisions, newest first, each with a plain-language rendering
     * of that revision's definition/conditions.
     *
     * @return array<int, array{version: int, created_at: ?string, sentence: string}>
     */
    public function getRevisionEntries(): array
    {
        $workflow = $this->getWorkflow();
        $workflowId = $workflow?->getWorkflowId();
        if ($workflow === null || $workflowId === null) {
            return [];
        }

        $rows = $this->revisionResource->getRevisions($workflowId);
        return $this->revisionHistory->buildEntries($workflow, $rows);
    }
}
