<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Draft;

use MageOS\Workflows\Model\Rule\ConditionMetaProvider;
use MageOS\Workflows\Model\Search\ConditionSql;
use MageOS\Workflows\Model\Search\SearchConditionMeta;

/**
 * What conditions can ask about a kind of record, under short names. The
 * names of classes never leave the shop, and only what is listed here can
 * come back.
 *
 * @phpstan-type Field array{type: string, label: string, input: string, operators: string[],
 *     options: array<array-key, string>}
 * @phpstan-type Group array{type: string, label: string, fields: array<string, Field>}
 */
class ConditionCatalog
{
    /** @var array<string, array{root: string, fields: array<string, Field>, groups: array<string, Group>}|null> */
    private array $known = [];

    public function __construct(
        private readonly ConditionMetaProvider $metaProvider,
        private readonly SearchConditionMeta $searchMeta
    ) {
    }

    /**
     * @param string $entity a record type, or the code of a "Get data" step
     * @return array{root: string, fields: array<string, Field>, groups: array<string, Group>}|null
     */
    public function get(string $entity): ?array
    {
        if (!array_key_exists($entity, $this->known)) {
            $this->known[$entity] = $this->load($entity);
        }
        return $this->known[$entity];
    }

    /**
     * @return array{root: string, fields: array<string, Field>, groups: array<string, Group>}|null
     */
    private function load(string $entity): ?array
    {
        $source = $this->searchMeta->getSource($entity);
        if ($source !== null) {
            return [
                'root' => ConditionSql::TYPE_GROUP,
                'fields' => $this->toFields(
                    ConditionSql::TYPE_FIELD,
                    $this->searchMeta->getMetaForNode($source, ConditionSql::TYPE_FIELD)
                ),
                'groups' => [],
            ];
        }
        try {
            $root = $this->metaProvider->getRootType($entity);
            [$fields, $others] = $this->getChildren($entity, $root);
            $groups = [];
            foreach ($others as $type => $label) {
                $meta = $this->metaProvider->getMetaForNode($entity, $type);
                if ($type !== $root && $meta['kind'] === ConditionMetaProvider::KIND_COMBINE) {
                    $groups[self::shorten($type)] = [
                        'type' => $type,
                        'label' => $label,
                        'fields' => $this->getChildren($entity, $type)[0],
                    ];
                }
            }
        } catch (\InvalidArgumentException $e) {
            return null;
        }
        return ['root' => $root, 'fields' => $fields, 'groups' => $groups];
    }

    /**
     * @return array{0: array<string, Field>, 1: array<string, string>} fields, and labels of everything else by class
     */
    private function getChildren(string $entity, string $type): array
    {
        $fields = [];
        $others = [];
        foreach ($this->metaProvider->getMetaForNode($entity, $type)['new_children'] as $menu) {
            foreach ($menu['options'] as $option) {
                [$class, $attribute] = explode('|', $option['value'], 2) + [1 => ''];
                if ($attribute === '') {
                    $others[$class] = $option['label'];
                } elseif (!isset($fields[$attribute])) {
                    $fields += $this->toFields($class, $this->metaProvider->getMetaForNode($entity, $class));
                }
            }
        }
        return [$fields, $others];
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, Field>
     */
    private function toFields(string $type, array $meta): array
    {
        $fields = [];
        foreach ($meta['attributes'] as $code => $attribute) {
            $fields[(string) $code] = [
                'type' => $type,
                'label' => $attribute['label'],
                'input' => $attribute['input_type'],
                'operators' => array_column($attribute['operators'], 'value'),
                'options' => array_filter(
                    array_column($attribute['value_options'], 'label', 'value'),
                    static fn (int|string $value): bool => $value !== '',
                    ARRAY_FILTER_USE_KEY
                ),
            ];
        }
        return $fields;
    }

    /**
     * ...\Condition\Customer\Combine => customer, ...\Order\ItemsFound => items
     */
    private static function shorten(string $class): string
    {
        $parts = explode('\\', $class);
        $name = (string) array_pop($parts);

        return strtolower($name === 'Combine' ? (string) end($parts) : (string) preg_replace('/Found$/', '', $name));
    }
}
