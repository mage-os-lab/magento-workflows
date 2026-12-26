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
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Variable\VariableCatalog;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * The values a workflow can use, with samples from a real entity: the one the
 * client asks for, or else the newest. Real data needs the dry-run permission;
 * without it the samples are examples.
 *
 * With a definition and a step_key the list also has what only this step can
 * use: the results of the steps before it and the current item of its loop.
 * Send those by POST, a definition can be long.
 *
 * GET|POST ?trigger_type&trigger_ref&entity_type[&entity_id][&definition&step_key]
 *   => {variables: [...], entity_id: int|null, recent: [{id, label}]}
 */
class Variables extends AbstractJsonAction implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::view';

    private const RESOURCE_REAL_DATA = 'MageOS_Workflows::dry_run';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly VariableCatalog $variableCatalog,
        private readonly EntityLookupPool $entityLookupPool,
        private readonly RecordAccess $recordAccess
    ) {
        parent::__construct($context, $logger);
    }

    protected function respond(): array|Json
    {
        $this->releaseSession();
        $entityType = $this->getStringParam('entity_type');
        if ($entityType === null) {
            return $this->failure(400, __('Missing entity_type'));
        }

        $recent = [];
        $entityId = 0;
        if ($this->_authorization->isAllowed(self::RESOURCE_REAL_DATA)
            && $this->recordAccess->isAllowed($entityType)
        ) {
            $recent = $this->entityLookupPool->search($entityType, '');
            $entityId = $this->getIntParam('entity_id') ?: (int) ($recent[0]['id'] ?? 0);
        }

        $triggerType = (string) $this->getStringParam('trigger_type');
        $triggerRef = (string) $this->getStringParam('trigger_ref');
        $variables = $this->variableCatalog->getVariables($triggerType, $triggerRef, $entityType, $entityId);

        $stepKey = $this->getStringParam('step_key');
        if ($stepKey !== null) {
            array_push($variables, ...$this->variableCatalog->getStepVariables(
                Definition::fromJson((string) $this->getStringParam('definition')),
                $stepKey,
                $variables,
                $this->variableCatalog->getSamplePayload($triggerType, $triggerRef, $entityType, $entityId),
                $entityType,
                $this->_authorization->isAllowed(self::RESOURCE_REAL_DATA)
            ));
        }

        return ['variables' => $variables, 'entity_id' => $entityId ?: null, 'recent' => $recent];
    }
}
