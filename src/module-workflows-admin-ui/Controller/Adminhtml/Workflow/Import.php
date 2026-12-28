<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem\Driver\File;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;
use MageOS\WorkflowsAdminUi\Model\Import\FileImport;
use MageOS\WorkflowsAdminUi\Model\Import\ImportedPoints;
use Psr\Log\LoggerInterface;

/**
 * Creates a workflow from a file that was saved with "Save as file".
 *
 * POST workflow=<content of the file>, or an uploaded file=<…> => {"ok": true, "workflow_id": 7,
 * "url": "<editor>", "messages": ["Step \"Email the team\": is anna@example.com right for this shop?"]}
 *
 * @method \Magento\Framework\App\Request\Http getRequest()
 */
class Import extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public const MAX_BYTES = 2097152;

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly FileImport $fileImport,
        private readonly ImportedPoints $importedPoints,
        private readonly EditorUrl $editorUrl,
        private readonly File $fileDriver
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array
    {
        ['workflow_id' => $workflowId, 'points' => $points] = $this->fileImport->import($this->readFile());
        $this->importedPoints->remember($workflowId, $points);

        return [
            'ok' => true,
            'workflow_id' => $workflowId,
            'url' => $this->editorUrl->get($workflowId),
            'messages' => $points,
        ];
    }

    /**
     * @throws LocalizedException
     */
    private function readFile(): string
    {
        $text = $this->getRequest()->getParam('workflow');
        $file = $this->getRequest()->getFiles('file');
        $path = is_array($file) && is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
        if (!is_string($text) && ($path === '' || ($file['error'] ?? null) !== UPLOAD_ERR_OK)) {
            throw new LocalizedException(__('The file could not be uploaded. Try again with a smaller file.'));
        }
        if ((is_string($text) ? strlen($text) : (int) $file['size']) > self::MAX_BYTES) {
            throw new LocalizedException(__('This file is too big for a workflow.'));
        }
        return is_string($text) ? $text : $this->fileDriver->fileGetContents($path);
    }
}
