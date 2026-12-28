<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Workflow;

use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Ui\DataProvider\AbstractDataProvider;
use MageOS\Workflows\Api\EntityTypeMetadataProviderInterface;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\ResourceModel\Workflow\CollectionFactory;
use MageOS\Workflows\Model\Workflow;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow\Save;

/**
 * Form data provider for the workflow edit form (peer domain collection, not the grid
 * SearchResult -- the form needs full entity fidelity, e.g. website_ids from the join table).
 *
 * Also restores merchant input persisted by the Save controller after a failed save
 * (validation/authorization error): persisted data is merged over the loaded record --
 * or into a synthetic record for new workflows -- and the persistor is cleared.
 */
class DataProvider extends AbstractDataProvider
{
    /**
     * @var array<int|string, array<string, mixed>>|null
     */
    private ?array $loadedData = null;

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $data
     */
    public function __construct(
        $name,
        $primaryFieldName,
        $requestFieldName,
        CollectionFactory $collectionFactory,
        private readonly DataPersistorInterface $dataPersistor,
        private readonly RequestInterface $request,
        private readonly EntityTypeMetadataProviderInterface $metadataProvider,
        private readonly WorkflowLifecycle $lifecycle,
        private readonly AuthorizationInterface $authorization,
        array $meta = [],
        array $data = []
    ) {
        $this->collection = $collectionFactory->create();
        parent::__construct($name, $primaryFieldName, $requestFieldName, $meta, $data);
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getData(): array
    {
        if (!$this->authorization->isAllowed('MageOS_Workflows::manage')) {
            return [];
        }
        if ($this->loadedData !== null) {
            return $this->loadedData;
        }

        $this->loadedData = [];
        $requested = (int) $this->request->getParam($this->getRequestFieldName());
        $items = $requested > 0
            ? $this->collection->addFieldToFilter('workflow_id', $requested)->getItems()
            : [];
        /** @var Workflow $model */
        foreach ($items as $model) {
            $row = $model->getData();
            if (method_exists($model, 'getWebsiteIds')) {
                $row['website_ids'] = $model->getWebsiteIds();
            }
            $this->applyFanOut($row);
            if ((int) $model->getVersion() === 0) {
                // Never live, so all there is to edit is the draft
                $row = array_replace($row, $this->lifecycle->getEditableFields($model));
            }
            $this->loadedData[$model->getId()] = $row;
        }

        $this->seedNewWorkflow();

        $persisted = $this->dataPersistor->get(Save::PERSISTOR_KEY);
        if (is_array($persisted) && $persisted !== [] && (int) ($persisted['workflow_id'] ?? 0) === $requested) {
            $id = !empty($persisted['workflow_id']) ? (int) $persisted['workflow_id'] : '';
            $this->loadedData[$id] = array_merge($this->loadedData[$id] ?? [], $persisted);
            $this->dataPersistor->clear(Save::PERSISTOR_KEY);
        }

        return $this->loadedData;
    }

    /**
     * Lets a link choose the record type of a new workflow with `entity_type`
     */
    private function seedNewWorkflow(): void
    {
        if ($this->request->getParam($this->getRequestFieldName())) {
            return;
        }
        $entityType = (string) $this->request->getParam('entity_type');
        if ($entityType === '' || !$this->isKnownEntityType($entityType)) {
            return;
        }
        $this->loadedData[''] = ['entity_type' => $entityType];
    }

    private function isKnownEntityType(string $code): bool
    {
        foreach ($this->metadataProvider->getEntityTypes() as $entityType) {
            if ($entityType->getCode() === $code) {
                return true;
            }
        }
        return false;
    }

    /**
     * Decode the fan_out column JSON ({relation, cap}) into the two flat form
     * fields the fan-out fieldset binds to. The Save controller reassembles
     * them; leaving them absent renders an empty (no fan-out) fieldset.
     *
     * @param array<string, mixed> $row
     */
    private function applyFanOut(array &$row): void
    {
        $fanOut = $row['fan_out'] ?? null;
        if (is_string($fanOut) && trim($fanOut) !== '') {
            $fanOut = json_decode($fanOut, true);
        }
        if (is_array($fanOut)) {
            $row['fan_out_relation'] = (string) ($fanOut['relation'] ?? '');
            if (isset($fanOut['cap']) && (int) $fanOut['cap'] > 0) {
                $row['fan_out_cap'] = (int) $fanOut['cap'];
            }
        }
    }

    /**
     * The "Execution Log" fieldset embeds the executions listing filtered by workflow_id;
     * on the new-workflow form there is no id to filter by yet, so hide it. Without the
     * permission to turn workflows on or off, the status can only be read.
     *
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        $meta = parent::getMeta();
        if (!$this->request->getParam($this->getRequestFieldName())) {
            $meta['execution_log']['arguments']['data']['config']['visible'] = false;
            $meta['execution_log']['arguments']['data']['config']['componentDisabled'] = true;
        }
        if (!$this->authorization->isAllowed('MageOS_Workflows::enable')) {
            $meta['general']['children']['status']['arguments']['data']['config']['disabled'] = true;
        }
        return $meta;
    }
}
