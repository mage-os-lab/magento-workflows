<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Plugin;

use Magento\Framework\App\RequestInterface;
use MagoAssistant\Mago\Api\Config\RepositoryInterface;

/**
 * The floating dock can cover canvas controls, grid actions and the guide's search field.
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
