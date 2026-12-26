<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Execution;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Queue\LostRuns;
use Psr\Log\LoggerInterface;

/**
 * Lets runs go on that got stuck more than a day ago, or ends them. One, or all without an ID.
 */
class Lost extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manual_run';

    /** More than that take too long for one click. The list then still shows the rest. */
    private const MAX_RUNS = 1000;

    public function __construct(
        Action\Context $context,
        private readonly LostRuns $lostRuns,
        private readonly RunControl $runControl,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create()->setPath('*/workflow/index');
        $executionId = (int) $this->getRequest()->getParam('execution_id');
        $decision = $this->getRequest()->getParam('decision');
        if (!in_array($decision, ['start', 'end'], true)) {
            return $redirect;
        }
        $isStart = $decision === 'start';
        $old = array_map('intval', array_column($this->lostRuns->getOld(self::MAX_RUNS), 'execution_id'));
        $done = 0;
        try {
            foreach ($executionId > 0 ? array_intersect($old, [$executionId]) : $old as $id) {
                $done += (int) ($isStart ? $this->lostRuns->start($id) : $this->runControl->cancel($id));
            }
            if ($done > 0) {
                $this->messageManager->addSuccessMessage((string) match (true) {
                    $isStart => $done === 1
                        ? __('The run starts in a moment.')
                        : __('%1 runs start in a moment.', $done),
                    default => $done === 1 ? __('The run was ended.') : __('%1 runs were ended.', $done),
                });
            } else {
                $this->messageManager->addNoticeMessage(__('This was done already.'));
            }
        } catch (\Throwable $e) {
            $this->logger->error('Stuck runs could not be started: ' . $e->getMessage(), ['exception' => $e]);
            $this->messageManager->addErrorMessage(__(
                'The queue of this shop can\'t be reached, so the runs can\'t start. Ask your developer to check it.'
            ));
        }
        return $redirect;
    }
}
