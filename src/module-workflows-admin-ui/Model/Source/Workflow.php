<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MageOS\Workflows\Model\ResourceModel\DeletedWorkflows;
use MageOS\Workflows\Model\ResourceModel\Workflow\CollectionFactory;

/**
 * All workflows by name, and the deleted ones that still have runs
 */
class Workflow implements OptionSourceInterface
{
    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly DeletedWorkflows $deletedWorkflows
    ) {
    }

    /**
     * @inheritDoc
     *
     * @return array<int, array<string, mixed>>
     */
    public function toOptionArray(): array
    {
        $collection = $this->collectionFactory->create();
        $select = $collection->getSelect()->reset('columns')->columns(['workflow_id', 'name'])->order('name');

        $options = [];
        $names = $collection->getConnection()->fetchPairs($select) + $this->deletedWorkflows->getLabels();
        foreach ($names as $workflowId => $name) {
            $options[] = ['value' => (string) $workflowId, 'label' => $name, '__disableTmpl' => true];
        }
        return $options;
    }
}
