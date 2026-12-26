<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Segment;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Option\DirectoryOptions;
use MageOS\WorkflowsCustomer\Model\Option\CustomerGroupOptionSource;

/**
 * Segment codes travel with a workflow. Never bind a copied workflow to a different
 * segment just because two shops assigned the same number or used the same name.
 */
class SegmentCatalog
{
    private const TABLE = 'mageos_workflow_segment';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly CustomerGroupOptionSource $groups,
        private readonly DirectoryOptions $directory
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string, websiteId: int}>
     */
    public function options(): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()
            ->from(['s' => $this->resource->getTableName(self::TABLE)], ['code', 'name', 'website_id'])
            ->joinInner(['w' => $this->resource->getTableName('store_website')], 'w.website_id = s.website_id', [
                'website' => 'name',
            ])->order(['s.name', 'w.name']));
        return array_map(static fn (array $row): array => [
            'value' => $row['code'],
            'websiteId' => (int) $row['website_id'],
            'label' => $row['name'] . ' · ' . $row['website'],
        ], $rows);
    }

    /**
     * @return array<int, array{value: string, label: string, currency: string}>
     */
    public function websites(): array
    {
        $options = [];
        foreach ($this->stores->getWebsites() as $website) {
            if ($website instanceof Website && $website->getDefaultStore()) {
                $options[] = [
                    'value' => (string) $website->getId(),
                    'label' => (string) $website->getName(),
                    'currency' => (string) $website->getBaseCurrencyCode(),
                ];
            }
        }
        return $options;
    }

    public function websiteFor(Segment $segment): Website
    {
        $site = $this->website($segment->websiteId);
        if ($segment->uses('spent') && $site->getBaseCurrencyCode() !== $segment->currency) {
            throw new LocalizedException(__('The website currency has changed. Save a new segment.'));
        }
        return $site;
    }

    public function website(int $id): Website
    {
        $website = $this->stores->getWebsites()[$id] ?? null;
        if ($id < 1 || !$website instanceof Website || !$website->getDefaultStore()) {
            throw new LocalizedException(__('Choose a website with a store view.'));
        }
        return $website;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function groups(): array
    {
        return array_values(array_filter($this->groups->all(), static fn (array $g): bool => (int) $g['value'] > 0));
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function countries(): array
    {
        $options = [];
        foreach ($this->directory->getCountries() as $country) {
            if (is_string($country['value']) && preg_match('/^[A-Z]{2}$/D', $country['value'])) {
                $options[] = ['value' => $country['value'], 'label' => (string) $country['label']];
            }
        }
        return $options;
    }

    /**
     * @param array<mixed> $rules
     */
    public function prepare(int $websiteId, string $match, array $rules, string $name = ''): Segment
    {
        $website = $this->website($websiteId);
        $segment = new Segment(
            'sg' . bin2hex(random_bytes(12)),
            trim($name),
            $websiteId,
            (string) $website->getBaseCurrencyCode(),
            $match,
            $rules
        );
        $choices = [];
        foreach ($segment->rules as $rule) {
            if ($rule['field'] === 'group') {
                $choices['group'] ??= array_column($this->groups(), 'value');
            } elseif ($rule['field'] === 'country') {
                $choices['country'] ??= array_column($this->countries(), 'value');
            }
            if (isset($choices[$rule['field']]) && !in_array($rule['value'], $choices[$rule['field']], true)) {
                throw new LocalizedException(__('Choose an available group or country.'));
            }
        }
        return $segment;
    }

    public function save(Segment $segment): void
    {
        if ($segment->name === '' || mb_strlen($segment->name) > 100
            || preg_match('/[\p{C}<>{}]/u', $segment->name) !== 0
        ) {
            throw new LocalizedException(__('Enter a plain name of up to 100 characters.'));
        }
        try {
            $this->resource->getConnection()->insert($this->resource->getTableName(self::TABLE), [
                'code' => $segment->code,
                'website_id' => $segment->websiteId,
                'currency' => $segment->currency,
                'name' => $segment->name,
                'criteria' => json_encode(['match' => $segment->match, 'rules' => $segment->rules], JSON_THROW_ON_ERROR),
            ]);
        } catch (DuplicateException) {
            throw new LocalizedException(__('This website already has a segment with that name.'));
        }
    }

    public function get(string $code): Segment
    {
        $db = $this->resource->getConnection();
        $row = preg_match('/^sg[a-f0-9]{24}$/D', $code)
            ? $db->fetchRow($db->select()->from($this->resource->getTableName(self::TABLE))->where('code = ?', $code))
            : null;
        if (!$row) {
            throw new LocalizedException(__('Choose a saved customer segment in this shop.'));
        }
        $criteria = json_decode($row['criteria'], true, 8, JSON_THROW_ON_ERROR);
        return new Segment(
            $row['code'],
            $row['name'],
            (int) $row['website_id'],
            $row['currency'],
            $criteria['match'],
            $criteria['rules']
        );
    }

    /** In-flight runs continue using the definition they started with. */
    public function remove(string $code): void
    {
        $this->get($code);
        $db = $this->resource->getConnection();
        $uses = [
            'mageos_workflow' => 'definition',
            'mageos_workflow_draft' => 'settings',
            'mageos_workflow_execution' => 'definition_snapshot',
        ];
        foreach ($uses as $table => $column) {
            $query = $db->select()->from($this->resource->getTableName($table), ['workflow_id'])
                ->where("LOCATE(?, $column) > 0", $code)->limit(1);
            if ($table === 'mageos_workflow_execution') {
                $query->where('status IN (?)', [
                    WorkflowExecutionInterface::STATUS_PENDING,
                    WorkflowExecutionInterface::STATUS_RUNNING,
                    WorkflowExecutionInterface::STATUS_WAITING,
                ]);
            }
            if ($db->fetchRow($query)) {
                throw new LocalizedException(__('A workflow, draft or unfinished run still uses this segment.'));
            }
        }
        $db->delete($this->resource->getTableName(self::TABLE), ['code = ?' => $code]);
    }
}
