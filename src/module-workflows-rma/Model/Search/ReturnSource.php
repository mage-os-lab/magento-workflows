<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Model\Search;

use Magento\Store\Model\System\Store;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;
use MageOS\WorkflowsRma\Model\ReturnOptions;
use MageOS\WorkflowsRma\Model\ReturnPayload;

class ReturnSource extends RecordSource
{
    public const RECORD_TYPE = 'sales_return';

    public function __construct(
        private readonly ReturnOptions $options,
        private readonly Store $store,
        private readonly ReturnPayload $returnPayload
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Returns');
    }

    public function getDescription(): string
    {
        return (string) __('Finds returns, for example those that wait for an answer.');
    }

    public function getRecordType(): string
    {
        return self::RECORD_TYPE;
    }

    public function getTable(): string
    {
        return 'rma_entity';
    }

    public function getAclResource(): string
    {
        return 'MageOS_RMA::rma_manage';
    }

    public function getScopeFields(): array
    {
        return ['store' => 'store_id'];
    }

    public function getFields(): array
    {
        return [
            'increment_id' => Field::text((string) __('Return Number'), 'main.increment_id'),
            'status' => Field::select(
                (string) __('Status'),
                'status.code',
                $this->options->getStatuses(...)
            )->onlySearch(),
            'status_label' => Field::text((string) __('Status'), 'status.label')->onlyResult(),
            'reason' => Field::select(
                (string) __('Reason'),
                'reason.code',
                $this->options->getReasons(...)
            )->onlySearch(),
            'reason_label' => Field::text((string) __('Reason'), 'reason.label')->onlyResult(),
            'resolution' => Field::select(
                (string) __('Wanted Solution'),
                'resolution.code',
                $this->options->getResolutions(...)
            )->onlySearch(),
            'resolution_label' => Field::text((string) __('Wanted Solution'), 'resolution.label')->onlyResult(),
            'created_at' => Field::date((string) __('Requested On'), 'main.created_at'),
            'updated_at' => Field::date((string) __('Last Changed'), 'main.updated_at'),
            'customer_name' => Field::text((string) __('Customer Name'), 'main.customer_name'),
            'customer_email' => Field::text((string) __('Customer Email'), 'main.customer_email'),
            'customer_id' => Field::number((string) __('Customer ID'), 'main.customer_id'),
            'order_id' => Field::number((string) __('Order ID'), 'main.order_id'),
            'order_increment_id' => Field::text((string) __('Order Number'), 'orders.increment_id'),
            'items' => Field::text((string) __('Returned Items'), '')->addedLater()->onlyResult(),
            'store_id' => Field::select(
                (string) __('Store View'),
                'main.store_id',
                fn (): array => $this->store->getStoreValuesForForm()
            ),
        ];
    }

    public function getJoins(): array
    {
        return [
            'status' => ['rma_status', 'status.entity_id = main.status_id'],
            'reason' => ['rma_reason', 'reason.entity_id = main.reason_id'],
            'resolution' => ['rma_resolution_type', 'resolution.entity_id = main.resolution_type_id'],
            'orders' => ['sales_order', 'orders.entity_id = main.order_id'],
        ];
    }

    public function complete(array $records): array
    {
        $items = $this->returnPayload->getItems(array_keys($records));
        foreach ($records as $returnId => $record) {
            $records[$returnId]['items'] = $items[$returnId] ?? [];
        }
        return $records;
    }
}
