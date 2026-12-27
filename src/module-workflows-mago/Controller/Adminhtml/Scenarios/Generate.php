<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Controller\Adminhtml\Scenarios;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Exception\AuthorizationException;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use MageOS\WorkflowsMago\Model\ScenarioConfig;
use MageOS\WorkflowsMago\Model\ScenarioGenerator;
use Psr\Log\LoggerInterface;

/**
 * Takes a record type and one condition tree. The selected record stays in the editor.
 */
class Generate extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = ScenarioConfig::RESOURCE;

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly ScenarioConfig $config,
        private readonly ScenarioGenerator $generator
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array|Json
    {
        if (!$this->config->isAllowed()) {
            throw new AuthorizationException(__('The assistant is unavailable. You can still test manually.'));
        }
        $this->releaseSession();
        return $this->generator->generate(
            (string) $this->getStringParam('entity_type'),
            (string) $this->getStringParam('conditions_serialized')
        );
    }
}
