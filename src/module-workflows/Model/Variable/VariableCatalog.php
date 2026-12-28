<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Variable;

use Magento\Framework\Phrase;
use MageOS\Workflows\Api\ActionInterface;
use MageOS\Workflows\Api\ConfiguredListsInterface;
use MageOS\Workflows\Api\ConfiguredOutputInterface;
use MageOS\Workflows\Api\ConfiguredRecordsInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\PreviewsEmailInterface;
use MageOS\Workflows\Api\ReturnsRecordsInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\FindRecords;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Lookup\RecordUrls;
use MageOS\Workflows\Model\Search\LineItemSourceInterface;
use MageOS\Workflows\Model\Text\ListLayout;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * Every value a workflow can use in its texts and settings, with a name a
 * merchant understands. Built from the same data a run gets, so whatever is
 * listed here also resolves.
 *
 * Each entry: path ("trigger.grand_total"), label, group, type ("text" or
 * "list"), common (what most people look for), named (false = only known by
 * its code), sample (as it reads in a text, "$129.00"), raw (as programs get
 * it, "129.0000"), kind (see ReadableValue) and options (what a condition can
 * compare it with, only for values that aren't a field of the record). Lists also have columns (the
 * fields of an item) with column_labels, usual_line and usual_columns (what
 * the filters "lines" and "table" show by default), and record_types (what a
 * step inside a loop can work on). The totals of an order are a list of the
 * kind "record": a table with a line per column, nothing to loop through.
 *
 * "often" marks the few values most texts need. "format" is the filter a value
 * is inserted with when it isn't to appear as it is: a link becomes a button.
 */
class VariableCatalog
{
    private const RARE_COLUMNS = ['entity_id', 'created_at', 'updated_at'];

    /** Files and lists behind the picture of a product, which has a name of its own */
    private const HIDDEN = ['media_gallery', 'image', 'small_image', 'thumbnail', 'swatch_image'];

    /** By the type of the question of an approval */
    private const KINDS_OF_ANSWERS = ['number' => ReadableValue::NUMBER, 'boolean' => ReadableValue::YES_NO];

    private const MAX_DEPTH = 3;
    private const MAX_SAMPLE = 120;

    /** Fields of an order or cart item that merchants look for */
    private const ITEM_LABELS = [
        'sku' => 'SKU',
        'name' => 'Name',
        'qty_ordered' => 'Quantity',
        'qty' => 'Quantity',
        'qty_requested' => 'Quantity',
        'price' => 'Price',
        'row_total' => 'Row total',
        'product_id' => 'Product ID',
        'image_url' => 'Picture',
    ];

    /** What most texts are about */
    private const OFTEN = [
        'trigger.increment_id', 'trigger.grand_total', 'trigger.items', 'trigger.totals', 'trigger.customer_firstname',
        'trigger.customer_email', 'trigger.firstname', 'trigger.email', 'trigger.name', 'trigger.sku', 'trigger.price',
        'trigger.product_name', 'trigger.product_url', 'trigger.cart_url', 'trigger.comment', 'trigger.title',
        'trigger.detail', 'item.name', 'item.sku', 'item.increment_id', 'item.email', 'item.customer_email',
    ];
    /** The same for what steps before give */
    private const OFTEN_RESULTS = ['items', 'coupon_code', 'note', 'answer', 'value', 'code'];

    /** What a button says. Other links "Open". */
    private const BUTTONS = [
        'cart_url' => 'Open my cart',
        'product_url' => 'See the product',
        'wishlist_url' => 'Open my wish list',
        'run_url' => 'Open the run',
        'record_url' => 'Open in the admin',
    ];
    /** Links that are no button, because they aren't what an email is for */
    private const SMALL_LINKS = ['unsubscribe_url' => 'Unsubscribe'];

    private readonly ListLayout $listLayout;

    private readonly StepNames $stepNames;

    /** Reads out the samples of the current request */
    private ?ValueReader $reader = null;

    public function __construct(
        private readonly TriggerRegistry $triggerRegistry,
        private readonly TriggerPayload $triggerPayload,
        private readonly ActionPool $actionPool,
        private readonly LoopItems $loopItems,
        private readonly ReadableValue $readableValue,
        private readonly ShopFormats $shopFormats,
        private readonly RecordUrls $recordUrls
    ) {
        $this->listLayout = new ListLayout();
        $this->stepNames = new StepNames($actionPool, $triggerRegistry);
    }

    /**
     * @param int $entityId entity whose real values are used as samples; 0 = example values
     * @return array<int, array<string, mixed>>
     */
    public function getVariables(
        string $triggerType,
        string $triggerRef,
        string $entityType,
        int $entityId = 0
    ): array {
        $payload = $this->getSamplePayload($triggerType, $triggerRef, $entityType, $entityId);
        $this->reader = $this->createReader(['trigger' => $payload], $entityType);
        $variables = [];

        $trigger = $this->getTrigger($triggerType, $triggerRef);
        if ($trigger !== null) {
            foreach ($trigger['fields'] ?? [] as $field) {
                $this->add($variables, $payload, $field, (string) new Phrase((string) $trigger['label']), true);
            }
        }
        $entity = $this->triggerRegistry->getEntity($entityType);
        $entityLabel = $entity !== null ? (string) new Phrase($entity['label']) : $entityType;
        foreach ($entity['fields'] ?? [] as $field) {
            $this->add($variables, $payload, $field, $entityLabel);
        }
        if ($this->recordUrls->canLinkTo($entityType)) {
            $variables['workflow.record_url'] = $this->variable(
                'workflow.record_url',
                (string) match ($entityType) {
                    'sales_order' => __('Link to the order (for your team)'),
                    'catalog_product' => __('Link to the product (for your team)'),
                    'customer' => __('Link to the customer (for your team)'),
                    default => __('Link to the record (for your team)'),
                },
                $entityLabel,
                true,
                $entityId > 0 ? $this->recordUrls->getLink($entityType, $entityId) : null
            );
        }
        $this->addRemaining($variables, $payload, 'trigger', $entityLabel, 1);

        $workflow = (string) __('Workflow');
        foreach ([
            'workflow.run_url' => (string) __('Link to the run (for your team)'),
            'workflow.name' => (string) __('Workflow name'),
            'workflow.started_at' => (string) __('Start of the run'),
            'workflow.run_id' => (string) __('Run ID'),
            'workflow.id' => (string) __('Workflow ID'),
        ] as $path => $label) {
            $variables[$path] = $this->variable($path, $label, $workflow, false);
        }

        return array_values($variables);
    }

    /**
     * What a step can use on top of the trigger: the results of the steps that
     * run before it, and inside a loop the current item.
     *
     * @param array<int, array<string, mixed>> $triggerVariables from getVariables()
     * @param array<string, mixed> $payload the trigger data, for samples
     * @param bool $withRecords whether to look up a real record as the sample of a "Get …" step
     * @return array<int, array<string, mixed>>
     */
    public function getStepVariables(
        Definition $definition,
        string $stepKey,
        array $triggerVariables,
        array $payload,
        string $entityType = '',
        bool $withRecords = false
    ): array {
        if (!$definition->hasStep($stepKey)) {
            return [];
        }
        $available = array_diff($definition->getStepsBefore($stepKey), array_keys($definition->getExpiredResults($stepKey)));
        $examples = $withRecords ? $this->findExamples($definition, $available) : [];
        $this->reader = $this->createReader(['trigger' => $payload, 'steps' => $examples], $entityType);
        $loops = $definition->getEnclosingLoops($stepKey);
        $names = $this->getStepNames($definition);
        $variables = [];
        $emails = [];
        foreach ($available as $key) {
            // The results of another loop's steps are gone once it is done
            if (!in_array($key, $loops, true) && in_array($definition->getLoopOf($key), [null, ...$loops], true)) {
                if ($this->getAction($definition, $key) instanceof PreviewsEmailInterface) {
                    $emails[] = $key;
                } else {
                    $this->addStepOutput($variables, $definition, $key, $names[$key], $examples[$key]['items'] ?? []);
                }
            }
        }
        // Hardly anybody needs the subject of an email that was sent before
        foreach ($emails as $key) {
            $this->addStepOutput($variables, $definition, $key, $names[$key], []);
        }
        $variables = $this->tellApart($variables);
        $known = array_column([...$triggerVariables, ...array_values($variables)], null, 'path');
        $samples = ['trigger' => $payload, 'steps' => $examples];
        foreach ($loops as $level => $loopKey) {
            $list = trim((string) ($definition->getStep($loopKey)['list'] ?? ''));
            $first = $this->firstItem($samples, $list);
            $parent = $level === 0 && count($loops) > 1;
            $this->addItem($variables, $known[$list] ?? [], $first, $list, $parent);
            $samples['item'] = $first;
            $lines = $this->lineItems($definition, $list, $first);
            if ($lines !== null) {
                $known['item.lines'] = $lines;
                if (!$parent) {
                    $variables['item.lines'] = $lines;
                }
                unset($first['lines']);
            }
            // A list on an item (for example the lines of an order). A record, such
            // as a shipping address, is not a second list.
            foreach ($first as $name => $value) {
                if (is_array($value) && array_is_list($value) && preg_match('/^[a-zA-Z0-9_-]+$/D', (string) $name)) {
                    $path = 'item.' . $name;
                    $known[$path] = $this->variable(
                        $path,
                        ValueNames::humanize((string) $name),
                        (string) __('Current item'),
                        true,
                        $value
                    );
                    if (!$parent) {
                        $variables[$path] = $known[$path];
                    }
                }
            }
        }
        return array_values($variables);
    }

    /**
     * Use declared columns even if there is no example order or the first product was deleted.
     *
     * @param array<string, mixed> $first
     * @return array<string, mixed>|null
     */
    private function lineItems(Definition $definition, string $list, array $first): ?array
    {
        if (!preg_match('/^steps\.([a-zA-Z0-9_-]+)\.items$/D', $list, $match)
            || !$definition->hasStep($match[1])
            || ($definition->getStep($match[1])['config']['result'] ?? '') !== 'with_lines'
        ) {
            return null;
        }
        $action = $this->getAction($definition, $match[1]);
        $source = $action instanceof FindRecords ? $action->getSource() : null;
        if (!$source instanceof LineItemSourceInterface) {
            return null;
        }
        $fields = $source->getLineItemFields();
        $empty = array_fill_keys(array_keys($fields), '');
        $group = (string) __('Current item');
        $label = (string) __('Line items');
        $example = $first['lines'] ?? [];
        return [
            'column_labels' => $fields,
            'sample' => !$example ? null : $this->variable('item.lines', $label, $group, true, $example)['sample'],
        ] + $this->variable('item.lines', $label, $group, true, [$empty]);
    }

    /**
     * @param array<string, array<string, mixed>> $variables
     * @param array<string, mixed> $known list description
     * @param array<string, mixed> $first
     */
    private function addItem(array &$variables, array $known, array $first, string $list, bool $parent): void
    {
        $group = (string) ($parent ? __('Outer item') : __('Current item'));
        $prefix = $parent ? 'loop.parent' : 'item';
        $columns = $known['columns'] ?? [];
        if ($columns === []) {
            $variables[$prefix] = $this->variable($prefix, $group, $group, true, '');
        }
        $isFound = str_starts_with($list, 'steps.');
        foreach ($columns as $column) {
            $path = $prefix . '.' . $column;
            $variables[$path] = $this->variable(
                $path,
                (string) ($known['column_labels'][$column] ?? ValueNames::humanize($column)),
                $group,
                isset(self::ITEM_LABELS[$column]) || ($isFound && !in_array($column, self::RARE_COLUMNS, true)),
                $first[$column] ?? '',
                $first,
                true
            );
        }
        $index = $parent ? 'loop.parent_index' : 'loop.index';
        $variables[$index] = $this->variable($index, (string) __('Position in the list'), $group, true, '1');
    }

    /**
     * "Note about the decision (Ask Tom)", when somebody else is asked as well
     *
     * @param array<string, array<string, mixed>> $variables results of steps, grouped by the name of the step
     * @return array<string, array<string, mixed>>
     */
    private function tellApart(array $variables): array
    {
        $times = array_count_values(array_column($variables, 'label'));
        foreach ($variables as $path => $variable) {
            if ($times[$variable['label']] > 1) {
                $variables[$path]['label'] = $variable['label'] . ' (' . $variable['group'] . ')';
                // The editor knows how steps are called by now and can add that instead
                $variables[$path]['name'] = $variable['label'];
            }
        }
        return $variables;
    }

    /**
     * What to call the steps whose results can be used: two that would have the same name get a number
     *
     * @return array<string, string> by step
     */
    private function getStepNames(Definition $definition): array
    {
        $names = $seen = [];
        foreach ($definition->getRunOrder() as $key) {
            $name = $this->stepNames->getNameIn($definition, $key);
            $seen[$name] = ($seen[$name] ?? 0) + 1;
            $names[$key] = $seen[$name] === 1 ? $name : $name . ' ' . $seen[$name];
        }
        return $names;
    }

    /**
     * @param array<string, array<string, mixed>> $variables
     * @param array<int, array<string, mixed>> $examples records that a "Get …" step would find
     */
    private function addStepOutput(
        array &$variables,
        Definition $definition,
        string $stepKey,
        string $group,
        array $examples
    ): void {
        $step = $definition->getStep($stepKey);
        $prefix = 'steps.' . $stepKey . '.';
        if ($step['type'] === Definition::STEP_FOREACH) {
            $fields = [
                'count' => (string) __('Number of items'),
                'succeeded' => (string) __('Items without a problem'),
                'failed' => (string) __('Items that failed'),
            ];
            foreach ($fields as $field => $label) {
                $variables[$prefix . $field] = $this->variable($prefix . $field, $label, $group, true, '');
            }
            return;
        }
        if ($step['type'] === Definition::STEP_APPROVAL) {
            $fields = ['decided_by' => (string) __('Decided by'), 'note' => (string) __('Note about the decision')];
            $kinds = [];
            foreach ((array) ($step['config']['payload_fields'] ?? []) as $field) {
                $name = 'payload.' . ($field['key'] ?? '');
                $fields[$name] = (string) (($field['label'] ?? '') ?: ($field['key'] ?? ''));
                $kinds[$name] = ['kind' => self::KINDS_OF_ANSWERS[$field['type'] ?? ''] ?? ReadableValue::TEXT];
            }
            foreach ($fields as $field => $label) {
                $variables[$prefix . $field] = ($kinds[$field] ?? [])
                    + $this->variable($prefix . $field, $label, $group, true, '');
            }
            return;
        }
        $action = $this->getAction($definition, $stepKey);
        if (!$action instanceof DescribesOutputInterface) {
            return;
        }
        $fields = $action instanceof ConfiguredOutputInterface
            ? $action->getConfiguredOutputFields((array) ($step['config'] ?? []))
            : $action->getOutputFields();
        $lists = $action instanceof ConfiguredListsInterface
            ? $action->getConfiguredLists((array) ($step['config'] ?? []))
            : [];
        $columns = $action instanceof ConfiguredRecordsInterface
            ? $action->getConfiguredRecordFields((array) ($step['config'] ?? []))
            : ($action instanceof ReturnsRecordsInterface ? $action->getRecordFields() : []);
        $isEmail = $action instanceof PreviewsEmailInterface;
        foreach ($fields as $field => $label) {
            $path = $prefix . $field;
            if (isset($lists[$field])) {
                $row = array_fill_keys($lists[$field], '');
                $variables[$path] = $this->variable($path, $label, $group, true, [$row]);
                $variables[$path]['sample'] = null;
                continue;
            }
            $variables[$path] = $field === 'items' && $action instanceof ReturnsRecordsInterface
                ? $this->recordList($path, $label, $group, $action, $examples, $columns)
                : $this->variable($path, $label, $group, !$isEmail, '', $fields);
        }
        if (!$action instanceof ReturnsRecordsInterface || !isset($fields['items'])) {
            return;
        }
        $usual = array_keys(ListLayout::parseColumns($variables[$prefix . 'items']['usual_columns']));
        foreach ($columns as $field => $label) {
            $path = $prefix . 'first.' . $field;
            $variables[$path] = $this->variable(
                $path,
                (string) __('First found: %1', $label),
                $group,
                in_array($field, $usual, true),
                $examples[0][$field] ?? '',
                ($examples[0] ?? []) + [LoopItems::RECORD_TYPE => $action->getRecordType()],
                true
            );
        }
    }

    /**
     * What a "Get …" step found
     *
     * @param array<string, string> $fields
     * @param array<int, array<string, mixed>> $examples
     * @return array<string, mixed>
     */
    private function recordList(
        string $path,
        string $label,
        string $group,
        ReturnsRecordsInterface $action,
        array $examples,
        array $fields
    ): array {
        $empty = array_fill_keys(array_keys($fields), '') + [LoopItems::RECORD_TYPE => $action->getRecordType()];
        $list = $this->variable($path, $label, $group, true, [$empty]);

        return [
            'sample' => $examples === [] ? null : $this->variable($path, $label, $group, true, $examples)['sample'],
            'columns' => array_keys($fields),
            'column_labels' => $fields,
            'usual_columns' => ListLayout::getUsualColumns(
                array_keys($fields),
                static fn (string $field): string => $fields[$field]
            ),
        ] + $list;
    }

    /**
     * One record per "Get …" step before this one
     *
     * @param string[] $available
     * @return array<string, array{items: array<int, array<string, mixed>>}> by step
     */
    private function findExamples(Definition $definition, array $available): array
    {
        $examples = [];
        foreach ($available as $key) {
            $action = $this->getAction($definition, $key);
            $record = $action instanceof FindRecords
                ? $action->getExample((array) ($definition->getStep($key)['config'] ?? []))
                : [];
            if ($record !== []) {
                $examples[$key] = ['items' => [$record]];
            }
        }
        return $examples;
    }

    private function getAction(Definition $definition, string $stepKey): ?ActionInterface
    {
        $code = (string) ($definition->getStep($stepKey)['action'] ?? '');

        return $this->actionPool->has($code) ? $this->actionPool->get($code) : null;
    }

    /**
     * @param array<string, mixed> $values trigger and steps
     */
    private function createReader(array $values, string $entityType): ValueReader
    {
        return new ValueReader(
            $this->readableValue,
            $this->shopFormats->get((int) ($values['trigger']['store_id'] ?? 0)),
            static function (string $path) use ($values): mixed {
                foreach (explode('.', $path) as $segment) {
                    $values = is_array($values) ? ($values[$segment] ?? null) : null;
                }
                return $values;
            },
            $entityType
        );
    }

    /**
     * @param array<string, mixed> $value trigger and steps
     * @return array<string, mixed>
     */
    private function firstItem(array $value, string $list): array
    {
        foreach (explode('.', $list) as $segment) {
            $value = is_array($value) ? ($value[$segment] ?? null) : null;
        }
        $first = is_array($value) ? reset($value) : null;
        return is_array($first) ? $first : [];
    }

    /**
     * The trigger data of a run on this entity. Values that only an event can
     * know (the previous status, the invoice) are filled with examples.
     *
     * @param array<string, mixed> $known values of the event that aren't an example
     * @return array<string, mixed>
     */
    public function getSamplePayload(
        string $triggerType,
        string $triggerRef,
        string $entityType,
        int $entityId,
        array $known = []
    ): array {
        $payload = ($entityId > 0 ? ['entity_id' => $entityId] : [])
            + $known
            + $this->triggerPayload->getCustomer((int) ($known['customer_id'] ?? 0));
        foreach ($this->getTrigger($triggerType, $triggerRef)['fields'] ?? [] as $field) {
            $this->set($payload, $field['name'], $this->readSample($field['sample']));
        }
        if ($entityId > 0) {
            return $this->triggerPayload->complete($entityType, $entityId, $payload);
        }
        foreach ($this->triggerRegistry->getEntity($entityType)['fields'] ?? [] as $field) {
            $this->set($payload, $field['name'], $this->readSample($field['sample']));
        }
        return $payload;
    }

    /**
     * @return array<int|string, mixed>|string|null a list or a record is written as JSON
     */
    private function readSample(?string $sample): array|string|null
    {
        return preg_match('/^(\[\{|\{")/', (string) $sample) === 1 ? json_decode((string) $sample, true) : $sample;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getTrigger(string $triggerType, string $triggerRef): ?array
    {
        return match ($triggerType) {
            WorkflowInterface::TRIGGER_TYPE_EVENT => $this->triggerRegistry->getByEvent($triggerRef),
            // What a scheduled run knows, with or without a record
            WorkflowInterface::TRIGGER_TYPE_SCHEDULE => [
                'label' => (string) __('Schedule'),
                'fields' => [
                    [
                        'name' => 'scheduled_at',
                        'label' => (string) __('Planned time of this run'),
                        'sample' => '2026-01-15 09:00:00',
                    ],
                    [
                        'name' => 'last_run_at',
                        'label' => (string) __('Time of the previous run'),
                        'sample' => '2026-01-14 09:00:00',
                    ],
                ],
            ],
            default => null,
        };
    }

    /**
     * @param array<string, array<string, mixed>> $variables
     * @param array<string, mixed> $payload
     * @param array{name: string, label: string, sample: ?string, common?: bool} $field
     */
    private function add(
        array &$variables,
        array $payload,
        array $field,
        string $group,
        bool $withOptions = false
    ): void {
        $path = 'trigger.' . $field['name'];
        if (isset($variables[$path])) {
            return;
        }
        $value = $payload;
        foreach (explode('.', $field['name']) as $segment) {
            $value = is_array($value) ? ($value[$segment] ?? null) : null;
        }
        $label = (string) new Phrase($field['label']);
        $variables[$path] = $this->variable($path, $label, $group, $field['common'] ?? true, $value, null, $withOptions);
    }

    /**
     * Everything else in the data, listed by its code.
     *
     * @param array<string, array<string, mixed>> $variables
     * @param array<int|string, mixed> $data
     */
    private function addRemaining(array &$variables, array $data, string $prefix, string $group, int $depth): void
    {
        foreach ($data as $key => $value) {
            $path = $prefix . '.' . $key;
            // The placeholder syntax allows nothing else in a path. A number is the ID of one record, such as
            // the address of this order: the next order has another one.
            if (isset($variables[$path]) || in_array($key, self::HIDDEN, true) || !preg_match('/^(?!\d+$)[a-zA-Z0-9_\-]+$/', (string) $key)) {
                continue;
            }
            if (is_array($value) && !array_is_list($value)) {
                if ($depth < self::MAX_DEPTH) {
                    $this->addRemaining($variables, $value, $path, $group, $depth + 1);
                }
                continue;
            }
            $names = array_map(ValueNames::humanize(...), array_slice(explode('.', $path), 1));
            $variables[$path] = ['named' => false]
                + $this->variable($path, implode(': ', $names), $group, false, $value);
        }
    }

    /**
     * @param array<array-key, mixed>|null $record what the value is a part of, null for a value of the run
     * @param bool $withOptions with the choices, for conditions. Those of the workflow's record have their own.
     * @return array<string, mixed>
     */
    private function variable(
        string $path,
        string $label,
        string $group,
        bool $common,
        mixed $value = null,
        ?array $record = null,
        bool $withOptions = false
    ): array {
        $variable = [
            'path' => $path,
            'label' => $label,
            'group' => $group,
            'common' => $common,
            'named' => true,
            'type' => is_array($value) ? 'list' : 'text',
        ];
        $segments = explode('.', $path);
        $field = (string) end($segments);
        if (in_array($path, self::OFTEN, true)
            || ($segments[0] === 'steps' && count($segments) === 3 && in_array($field, self::OFTEN_RESULTS, true))
        ) {
            $variable['often'] = true;
        }
        if (is_array($value)) {
            $isRecord = array_filter(array_keys($value), 'is_string') !== [];
            return $variable + ($isRecord ? $this->describeRecord($value) : $this->describeList($value));
        }
        $options = $withOptions ? $this->reader?->getOptions($path, $value, $record) : [];
        $kind = $this->reader?->getKind($path, $value, $record) ?? ReadableValue::TEXT;
        if ($kind === ReadableValue::LINK) {
            $text = self::SMALL_LINKS[$field] ?? self::BUTTONS[$field] ?? 'Open';
            $variable['format'] = (isset(self::SMALL_LINKS[$field]) ? 'link' : 'button')
                . ': "' . str_replace('"', '', (string) __($text)) . '"';
        }
        return $variable + ($options ? ['options' => $options] : []) + [
            'kind' => $kind,
            'sample' => is_scalar($value) ? $this->shorten((string) $this->reader?->read($path, $value, $record)) : null,
            'raw' => is_scalar($value) ? $this->shorten((string) $value) : null,
        ];
    }

    /**
     * @param array<array-key, mixed> $list
     * @return array<string, mixed>
     */
    private function describeList(array $list): array
    {
        $first = reset($list);
        $columns = is_array($first)
            ? array_values(array_filter(
                array_map('strval', array_keys($first)),
                static fn (string $column): bool => is_scalar($first[$column] ?? null)
            ))
            : [];
        $labels = [];
        foreach ($columns as $column) {
            $labels[$column] = isset(self::ITEM_LABELS[$column])
                ? (string) new Phrase(self::ITEM_LABELS[$column])
                : (string) $this->reader?->getLabel($column, $first);
        }
        $line = ListLayout::getUsualLine($columns);
        return [
            'kind' => 'list',
            'sample' => $line === ''
                ? null
                : $this->shorten($this->listLayout->renderLines([$first], $line, $this->reader)),
            'columns' => $columns,
            'column_labels' => $labels,
            'usual_line' => $line,
            'usual_columns' => ListLayout::getUsualColumns(
                $columns,
                static fn (string $column): string => $labels[$column]
            ),
            'record_types' => is_array($first) ? $this->loopItems->getRecordTypes($first) : [],
        ];
    }

    /**
     * @param array<string, mixed> $record such as the totals of an order
     * @return array<string, mixed>
     */
    private function describeRecord(array $record): array
    {
        $fields = array_keys($record);
        $labels = array_combine($fields, array_map(ValueNames::humanize(...), $fields));

        return [
            'kind' => 'record',
            'sample' => $this->shorten(str_replace(
                "\n",
                ', ',
                $this->listLayout->renderRecord($record, null, $this->reader, false)
            )),
            'columns' => $fields,
            'column_labels' => $labels,
            'usual_line' => '',
            'usual_columns' => implode(', ', array_map(
                static fn (string $field): string => $field . ': ' . $labels[$field],
                $fields
            )),
            'record_types' => [],
        ];
    }

    private function shorten(string $text): string
    {
        return mb_substr($text, 0, self::MAX_SAMPLE);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function set(array &$data, string $path, mixed $value): void
    {
        $segments = explode('.', $path);
        $last = array_pop($segments);
        $node = &$data;
        foreach ($segments as $segment) {
            $node[$segment] ??= [];
            if (!is_array($node[$segment])) {
                return;
            }
            $node = &$node[$segment];
        }
        $node[$last] ??= $value;
    }
}
