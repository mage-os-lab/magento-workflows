<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Controller\Adminhtml\Data;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use MageOS\WorkflowsCanvas\Model\RunPath;
use Psr\Log\LoggerInterface;

/**
 * GET ?execution_id => what the picture of a run shows, see RunPath
 */
class ExecutionSteps extends AbstractJsonAction implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::view';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly RunPath $runPath
    ) {
        parent::__construct($context, $logger);
    }

    protected function respond(): array|Json
    {
        $this->releaseSession();
        try {
            return $this->runPath->get((int) $this->getIntParam('execution_id'));
        } catch (NoSuchEntityException) {
            return $this->failure(404, __('This run no longer exists. Old runs are deleted after a while.'));
        }
    }
}
