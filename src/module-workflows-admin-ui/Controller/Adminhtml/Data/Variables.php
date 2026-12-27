<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use MageOS\Workflows\Model\DryRun\RecentEntityProviderPool;
use MageOS\Workflows\Model\Variable\VariableCatalog;

/**
 * The values a workflow can use, with samples from a real entity: the one the
 * client asks for, or else the newest. Real data needs the dry-run permission;
 * without it the samples are examples.
 *
 * GET ?trigger_type&trigger_ref&entity_type[&entity_id]
 *   => {variables: [...], entity: {id, label}|null, recent: [{id, label}]}
 */
class Variables extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::view';

    private const RESOURCE_REAL_DATA = 'MageOS_Workflows::dry_run';

    public function __construct(
        Action\Context $context,
        private readonly VariableCatalog $variableCatalog,
        private readonly RecentEntityProviderPool $recentEntityProviderPool
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        /** @var Json $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        $request = $this->getRequest();
        $entityType = (string) $request->getParam('entity_type', '');
        if ($entityType === '') {
            return $result->setHttpResponseCode(400)->setData(['error' => (string) __('Missing entity_type')]);
        }

        $recent = [];
        $entityId = 0;
        if ($this->_authorization->isAllowed(self::RESOURCE_REAL_DATA)) {
            $recent = $this->recentEntityProviderPool->getRecent($entityType);
            $entityId = (int) $request->getParam('entity_id') ?: (int) ($recent[0]['id'] ?? 0);
        }

        return $result->setData([
            'variables' => $this->variableCatalog->getVariables(
                (string) $request->getParam('trigger_type', ''),
                (string) $request->getParam('trigger_ref', ''),
                $entityType,
                $entityId
            ),
            'entity_id' => $entityId ?: null,
            'recent' => $recent,
        ]);
    }
}
