<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model;

use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\Data\WorkflowSearchResultsInterfaceFactory;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Lifecycle\Author;
use MageOS\Workflows\Model\Lifecycle\WorkflowFields;
use MageOS\Workflows\Model\Lifecycle\WorkflowHistory;
use MageOS\Workflows\Model\ResourceModel\Workflow as WorkflowResource;
use MageOS\Workflows\Model\ResourceModel\Workflow\CollectionFactory;
use MageOS\Workflows\Model\ResourceModel\WorkflowRevision as WorkflowRevisionResource;
use MageOS\Workflows\Model\Rule\ConditionTypeResolver;

class WorkflowRepository implements WorkflowRepositoryInterface
{
    /**
     * Changing any of these makes a new version. Turning a workflow on or off doesn't.
     */
    private const VERSIONED_FIELDS = [
        WorkflowInterface::NAME,
        WorkflowInterface::TRIGGER_TYPE,
        WorkflowInterface::TRIGGER_REF,
        WorkflowInterface::ENTITY_TYPE,
        WorkflowInterface::CONDITIONS_SERIALIZED,
        WorkflowInterface::DEFINITION,
        WorkflowInterface::AGGREGATION,
        WorkflowInterface::FAN_OUT,
        WorkflowInterface::LOOP_GUARD_DEPTH,
        Workflow::WEBSITE_IDS,
    ];

    public function __construct(
        private readonly WorkflowFactory $workflowFactory,
        private readonly WorkflowResource $workflowResource,
        private readonly WorkflowRevisionResource $revisionResource,
        private readonly CollectionFactory $collectionFactory,
        private readonly CollectionProcessorInterface $collectionProcessor,
        private readonly WorkflowSearchResultsInterfaceFactory $searchResultsFactory,
        private readonly WorkflowIndex $workflowIndex,
        private readonly WorkflowFields $workflowFields,
        private readonly Author $author,
        private readonly ConditionTypeResolver $conditionTypeResolver,
        private readonly WorkflowHistory $history,
        private readonly RunControl $runControl
    ) {
    }

    /**
     * @inheritDoc
     */
    public function save(WorkflowInterface $workflow): WorkflowInterface
    {
        /** @var Workflow $workflow */
        $workflow->setConditionsSerialized(
            $this->conditionTypeResolver->normalizeSerialized($workflow->getConditionsSerialized())
        );
        $workflow->setDefinition($this->conditionTypeResolver->normalizeDefinition($workflow->getDefinition()));
        $connection = $this->workflowResource->getConnection();
        $connection->beginTransaction();
        try {
            $workflowId = $workflow->getWorkflowId();
            $prior = $this->workflowFactory->create();
            if ($workflowId) {
                $this->workflowResource->lock(
                    (int) $workflowId,
                    $workflow->hasData(WorkflowInterface::STATUS) ? $workflow->getStatus() : null
                );
                $this->workflowResource->load($prior, $workflowId);
            }
            $isChanged = !$prior->getWorkflowId() || $this->isChanged($prior, $workflow);
            if ($prior->getWorkflowId()) {
                $workflow->setVersion($prior->getVersion() + ($isChanged ? 1 : 0));
            }
            if ($isChanged) {
                // Version 0 was never live, there is nothing to keep
                if ($prior->getWorkflowId() && $prior->getVersion() > 0) {
                    $this->revisionResource->archive(
                        $workflowId,
                        $prior->getVersion(),
                        $prior->getDefinition(),
                        $prior->getConditionsSerialized(),
                        $this->workflowFields->read($prior) + ['aggregation' => $prior->getAggregation()],
                        $prior->getData('applied_at'),
                        $prior->getData('applied_by')
                    );
                }
                $now = gmdate('Y-m-d H:i:s');
                $workflow->setData('applied_at', $now);
                $workflow->setData('updated_at', $now);
                // What fails from now on is a new problem
                $workflow->setData('error_notified_at');
                $workflow->setData('error_told_at');
                $workflow->setData('retry_told_at');
                $workflow->setData('applied_by', $this->author->getName());
            }
            if ($workflow->getStatus() === WorkflowInterface::STATUS_ENABLED
                && (!$prior->getWorkflowId() || $prior->getStatus() !== WorkflowInterface::STATUS_ENABLED)
            ) {
                $workflow->addData($this->author->getOwnerData());
            }
            $this->workflowResource->save($workflow);
            if ($prior->getWorkflowId() && $workflow->hasData(WorkflowInterface::STATUS)
                && $prior->getStatus() !== $workflow->getStatus()
            ) {
                $this->runControl->cancelFollowingDelays((int) $prior->getWorkflowId());
            }
            $this->history->addStatus(
                (int) $workflow->getWorkflowId(),
                $prior->getWorkflowId() ? $prior->getStatus() : null,
                $workflow->getStatus()
            );
            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            throw new CouldNotSaveException(__('Could not save workflow: %1', $e->getMessage()), $e);
        }
        $this->workflowIndex->clean();

        return $workflow;
    }

    /**
     * @inheritDoc
     */
    public function getById(int $workflowId): WorkflowInterface
    {
        $workflow = $this->workflowFactory->create();
        $this->workflowResource->load($workflow, $workflowId);
        if (!$workflow->getWorkflowId()) {
            throw new NoSuchEntityException(
                __('There is no workflow with the ID %1. Maybe somebody deleted it.', $workflowId)
            );
        }

        return $workflow;
    }

    /**
     * @inheritDoc
     */
    public function getList(SearchCriteriaInterface $searchCriteria): SearchResultsInterface
    {
        $collection = $this->collectionFactory->create();
        $this->collectionProcessor->process($searchCriteria, $collection);

        /** @var WorkflowInterface[] $items */
        $items = $collection->getItems();
        $searchResults = $this->searchResultsFactory->create();
        $searchResults->setSearchCriteria($searchCriteria);
        $searchResults->setItems($items);
        $searchResults->setTotalCount($collection->getSize());

        return $searchResults;
    }

    /**
     * @inheritDoc
     */
    public function delete(WorkflowInterface $workflow): bool
    {
        /** @var Workflow $workflow */
        try {
            $this->workflowResource->delete($workflow);
        } catch (\Exception $e) {
            throw new CouldNotDeleteException(__('Could not delete workflow: %1', $e->getMessage()), $e);
        }
        $this->workflowIndex->clean();

        return true;
    }

    /**
     * @inheritDoc
     */
    public function deleteById(int $workflowId): bool
    {
        return $this->delete($this->getById($workflowId));
    }

    /**
     * Compares what was set: a REST client may leave fields out, and those keep their value.
     */
    private function isChanged(Workflow $prior, Workflow $workflow): bool
    {
        foreach (self::VERSIONED_FIELDS as $field) {
            if (!$workflow->hasData($field)) {
                continue;
            }
            if ($field === Workflow::WEBSITE_IDS) {
                $before = $prior->getWebsiteIds();
                $after = $workflow->getWebsiteIds();
                sort($before);
                sort($after);
            } else {
                $before = (string) $prior->getDataUsingMethod($field);
                $after = (string) $workflow->getDataUsingMethod($field);
            }
            if ($before !== $after) {
                return true;
            }
        }
        return false;
    }
}
