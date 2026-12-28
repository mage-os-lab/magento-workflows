<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\TagsGraphQl\Model\Resolver;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use MageOS\Tags\Api\CustomerNoteInterface;
use MageOS\Tags\Api\Data\OrderFieldInterface;
use MageOS\Tags\Api\OrderFieldManagementInterface;
use MageOS\Tags\Api\TagManagementInterface;
use MageOS\TagsGraphQl\Model\Access;

/**
 * The team's data has dedicated root fields. None extend a storefront type.
 */
class AdminData implements ResolverInterface
{
    private const MAX_TAGS = 100;

    public function __construct(
        private readonly Access $access,
        private readonly TagManagementInterface $tags,
        private readonly OrderFieldManagementInterface $fields,
        private readonly CustomerNoteInterface $notes
    ) {
    }

    /**
     * @inheritdoc
     *
     * @param array<string, mixed>|null $value
     * @param array<string, mixed>|null $args
     */
    public function resolve(
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        ?array $args = null
    ) {
        $name = $field->getName();
        $type = strtolower($args['record_type'] ?? '');
        if (!$this->access->isAllowed($name, $type)) {
            throw new GraphQlAuthorizationException(__('You do not have permission to access this record.'));
        }
        $id = $args['record_id'] ?? $args['order_id'] ?? $args['customer_id'] ?? 0;
        if ($id < 1) {
            throw new GraphQlInputException(__('Use a positive entity ID.'));
        }
        if (count($args['tags'] ?? []) > self::MAX_TAGS) {
            throw new GraphQlInputException(__('Send at most %1 tags at once.', self::MAX_TAGS));
        }

        try {
            return match ($name) {
                'adminRecordTags' => $this->tags->getList($type, $id),
                'updateAdminRecordTags' => $this->changeTags($type, $id, $args['operation'], $args['tags']),
                'adminOrderFields' => array_map($this->formatField(...), $this->fields->getList($id)),
                'setAdminOrderField' => $this->formatField(
                    $this->fields->set($id, $args['name'], $args['value'])
                ),
                'removeAdminOrderField' => $this->fields->remove($id, $args['name']),
                'adminCustomerNote' => $this->notes->get($id),
                'saveAdminCustomerNote' => $this->notes->save($id, $args['note']),
                default => throw new \LogicException('No resolver for the field ' . $name),
            };
        } catch (NoSuchEntityException) {
            throw new GraphQlNoSuchEntityException(__('The requested record does not exist.'));
        } catch (LocalizedException) {
            throw new GraphQlInputException(__('Check the names and values for this record and try again.'));
        }
    }

    /**
     * @param string[] $tags
     * @return string[]
     */
    private function changeTags(string $type, int $id, string $operation, array $tags): array
    {
        return match ($operation) {
            'ADD' => $this->tags->add($type, $id, $tags),
            'REMOVE' => $this->tags->remove($type, $id, $tags),
            'REPLACE' => $this->tags->replace($type, $id, $tags),
            default => throw new \LogicException('Unknown operation ' . $operation),
        };
    }

    /**
     * @return array{code:string, name:string, value:string}
     */
    private function formatField(OrderFieldInterface $field): array
    {
        return ['code' => $field->getCode(), 'name' => $field->getName(), 'value' => $field->getValue()];
    }
}
