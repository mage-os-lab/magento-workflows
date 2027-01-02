<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\Response\Http\FileFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Import\WorkflowExporter;

/**
 * Downloads a workflow as a file that Import and `bin/magento workflow:import` can read.
 */
class Export extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public function __construct(
        Action\Context $context,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly WorkflowExporter $exporter,
        private readonly FileFactory $fileFactory
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        try {
            $workflow = $this->workflowRepository->getById((int) $this->getRequest()->getParam('workflow_id'));
            $json = $this->exporter->toJson($workflow);
        } catch (NoSuchEntityException) {
            $this->messageManager->addErrorMessage(__('This workflow no longer exists.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/index');
        } catch (\InvalidArgumentException) {
            $this->messageManager->addErrorMessage(__('The steps of this workflow could not be read.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/index');
        }
        $name = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $workflow->getName())), '-');

        return $this->fileFactory->create(
            ($name ?: 'workflow') . '.json',
            ['type' => 'string', 'value' => $json, 'rm' => true],
            DirectoryList::VAR_DIR,
            'application/json'
        );
    }
}
