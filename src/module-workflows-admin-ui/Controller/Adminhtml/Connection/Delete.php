<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Connection;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use MageOS\Workflows\Model\Connection\ConnectionManager;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Model\Connection\ConnectionUsage;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * Removes a key or account: POST name, confirmed=1 => {"message"}.
 * Without confirmation return 409 and the list visible to this role.
 */
class Delete extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::secrets';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly ConnectionManager $connectionManager,
        private readonly ConnectionStore $connectionStore,
        private readonly ConnectionUsage $usage
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array|Json
    {
        $connection = $this->connectionManager->get((string) $this->getStringParam('name'));
        $workflows = array_column($this->usage->getWorkflowsUsing($connection->name), 'name');
        if ($workflows !== [] && !$this->getIntParam('confirmed')) {
            if (!$this->_authorization->isAllowed('MageOS_Workflows::view')
                && !$this->_authorization->isAllowed('MageOS_Workflows::manage')
            ) {
                return $this->json([
                    'error' => (string) __(
                        'Steps that use "%1" will stop working. Replace the connection to keep them running.',
                        $connection->name
                    ),
                    'workflows' => [],
                ], 409);
            }
            return $this->json([
                'error' => (string) __(
                    'These workflows use "%1" and will fail without it: %2',
                    $connection->name,
                    implode(', ', $workflows)
                ),
                'workflows' => $workflows,
            ], 409);
        }
        $this->connectionStore->delete($connection->name);

        return ['message' => (string) __('"%1" was removed.', $connection->name)];
    }
}
