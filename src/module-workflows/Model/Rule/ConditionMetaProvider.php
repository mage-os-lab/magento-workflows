<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

use Magento\Framework\ObjectManagerInterface;
use Magento\Rule\Model\Condition\AbstractCondition;
use Magento\Rule\Model\Condition\Combine;
use MageOS\Workflows\Api\RelationInterface;
use MageOS\Workflows\Model\Relation\RelationPool;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCondition;
use MageOS\Workflows\Model\Rule\Condition\CompareValue;
use MageOS\Workflows\Model\Rule\Condition\RelatedEntity\Combine as RelatedEntityCombine;
use MageOS\Workflows\Model\Rule\Condition\TriggerData;
use MageOS\Workflows\Model\Variable\ReadableValue;
use Psr\Log\LoggerInterface;

/**
 * What an editor needs to know about conditions: which ones can be added, their
 * fields, operators and values.
 *
 * It asks the condition classes the way Magento's own rule editor does, so the
 * conditions of other modules show up without further work. Editors ask for one
 * type at a time, nothing is walked through here.
 *
 * The type comes from the request. Before anything is created it has to be
 * reachable from the root of the entity type, and to be a condition class.
 */
class ConditionMetaProvider
{
    /**
     * Node kinds the client renders differently (combine row vs. leaf row vs.
     * relation row vs. free dot-path row)
     */
    public const KIND_COMBINE = 'combine';
    public const KIND_LEAF = 'leaf';
    public const KIND_RELATED = 'related';
    public const KIND_TRIGGER_DATA = 'trigger_data';

    /**
     * Reachable node types per entity type: class => label under which the
     * class was OFFERED by its parent combine (memoized per request).
     *
     * @var array<string, array<string, string>>
     */
    private array $reachableByEntityType = [];

    /**
     * The ObjectManager is used directly for the same reason the condition
     * pools do (see ConditionCombinePool): node class names are dynamic data
     * from the DI map and the child-option lists, mirroring how the core rule
     * module instantiates condition classes by name
     * (\Magento\Rule\Model\ConditionFactory). Every creation here is gated by
     * createNode()'s reachability + subclass validation.
     */
    public function __construct(
        private readonly ObjectManagerInterface $objectManager,
        private readonly ConditionCombinePool $combinePool,
        private readonly RelationPool $relationPool,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Root combine class for the entity type — the default node type of a
     * fresh tree.
     *
     * @throws \InvalidArgumentException when no domain pack registered the entity type
     */
    public function getRootType(string $entityType): string
    {
        $class = $this->combinePool->getCombineClass($entityType);
        if ($class === null) {
            throw new \InvalidArgumentException(
                sprintf('No workflow condition combine registered for entity type "%s"', $entityType)
            );
        }
        return $class;
    }

    /**
     * Metadata for ONE node type of the entity's condition tree.
     *
     * Keys are stable: `type`, `kind`, `label`, `new_children`, `attributes`,
     * `relations`, `aggregators`, plus `value_options` (the node's own value
     * select), `match_modes` (related nodes) and the leaf defaults
     * `input_type` / `value_element` / `operators` — the only operator source
     * for a free-attribute leaf such as TriggerData, which by design has no
     * attribute option list.
     *
     * @return array<string, mixed>
     * @throws \InvalidArgumentException when the node type is unreachable or is not a condition
     */
    public function getMetaForNode(string $entityType, string $nodeType): array
    {
        $node = $this->createNode($entityType, $nodeType);
        $kind = $this->classifyKind($node);
        $isCombine = $node instanceof Combine;
        $isLeaf = $kind === self::KIND_LEAF || $kind === self::KIND_TRIGGER_DATA;

        // Attribute-less leaf defaults; per-attribute values in `attributes`
        // take precedence once the merchant picks an attribute. Read BEFORE
        // attributes(), which walks the option list by setting `attribute` on
        // this very instance (the widget does the same and re-renders per row).
        $defaults = [
            'input_type' => $isLeaf ? (string) $node->getInputType() : null,
            'value_element' => $isLeaf ? (string) $node->getValueElementType() : null,
            'operators' => $isLeaf ? $this->operators($node) : [],
        ];

        return [
            'type' => $nodeType,
            'kind' => $kind,
            'label' => $this->labelFor($entityType, $nodeType),
            'new_children' => $isCombine ? $this->newChildren($node) : [],
            'attributes' => $isCombine ? [] : $this->attributes($node),
            'relations' => $node instanceof RelatedEntityCombine ? $this->relations($entityType, $node) : [],
            'aggregators' => $isCombine ? $this->aggregators($node) : [],
            // The node's own value select: nothing for a plain combine,
            // FOUND/NOT FOUND for an items subtree, EXISTS/NOT EXISTS for a
            // relation node — always read from the node's own loadValueOptions().
            'value_options' => $isCombine ? $this->combineValueOptions($node) : [],
            'match_modes' => $kind === self::KIND_RELATED ? $this->matchModes() : [],
            'input_type' => $defaults['input_type'],
            'value_element' => $defaults['value_element'],
            'operators' => $defaults['operators'],
            // "Compare a value": the attribute is the path of a variable
            'compares_variable' => $node instanceof CompareValue,
            // What such a variable is only shows in the list of variables, see their "kind"
            'operators_by_kind' => $node instanceof TriggerData ? $this->operatorsByKind() : (object) [],
            'operators_without_value' => $isLeaf ? [Operators::IS_EMPTY, Operators::NOT_EMPTY] : [],
        ];
    }

    /**
     * Conditions of a tree that the menus don't offer in that place, such as a
     * field of another kind of record or an attribute that was deleted.
     *
     * Values from the event have no list of fields and are left out.
     *
     * @param array<string, mixed> $tree
     * @return array<int, array{type: string, attribute: string}>
     */
    public function findMisfits(string $entityType, array $tree): array
    {
        $root = $this->combinePool->getCombineClass($entityType);
        if (isset($tree['attribute'])) {
            $tree = ['conditions' => [$tree]]; // a single condition without a group
        }
        // The root is always the one of the record type, whatever the tree says
        return $root === null ? [] : $this->findMisfitsBelow(['type' => $root] + $tree);
    }

    /**
     * @param array<string, mixed> $node
     * @return array<int, array{type: string, attribute: string}>
     */
    private function findMisfitsBelow(array $node): array
    {
        $children = array_filter((array) ($node['conditions'] ?? []), 'is_array');
        $combine = $children === [] ? null : $this->createForWalk((string) $node['type']);
        if ($combine === null) {
            return [];
        }
        // What a related record offers depends on the relation
        $combine->addData(array_diff_key($node, ['conditions' => true]));
        $offered = [];
        foreach ($this->childOptionGroups($combine) as $group) {
            $offered += array_flip(array_column($group['options'], 'value'));
        }

        $misfits = [];
        foreach ($children as $child) {
            // An import or the REST API can bring anything
            [$type, $attribute] = array_map(
                static fn (string $field): string => is_string($child[$field] ?? null) ? $child[$field] : '',
                ['type', 'attribute']
            );
            $type = ltrim($type, '\\');
            if (!is_a($type, AbstractCondition::class, true) || is_a($type, TriggerData::class, true)) {
                continue;
            }
            if (!isset($offered[$type]) && !isset($offered[$type . '|' . $attribute])) {
                $misfits[] = ['type' => $type, 'attribute' => $attribute];
            } elseif (is_a($type, Combine::class, true)) {
                array_push($misfits, ...$this->findMisfitsBelow(['type' => $type] + $child));
            }
        }
        return $misfits;
    }

    /**
     * A stored condition in words: "Order Total is more than"
     *
     * @param array<string, mixed> $node
     * @return array{label: string, input_type: string, choices: string[], choice_labels: string[]}|null null when
     *     this record type has no such condition. No choices means that any value is fine.
     */
    public function describe(string $entityType, array $node): ?array
    {
        $type = is_string($node['type'] ?? null) ? ltrim($node['type'], '\\') : '';
        if (!isset($this->getReachable($entityType)[$type]) || is_a($type, Combine::class, true)) {
            return null;
        }
        $condition = $this->createNode($entityType, $type);
        $condition->setAttribute((string) $node['attribute']);
        $condition->setOperator((string) ($node['operator'] ?? ''));
        // The path of a value: steps.find_orders.count
        $name = $condition instanceof TriggerData
            ? ucfirst(str_replace('_', ' ', substr((string) strrchr('.' . $node['attribute'], '.'), 1)))
            : (string) (((array) $condition->loadAttributeOptions()->getAttributeOption())[$node['attribute']] ?? '');

        $inputType = (string) $condition->getInputType();
        $choices = in_array($inputType, ['select', 'multiselect'], true) ? self::getChoices($condition) : [];

        return [
            'label' => trim(($name ?: $node['attribute']) . ' ' . $condition->getOperatorName()),
            'input_type' => $inputType,
            'choices' => array_map('strval', array_column($choices, 'value')),
            'choice_labels' => array_map('strval', array_column($choices, 'label')),
        ];
    }

    /**
     * combine / leaf / related / trigger_data. Order matters: the relation
     * combine IS a combine and the trigger-data leaf IS a leaf, so the two
     * specialized kinds are recognized first (subclasses included).
     */
    private function classifyKind(AbstractCondition $node): string
    {
        if ($node instanceof RelatedEntityCombine) {
            return self::KIND_RELATED;
        }
        if ($node instanceof TriggerData) {
            return self::KIND_TRIGGER_DATA;
        }
        return $node instanceof Combine ? self::KIND_COMBINE : self::KIND_LEAF;
    }

    /**
     * Validate-then-create. See the class docblock for why the reachability
     * lookup runs BEFORE any class-loader contact with the request value.
     *
     * @throws \InvalidArgumentException
     */
    private function createNode(string $entityType, string $nodeType): AbstractCondition
    {
        if (!isset($this->getReachable($entityType)[$nodeType])) {
            throw new \InvalidArgumentException(sprintf(
                'Condition type "%s" is not reachable from the "%s" condition root',
                $nodeType,
                $entityType
            ));
        }
        if (!is_a($nodeType, AbstractCondition::class, true)) {
            throw new \InvalidArgumentException(sprintf(
                'Condition type "%s" must extend %s',
                $nodeType,
                AbstractCondition::class
            ));
        }
        $node = $this->objectManager->create($nodeType);
        if (!$node instanceof AbstractCondition) {
            throw new \InvalidArgumentException(sprintf(
                'Condition type "%s" must extend %s',
                $nodeType,
                AbstractCondition::class
            ));
        }
        return $node;
    }

    /**
     * Transitive closure of the entity root's new-child options: class => the
     * label it was offered under. Cycle-guarded through the visited set (the
     * order root offers the customer subtree, the relation combine offers
     * itself, …) and memoized per entity type for the life of the request.
     *
     * Only combines are instantiated during the walk — a leaf offers no
     * children, so its class name is recorded without ever being constructed
     * (`is_a(..., true)` answers "is this a combine?" from the class name).
     *
     * @return array<string, string>
     */
    private function getReachable(string $entityType): array
    {
        if (isset($this->reachableByEntityType[$entityType])) {
            return $this->reachableByEntityType[$entityType];
        }

        $root = $this->getRootType($entityType);
        $labels = [
            $root => (string) __('Conditions'),
            // No longer in the menu, but existing workflows use it
            TriggerData::class => (string) __('Value from the event'),
        ];
        $visited = [];
        $queue = [$root];

        while ($queue !== []) {
            $class = (string) array_shift($queue);
            if (isset($visited[$class])) {
                continue;
            }
            $visited[$class] = true;
            if (!is_a($class, Combine::class, true)) {
                continue;
            }
            $combine = $this->createForWalk($class);
            if ($combine === null) {
                continue;
            }
            foreach ($this->childOptionGroups($combine) as $group) {
                foreach ($group['options'] as $option) {
                    $childClass = $this->classPart($option['value']);
                    if ($childClass === '') {
                        continue;
                    }
                    // A real optgroup names the CLASS ("Order Attribute") while
                    // its options name attributes; an ungrouped option names the
                    // class itself ("Order Items"). First offer wins.
                    $labels[$childClass] ??= $group['grouped'] ? $group['label'] : $option['label'];
                    if (!isset($visited[$childClass])) {
                        $queue[] = $childClass;
                    }
                }
            }
        }

        return $this->reachableByEntityType[$entityType] = $labels;
    }

    /**
     * Instantiate a combine for the reachability walk. A class that cannot be
     * constructed (broken third-party DI wiring) must not take the whole
     * editor down with it: its subtree is skipped and the class stays
     * reachable, so a direct request for it surfaces the real failure.
     */
    private function createForWalk(string $class): ?Combine
    {
        try {
            $combine = $this->objectManager->create($class);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'Workflow condition class "%s" could not be instantiated for condition metadata: %s',
                $class,
                $e->getMessage()
            ));
            return null;
        }
        return $combine instanceof Combine ? $combine : null;
    }

    /**
     * The "Add condition" menu as the client renders it: a list of groups.
     *
     * @return array<int, array{label: string, options: array<int, array{value: string, label: string}>}>
     */
    private function newChildren(Combine $combine): array
    {
        $groups = [];
        foreach ($this->childOptionGroups($combine) as $group) {
            $groups[] = ['label' => $group['label'], 'options' => $group['options']];
        }
        return $groups;
    }

    /**
     * Sorts the choices of a "new condition" list into groups. Those without a group come last, together.
     * Empty groups and "Please choose" are left out.
     *
     * @return array<int, array{label: string, grouped: bool, options: array<int, array{value: string, label: string}>}>
     */
    private function childOptionGroups(Combine $combine): array
    {
        $raw = $combine->getNewChildSelectOptions();
        $ungrouped = [];
        $groups = [];
        foreach (is_array($raw) ? $raw : [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $label = (string) ($entry['label'] ?? '');
            $value = $entry['value'] ?? null;
            if (is_array($value)) {
                $options = $this->childOptions($value);
                if ($options !== []) {
                    $groups[] = ['label' => $label, 'grouped' => true, 'options' => $options];
                }
                continue;
            }
            $options = $this->childOptions([$entry]);
            if ($options !== []) {
                $ungrouped[] = $options[0];
            }
        }

        if ($ungrouped !== []) {
            $groups[] = ['label' => (string) __('More conditions'), 'grouped' => false, 'options' => $ungrouped];
        }
        return $groups;
    }

    /**
     * @param array<int|string, mixed> $raw
     * @return array<int, array{value: string, label: string}>
     */
    private function childOptions(array $raw): array
    {
        $options = [];
        foreach ($raw as $option) {
            if (!is_array($option)) {
                continue;
            }
            $value = $option['value'] ?? null;
            if (!is_string($value) || $value === '') {
                continue;
            }
            $options[] = ['value' => $value, 'label' => (string) ($option['label'] ?? '')];
        }
        return $options;
    }

    /**
     * The class part of a child-option value: `FQCN` or `FQCN|attribute`.
     */
    private function classPart(string $value): string
    {
        $separator = strpos($value, '|');
        return $separator === false ? $value : substr($value, 0, $separator);
    }

    /**
     * Per-attribute metadata for a leaf, asked of the leaf exactly the way the
     * stock widget asks a rendered row: set the attribute, then read the input
     * type, value element, operators and inline value options.
     *
     * @return array<string, array<string, mixed>>
     */
    private function attributes(AbstractCondition $leaf): array
    {
        $options = $leaf->loadAttributeOptions()->getAttributeOption();
        if (!is_array($options)) {
            return [];
        }
        $attributes = [];
        foreach ($options as $code => $label) {
            $code = (string) $code;
            $leaf->setAttribute($code);
            // Leaves memoize their resolved option list per instance (see
            // Order\Attribute::getValueSelectOptions) — clear it so attribute
            // N+1 is not served attribute N's options.
            $leaf->unsetData('value_select_options');
            $valueElement = (string) $leaf->getValueElementType();
            $attributes[$code] = [
                'label' => (string) $label,
                'input_type' => (string) $leaf->getInputType(),
                'value_element' => $valueElement,
                'operators' => $this->operators($leaf),
                // Served inline when the leaf has a bounded list; an unbounded
                // source (search-typed pickers) legitimately returns nothing.
                'value_options' => $this->valueOptions($leaf, $valueElement),
            ];
            if ($leaf instanceof AbstractWorkflowCondition && $leaf->isMoney()) {
                $attributes[$code]['kind'] = ReadableValue::MONEY;
            }
            $help = $leaf instanceof AbstractWorkflowCondition ? $leaf->getFieldHelp() : '';
            if ($help !== '') {
                $attributes[$code]['help'] = $help;
            }
        }
        return $attributes;
    }

    /**
     * The values to choose from, only for fields that have such a list: each one is a query. Text
     * fields with suggestions have one, too, such as the regions of a country.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function valueOptions(AbstractCondition $leaf, string $valueElement): array
    {
        $hasList = $valueElement !== 'date'
            && ($valueElement !== 'text' || $leaf instanceof SuggestsValuesInterface);

        return $hasList ? self::getChoices($leaf) : [];
    }

    /**
     * What a condition can be compared with. "Is empty" is a comparison of its own, so there is no empty choice.
     *
     * @return array<int, array{value: string, label: string, group?: string}>
     */
    public static function getChoices(AbstractCondition $condition): array
    {
        $options = array_values(array_filter(
            self::flattenOptions($condition->getValueSelectOptions()),
            static fn (array $option): bool => $option['value'] !== '' && $option['label'] !== ''
        ));
        return $options !== [] || $condition->getInputType() !== 'boolean' ? $options : [
            ['value' => '1', 'label' => (string) __('Yes')],
            ['value' => '0', 'label' => (string) __('No')],
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function operators(AbstractCondition $condition): array
    {
        return self::flattenOptions($condition->getOperatorSelectOptions());
    }

    /**
     * The comparisons that make sense for each kind of variable
     *
     * @return array<string, array<int, array{value: string, label: string}>>
     */
    private function operatorsByKind(): array
    {
        return array_map(self::flattenOptions(...), Operators::getByKind());
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function aggregators(Combine $combine): array
    {
        return self::flattenOptions($combine->loadAggregatorOptions()->getAggregatorSelectOptions());
    }

    /**
     * Nothing for a group that only knows TRUE and FALSE: whoever shows it has better words for that,
     * and couldn't tell it from the others in the language of the admin.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function combineValueOptions(Combine $combine): array
    {
        $options = self::flattenOptions($combine->loadValueOptions()->getValueSelectOptions());
        $plain = ['1' => (string) __('TRUE'), '0' => (string) __('FALSE')];
        return array_column($options, 'label', 'value') == $plain ? [] : $options;
    }

    /**
     * Relations sourced FROM this entity type, keyed by the pool code the
     * RelatedEntity combine stores in `relation`. Cardinality travels with the
     * row because the match mode only means something for a to-many relation.
     *
     * @return array<int, array{value: string, label: string, cardinality: string}>
     */
    private function relations(string $entityType, RelatedEntityCombine $node): array
    {
        $rows = [];
        $chosen = $node->getData('relation');
        foreach ($this->relationPool->getBySourceEntityType($entityType) as $code => $relation) {
            /** @var RelationInterface $relation */
            $rows[] = [
                'value' => (string) $code,
                'label' => (string) $relation->getLabel(),
                'cardinality' => $relation->getCardinality(),
                // Only what this kind of record has
                'new_children' => $this->newChildren($node->setData('relation', (string) $code)),
            ];
        }
        $node->setData('relation', $chosen);
        return $rows;
    }

    /**
     * ANY / ALL / NONE over a to-many relation (docs/06-conditions.md
     * "Related-entity conditions").
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function matchModes(): array
    {
        return [
            ['value' => RelatedEntityCombine::MATCH_ANY, 'label' => (string) __('At least one of them')],
            ['value' => RelatedEntityCombine::MATCH_ALL, 'label' => (string) __('All of them')],
            ['value' => RelatedEntityCombine::MATCH_NONE, 'label' => (string) __('None of them')],
        ];
    }

    /**
     * Label a node was offered under by its parent combine; the raw class name
     * is the last resort so an unlabeled third-party node still renders.
     */
    private function labelFor(string $entityType, string $nodeType): string
    {
        $label = $this->getReachable($entityType)[$nodeType] ?? '';
        return $label !== '' ? $label : $nodeType;
    }

    /**
     * A list without nesting. Each choice keeps the outermost group it was in: "Ground" says little
     * without "UPS".
     *
     * @param mixed $raw
     * @param string|null $group heading of the group around it
     * @return array<int, array{value: string, label: string, group?: string}>
     */
    public static function flattenOptions(mixed $raw, ?string $group = null): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $rows = [];
        foreach ($raw as $key => $option) {
            if (!is_array($option)) {
                // A plain code => label hash is a legal option source too.
                $rows[] = self::optionRow((string) $key, (string) $option, $group);
                continue;
            }
            $value = $option['value'] ?? null;
            if (is_array($value)) {
                // The outermost heading wins for deeper nesting (website >
                // store group > store view reads best as one website group).
                $heading = trim((string) ($option['label'] ?? ''));
                $rows = array_merge(
                    $rows,
                    self::flattenOptions($value, $group ?? ($heading !== '' ? $heading : null))
                );
                continue;
            }
            if ($value === null || is_object($value)) {
                continue;
            }
            $rows[] = self::optionRow(
                is_bool($value) ? (string) (int) $value : (string) $value,
                (string) ($option['label'] ?? ''),
                $group
            );
        }
        return $rows;
    }

    /**
     * @return array{value: string, label: string, group?: string}
     */
    private static function optionRow(string $value, string $label, ?string $group): array
    {
        // Core indents store views with non-breaking spaces and keeps some names of attributes as HTML
        $label = html_entity_decode($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $row = ['value' => $value, 'label' => (string) preg_replace('/^[\s\x{A0}]+|[\s\x{A0}]+$/u', '', $label)];
        if ($group !== null && $group !== '') {
            $row['group'] = $group;
        }
        return $row;
    }
}
