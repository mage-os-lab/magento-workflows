<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Lifecycle\EditConflictException;
use MageOS\Workflows\Model\Lifecycle\IncompleteWorkflowException;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use Psr\Log\LoggerInterface;

/**
 * Changes a workflow and answers with its new state:
 * 200 {"ok": true, "workflow": {...}, "messages": [...]},
 * 409 {"conflict": {"updatedAt", "updatedBy"}} when someone else changed it,
 * 422 {"ok": false, "messages": [...]} when it isn't complete.
 */
abstract class AbstractLifecycleAction extends AbstractJsonAction implements HttpPostActionInterface
{
    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        protected readonly WorkflowLifecycle $lifecycle
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @return int ID of the changed workflow
     * @throws LocalizedException
     */
    abstract protected function change(): int;

    /**
     * @inheritDoc
     */
    protected function respond(): array|Json
    {
        try {
            $workflowId = $this->change();
        } catch (EditConflictException $e) {
            return $this->json([
                'error' => $e->getMessage(),
                'conflict' => ['updatedAt' => $e->getUpdatedAt(), 'updatedBy' => $e->getUpdatedBy()],
            ], 409);
        } catch (IncompleteWorkflowException $e) {
            return $this->json([
                'ok' => false,
                'error' => $e->getMessage(),
                'messages' => $this->messagesToArray($e->getMessages()),
            ], 422);
        }
        return [
            'ok' => true,
            'workflow' => $this->lifecycle->getState($workflowId),
            'messages' => $this->messagesToArray($this->lifecycle->getMessages($workflowId)),
        ];
    }
}
