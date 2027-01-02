<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml\Workflow\Edit;

use Magento\Backend\Block\Widget\Context;

/**
 * What the buttons of the form need. They are declared in mageos_workflows_form.xml: only buttons
 * of the form component get the IDs that Magento_Ui/js/form/adapter looks for.
 */
abstract class GenericButton
{
    public function __construct(
        protected readonly Context $context
    ) {
    }

    /**
     * Null on the new-workflow form.
     */
    public function getWorkflowId(): ?int
    {
        $id = (int) $this->context->getRequest()->getParam('workflow_id');
        return $id ?: null;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function getUrl(string $route = '', array $params = []): string
    {
        return $this->context->getUrlBuilder()->getUrl($route, $params);
    }

    protected function isAllowed(string $resource): bool
    {
        return $this->context->getAuthorization()->isAllowed($resource);
    }
}
