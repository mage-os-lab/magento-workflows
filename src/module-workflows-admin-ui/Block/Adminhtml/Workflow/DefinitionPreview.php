<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml\Workflow;

use Magento\Backend\Block\Template;
use MageOS\Workflows\Api\Data\DefinitionValidationResultInterface;
use MageOS\Workflows\Api\Data\ValidationMessageInterface;
use MageOS\Workflows\Api\DefinitionValidationInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;

/**
 * The summary of the workflow in the form, and what is wrong with it. The button
 * "Refresh the summary" asks the Preview controller.
 */
class DefinitionPreview extends Template
{
    /**
     * @var string
     */
    protected $_template = 'MageOS_WorkflowsAdminUi::workflow/definition_preview.phtml';

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Template\Context $context,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly DefinitionValidationInterface $definitionValidation,
        private readonly WorkflowLifecycle $lifecycle,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * The saved workflow's validation result for the initial (server) render,
     * or null on the new-workflow form / when the record cannot be loaded.
     */
    public function getInitialResult(): ?DefinitionValidationResultInterface
    {
        $workflowId = (int) $this->getRequest()->getParam('workflow_id');
        if ($workflowId === 0) {
            return null;
        }
        try {
            $workflow = $this->workflowRepository->getById($workflowId);
            if ($workflow->getVersion() === 0) {
                // The form shows the draft, too
                $draft = $this->lifecycle->getEditableFields($workflow);
                return $this->definitionValidation->validate(
                    $draft['definition'],
                    $draft['conditions_serialized'] ?: null,
                    $draft['trigger_type'],
                    $draft['trigger_ref'],
                    $draft['entity_type']
                );
            }
            $definition = (string) $workflow->getDefinition();
            if (trim($definition) === '') {
                return null;
            }
            return $this->definitionValidation->validate(
                $definition,
                $workflow->getConditionsSerialized(),
                $workflow->getTriggerType(),
                $workflow->getTriggerRef(),
                $workflow->getEntityType()
            );
        } catch (\Throwable $e) {
            // The form has to work without the summary. Also after an \Error: that would
            // leave the whole form empty, because this is part of its JSON.
            $this->_logger->error('The summary of a workflow failed: ' . $e->getMessage(), ['exception' => $e]);
            return null;
        }
    }

    public function getRefreshUrl(): string
    {
        return $this->getUrl('mageos_workflows/workflow/preview');
    }

    /**
     * Display label for a finding's severity.
     */
    public function getSeverityLabel(string $severity): \Magento\Framework\Phrase
    {
        return $severity === ValidationMessageInterface::SEVERITY_ERROR ? __('Error') : __('Warning');
    }
}
