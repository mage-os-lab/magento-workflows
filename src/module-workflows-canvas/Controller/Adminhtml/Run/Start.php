<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Controller\Adminhtml\Run;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Lookup\TriggerRecordsPool;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * Starts the live workflow without leaving the editor, which then shows the path of the run.
 *
 * POST workflow_id, entity_id => {"ok": true, "run": {"id": 53, "url": "<page of the run>"}}
 *
 * A record from data/entitySearch can have a payload, such as the stars of a review. It comes along
 * with the q it was found with. It only says which of the records is meant: the run gets the values
 * of the shop.
 */
class Start extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manual_run';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly RunControl $runControl,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly TriggerRecordsPool $triggerRecordsPool
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array
    {
        $workflow = $this->workflowRepository->getById($this->getWorkflowId());
        $entityId = $this->getIntParam('entity_id');
        $executionId = $this->runControl->start(
            (int) $workflow->getWorkflowId(),
            $entityId,
            $this->getEventValues($workflow, $entityId)
        );

        return ['ok' => true, 'run' => [
            'id' => $executionId,
            'url' => $this->getUrl('mageos_workflows/execution/view', ['execution_id' => $executionId]),
        ]];
    }

    /**
     * @return array<string, mixed>
     * @throws LocalizedException
     */
    private function getEventValues(WorkflowInterface $workflow, ?int $entityId): array
    {
        $chosen = json_decode((string) $this->getStringParam('payload'), true);
        if (!is_array($chosen) || $chosen === []) {
            return [];
        }
        $offered = $this->triggerRecordsPool->search(
            $workflow->getEntityType(),
            $workflow->getTriggerRef(),
            (string) $this->getStringParam('q')
        );
        foreach ($offered as $record) {
            // Loose, because a number can lose its ".0" on the way
            if ($record['id'] === $entityId && $record['payload'] == $chosen) {
                return $record['payload'];
            }
        }
        throw new LocalizedException(__('What you chose has changed in the meantime. Please choose it again.'));
    }
}
