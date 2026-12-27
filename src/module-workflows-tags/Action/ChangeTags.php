<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Action;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Model\ResourceModel\Tag;
use MageOS\Tags\Model\TagNames;
use MageOS\Tags\Model\TagWriter;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\DryRun\SimulatedChanges;
use MageOS\Workflows\Model\Engine\LoopItems;

/**
 * "Add ... Tags" and "Remove ... Tags" for orders, customers and products, see
 * di.xml. The customer steps also work for the customer of an order.
 */
class ChangeTags extends AbstractAction implements SimulateableActionInterface, DescribesOutputInterface
{
    private const ENTITIES = [
        'order' => ['sales_order'],
        'customer' => ['customer', 'sales_order'],
        'product' => ['catalog_product'],
    ];

    private readonly RecordType $type;

    public function __construct(
        private readonly TagWriter $tagWriter,
        private readonly TagNames $tagNames,
        private readonly Tag $tag,
        private readonly LoopItems $loopItems,
        private readonly ResourceConnection $resourceConnection,
        private readonly SimulatedChanges $simulatedChanges,
        string $recordType,
        private readonly bool $isRemoval = false
    ) {
        $this->type = RecordType::from($recordType);
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return $this->type->value . ($this->isRemoval ? '.remove_tags' : '.add_tags');
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string) match ($this->type) {
            RecordType::Order => $this->isRemoval ? __('Remove Order Tags') : __('Add Order Tags'),
            RecordType::Customer => $this->isRemoval ? __('Remove Customer Tags') : __('Add Customer Tags'),
            RecordType::Product => $this->isRemoval ? __('Remove Product Tags') : __('Add Product Tags'),
        };
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string) match ($this->type) {
            RecordType::Order => $this->isRemoval
                ? __('Removes tags from the order. In a loop, every order in it loses them.')
                : __('Adds tags to the order. In a loop, every order in it gets them. Only your team sees them.'),
            RecordType::Customer => $this->isRemoval
                ? __('Removes tags from the customer. In a loop, every customer in it loses them.')
                : __('Adds tags to the customer. In a loop, every customer in it gets them. Only your team sees them.'),
            RecordType::Product => $this->isRemoval
                ? __('Removes tags from the product. In a loop, every product in it loses them.')
                : __('Adds tags to the product. In a loop, every product in it gets them. Only your team sees them.'),
        };
    }

    /**
     * @inheritDoc
     */
    public function getGroup(): string
    {
        return (string) match ($this->type) {
            RecordType::Order => __('Sales'),
            RecordType::Customer => __('Customer'),
            RecordType::Product => __('Catalog'),
        };
    }

    /**
     * @inheritDoc
     */
    public function getApplicableEntities(): array
    {
        return self::ENTITIES[$this->type->value];
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [[
            'name' => 'tags',
            'label' => (string) __('Tags'),
            'type' => 'tags',
            'required' => true,
            'help' => (string) ($this->isRemoval
                ? __('Press Enter after each tag. Tags that aren\'t there are ignored.')
                : __('Press Enter after each tag. New tags are created.')),
        ]];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return ['tags' => (string) __('All tags after the change')];
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$recordId, $names] = $prepared;
        try {
            $result = $this->tagWriter->change(
                $this->type,
                [$recordId],
                $this->isRemoval ? [] : $names,
                $this->isRemoval ? $names : []
            );
        } catch (\Exception $e) {
            return ActionResult::failure((string) __('Couldn\'t change the tags: %1', $e->getMessage()), true);
        }
        if ($result['missing'] !== []) {
            throw new MissingRecordException((string) $this->type->describeMissing($recordId));
        }
        if ($result['full'] !== []) {
            return ActionResult::failure(
                (string) __('That\'s too many tags. Up to %1 are possible.', TagWriter::MAX_TAGS)
            );
        }
        $tags = $this->getTags($recordId);

        return $result['changed'] === []
            ? $this->nothingToDo($recordId, $tags)
            : ActionResult::success(['tags' => implode(TagNames::SEPARATOR, $tags)]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$recordId, $names] = $prepared;
        $changeName = 'tags of ' . $this->type->value . ' ' . $recordId;
        $tags = [];
        foreach ($this->simulatedChanges->get($ctx, $changeName) ?? $this->getTags($recordId) as $tag) {
            $tags[$this->tagNames->getKey($tag)] = $tag;
        }
        $change = $this->isRemoval ? array_intersect_key($tags, $names) : array_diff_key($names, $tags);
        if ($change === []) {
            return $this->nothingToDo($recordId, $tags);
        }
        $list = implode(TagNames::SEPARATOR, $change);
        $record = $this->getRecordName($recordId);
        $tags = $this->isRemoval ? array_diff_key($tags, $change) : $tags + $change;
        $this->simulatedChanges->set($ctx, $changeName, array_values($tags));

        return $this->simulated(
            (string) ($this->isRemoval
                ? __('Remove the tags from %1: %2', $record, $list)
                : __('Add the tags to %1: %2', $record, $list)),
            ['tags' => implode(TagNames::SEPARATOR, $tags)]
        );
    }

    /**
     * Later steps can use the tags all the same
     *
     * @param string[] $tags
     */
    private function nothingToDo(int $recordId, array $tags): ActionResult
    {
        $record = $this->getRecordName($recordId);
        return new ActionResult(ActionResult::STATUS_SKIPPED, [
            'reason' => (string) ($this->isRemoval
                ? __('None of these tags was there (%1)', $record)
                : __('These tags were already there (%1)', $record)),
            'tags' => implode(TagNames::SEPARATOR, $tags),
        ]);
    }

    /**
     * The ID of the record and the tags, or why there is nothing to do
     *
     * @param array<string, mixed> $config
     * @return array{0: int, 1: array<string, string>}|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        try {
            $names = $this->tagNames->parse((string) $this->stringConfig($config, 'tags'));
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }
        if ($names === []) {
            return $this->missingConfig('tags');
        }
        $recordId = $this->type === RecordType::Customer ? $this->getCustomerId($ctx) : $ctx->getEntityId();

        return $recordId > 0
            ? [$recordId, $names]
            : ActionResult::skipped((string) __('The order was placed by a guest, so there\'s no customer to tag'));
    }

    /**
     * The customer of the current item, of the workflow, or of its order
     */
    private function getCustomerId(ExecutionContextInterface $ctx): int
    {
        $customerId = $this->loopItems->findRecordId('customer', $ctx);
        if ($customerId !== null) {
            return $customerId;
        }
        // Not from the trigger data: a guest may have got an account since then
        $connection = $this->resourceConnection->getConnection();

        return (int) $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('sales_order'), ['customer_id'])
                ->where('entity_id = ?', $ctx->getEntityId())
        );
    }

    private function getRecordName(int $recordId): string
    {
        $connection = $this->resourceConnection->getConnection();
        $name = (string) $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName($this->type->getRecordTable()), [match ($this->type) {
                    RecordType::Order => 'increment_id',
                    RecordType::Customer => 'email',
                    RecordType::Product => 'sku',
                }])
                ->where('entity_id = ?', $recordId)
        );
        return (string) match ($this->type) {
            RecordType::Order => __('order %1', $name),
            RecordType::Customer => __('customer %1', $name),
            RecordType::Product => __('product %1', $name),
        };
    }

    /**
     * @return string[]
     */
    private function getTags(int $recordId): array
    {
        return array_values($this->tag->getOfRecords($this->type, [$recordId])[$recordId] ?? []);
    }
}
