<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use MageOS\Workflows\Model\Lifecycle\FormerOwners;

/**
 * Keeps the workflows of people who left. Nothing about them changes, the health
 * notice just stops asking.
 */
class TakeOver extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::enable';

    public function __construct(
        Action\Context $context,
        private readonly FormerOwners $formerOwners
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute(): Redirect
    {
        $count = $this->formerOwners->takeOver();
        if ($count > 0) {
            $this->messageManager->addSuccessMessage((string) ($count === 1
                ? __('1 workflow keeps running.')
                : __('%1 workflows keep running.', $count)));
        } else {
            $this->messageManager->addNoticeMessage(__('This was done already.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
