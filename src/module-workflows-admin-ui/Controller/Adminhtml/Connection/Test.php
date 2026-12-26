<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Connection;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use MageOS\Workflows\Model\Connection\ConnectionManager;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * Asks the service whether the stored access still works: POST name => {"message"}
 */
class Test extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::secrets';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly ConnectionManager $connectionManager
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @return array<string, string>
     */
    protected function respond(): array
    {
        $service = $this->connectionManager->test((string) $this->getStringParam('name'));

        return ['message' => (string) __('The connection check for %1 passed.', $service->getLabel())];
    }
}
