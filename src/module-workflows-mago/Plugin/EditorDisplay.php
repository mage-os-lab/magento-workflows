<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Plugin;

use Magento\Framework\App\Request\Http;
use Magento\Framework\App\RequestInterface;
use MageOS\WorkflowsAdminUi\Model\SetupPage;
use MagoAssistant\Mago\Api\Config\RepositoryInterface;

/**
 * The floating dock can cover canvas controls, grid actions, search and setup fields.
 */
class EditorDisplay
{
    /**
     * @param RequestInterface $request
     */
    public function __construct(private readonly RequestInterface $request)
    {
    }

    /**
     * Leave the configured display mode on all other admin pages.
     *
     * @param RepositoryInterface $subject
     * @param string $result
     * @return string
     */
    public function afterGetDisplayMode(RepositoryInterface $subject, string $result): string
    {
        $module = $this->request->getModuleName();
        if ($module === 'mageos_workflows_canvas') {
            return RepositoryInterface::DISPLAY_MODE_BUTTON;
        }
        if (!$this->request instanceof Http) {
            return $result;
        }
        if ($this->request->getFullActionName() === 'adminhtml_system_config_edit'
            && SetupPage::isRequested($this->request)
        ) {
            return RepositoryInterface::DISPLAY_MODE_BUTTON;
        }
        if ($module === 'mageos_workflows') {
            $controller = $this->request->getControllerName();
            if (in_array($controller, ['help', 'template'], true)
                || ($controller === 'execution' && in_array($this->request->getActionName(), ['index', 'view'], true))
                || ($controller === 'workflow' && $this->request->getActionName() === 'index')
            ) {
                return RepositoryInterface::DISPLAY_MODE_BUTTON;
            }
        }
        return $result;
    }
}
