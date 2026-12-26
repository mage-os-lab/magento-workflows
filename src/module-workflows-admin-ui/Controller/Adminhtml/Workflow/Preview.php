<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use MageOS\Workflows\Api\DefinitionValidationInterface;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * Describes the workflow in the form in plain words and checks it, without saving
 */
class Preview extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly DefinitionValidationInterface $definitionValidation
    ) {
        parent::__construct($context, $logger);
    }

    protected function respond(): array
    {
        $validation = $this->definitionValidation->validate(
            (string) $this->getStringParam('definition'),
            $this->getStringParam('conditions_serialized'),
            (string) $this->getStringParam('trigger_type'),
            (string) $this->getStringParam('trigger_ref'),
            (string) $this->getStringParam('entity_type')
        );

        return [
            'plain_language' => $validation->getPlainLanguage(),
            'messages' => $this->messagesToArray($validation->getMessages()),
        ];
    }
}
