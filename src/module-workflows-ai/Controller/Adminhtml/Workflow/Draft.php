<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use MageOS\Workflows\Model\Connection\ServiceException;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use MageOS\WorkflowsAi\Model\Draft\DraftFailedException;
use MageOS\WorkflowsAi\Model\Draft\DraftWriter;
use Psr\Log\LoggerInterface;

/**
 * Turns {prompt, current} into a workflow for the editor to show. "current" is
 * JSON with the fields of workflow/saveJson, or missing. Stores nothing.
 */
class Draft extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly DraftWriter $draftWriter
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array|Json
    {
        // The AI can take a minute, and the merchant may go on working meanwhile
        $this->releaseSession();
        $posted = $this->getStringParam('current') ?? 'null';
        $current = json_decode($posted, true);
        if (!is_array($current) && trim($posted) !== 'null') {
            $current = []; // broken, and that must not become a new workflow
        }
        try {
            $draft = $this->draftWriter->write(
                (string) $this->getStringParam('prompt'),
                is_array($current) ? $current : null
            );
        } catch (DraftFailedException|ServiceException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        return ['ok' => true] + ['messages' => $this->messagesToArray($draft['messages'])] + $draft;
    }
}
