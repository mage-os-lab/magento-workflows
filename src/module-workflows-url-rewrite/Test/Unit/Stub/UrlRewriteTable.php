<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsUrlRewrite\Test\Unit\Stub;

use Magento\Framework\Serialize\Serializer\Json;
use Magento\UrlRewrite\Model\ResourceModel\UrlRewrite as UrlRewriteResource;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;

/**
 * The url_rewrite table in memory: rows keyed by ID.
 */
class UrlRewriteTable extends UrlRewriteResource implements UrlFinderInterface
{
    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    public function __construct()
    {
    }

    private array $snapshot = [];
    public ?int $failStore = null;

    public function beginTransaction()
    {
        $this->snapshot = $this->rows;
        return $this;
    }

    public function commit()
    {
        $this->snapshot = [];
        return $this;
    }

    public function rollBack()
    {
        $this->rows = $this->snapshot;
        return $this;
    }

    public function add(string $from, string $to, int $type = 0, int $storeId = 1): void
    {
        $this->rows[count($this->rows) + 1] = [
            'request_path' => $from,
            'target_path' => $to,
            'redirect_type' => $type,
            'store_id' => $storeId,
        ];
    }

    /**
     * @return string[] "1: old -> new (301)"
     */
    public function toStrings(): array
    {
        return array_values(array_map(
            static fn (array $row) => sprintf(
                '%d: %s -> %s (%d)',
                $row['store_id'],
                $row['request_path'],
                $row['target_path'],
                $row['redirect_type']
            ),
            $this->rows
        ));
    }

    public function findOneByData(array $data)
    {
        return $this->findAllByData($data)[0] ?? null;
    }

    public function findAllByData(array $data)
    {
        $found = [];
        foreach ($this->rows as $id => $row) {
            foreach ($data as $column => $values) {
                if (!in_array($row[$column], (array)$values)) {
                    continue 2;
                }
            }
            $found[] = new UrlRewrite($row + ['url_rewrite_id' => $id], new Json());
        }
        return $found;
    }

    public function load($object, $value, $field = null)
    {
        $object->setData(($this->rows[$value] ?? []) + ['id' => $value]);
        return $this;
    }

    public function save($object)
    {
        if ($this->failStore === (int)$object->getData('store_id')) {
            throw new \RuntimeException('Store failed');
        }
        $this->rows[$object->getId() ?: count($this->rows) + 1] = $object->getData();
        return $this;
    }

    public function delete($object)
    {
        unset($this->rows[$object->getId()]);
        return $this;
    }
}
