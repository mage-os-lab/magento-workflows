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
use MageOS\Workflows\Model\Connection\ConnectionTypePool;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * Connects an account or stores a key: POST type, name, value => {"name", "message"}.
 * With replace=1 an existing one gets the new value. The answer never contains it.
 */
class Save extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::secrets';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly ConnectionManager $connectionManager,
        private readonly ConnectionTypePool $types
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @return array<string, string>
     */
    protected function respond(): array
    {
        $name = (string) $this->getStringParam('name');
        $value = (string) $this->getStringParam('value');
        if ($this->getIntParam('replace')) {
            $name = $this->connectionManager->get($name)->name;
            $newAccount = $this->connectionManager->replace($name, $value);

            return [
                'name' => $name,
                'message' => (string) ($newAccount === ''
                    ? __('"%1" uses the new access from now on.', $name)
                    : __(
                        '"%1" belongs to another account now: %2 Check the workflows that use it.',
                        $name,
                        rtrim($newAccount, '.') . '.'
                    )),
            ];
        }
        $type = (string) $this->getStringParam('type');
        $name = $this->connectionManager->connect($name, $type, $value);
        $service = $this->types->get($type)?->getLabel();

        return [
            'name' => $name,
            'message' => (string) ($service === null
                ? __('"%1" is stored.', $name)
                : __('Saved the connection "%1" for %2.', $name, $service)),
        ];
    }
}
