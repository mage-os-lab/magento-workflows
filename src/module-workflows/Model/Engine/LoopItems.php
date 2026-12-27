<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Engine;

use Magento\Framework\App\Config\ScopeConfigInterface;
use MageOS\Workflows\Api\EditorConfigProviderInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Variable\ItemList;

/**
 * The items a loop goes through, and the record behind each of them. Shared
 * by real runs and dry-runs so both see the same.
 */
class LoopItems implements EditorConfigProviderInterface
{
    public const CONFIG_LIMIT = 'mageos_workflows/guards/loop_limit';
    public const DEFAULT_LIMIT = 1000;

    /** Names the kind of record an item is. Set by every "Get data" action. */
    public const RECORD_TYPE = 'record_type';

    private const ID_FIELDS = ['entity_id', 'id'];

    /** Items that aren't a record of this kind, but belong to one: an order item names its product */
    private const REFERENCES = [
        'sales_order' => 'order_id',
        'catalog_product' => 'product_id',
        'customer' => 'customer_id',
        'quote' => 'quote_id',
        'company' => 'company_id',
    ];

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * @param array<string, mixed> $step the loop
     * @return array{items: array<int, mixed>, total: int, message: string|null, error?: string}
     */
    public function getItems(array $step, ExecutionContext $ctx, string $workflowEntity): array
    {
        $path = trim((string) ($step['list'] ?? ''));
        $value = $ctx->resolvePath($path);
        $items = ItemList::from($value) ?? [];
        $total = count($items);

        if ($total === 0) {
            $message = $value === null || $value === '' || $value === []
                ? __('The list "%1" was empty.', $path)
                : __('"%1" is not a list.', $path);
            return ['items' => [], 'total' => 0, 'message' => (string) $message];
        }

        $limit = $this->limit();
        // Inner lists have their own shared allowance. Only the outer loop offers a choice.
        if ($total > $limit && $ctx->getIteration() === null && ($step['config']['stop_on_overflow'] ?? false) === true) {
            return [
                'items' => [],
                'total' => $total,
                'message' => null,
                'error' => (string) __(
                    'The list has %1 items. The limit is %2. Use a smaller list or change the loop settings.',
                    $total,
                    $limit
                ),
            ];
        }

        // The items of a digest are records of the workflow's own kind
        if ($path === 'trigger.items' && !empty($ctx->getTrigger()['batch'])) {
            $items = array_map(
                static fn (mixed $item): mixed => is_array($item)
                    ? $item + [self::RECORD_TYPE => $workflowEntity]
                    : $item,
                $items
            );
        }

        if ($total <= $limit) {
            return ['items' => $items, 'total' => $total, 'message' => null];
        }
        return [
            'items' => array_slice($items, 0, $limit),
            'total' => $total,
            'message' => (string) __(
                'The list has %1 items. Only the first %2 were used, because a loop stops there.',
                $total,
                $limit
            ),
        ];
    }

    /** @inheritDoc */
    public function getConfig(): array
    {
        return ['limits' => ['loopItems' => $this->limit()]];
    }

    public function limit(): int
    {
        $limit = (int) $this->scopeConfig->getValue(self::CONFIG_LIMIT);
        return $limit > 0 ? $limit : self::DEFAULT_LIMIT;
    }

    /**
     * Prefer the innermost matching item. A missing ID on that item still
     * skips the action, even when the parent has an ID for the same type.
     *
     * @param string[] $types
     */
    public function itemFor(array $types, ExecutionContextInterface $ctx): mixed
    {
        $item = $ctx->resolvePath('item');
        $parent = $ctx->resolvePath('loop.parent');
        if (is_array($parent) && array_intersect($types, $this->getRecordTypes($parent))
            && (!is_array($item) || !array_intersect($types, $this->getRecordTypes($item)))
        ) {
            return $parent;
        }
        return $item;
    }

    /**
     * The record an action works on: "Hold Order" holds the order of the
     * current item, not the one that started the workflow.
     *
     * @param string[] $actionEntities record types the action works on
     * @return int|null null when the action needs no record, or works on the workflow's own
     * @throws \InvalidArgumentException when the items of the list are something else
     * @throws MissingRecordException when this one has no such record
     */
    public function getRecordId(array $actionEntities, mixed $item, string $workflowEntity): ?int
    {
        if ($actionEntities === []) {
            return null;
        }
        $item = is_array($item) ? $item : [];
        foreach ($actionEntities as $entityType) {
            $field = $this->getIdField($item, $entityType);
            if ($field === null) {
                continue;
            }
            if (is_numeric($item[$field]) && (int) $item[$field] > 0) {
                return (int) $item[$field];
            }
            // A guest order has no customer: never fall back to another record
            throw new MissingRecordException((string) match ($entityType) {
                'customer' => __('This item has no customer account. Guests don\'t have one.'),
                'sales_order' => __('This item has no order.'),
                'catalog_product' => __('This item has no product.'),
                'quote' => __('This item has no cart.'),
                'company' => __('This item has no company.'),
                default => __('The item has no value in "%1", so there is nothing to work on.', $field),
            });
        }
        if (in_array($workflowEntity, $actionEntities, true)) {
            return null;
        }
        throw new \InvalidArgumentException((string) __('This step doesn\'t fit the items of the list.'));
    }

    /**
     * The record for an action that takes one, but can also be told which: a
     * product step in an order workflow has the SKU in its settings.
     *
     * @return int|null null when neither the item nor the workflow is such a record
     * @throws MissingRecordException when the item should name the record, but doesn't
     */
    public function findRecordId(string $entityType, ExecutionContextInterface $ctx): ?int
    {
        $workflowEntity = (string) ($ctx->getWorkflow()['entity_type'] ?? '');
        $item = $this->itemFor([$entityType], $ctx);
        if ($workflowEntity !== $entityType && (!is_array($item) || $this->getIdField($item, $entityType) === null)) {
            return null;
        }
        return $this->getRecordId([$entityType], $item, $workflowEntity) ?? $ctx->getEntityId();
    }

    /**
     * Record types that steps inside a loop can work on, given an example item
     *
     * @param array<int|string, mixed> $item
     * @return string[]
     */
    public function getRecordTypes(array $item): array
    {
        $own = $item[self::RECORD_TYPE] ?? null;
        $types = is_string($own) && $own !== '' ? [$own] : [];
        foreach (self::REFERENCES as $entityType => $field) {
            if (array_key_exists($field, $item)) {
                $types[] = $entityType;
            }
        }
        return array_values(array_unique($types));
    }

    /**
     * @param array<int|string, mixed> $item
     */
    private function getIdField(array $item, string $entityType): ?string
    {
        $fields = ($item[self::RECORD_TYPE] ?? null) === $entityType
            ? self::ID_FIELDS
            : [self::REFERENCES[$entityType] ?? null];
        foreach ($fields as $field) {
            if ($field !== null && array_key_exists($field, $item)) {
                return $field;
            }
        }
        return null;
    }
}
