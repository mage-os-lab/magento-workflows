<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use MageOS\Workflows\Model\DryRun\DryRunService;
use MageOS\Workflows\Model\Lifecycle\WorkflowFields;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Lookup\TriggerRecordsPool;
use Psr\Log\LoggerInterface;

/**
 * Records to test a workflow with.
 *
 * GET ?entity_type&trigger_ref&q => {"items": [{id, label, hint, payload}]}, the
 * newest without a query. With a trigger these are records it can start with.
 * payload holds the values the event adds, to be sent with the test.
 *
 * POST the fields of AbstractTestAction => the newest, the first one the posted
 * workflow runs for in front.
 *
 * @method \Magento\Framework\App\Request\Http getRequest()
 */
class EntitySearch extends AbstractTestAction implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::dry_run';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly TriggerRecordsPool $triggerRecordsPool,
        private readonly RecordAccess $recordAccess,
        private readonly DryRunService $dryRunService,
        private readonly WorkflowFields $fields
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array|Json
    {
        $this->releaseSession();
        if ($this->getRequest()->isPost()) {
            $fields = $this->fields->normalize($this->getRequest()->getPostValue());

            return ['items' => $this->dryRunService->getRecords($this->getTestRequest($fields))];
        }
        $entityType = (string) $this->getStringParam('entity_type');
        $this->recordAccess->assertAllowed($entityType);

        return ['items' => $this->triggerRecordsPool->search(
            $entityType,
            (string) $this->getStringParam('trigger_ref'),
            (string) $this->getStringParam('q')
        )];
    }
}
