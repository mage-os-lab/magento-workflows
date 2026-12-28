<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Search;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\AbstractEntity;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\App\ResourceConnection;

/**
 * Attributes of products, categories and customers as fields of a search.
 * Conditions use the values for all store views.
 */
class EavFields
{
    private const SKIPPED_INPUTS = ['gallery', 'image', 'file', 'weee', 'hidden'];

    public function __construct(
        private readonly EavConfig $eavConfig,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param string[] $inResult attributes that later steps get, besides those the merchant created
     * @param string[] $excluded
     * @return array<string, Field>
     */
    public function getFields(string $entityType, array $inResult = [], array $excluded = []): array
    {
        $fields = [];
        foreach ($this->getAttributes($entityType) as $code => $attribute) {
            if (in_array($code, $excluded, true)) {
                continue;
            }
            $field = $this->createField($code, $attribute);
            $isLong = in_array($attribute->getFrontendInput(), ['textarea', 'texteditor', 'pagebuilder'], true);
            $fields[$code] = !$isLong && ($attribute->getIsUserDefined() || in_array($code, $inResult, true))
                ? $field->addedLater()
                : $field->onlySearch();
        }
        return $fields;
    }

    /**
     * @param bool $hasStores whether values can differ by store view
     * @return array<string, array{0: string, 1: string}>
     */
    public function getJoins(string $entityType, bool $hasStores = true): array
    {
        $link = $this->getLinkField($entityType);
        $joins = [];
        foreach ($this->getAttributes($entityType) as $code => $attribute) {
            $alias = 'at_' . $code;
            $joins[$alias] = [
                (string) $attribute->getBackendTable(),
                "$alias.$link = main.$link AND $alias.attribute_id = " . (int) $attribute->getAttributeId()
                    . ($hasStores ? " AND $alias.store_id = 0" : ''),
            ];
        }
        return $joins;
    }

    /**
     * Adds the values of all fields marked with addedLater(): one query per value table
     *
     * @param array<int, array<string, mixed>> $records by ID
     * @param array<string, Field> $fields
     * @return array<int, array<string, mixed>>
     */
    public function complete(string $entityType, array $records, array $fields, bool $hasStores = true): array
    {
        $codes = array_keys(array_filter($fields, static fn (Field $field): bool => $field->isAddedLater));
        if ($records === [] || $codes === []) {
            return $records;
        }
        $empty = array_fill_keys($codes, null);
        foreach ($records as $id => $record) {
            $records[$id] = $record + $empty;
        }
        $tables = [];
        foreach (array_intersect_key($this->getAttributes($entityType), $empty) as $code => $attribute) {
            $tables[(string) $attribute->getBackendTable()][(int) $attribute->getAttributeId()] = $code;
        }
        $link = $this->getLinkField($entityType);
        $connection = $this->resourceConnection->getConnection();
        $main = $this->resourceConnection->getTableName(
            $this->eavConfig->getEntityType($entityType)->getEntityTable()
        );
        foreach ($tables as $table => $attributes) {
            $select = $connection->select()
                ->from(['main' => $main], ['entity_id'])
                ->join(['value' => $table], "value.$link = main.$link", ['attribute_id', 'value'])
                ->where('main.entity_id IN (?)', array_keys($records))
                ->where('value.attribute_id IN (?)', array_keys($attributes));
            if ($hasStores) {
                $select->where('value.store_id = 0');
            }
            foreach ($connection->fetchAll($select) as $row) {
                $records[$row['entity_id']][$attributes[(int) $row['attribute_id']]]
                    = $row['value'] === 'no_selection' ? null : $row['value'];
            }
        }
        return $records;
    }

    private function createField(string $code, AbstractAttribute $attribute): Field
    {
        $label = trim((string) $attribute->getDefaultFrontendLabel());
        $column = 'at_' . $code . '.value';
        $options = static fn (): array => $attribute->usesSource()
            ? $attribute->getSource()->getAllOptions(false) // @phpstan-ignore arguments.count (only some sources know it)
            : [];
        return match (true) {
            // The names are only "Base", "Small" and so on
            $attribute->getFrontendInput() === 'media_image' => Field::text(
                (string) __('%1 Image', $label),
                "NULLIF($column, 'no_selection')"
            ),
            $attribute->getFrontendInput() === 'multiselect' => Field::list($label, $column, $options),
            $attribute->getFrontendInput() === 'boolean' => Field::boolean($label, $column),
            $attribute->getFrontendInput() === 'select' => Field::select($label, $column, $options),
            $attribute->getBackendType() === 'datetime' => Field::day($label, $column),
            in_array($attribute->getBackendType(), ['decimal', 'int'], true) => Field::number($label, $column),
            default => Field::text($label, $column),
        };
    }

    /**
     * Attributes with a value table and a name. The codes are safe to use in SQL.
     *
     * @return array<string, AbstractAttribute>
     */
    private function getAttributes(string $entityType): array
    {
        $attributes = [];
        foreach ($this->eavConfig->getEntityAttributes($entityType) as $code => $attribute) {
            if ($attribute->getBackendType() !== 'static'
                && !in_array($attribute->getFrontendInput(), self::SKIPPED_INPUTS, true)
                && trim((string) $attribute->getDefaultFrontendLabel()) !== ''
                && preg_match('/^\w+$/', (string) $code)
            ) {
                $attributes[(string) $code] = $attribute;
            }
        }
        return $attributes;
    }

    /**
     * Adobe Commerce links values to "row_id"
     */
    private function getLinkField(string $entityType): string
    {
        /** @var AbstractEntity $entity */
        $entity = $this->eavConfig->getEntityType($entityType)->getEntity();

        return (string) $entity->getLinkField();
    }
}
