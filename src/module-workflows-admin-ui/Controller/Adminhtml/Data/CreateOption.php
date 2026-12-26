<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\AuthorizationException;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use MageOS\WorkflowsAdminUi\Model\Option\CreateForms;
use Psr\Log\LoggerInterface;

/**
 * Creates what a search field didn't find, such as a discount: POST source and the values of its form
 *   => {"value": "7", "label": "10% off"}
 */
class CreateOption extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly CreateForms $createForms
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array
    {
        $source = $this->createForms->getSource((string) $this->getStringParam('source'));
        if ($source === null) {
            throw new AuthorizationException(__('You don\'t have permission to do this.'));
        }
        $values = [];
        foreach ($source->getCreateForm() as $field) {
            $values[$field['name']] = (string) $this->getStringParam($field['name']);
        }
        return $source->create($values);
    }
}
