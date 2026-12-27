<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model;

use Magento\Framework\App\RequestInterface;

/**
 * Only setup pages opened from Workflows opt into its configuration layout.
 */
class SetupPage
{
    public static function isRequested(RequestInterface $request): bool
    {
        return $request->getParam('from_workflows') === '1'
            && in_array($request->getParam('section'), ['mageos_ai', 'mago', 'reports'], true);
    }
}
