<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\UrlInterface;

/**
 * Where a workflow opens: in the visual editor if its module is on, else in the classic form.
 */
class EditorUrl
{
    public function __construct(
        private readonly UrlInterface $urlBuilder,
        private readonly ModuleManager $moduleManager,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * @param string $entityType what a new workflow is about
     * @return string empty when the user may not open it
     */
    public function get(?int $workflowId = null, string $entityType = ''): string
    {
        $params = $workflowId !== null
            ? ['workflow_id' => $workflowId]
            : array_filter(['entity_type' => $entityType]);
        if ($this->authorization->isAllowed('MageOS_Workflows::manage')) {
            return $this->urlBuilder->getUrl(
                $this->hasVisualEditor() ? 'mageos_workflows_canvas/canvas/edit' : 'mageos_workflows/workflow/edit',
                $params
            );
        }
        return $workflowId !== null && $this->hasVisualEditor()
            ? $this->urlBuilder->getUrl('mageos_workflows_canvas/canvas/view', $params)
            : '';
    }

    /**
     * The same preview from the gallery, the help page and other entry points.
     */
    public function getTemplate(string $code, bool $compatible = true): string
    {
        if (!$this->authorization->isAllowed('MageOS_Workflows::manage')) {
            return '';
        }
        return $compatible && $this->hasVisualEditor()
            ? $this->urlBuilder->getUrl('mageos_workflows_canvas/canvas/edit', ['template' => $code])
            : $this->urlBuilder->getUrl('mageos_workflows/template/view', ['code' => $code]);
    }

    public function hasVisualEditor(): bool
    {
        return $this->moduleManager->isEnabled('MageOS_WorkflowsCanvas');
    }
}
