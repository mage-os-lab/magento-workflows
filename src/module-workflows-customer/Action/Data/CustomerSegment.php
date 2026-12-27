<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsCustomer\Action\Data;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\AdditionalPermissionsInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\WorkflowsCustomer\Model\Segment\Segment;
use MageOS\WorkflowsCustomer\Model\Segment\SegmentAccess;
use MageOS\WorkflowsCustomer\Model\Segment\SegmentCatalog;
use MageOS\WorkflowsCustomer\Model\Segment\SegmentQuery;

/**
 * Resolve the account from the actual record. A guest with the same email as
 * a registered customer is still a guest. Expose one boolean to later steps.
 */
class CustomerSegment extends AbstractAction implements
    DescribesOutputInterface,
    SimulateableActionInterface,
    AdditionalPermissionsInterface
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly SegmentCatalog $catalog,
        private readonly SegmentQuery $query,
        private readonly SegmentAccess $access,
        private readonly RecordAccess $records,
        private readonly RecordSearch $search,
        private readonly LoopItems $items
    ) {
    }

    public function getCode(): string
    {
        return 'data.customer_segment';
    }

    public function getLabel(): string
    {
        return (string) __('Check Customer Segment');
    }

    public function getGroup(): string
    {
        return (string) __('Get Data');
    }

    public function getDescription(): string
    {
        return (string) __('Check whether the customer belongs to a saved segment. Use the answer in a condition.');
    }

    public function getApplicableEntities(): array
    {
        return ['sales_order', 'quote', 'customer'];
    }

    public function getAclResource(): ?string
    {
        return SegmentAccess::CUSTOMERS;
    }

    public function getAdditionalPermissions(): array
    {
        return [SegmentAccess::ORDERS];
    }

    public function getConfigForm(): array
    {
        // Keep shop-specific names out of the action catalog and the assistant's prompts.
        return [[
            'name' => 'segment',
            'type' => 'select',
            'label' => (string) __('Customer segment'),
            'required' => true,
            'local_only' => true,
            'help' => (string) __('Guests and records from a different website never match.'),
        ]];
    }

    public function getOutputFields(): array
    {
        return ['is_member' => (string) __('In this segment')];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        try {
            $segment = $this->access->resolve($config['segment'] ?? null, $this->search->websitesFor($ctx));
            $type = $this->recordType($ctx);
            $this->records->assertAllowed($type);
            $id = $this->customerId($type, $ctx->getEntityId(), $segment);
            return ActionResult::success(['is_member' => $this->query->contains($segment, $id)]);
        } catch (LocalizedException $error) {
            return ActionResult::failure($error->getMessage());
        }
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $result = $this->execute($ctx, $config);
        if (!$result->isSuccess()) {
            return $result;
        }
        $output = $result->getOutput();
        return $this->simulated(
            $output['is_member'] ? (string) __('In this segment') : (string) __('Outside this segment'),
            $output
        );
    }

    private function recordType(ExecutionContextInterface $ctx): string
    {
        $item = $ctx->resolvePath('item');
        if (is_array($item)) {
            $types = $this->items->getRecordTypes($item);
            foreach ($this->getApplicableEntities() as $type) {
                if (in_array($type, $types, true)) {
                    return $type;
                }
            }
        }
        return (string) ($ctx->getWorkflow()['entity_type'] ?? '');
    }

    private function customerId(string $type, int $id, Segment $segment): int
    {
        if ($type === 'customer') {
            return $id;
        }
        $table = match ($type) {
            'sales_order' => 'sales_order',
            'quote' => 'quote',
            default => throw new LocalizedException(__('Choose a customer, order or cart.')),
        };
        $stores = $this->catalog->website($segment->websiteId)->getStoreIds();
        $db = $this->resource->getConnection();
        return (int) $db->fetchOne(
            $db->select()->from($this->resource->getTableName($table), ['customer_id'])
                ->where('entity_id = ?', $id)->where('store_id IN (?)', array_map('intval', $stores))
                ->where('customer_is_guest = 0 OR customer_is_guest IS NULL')
        );
    }
}
