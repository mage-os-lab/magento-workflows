<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Json;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;

/**
 * Supplies only the signed-in user's address, on request, without sending mail.
 */
class MyEmail extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public static function isAvailable(AuthorizationInterface $acl): bool
    {
        return $acl->isAllowed(self::ADMIN_RESOURCE) && $acl->isAllowed('MageOS_Workflows::action_notify');
    }

    /**
     * @inheritDoc
     */
    protected function _isAllowed(): bool
    {
        return self::isAvailable($this->_authorization);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): Json
    {
        $email = trim((string) $this->_auth->getUser()?->getEmail());
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->failure(422, __('Check the email address in your admin account or enter one here.'));
        }
        $result = $this->json(['email' => $email]);
        $result->setHeader('Cache-Control', 'private, no-store', true);
        return $result;
    }
}
