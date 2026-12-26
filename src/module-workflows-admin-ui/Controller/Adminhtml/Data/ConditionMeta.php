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
use MageOS\Workflows\Model\Rule\ConditionMetaProvider;
use MageOS\Workflows\Model\Search\ConditionSql;
use MageOS\Workflows\Model\Search\SearchConditionMeta;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * What a condition can check: its fields, their operators and choices
 *
 * GET ?entity_type&node_type => {success: true, root, node}
 *   entity_type is a record type, or the "entity" of a form field for conditions, such
 *   as "data.find_orders". node_type is the class of the condition, the root if it is
 *   missing. Only classes that can be reached from the root are ever created.
 */
class ConditionMeta extends AbstractJsonAction implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::view';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly ConditionMetaProvider $conditionMetaProvider,
        private readonly SearchConditionMeta $searchConditionMeta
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
        $nodeType = $this->getStringParam('node_type');

        $source = $this->searchConditionMeta->getSource($entityType);
        if ($source !== null) {
            $root = ConditionSql::TYPE_GROUP;
            $node = $this->searchConditionMeta->getMetaForNode($source, $nodeType ?? $root);
        } else {
            $root = $this->conditionMetaProvider->getRootType($entityType);
            $node = $this->conditionMetaProvider->getMetaForNode($entityType, $nodeType ?? $root);
        }

        return ['success' => true, 'root' => $root, 'node' => $node];
    }
}
