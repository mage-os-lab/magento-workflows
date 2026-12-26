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
 * The dock can cover editor controls and the merchant guide's search field on small screens.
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
        if ($module === 'mageos_workflows_canvas'
            || ($module === 'mageos_workflows' && $this->request->getControllerName() === 'help')
        ) {
            return RepositoryInterface::DISPLAY_MODE_BUTTON;
        }
        return $result;
    }
}
