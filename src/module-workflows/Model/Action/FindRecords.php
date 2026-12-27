<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Action;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\BatchCapableActionInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\ConfiguredOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\ReturnsRecordsInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\LineItemSourceInterface;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\Search\RecordSource;
use MageOS\Workflows\Model\Search\SearchException;

/**
 * "Get Orders", "Get Products" and so on: looks up records in the middle of a
 * workflow. What differs between them is the source, see etc/di.xml.
 */
class FindRecords extends AbstractAction implements
    ReturnsRecordsInterface,
    ConfiguredOutputInterface,
    SimulateableActionInterface,
    BatchCapableActionInterface,
    ConfigFieldTypesInterface
{
    public function __construct(
        private readonly RecordSearch $search,
        private readonly RecordSource $source,
        private readonly string $code
    ) {
    }

    public function getSource(): RecordSource
    {
        return $this->source;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getLabel(): string
    {
        return (string) __('Get %1', $this->source->getLabel());
    }

    public function getDescription(): string
    {
        return $this->source->getDescription();
    }

    public function getGroup(): string
    {
        return (string) __('Get Data');
    }

    /**
     * Whoever may not see customers in the admin can't read them with a workflow
     */
    public function getAclResource(): ?string
    {
        return $this->source->getAclResource();
    }

    public function getConfigFieldTypes(): array
    {
        return ['conditions' => self::CONDITIONS];
    }

    public function getConfigForm(): array
    {
        $withRecords = ['result' => ['records', '']];
        $options = [['value' => 'records', 'label' => (string) __('Records and total count')]];
        $help = (string) __('Count only gives later steps the total without loading individual records.');
        if ($this->source instanceof LineItemSourceInterface) {
            $withRecords['result'][] = 'with_lines';
            $help = (string) __('Choose line items to repeat steps for each product in each order. Count only skips the records.');
            $options[] = ['value' => 'with_lines', 'label' => (string) __('Records with line items and total count')];
        }
        $options[] = ['value' => 'count', 'label' => (string) __('Count only')];
        $sortable = [['value' => '', 'label' => (string) __('Newest')]];
        foreach ($this->source->getFields() as $code => $field) {
            if ($field->isSortable()) {
                $sortable[] = ['value' => $code, 'label' => $field->label];
            }
        }
        return [
            ['name' => 'result', 'label' => (string) __('What do you need?'), 'type' => 'select',
                'required' => false, 'default' => 'records', 'options' => $options,
                'help' => $help],
            ['name' => 'conditions', 'label' => (string) __('Conditions'), 'type' => 'conditions', 'entity' => $this->code,
                'required' => false, 'help' => (string) __('Without conditions every record matches.')],
            ['name' => 'sort', 'label' => (string) __('Sort by'), 'type' => 'select', 'required' => false, 'default' => '',
                'depends' => $withRecords, 'options' => $sortable],
            ['name' => 'direction', 'label' => (string) __('Start with'), 'type' => 'select', 'required' => false, 'default' => 'desc',
                'depends' => $withRecords,
                'options' => [
                    ['value' => 'desc', 'label' => (string) __('The highest or newest')],
                    ['value' => 'asc', 'label' => (string) __('The lowest or oldest')],
                ]],
            ['name' => 'limit', 'label' => (string) __('Maximum'), 'type' => 'integer', 'required' => false,
                'depends' => $withRecords,
                'min' => 1, 'max' => RecordSearch::MAX_RECORDS, 'default' => RecordSearch::DEFAULT_RECORDS,
                'help' => (string) __(
                    'Up to %1. When more match, the others are left out.',
                    RecordSearch::MAX_RECORDS
                )],
        ];
    }

    public function getOutputFields(): array
    {
        return [
            'items' => $this->source->getLabel(),
            'count' => (string) __('Number of results'),
        ];
    }

    public function getConfiguredOutputFields(array $config): array
    {
        $fields = $this->getOutputFields();
        if (self::countsOnly($config)) {
            unset($fields['items']);
        }
        return $fields;
    }

    public function getRecordType(): string
    {
        return $this->source->getRecordType();
    }

    /**
     * Older definitions return a list and its total.
     *
     * @param array<string, mixed> $config
     */
    public static function countsOnly(array $config): bool
    {
        return ($config['result'] ?? null) === 'count';
    }

    /** @param array<string, mixed> $config */
    public function supportsResult(array $config): bool
    {
        $result = $config['result'] ?? 'records';
        return in_array($result, ['records', '', 'count'], true)
            || ($result === 'with_lines' && $this->source instanceof LineItemSourceInterface);
    }

    /** @param array<string, mixed> $config */
    private function sourceFor(array $config): RecordSource
    {
        return ($config['result'] ?? null) === 'with_lines' && $this->source instanceof LineItemSourceInterface
            ? $this->source->withLineItems()
            : $this->source;
    }

    public function getRecordFields(): array
    {
        $fields = array_filter($this->source->getFields(), static fn (Field $field): bool => $field->isInResult);
        return ['entity_id' => (string) __('ID')]
            + array_map(static fn (Field $field): string => $field->label, $fields);
    }

    /**
     * A record to show what the next steps can use, for whoever may see it
     *
     * @param array<string, mixed> $config the settings as the merchant wrote them
     * @return array<string, mixed>
     */
    public function getExample(array $config): array
    {
        if (self::countsOnly($config) || !$this->source->isAvailable() || !$this->search->isAllowed($this->source)) {
            return [];
        }
        $conditions = $this->stringConfig($config, 'conditions') ?? '';
        try {
            $source = $this->sourceFor($config);
            // What a placeholder will contain is only known in a run
            $found = str_contains($conditions, '{{') ? [] : $this->search->find(
                $source,
                $conditions,
                $this->stringConfig($config, 'sort') ?? '',
                $this->stringConfig($config, 'direction') !== 'asc',
                1
            );
            return ($found ?: $this->search->find($source, '', '', true, 1))[0] ?? [];
        } catch (SearchException) {
            return [];
        }
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        if (!$this->source->isAvailable()) {
            return ActionResult::failure((string) __('This shop has no %1.', $this->source->getLabel()));
        }
        $conditions = $this->stringConfig($config, 'conditions') ?? '';
        try {
            $websiteIds = $this->search->websitesFor($ctx);
            if (self::countsOnly($config)) {
                return ActionResult::success([
                    'count' => $this->search->count($this->source, $conditions, $websiteIds, true),
                ]);
            }
            if (!$this->supportsResult($config)) {
                return ActionResult::failure((string) __('Choose records and total count or count only.'));
            }
            $limit = min($this->intConfig($config, 'limit', RecordSearch::DEFAULT_RECORDS), RecordSearch::MAX_RECORDS);
            $items = $this->search->find(
                $this->sourceFor($config),
                $conditions,
                $this->stringConfig($config, 'sort') ?? '',
                $this->stringConfig($config, 'direction') !== 'asc',
                $limit,
                $websiteIds
            );
            // The list ends at the maximum, but a report has to name the real number
            $count = count($items) < $limit
                ? count($items)
                : $this->search->count($this->source, $conditions, $websiteIds, true);
        } catch (SearchException $e) {
            return ActionResult::failure($e->getMessage());
        }
        return ActionResult::success(['items' => $items, 'count' => $count]);
    }

    /**
     * What was found before a run waited, as it is now. Records that are gone are left out.
     *
     * @param array<int, mixed> $items
     * @return array<int, mixed>
     */
    public function refresh(array $items): array
    {
        $ids = array_filter(array_map(static fn (mixed $item): int => (int) ($item['entity_id'] ?? 0), $items));
        $source = isset($items[0]['lines']) && $this->source instanceof LineItemSourceInterface
            ? $this->source->withLineItems()
            : $this->source;
        $records = $source->isAvailable() ? $this->search->reload($source, $ids) : [];

        return array_values(array_filter(array_map(
            static fn (mixed $item): mixed => $records[(int) ($item['entity_id'] ?? 0)] ?? null,
            $items
        )));
    }

    /**
     * Reads for real, so a test shows what the next steps get
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        if (!$this->search->isAllowed($this->source)) {
            return ActionResult::failure((string) __('You don\'t have the permission to see these records.'));
        }
        $result = $this->execute($ctx, $config);
        if ($result->isFailure()) {
            return $result;
        }
        $count = $result->getOutput()['count'];
        if (self::countsOnly($config)) {
            return $this->simulated(
                (string) __('%1: %2 found. Count only.', $this->source->getLabel(), $count),
                $result->getOutput()
            );
        }
        $items = $result->getOutput()['items'];
        return $this->simulated(
            (string) ($count > count($items)
                ? __('%1: %2 found, %3 used (the maximum)', $this->source->getLabel(), $count, count($items))
                : __('%1: %2 found', $this->source->getLabel(), $count)),
            $result->getOutput()
        );
    }
}
