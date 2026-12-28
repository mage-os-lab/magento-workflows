<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Controller\Adminhtml\Approval;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Ui\Component\MassAction\Filter;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use MageOS\WorkflowsApprovals\Model\Exception\MassDecideCapExceededException;
use MageOS\WorkflowsApprovals\Model\MassDecideProcessor;
use MageOS\WorkflowsApprovals\Model\ResourceModel\Approval\CollectionFactory;

/**
 * One decision for the selected approvals, up to the limit in the configuration
 */
abstract class AbstractMassDecide extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_WorkflowsApprovals::approvals_decide';

    private const CONFIG_CAP = 'mageos_workflows/guards/approval_mass_decide_cap';
    private const DEFAULT_CAP = 200;

    public function __construct(
        Action\Context $context,
        private readonly Filter $filter,
        private readonly CollectionFactory $collectionFactory,
        private readonly MassDecideProcessor $massDecideProcessor,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
        parent::__construct($context);
    }

    abstract protected function getDecision(): string;

    public function execute(): Redirect
    {
        /** @var Redirect $resultRedirect */
        $resultRedirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        $resultRedirect->setPath('mageos_workflows_approvals/approval/index');

        $collection = $this->filter->getCollection($this->collectionFactory->create());
        /** @var ApprovalInterface[] $tasks */
        $tasks = $collection->getItems();

        $adminUserId = (string) ($this->_auth->getUser()?->getId() ?? '');
        $cap = (int) $this->scopeConfig->getValue(self::CONFIG_CAP);
        if ($cap <= 0) {
            $cap = self::DEFAULT_CAP;
        }

        try {
            $result = $this->massDecideProcessor->process(
                $tasks,
                $this->getDecision(),
                $this->getText('note'),
                'admin',
                $adminUserId,
                $cap,
                $this->getText('internal_note')
            );
        } catch (MassDecideCapExceededException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $resultRedirect;
        }

        $message = $result->toMessage($this->getDecision());
        if ($result->getDecided() > 0 && $result->getLeftOut() === 0) {
            $this->messageManager->addSuccessMessage($message);
        } else {
            $this->messageManager->addWarningMessage($message);
        }
        return $resultRedirect;
    }

    private function getText(string $name): ?string
    {
        $text = $this->getRequest()->getParam($name);

        return is_string($text) && trim($text) !== '' ? $text : null;
    }
}
